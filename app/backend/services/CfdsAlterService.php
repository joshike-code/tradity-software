<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CfdsMarketService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

class CfdsAlterService
{
    public const VALID_SCOPES = ['all_real', 'all_demo', 'account_real', 'account_demo', 'position'];
    public const VALID_CURVES = ['realistic', 'organic', 'live_overlay', 'smooth'];
    public const VALID_PULLBACK_INTENSITIES = ['calm', 'natural', 'choppy'];
    public const VALID_POST_ACTIONS = ['close_and_revert', 'hold_and_revert', 'revert_immediately'];

    public static function scopeKeyForAlter(array $alter): string
    {
        $scope = (string)($alter['scope'] ?? '');
        if ($scope === 'all_real') return 'all:real';
        if ($scope === 'all_demo') return 'all:demo';
        if ($scope === 'account_real' || $scope === 'account_demo') {
            return 'acc:' . (string)($alter['account'] ?? '');
        }
        if ($scope === 'position') {
            return 'pos:' . (string)($alter['position_id'] ?? '');
        }
        return 'base';
    }

    public static function getAlters(array $filters = []): array
    {
        $conn = Database::ensureConnection();
        $where = ['1 = 1'];
        $types = '';
        $params = [];

        $phase = strtolower(trim((string)($filters['phase'] ?? 'all')));
        if ($phase === 'live') {
            $where[] = "a.phase IN ('active', 'holding', 'reverting')";
        } elseif (in_array($phase, ['active', 'holding', 'reverting', 'completed', 'cancelled'], true)) {
            $where[] = "a.phase = ?";
            $types .= 's';
            $params[] = $phase;
        }

        $scope = strtolower(trim((string)($filters['scope'] ?? 'all')));
        if (in_array($scope, self::VALID_SCOPES, true)) {
            $where[] = "a.scope = ?";
            $types .= 's';
            $params[] = $scope;
        }

        $symbol = trim((string)($filters['symbol'] ?? ''));
        if ($symbol !== '') {
            $where[] = "a.symbol = ?";
            $types .= 's';
            $params[] = $symbol;
        }

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = "(a.alter_id LIKE ? OR a.symbol LIKE ? OR a.account LIKE ? OR a.position_id LIKE ? OR u.email LIKE ? OR a.note LIKE ?)";
            $types .= 'ssssss';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $where);
        $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 100;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;

        $sql = "SELECT a.*, m.name AS market_name, m.digits AS market_digits, u.email AS user_email
                FROM cfds_alters a
                LEFT JOIN cfds_markets m ON m.symbol = a.symbol
                LEFT JOIN users u ON u.id = a.user_id
                WHERE {$whereSql}
                ORDER BY FIELD(a.phase, 'active', 'holding', 'reverting', 'completed', 'cancelled'), a.started_at_ms DESC, a.id DESC
                LIMIT {$limit} OFFSET {$offset}";

        $stmt = $conn->prepare($sql);
        $rows = [];
        if ($stmt) {
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $rows[] = self::normalizeAlterRow($row);
            }
            $stmt->close();
        }

        $kpiRes = $conn->query("
            SELECT
                SUM(CASE WHEN phase IN ('active','holding','reverting') THEN 1 ELSE 0 END) AS live_count,
                SUM(CASE WHEN phase = 'active' THEN 1 ELSE 0 END) AS active_count,
                SUM(CASE WHEN phase = 'holding' THEN 1 ELSE 0 END) AS holding_count,
                SUM(CASE WHEN phase = 'reverting' THEN 1 ELSE 0 END) AS reverting_count,
                SUM(CASE WHEN phase = 'completed' THEN 1 ELSE 0 END) AS completed_count
            FROM cfds_alters
        ");
        $kpi = $kpiRes ? ($kpiRes->fetch_assoc() ?: []) : [];

        return [
            'alters' => $rows,
            'stats'  => [
                'live_count'      => (int)($kpi['live_count'] ?? 0),
                'active_count'    => (int)($kpi['active_count'] ?? 0),
                'holding_count'   => (int)($kpi['holding_count'] ?? 0),
                'reverting_count' => (int)($kpi['reverting_count'] ?? 0),
                'completed_count' => (int)($kpi['completed_count'] ?? 0),
            ],
        ];
    }

    public static function getActiveAlters(): array
    {
        $conn = Database::ensureConnection();
        $res = $conn->query("SELECT * FROM cfds_alters WHERE phase IN ('active', 'holding', 'reverting') ORDER BY id ASC");
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = self::normalizeAlterRow($row);
            }
        }
        return $rows;
    }

    public static function createAlter(array $input, ?int $adminId = null): array
    {
        $conn = Database::ensureConnection();
        $scope = strtolower(trim((string)($input['scope'] ?? '')));
        if (!in_array($scope, self::VALID_SCOPES, true)) {
            return ['ok' => false, 'code' => 422, 'message' => 'Invalid alter scope.'];
        }

        $curveStyle = strtolower(trim((string)($input['curve_style'] ?? 'realistic')));
        if (!in_array($curveStyle, self::VALID_CURVES, true)) {
            $curveStyle = 'realistic';
        }

        $pullbackIntensity = strtolower(trim((string)($input['pullback_intensity'] ?? 'natural')));
        if (!in_array($pullbackIntensity, self::VALID_PULLBACK_INTENSITIES, true)) {
            $pullbackIntensity = 'natural';
        }

        $postAction = strtolower(trim((string)($input['post_action'] ?? 'hold_and_revert')));
        if (!in_array($postAction, self::VALID_POST_ACTIONS, true)) {
            $postAction = 'hold_and_revert';
        }

        $durationSec = max(3, min(86400, (int)($input['duration_sec'] ?? 60)));
        $holdSec = $postAction === 'hold_and_revert' ? max(0, min(86400, (int)($input['hold_sec'] ?? 30))) : 0;
        $revertSec = max(1, min(3600, (int)($input['revert_sec'] ?? 20)));
        $volScale = max(0.0, min(5.0, (float)($input['volatility_scale'] ?? 1.0)));
        $alterChart = isset($input['alter_chart']) ? ((int)$input['alter_chart'] ? 1 : 0) : 1;
        $note = isset($input['note']) ? substr(trim((string)$input['note']), 0, 250) : null;

        $symbol = trim((string)($input['symbol'] ?? ''));
        $accountHash = !empty($input['account']) ? trim((string)$input['account']) : null;
        $userId = isset($input['user_id']) && (int)$input['user_id'] > 0 ? (int)$input['user_id'] : null;
        $positionId = !empty($input['position_id']) ? trim((string)$input['position_id']) : null;

        $targetPrice = isset($input['target_price']) && $input['target_price'] !== '' ? (float)$input['target_price'] : null;
        $targetPnl = isset($input['target_pnl']) && $input['target_pnl'] !== '' ? (float)$input['target_pnl'] : null;

        $market = null;
        $positionRow = null;

        if ($scope === 'position') {
            if (!$positionId) {
                return ['ok' => false, 'code' => 422, 'message' => 'position_id is required for position scope.'];
            }
            $pStmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1");
            $pStmt->bind_param("s", $positionId);
            $pStmt->execute();
            $positionRow = $pStmt->get_result()->fetch_assoc();
            $pStmt->close();
            if (!$positionRow) {
                return ['ok' => false, 'code' => 404, 'message' => 'Position not found.'];
            }
            if ($positionRow['status'] !== 'open') {
                return ['ok' => false, 'code' => 422, 'message' => 'Only open positions can be targeted.'];
            }
            $symbol = (string)$positionRow['symbol'];
            $accountHash = (string)$positionRow['account'];
            $userId = (int)$positionRow['user_id'];
            $market = CfdsMarketService::getMarketBySymbol($symbol);
        } elseif ($scope === 'account_real' || $scope === 'account_demo') {
            $expectedType = $scope === 'account_real' ? 'real' : 'demo';
            if ($accountHash) {
                $aStmt = $conn->prepare("SELECT user_id, id_hash, type, service FROM accounts WHERE id_hash = ? AND service = 'cfds' LIMIT 1");
                $aStmt->bind_param("s", $accountHash);
                $aStmt->execute();
                $accRow = $aStmt->get_result()->fetch_assoc();
                $aStmt->close();
                if (!$accRow) {
                    return ['ok' => false, 'code' => 404, 'message' => 'CFD account not found.'];
                }
                if ($accRow['type'] !== $expectedType) {
                    return ['ok' => false, 'code' => 422, 'message' => "Account {$accountHash} is not a {$expectedType} CFD account."];
                }
                $userId = (int)$accRow['user_id'];
            } elseif ($userId) {
                $aStmt = $conn->prepare("SELECT user_id, id_hash, type FROM accounts WHERE user_id = ? AND service = 'cfds' AND type = ? ORDER BY date DESC LIMIT 1");
                $aStmt->bind_param("is", $userId, $expectedType);
                $aStmt->execute();
                $accRow = $aStmt->get_result()->fetch_assoc();
                $aStmt->close();
                if (!$accRow) {
                    return ['ok' => false, 'code' => 404, 'message' => "User does not have a {$expectedType} CFD account."];
                }
                $accountHash = (string)$accRow['id_hash'];
            } else {
                return ['ok' => false, 'code' => 422, 'message' => 'account or user_id is required for account scope.'];
            }
            $market = CfdsMarketService::getMarketBySymbol($symbol);
        } else {
            $accountHash = null;
            $positionId = null;
            $market = CfdsMarketService::getMarketBySymbol($symbol);
        }

        if (!$market) {
            return ['ok' => false, 'code' => 404, 'message' => 'Target market not found.'];
        }
        $symbol = (string)$market['symbol'];
        $digits = max(0, (int)$market['digits']);

        // Get current live price as start_price if not overridden
        $cache = CfdsMarketService::getLiveSnapshotCache();
        $liveMid = isset($cache[$symbol]['price']) ? (float)$cache[$symbol]['price'] : (float)$market['last_price'];
        $startPrice = isset($input['start_price']) && (float)$input['start_price'] > 0
            ? round((float)$input['start_price'], $digits)
            : round($liveMid, $digits);

        if ($scope === 'position' && $positionRow) {
            $units = max(0.0001, (float)$positionRow['volume'] * (int)$positionRow['contract_size']);
            $entryPrice = (float)$positionRow['entry_price'];
            $isBuy = ($positionRow['side'] === 'buy');
            $halfSpread = max((float)$market['pip_size'], (float)$market['spread']) / 2.0;

            if ($targetPrice === null && $targetPnl !== null) {
                $exitQuoteNeeded = $isBuy
                    ? ($entryPrice + ($targetPnl / $units))
                    : ($entryPrice - ($targetPnl / $units));
                $rawMid = $isBuy ? ($exitQuoteNeeded + $halfSpread) : ($exitQuoteNeeded - $halfSpread);
                $targetPrice = round(max((float)$market['pip_size'], $rawMid), $digits);
            } elseif ($targetPrice !== null && $targetPnl === null) {
                $targetPrice = round(max((float)$market['pip_size'], $targetPrice), $digits);
                $exitAtTarget = $isBuy ? ($targetPrice - $halfSpread) : ($targetPrice + $halfSpread);
                $targetPnl = round(($isBuy ? ($exitAtTarget - $entryPrice) : ($entryPrice - $exitAtTarget)) * $units, 2);
            }
        }

        if ($targetPrice === null || $targetPrice <= 0) {
            return ['ok' => false, 'code' => 422, 'message' => 'Valid target_price (or target_pnl for position) is required.'];
        }
        $targetPrice = round($targetPrice, $digits);

        // Cancel any active/holding/reverting alter on the exact same scope/target
        $nowSql = gmdate('Y-m-d H:i:s');
        if ($scope === 'position') {
            $cStmt = $conn->prepare("UPDATE cfds_alters SET phase = 'cancelled', completed_at = ? WHERE scope = 'position' AND position_id = ? AND phase IN ('active','holding','reverting')");
            if ($cStmt) {
                $cStmt->bind_param("ss", $nowSql, $positionId);
                $cStmt->execute();
                $cStmt->close();
            }
        } elseif ($scope === 'account_real' || $scope === 'account_demo') {
            $cStmt = $conn->prepare("UPDATE cfds_alters SET phase = 'cancelled', completed_at = ? WHERE scope = ? AND account = ? AND symbol = ? AND phase IN ('active','holding','reverting')");
            if ($cStmt) {
                $cStmt->bind_param("ssss", $nowSql, $scope, $accountHash, $symbol);
                $cStmt->execute();
                $cStmt->close();
            }
        } else {
            $cStmt = $conn->prepare("UPDATE cfds_alters SET phase = 'cancelled', completed_at = ? WHERE scope = ? AND symbol = ? AND phase IN ('active','holding','reverting')");
            if ($cStmt) {
                $cStmt->bind_param("sss", $nowSql, $scope, $symbol);
                $cStmt->execute();
                $cStmt->close();
            }
        }

        $alterId = 'ALT-' . strtoupper(bin2hex(random_bytes(5)));
        $startedAtMs = (int)round(microtime(true) * 1000);
        $seed = random_int(10000, 99999999);

        $ins = $conn->prepare(
            "INSERT INTO cfds_alters
                (alter_id, scope, symbol, account, user_id, position_id, start_price, target_price, target_pnl, duration_sec, hold_sec, revert_sec, curve_style, pullback_intensity, volatility_scale, post_action, alter_chart, phase, started_at_ms, current_price, seed, note, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?)"
        );
        if (!$ins) {
            return ['ok' => false, 'code' => 500, 'message' => 'Failed to prepare alter insert: ' . $conn->error];
        }
        $ins->bind_param(
            "ssssisdddiiissdsiidisis",
            $alterId,
            $scope,
            $symbol,
            $accountHash,
            $userId,
            $positionId,
            $startPrice,
            $targetPrice,
            $targetPnl,
            $durationSec,
            $holdSec,
            $revertSec,
            $curveStyle,
            $pullbackIntensity,
            $volScale,
            $postAction,
            $alterChart,
            $startedAtMs,
            $startPrice,
            $seed,
            $note,
            $adminId,
            $nowSql
        );
        if (!$ins->execute()) {
            $err = $ins->error;
            $ins->close();
            return ['ok' => false, 'code' => 500, 'message' => 'Failed to create alter rule: ' . $err];
        }
        $ins->close();

        WebSocketNotificationQueue::queueCfdsAlterReload();

        $rowStmt = $conn->prepare("SELECT * FROM cfds_alters WHERE alter_id = ? LIMIT 1");
        $rowStmt->bind_param("s", $alterId);
        $rowStmt->execute();
        $created = $rowStmt->get_result()->fetch_assoc();
        $rowStmt->close();

        return [
            'ok'    => true,
            'alter' => self::normalizeAlterRow($created ?: []),
        ];
    }

    public static function controlAlter(string $alterId, string $action): array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM cfds_alters WHERE alter_id = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'code' => 500, 'message' => 'DB prepare failed.'];
        }
        $stmt->bind_param("s", $alterId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['ok' => false, 'code' => 404, 'message' => 'Alter rule not found.'];
        }
        if (in_array($row['phase'], ['completed', 'cancelled'], true)) {
            return ['ok' => false, 'code' => 422, 'message' => 'Alter rule is already ' . $row['phase'] . '.'];
        }

        $nowMs = (int)round(microtime(true) * 1000);
        $nowSql = gmdate('Y-m-d H:i:s');
        $act = strtolower(trim($action));

        if ($act === 'revert_now') {
            $fromPrice = (float)($row['current_price'] ?? $row['target_price']);
            $upd = $conn->prepare(
                "UPDATE cfds_alters SET phase = 'reverting', phase_changed_at_ms = ?, revert_from_price = ? WHERE alter_id = ?"
            );
            $upd->bind_param("ids", $nowMs, $fromPrice, $alterId);
            $upd->execute();
            $upd->close();
        } elseif ($act === 'cancel_immediate' || $act === 'cancel') {
            $upd = $conn->prepare(
                "UPDATE cfds_alters SET phase = 'cancelled', phase_changed_at_ms = ?, completed_at = ? WHERE alter_id = ?"
            );
            $upd->bind_param("iss", $nowMs, $nowSql, $alterId);
            $upd->execute();
            $upd->close();
        } else {
            return ['ok' => false, 'code' => 422, 'message' => 'Unsupported action. Allowed: revert_now, cancel_immediate.'];
        }

        WebSocketNotificationQueue::queueCfdsAlterReload();
        return ['ok' => true, 'alter_id' => $alterId, 'action' => $act];
    }

    public static function getCandidateScopeKeysForConnection(?string $accountHash, ?string $accountType, string $symbol): array
    {
        $conn = Database::ensureConnection();
        $keys = [];

        if ($accountType === 'real' || $accountType === 'demo') {
            $keys[] = 'all:' . $accountType;
        }
        if ($accountHash !== null && $accountHash !== '') {
            $keys[] = 'acc:' . $accountHash;

            // Any open position (or recent position) altered on this account & symbol
            $pStmt = $conn->prepare(
                "SELECT position_id FROM cfds_positions WHERE account = ? AND symbol = ? AND status = 'open' ORDER BY id ASC"
            );
            if ($pStmt) {
                $pStmt->bind_param("ss", $accountHash, $symbol);
                $pStmt->execute();
                $pRes = $pStmt->get_result();
                while ($pRow = $pRes->fetch_assoc()) {
                    $keys[] = 'pos:' . (string)$pRow['position_id'];
                }
                $pStmt->close();
            }
        }

        return array_values(array_unique($keys));
    }

    public static function getMerged1mCandles(string $symbol, int $limit, ?string $accountHash = null, ?string $accountType = null): array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare(
            "SELECT bucket_ms, open, high, low, close FROM cfds_candles WHERE symbol = ? ORDER BY bucket_ms DESC LIMIT ?"
        );
        $raw1m = [];
        if ($stmt) {
            $stmt->bind_param("si", $symbol, $limit);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $raw1m[(int)$row['bucket_ms']] = [
                    'time'  => (int)$row['bucket_ms'],
                    'open'  => (float)$row['open'],
                    'high'  => (float)$row['high'],
                    'low'   => (float)$row['low'],
                    'close' => (float)$row['close'],
                ];
            }
            $stmt->close();
        }

        if (empty($raw1m)) {
            return [];
        }

        $minBucket = min(array_keys($raw1m));
        $scopeKeys = self::getCandidateScopeKeysForConnection($accountHash, $accountType, $symbol);
        if (!empty($scopeKeys)) {
            foreach ($scopeKeys as $sk) {
                $aStmt = $conn->prepare(
                    "SELECT bucket_ms, open, high, low, close FROM cfds_altered_candles WHERE scope_key = ? AND symbol = ? AND bucket_ms >= ? ORDER BY bucket_ms ASC"
                );
                if ($aStmt) {
                    $aStmt->bind_param("ssi", $sk, $symbol, $minBucket);
                    $aStmt->execute();
                    $aRes = $aStmt->get_result();
                    while ($aRow = $aRes->fetch_assoc()) {
                        $b = (int)$aRow['bucket_ms'];
                        $raw1m[$b] = [
                            'time'  => $b,
                            'open'  => (float)$aRow['open'],
                            'high'  => (float)$aRow['high'],
                            'low'   => (float)$aRow['low'],
                            'close' => (float)$aRow['close'],
                        ];
                    }
                    $aStmt->close();
                }
            }
        }

        ksort($raw1m);
        return array_values($raw1m);
    }

    public static function normalizeAlterRow(array $row): array
    {
        if (empty($row)) return [];
        $nowMs = (int)round(microtime(true) * 1000);
        $startedAt = (int)($row['started_at_ms'] ?? 0);
        $durMs = max(1000, ((int)($row['duration_sec'] ?? 60)) * 1000);
        $phase = (string)($row['phase'] ?? 'active');

        $progress = 0.0;
        if ($phase === 'active') {
            $progress = min(1.0, max(0.0, ($nowMs - $startedAt) / $durMs));
        } elseif ($phase === 'holding') {
            $progress = 1.0;
        } elseif ($phase === 'reverting') {
            $revStart = (int)($row['phase_changed_at_ms'] ?? $nowMs);
            $revMs = max(1000, ((int)($row['revert_sec'] ?? 20)) * 1000);
            $progress = min(1.0, max(0.0, ($nowMs - $revStart) / $revMs));
        } elseif ($phase === 'completed') {
            $progress = 1.0;
        }

        return [
            'id'                    => (int)($row['id'] ?? 0),
            'alter_id'              => (string)($row['alter_id'] ?? ''),
            'scope'                 => (string)($row['scope'] ?? ''),
            'symbol'                => (string)($row['symbol'] ?? ''),
            'market_name'           => (string)($row['market_name'] ?? ($row['symbol'] ?? '')),
            'digits'                => isset($row['market_digits']) ? (int)$row['market_digits'] : 2,
            'account'               => $row['account'] !== null ? (string)$row['account'] : null,
            'user_id'               => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'user_email'            => $row['user_email'] ?? null,
            'position_id'           => $row['position_id'] !== null ? (string)$row['position_id'] : null,
            'start_price'           => (float)($row['start_price'] ?? 0),
            'target_price'          => (float)($row['target_price'] ?? 0),
            'target_pnl'            => $row['target_pnl'] !== null ? (float)$row['target_pnl'] : null,
            'current_price'         => $row['current_price'] !== null ? (float)$row['current_price'] : (float)($row['start_price'] ?? 0),
            'duration_sec'          => (int)($row['duration_sec'] ?? 60),
            'hold_sec'              => (int)($row['hold_sec'] ?? 0),
            'revert_sec'            => (int)($row['revert_sec'] ?? 20),
            'curve_style'           => (string)($row['curve_style'] ?? 'realistic'),
            'pullback_intensity'    => (string)($row['pullback_intensity'] ?? 'natural'),
            'volatility_scale'      => (float)($row['volatility_scale'] ?? 1.0),
            'post_action'           => (string)($row['post_action'] ?? 'hold_and_revert'),
            'alter_chart'           => ((int)($row['alter_chart'] ?? 1) === 1),
            'phase'                 => $phase,
            'started_at_ms'         => $startedAt,
            'phase_changed_at_ms'   => $row['phase_changed_at_ms'] !== null ? (int)$row['phase_changed_at_ms'] : null,
            'revert_from_price'     => $row['revert_from_price'] !== null ? (float)$row['revert_from_price'] : null,
            'seed'                  => (int)($row['seed'] ?? 12345),
            'progress'              => round($progress, 4),
            'note'                  => $row['note'] ?? null,
            'created_at'            => $row['created_at'] ?? null,
            'completed_at'          => $row['completed_at'] ?? null,
        ];
    }
}
