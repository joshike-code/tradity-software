<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CfdsMarketService.php';
require_once __DIR__ . '/CfdsMarketScheduleService.php';
require_once __DIR__ . '/PlanService.php';
require_once __DIR__ . '/KycService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

class CfdsTradeService
{
    public static function resolveUserCfdsAccount(mysqli $conn, int $userId, ?string $accountFilter = null): ?array
    {
        $filter = $accountFilter !== null ? trim($accountFilter) : '';

        if ($filter === 'real' || $filter === 'demo') {
            $stmt = $conn->prepare(
                "SELECT * FROM accounts WHERE user_id = ? AND service = 'cfds' AND type = ? ORDER BY date DESC LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param("is", $userId, $filter);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                return $row ?: null;
            }
            return null;
        }

        if ($filter !== '') {
            $stmt = $conn->prepare(
                "SELECT * FROM accounts WHERE user_id = ? AND id_hash = ? AND service = 'cfds' LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param("is", $userId, $filter);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                return $row ?: null;
            }
            return null;
        }

        $targetHash = null;
        $uStmt = $conn->prepare("SELECT current_account FROM users WHERE id = ? LIMIT 1");
        if ($uStmt) {
            $uStmt->bind_param("i", $userId);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
            if ($uRow && !empty($uRow['current_account'])) {
                $targetHash = (string)$uRow['current_account'];
            }
        }

        if ($targetHash) {
            $stmt = $conn->prepare(
                "SELECT * FROM accounts WHERE user_id = ? AND id_hash = ? AND service = 'cfds' LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param("is", $userId, $targetHash);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row) {
                    return $row;
                }
            }
        }

        $fallback = $conn->prepare(
            "SELECT * FROM accounts WHERE user_id = ? AND service = 'cfds' ORDER BY FIELD(type, 'demo', 'real'), date DESC LIMIT 1"
        );
        if ($fallback) {
            $fallback->bind_param("i", $userId);
            $fallback->execute();
            $row = $fallback->get_result()->fetch_assoc();
            $fallback->close();
            return $row ?: null;
        }

        return null;
    }

    public static function getEffectiveLimitsForAccount(int $userId, string $accountType, array $market, ?array $accountRow = null): array
    {
        $accLev = isset($accountRow['leverage']) ? (int)$accountRow['leverage'] : 0;
        $baseLeverage = $accLev > 0 ? $accLev : max(1, (int)($market['leverage'] ?? 100));
        if ($accountType !== 'real') {
            return [
                'max_leverage' => $baseLeverage,
                'min_spread'   => 0.0,
                'plan_slug'    => null,
                'plan_name'    => null,
            ];
        }

        $planLimits = PlanService::getEffectiveCfdLimits($userId);
        return [
            'max_leverage' => min($baseLeverage, max(1, (int)($planLimits['max_leverage'] ?? $baseLeverage))),
            'min_spread'   => round((float)($planLimits['min_spread'] ?? 0), 2),
            'plan_slug'    => $planLimits['plan_slug'] ?? 'free',
            'plan_name'    => $planLimits['plan_name'] ?? 'Free',
        ];
    }

    public static function computePositionPnl(array $pos, float $exitQuotePrice): float
    {
        $entry = (float)($pos['entry_price'] ?? 0);
        $volume = (float)($pos['volume'] ?? 0.01);
        $contractSize = max(1, (int)($pos['contract_size'] ?? 1));
        $isBuy = (strtolower((string)($pos['side'] ?? 'buy')) === 'buy');
        $diff = $isBuy ? ($exitQuotePrice - $entry) : ($entry - $exitQuotePrice);
        return round($diff * $volume * $contractSize, 2);
    }

    public static function getLiveMidForSymbol(string $symbol): ?array
    {
        $cache = CfdsMarketService::getLiveSnapshotCache();
        if (isset($cache[$symbol]['price'])) {
            return [
                'price' => (float)$cache[$symbol]['price'],
                'tsMs'  => isset($cache[$symbol]['tsMs']) ? (int)$cache[$symbol]['tsMs'] : (int)round(microtime(true) * 1000),
            ];
        }
        $market = CfdsMarketService::getMarketBySymbol($symbol);
        if ($market) {
            return [
                'price' => (float)$market['last_price'],
                'tsMs'  => (int)round(microtime(true) * 1000),
            ];
        }
        return null;
    }

    /**
     * Returns an error response array if the given market symbol is currently closed,
     * or null when the market is open (or cannot be resolved).
     */
    public static function checkMarketOpenForSymbol(string $symbol, ?array $settings = null): ?array
    {
        $market = CfdsMarketService::getMarketBySymbol($symbol);
        if (!$market) {
            return null;
        }
        $settings = $settings ?? CfdsMarketService::getGlobalSettings();
        $snapshots = CfdsMarketService::getLiveSnapshotCache();
        $meta = CfdsMarketService::getLiveSnapshotMeta();
        $symKey = (string)$market['symbol'];
        $symSnap = $snapshots[$symKey] ?? [];
        $feedState = [
            'lastFinnhubTickMs'       => (int)($symSnap['lastFinnhubTickMs'] ?? 0),
            'finnhubGlobalLastTickMs' => (int)($meta['finnhubGlobalLastTickMs'] ?? 0),
            'finnhubAliveSinceMs'     => (int)($meta['finnhubAliveSinceMs'] ?? 0),
        ];

        $schedule = CfdsMarketScheduleService::evaluateMarketStatus($market, $settings, null, $feedState);
        if (!empty($schedule['isClosed'])) {
            $reopenTxt = !empty($schedule['reopensAtLabel']) ? " Reopens at {$schedule['reopensAtLabel']}." : '';
            return [
                'ok'        => false,
                'code'      => 403,
                'errorCode' => 'MARKET_CLOSED',
                'message'   => "Market is currently closed.{$reopenTxt}",
            ];
        }

        return null;
    }

    public static function placeOrder(
        int $userId,
        array $params,
        ?float $authoritativeMid = null,
        ?int $authoritativeTimeMs = null
    ): array {
        $conn = Database::ensureConnection();
        $settings = CfdsMarketService::getGlobalSettings();

        if ((int)$settings['cfds_enabled'] !== 1) {
            return ['ok' => false, 'code' => 403, 'message' => 'CFDs trading is currently disabled by administrator.'];
        }

        $symbolOrName = trim((string)($params['symbol'] ?? ($params['market'] ?? '')));
        $market = CfdsMarketService::getMarketBySymbol($symbolOrName);
        if (!$market || (int)$market['is_active'] !== 1) {
            return ['ok' => false, 'code' => 404, 'message' => 'Selected market is unavailable.'];
        }

        $symKey = (string)$market['symbol'];
        $closedErr = self::checkMarketOpenForSymbol($symKey, $settings);
        if ($closedErr !== null) {
            return $closedErr;
        }

        $sideRaw = strtolower(trim((string)($params['side'] ?? ($params['direction'] ?? 'buy'))));
        $side = ($sideRaw === 'sell' || $sideRaw === 'fall') ? 'sell' : 'buy';

        $accountFilter = isset($params['account']) ? trim((string)$params['account']) : null;
        $accountRow = self::resolveUserCfdsAccount($conn, $userId, $accountFilter);
        if (!$accountRow) {
            return ['ok' => false, 'code' => 404, 'message' => 'CFD account not found.'];
        }
        if (($accountRow['status'] ?? 'active') === 'suspended') {
            return ['ok' => false, 'code' => 403, 'message' => 'Your CFD account is suspended.'];
        }

        $accountHash = (string)$accountRow['id_hash'];
        $accountType = strtolower((string)($accountRow['type'] ?? 'demo'));

        $configuredLeverage = isset($accountRow['leverage']) ? (int)$accountRow['leverage'] : 0;
        if ($configuredLeverage <= 0) {
            return [
                'ok'          => false,
                'code'        => 422,
                'errorCode'   => 'LEVERAGE_NOT_SET',
                'accountType' => $accountType,
                'message'     => 'Please configure a leverage for your CFDs account before trading.',
            ];
        }

        if ($accountType === 'real') {
            $kycStatus = KycService::checkUserKycPermission('trade', $userId);
            if (!$kycStatus['has_access']) {
                return [
                    'ok'        => false,
                    'code'      => 403,
                    'errorCode' => 'KYC_REQUIRED',
                    'message'   => $kycStatus['error_message'] ?? 'Complete your profile setup to trade on a real account.',
                ];
            }
        }

        $volume = round((float)($params['volume'] ?? 0.01), 2);
        $minVol = max(0.01, (float)$market['min_volume']);
        $maxVol = max($minVol, (float)$market['max_volume']);
        if ($volume < $minVol || $volume > $maxVol) {
            return ['ok' => false, 'code' => 422, 'message' => "Volume must be between {$minVol} and {$maxVol} lots."];
        }

        $limits = self::getEffectiveLimitsForAccount($userId, $accountType, $market, $accountRow);
        $leverage = (int)$limits['max_leverage'];
        if (isset($params['leverage']) && (int)$params['leverage'] > 0) {
            $leverage = min($leverage, (int)$params['leverage']);
        }
        $leverage = max(1, $leverage);

        $mid = $authoritativeMid;
        $nowMs = $authoritativeTimeMs;
        if ($mid === null || $nowMs === null) {
            $live = self::getLiveMidForSymbol($symKey);
            if (!$live) {
                return ['ok' => false, 'code' => 503, 'message' => 'Market price feed unavailable.'];
            }
            $mid = $mid ?? $live['price'];
            $nowMs = $nowMs ?? $live['tsMs'];
        }

        $quote = CfdsMarketService::buildQuote($market, (float)$mid, $limits);
        $digits = (int)$quote['digits'];
        $contractSize = max(1, (int)$market['contract_size']);

        $rawOrderType = strtolower(trim((string)($params['orderType'] ?? ($params['order_type'] ?? 'market'))));
        $triggerPrice = isset($params['triggerPrice']) && $params['triggerPrice'] !== '' && $params['triggerPrice'] !== null
            ? round((float)$params['triggerPrice'], $digits)
            : null;

        $isPending = ($rawOrderType !== 'market' && $triggerPrice !== null && $triggerPrice > 0);
        if ($isPending) {
            if ($rawOrderType === 'limit' || $rawOrderType === 'stop') {
                $orderType = $rawOrderType;
            } else {
                $refPrice = $side === 'buy' ? $quote['ask'] : $quote['bid'];
                $orderType = $side === 'buy'
                    ? ($triggerPrice <= $refPrice ? 'limit' : 'stop')
                    : ($triggerPrice >= $refPrice ? 'limit' : 'stop');
            }
            $entryPrice = $triggerPrice;
        } else {
            $orderType = 'market';
            $triggerPrice = null;
            $entryPrice = $side === 'buy' ? $quote['ask'] : $quote['bid'];
        }

        $stopLoss = null;
        if (array_key_exists('stopLoss', $params) && $params['stopLoss'] !== '' && $params['stopLoss'] !== null) {
            if (!is_numeric($params['stopLoss']) || (float)$params['stopLoss'] <= 0) {
                return ['ok' => false, 'code' => 422, 'errorCode' => 'INVALID_TP_SL', 'message' => 'Stop Loss must be a valid positive price.'];
            }
            $stopLoss = round((float)$params['stopLoss'], $digits);
        }

        $takeProfit = null;
        if (array_key_exists('takeProfit', $params) && $params['takeProfit'] !== '' && $params['takeProfit'] !== null) {
            if (!is_numeric($params['takeProfit']) || (float)$params['takeProfit'] <= 0) {
                return ['ok' => false, 'code' => 422, 'errorCode' => 'INVALID_TP_SL', 'message' => 'Take Profit must be a valid positive price.'];
            }
            $takeProfit = round((float)$params['takeProfit'], $digits);
        }

        $tpSlErr = self::validateTpSlLevels(
            $side,
            $isPending ? 'pending' : 'market',
            $market,
            $quote,
            $triggerPrice,
            $stopLoss,
            $takeProfit
        );
        if ($tpSlErr !== null) {
            return $tpSlErr;
        }

        $notional = $entryPrice * $volume * $contractSize;
        $margin = round(max(0.01, $notional / $leverage), 2);
        $commissionRate = (float)($market['commission_rate'] ?? 0.15);
        $fees = round(max(0.01, $quote['spread'] * $volume * $contractSize * $commissionRate), 2);

        $positionId = ($isPending ? 'ORD-' : 'CFD-') . strtoupper(bin2hex(random_bytes(5)));
        $status = $isPending ? 'pending' : 'open';
        $createdAt = gmdate('Y-m-d H:i:s');
        $openedAtMs = $isPending ? null : $nowMs;
        $storedEntryPrice = $isPending ? null : $entryPrice;

        $conn->begin_transaction();
        try {
            $cntStmt = $conn->prepare(
                "SELECT COUNT(*) AS cnt FROM cfds_positions WHERE user_id = ? AND account = ? AND status IN ('open', 'pending')"
            );
            $cntStmt->bind_param("is", $userId, $accountHash);
            $cntStmt->execute();
            $cntRow = $cntStmt->get_result()->fetch_assoc();
            $cntStmt->close();
            if ($cntRow && (int)$cntRow['cnt'] >= (int)$settings['max_open_positions_per_user']) {
                $conn->rollback();
                return [
                    'ok'      => false,
                    'code'    => 429,
                    'message' => "Maximum concurrent open/pending CFD positions ({$settings['max_open_positions_per_user']}) reached.",
                ];
            }

            $aStmt = $conn->prepare("SELECT id, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            $aStmt->bind_param("si", $accountHash, $userId);
            $aStmt->execute();
            $lockedAcc = $aStmt->get_result()->fetch_assoc();
            $aStmt->close();
            if (!$lockedAcc) {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'message' => 'CFD account not found.'];
            }

            $balance = round((float)$lockedAcc['balance'], 2);

            if (class_exists('HookManager')) {
                $gate = HookManager::applyFilters('cfds.order.before_place', [
                    'allowed'      => true,
                    'message'      => '',
                    'code'         => 400,
                    'user_id'      => $userId,
                    'account'      => $accountHash,
                    'account_type' => $accountType,
                    'symbol'       => $symbol,
                    'side'         => $side,
                    'order_type'   => $orderType,
                    'volume'       => $volume,
                    'leverage'     => $leverage,
                    'margin'       => $margin,
                    'balance'      => $balance,
                ]);
                if (is_array($gate) && array_key_exists('allowed', $gate) && !$gate['allowed']) {
                    $conn->rollback();
                    $errMsg = trim((string)($gate['message'] ?? '')) ?: 'Order blocked by platform rule.';
                    $errCode = (int)($gate['code'] ?? 400);
                    if ($errCode < 400 || $errCode >= 500) {
                        $errCode = 400;
                    }
                    return ['ok' => false, 'code' => $errCode, 'message' => $errMsg];
                }
            }

            if ($balance < $margin) {
                $conn->rollback();
                return [
                    'ok'          => false,
                    'code'        => 402,
                    'errorCode'   => 'INSUFFICIENT_BALANCE',
                    'accountType' => $accountType,
                    'balance'     => $balance,
                    'message'     => $accountType === 'real'
                        ? 'Insufficient free margin in your Real CFD account. Transfer funds from your wallet to continue.'
                        : 'Insufficient Demo account balance. Reset your Demo balance to continue trading.',
                ];
            }

            $newBalance = round($balance - $margin, 2);
            $updAcc = $conn->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
            $updAcc->bind_param("di", $newBalance, $lockedAcc['id']);
            if (!$updAcc->execute()) {
                $updAcc->close();
                throw new \RuntimeException('Failed to lock margin on account.');
            }
            $updAcc->close();

            $ins = $conn->prepare(
                "INSERT INTO cfds_positions
                    (position_id, user_id, account, account_type, symbol, market_name, digits, side, order_type, volume, initial_volume, leverage, contract_size, margin, fees, swap, trigger_price, entry_price, stop_loss, take_profit, pnl, payout, status, opened_at_ms, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, 0.00, 0.00, ?, ?, ?)"
            );
            if (!$ins) {
                throw new \RuntimeException('Failed to prepare cfds_positions insert: ' . $conn->error);
            }

            // 22 placeholders:
            // s(position_id) i(user_id) s(account) s(account_type) s(symbol) s(market_name) i(digits)
            // s(side) s(order_type) d(volume) d(initial_volume) i(leverage) i(contract_size)
            // d(margin) d(fees) d(trigger_price) d(entry_price) d(stop_loss) d(take_profit)
            // s(status) i(opened_at_ms) s(created_at)
            $ins->bind_param(
                "sissssissddiiddddddsis",
                $positionId,
                $userId,
                $accountHash,
                $accountType,
                $symKey,
                $market['name'],
                $digits,
                $side,
                $orderType,
                $volume,
                $volume,
                $leverage,
                $contractSize,
                $margin,
                $fees,
                $triggerPrice,
                $storedEntryPrice,
                $stopLoss,
                $takeProfit,
                $status,
                $openedAtMs,
                $createdAt
            );
            if (!$ins->execute()) {
                $err = $ins->error;
                $ins->close();
                throw new \RuntimeException('Failed to insert CFD position: ' . $err);
            }
            $ins->close();

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ['ok' => false, 'code' => 500, 'message' => $e->getMessage()];
        }

        $row = self::getRawPositionById($conn, $positionId);
        $formatted = self::formatPositionForClient($row, (float)$mid);

        $orderPayload = $isPending
            ? [
                'ok'          => true,
                'isPending'   => true,
                'order'       => $formatted,
                'account'     => $accountHash,
                'accountType' => $accountType,
                'balance'     => $newBalance,
            ]
            : [
                'ok'          => true,
                'isPending'   => false,
                'contract'    => $formatted,
                'position'    => $formatted,
                'account'     => $accountHash,
                'accountType' => $accountType,
                'balance'     => $newBalance,
            ];

        if (class_exists('HookManager')) {
            HookManager::doAction('cfds.order.placed', $orderPayload);
        }
        if ($accountType === 'real') {
            try {
                require_once __DIR__ . '/TelegramService.php';
                $label = $isPending ? 'Pending CFD Order Placed' : 'CFD Order Opened';
                TelegramService::notifyUserAction(
                    'trading',
                    $label,
                    "Symbol: {$symbol}\nSide: " . strtoupper($side) . " ({$orderType})\nVolume: {$volume} lots | Leverage: 1:{$leverage}\nMargin: \$" . number_format($margin, 2),
                    $userId
                );
            } catch (\Throwable $te) {}
        }
        return $orderPayload;
    }

    public static function activatePendingOrder(string $positionId, float $fillPrice, ?int $nowMs = null): array
    {
        $conn = Database::ensureConnection();
        $tsMs = $nowMs ?? (int)round(microtime(true) * 1000);

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param("s", $positionId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row || $row['status'] !== 'pending') {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'message' => 'Pending order not found or already processed.'];
            }

            $digits = (int)$row['digits'];
            $entry = round($fillPrice, $digits);
            $upd = $conn->prepare(
                "UPDATE cfds_positions SET status = 'open', entry_price = ?, opened_at_ms = ? WHERE id = ? AND status = 'pending'"
            );
            $upd->bind_param("dii", $entry, $tsMs, $row['id']);
            $upd->execute();
            $upd->close();

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ['ok' => false, 'code' => 500, 'message' => $e->getMessage()];
        }

        $updated = self::getRawPositionById($conn, $positionId);
        return [
            'ok'       => true,
            'position' => self::formatPositionForClient($updated, $fillPrice),
            'userId'   => (int)$updated['user_id'],
            'account'  => (string)$updated['account'],
        ];
    }

    public static function closePosition(
        string $positionId,
        float $exitQuotePrice,
        string $closeReason = 'Manual close',
        ?int $userIdGuard = null,
        ?int $nowMs = null
    ): array {
        $conn = Database::ensureConnection();
        $tsMs = $nowMs ?? (int)round(microtime(true) * 1000);
        $closedAt = gmdate('Y-m-d H:i:s');

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param("s", $positionId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'message' => 'Position not found.'];
            }
            if ($userIdGuard !== null && (int)$row['user_id'] !== $userIdGuard) {
                $conn->rollback();
                return ['ok' => false, 'code' => 403, 'message' => 'Forbidden.'];
            }
            if ($row['status'] !== 'open') {
                $conn->rollback();
                return ['ok' => false, 'code' => 409, 'message' => 'Position already closed.'];
            }
            if ($userIdGuard !== null) {
                $closedErr = self::checkMarketOpenForSymbol((string)$row['symbol']);
                if ($closedErr !== null) {
                    $conn->rollback();
                    return $closedErr;
                }
            }

            $digits = (int)$row['digits'];
            $finalExit = round($exitQuotePrice, $digits);
            $pnl = self::computePositionPnl($row, $finalExit);
            $margin = round((float)$row['margin'], 2);
            $returned = round(max(0.0, $margin + $pnl), 2);

            $updPos = $conn->prepare(
                "UPDATE cfds_positions
                 SET status = 'closed', exit_price = ?, pnl = ?, payout = ?, close_reason = ?, closed_at_ms = ?, closed_at = ?
                 WHERE id = ? AND status = 'open'"
            );
            $updPos->bind_param("dddsisi", $finalExit, $pnl, $returned, $closeReason, $tsMs, $closedAt, $row['id']);
            $updPos->execute();
            $updPos->close();

            $aStmt = $conn->prepare("SELECT id, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            $aStmt->bind_param("si", $row['account'], $row['user_id']);
            $aStmt->execute();
            $accRow = $aStmt->get_result()->fetch_assoc();
            $aStmt->close();

            $newBalance = $accRow ? round((float)$accRow['balance'] + $returned, 2) : 0.0;
            if ($accRow) {
                $uAcc = $conn->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
                $uAcc->bind_param("di", $newBalance, $accRow['id']);
                $uAcc->execute();
                $uAcc->close();
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ['ok' => false, 'code' => 500, 'message' => $e->getMessage()];
        }

        $settledRow = self::getRawPositionById($conn, $positionId);
        $formatted = self::formatPositionForClient($settledRow, $finalExit);

        $closePayload = [
            'ok'          => true,
            'position'    => $formatted,
            'contract'    => $formatted,
            'userId'      => (int)$row['user_id'],
            'account'     => (string)$row['account'],
            'accountType' => (string)$row['account_type'],
            'balance'     => $newBalance,
            'profit'      => $pnl,
            'closeReason' => $closeReason,
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('cfds.position.closed', $closePayload);
        }
        if ((string)$row['account_type'] === 'real') {
            try {
                require_once __DIR__ . '/TelegramService.php';
                $pnlFormatted = ($pnl >= 0 ? '+$' : '-$') . number_format(abs((float)$pnl), 2);
                TelegramService::notifyUserAction(
                    'trading',
                    'CFD Position Closed',
                    "Symbol: {$row['symbol']}\nReason: {$closeReason}\nP&L: {$pnlFormatted}\nNew Balance: \$" . number_format($newBalance, 2),
                    (int)$row['user_id']
                );
            } catch (\Throwable $te) {}
        }
        return $closePayload;
    }

    public static function partialClosePosition(
        int $userId,
        string $positionId,
        float $closeVolume,
        float $exitQuotePrice,
        ?int $nowMs = null
    ): array {
        $conn = Database::ensureConnection();
        $tsMs = $nowMs ?? (int)round(microtime(true) * 1000);
        $closedAt = gmdate('Y-m-d H:i:s');

        if ($closeVolume <= 0) {
            return ['ok' => false, 'code' => 422, 'message' => 'Invalid partial close volume.'];
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param("si", $positionId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row || $row['status'] !== 'open') {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'message' => 'Open position not found.'];
            }
            $closedErr = self::checkMarketOpenForSymbol((string)$row['symbol']);
            if ($closedErr !== null) {
                $conn->rollback();
                return $closedErr;
            }

            $totalVol = (float)$row['volume'];
            if ($closeVolume >= $totalVol - 0.00001) {
                $conn->rollback();
                return self::closePosition($positionId, $exitQuotePrice, 'Manual close', $userId, $tsMs);
            }

            $digits = (int)$row['digits'];
            $finalExit = round($exitQuotePrice, $digits);
            $ratio = $closeVolume / $totalVol;
            $fullPnl = self::computePositionPnl($row, $finalExit);
            $closedPnl = round($fullPnl * $ratio, 2);
            $closedMargin = round((float)$row['margin'] * $ratio, 2);
            $returned = round(max(0.0, $closedMargin + $closedPnl), 2);

            $remVol = round($totalVol - $closeVolume, 2);
            $remMargin = round(max(0.01, (float)$row['margin'] - $closedMargin), 2);

            $upd = $conn->prepare("UPDATE cfds_positions SET volume = ?, margin = ? WHERE id = ?");
            $upd->bind_param("ddi", $remVol, $remMargin, $row['id']);
            $upd->execute();
            $upd->close();

            $closedPid = 'CFD-' . strtoupper(bin2hex(random_bytes(5)));
            $openedAtMs = $row['opened_at_ms'] !== null ? (int)$row['opened_at_ms'] : $tsMs;
            $zero = 0.00;
            $reason = 'Partial close';

            $ins = $conn->prepare(
                "INSERT INTO cfds_positions
                    (position_id, user_id, account, account_type, symbol, market_name, digits, side, order_type, volume, initial_volume, leverage, contract_size, margin, fees, swap, entry_price, exit_price, stop_loss, take_profit, pnl, payout, status, close_reason, parent_position_id, opened_at_ms, closed_at_ms, created_at, closed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, ?, 'closed', ?, ?, ?, ?, ?, ?)"
            );
            $ins->bind_param(
                "sissssissddiiddddddddssiiss",
                $closedPid,
                $row['user_id'],
                $row['account'],
                $row['account_type'],
                $row['symbol'],
                $row['market_name'],
                $row['digits'],
                $row['side'],
                $row['order_type'],
                $closeVolume,
                $row['initial_volume'],
                $row['leverage'],
                $row['contract_size'],
                $closedMargin,
                $zero,
                $row['entry_price'],
                $finalExit,
                $row['stop_loss'],
                $row['take_profit'],
                $closedPnl,
                $returned,
                $reason,
                $positionId,
                $openedAtMs,
                $tsMs,
                $row['created_at'],
                $closedAt
            );
            // Count check: 7(sissssi) + 6(ssddii) + 8(dddddddd) + 2(ss) + 2(ii) + 2(ss) = 27!
            if (!$ins->execute()) {
                $err = $ins->error;
                $ins->close();
                throw new \RuntimeException('Failed to insert partial close record: ' . $err);
            }
            $ins->close();

            $aStmt = $conn->prepare("SELECT id, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            $aStmt->bind_param("si", $row['account'], $row['user_id']);
            $aStmt->execute();
            $accRow = $aStmt->get_result()->fetch_assoc();
            $aStmt->close();

            $newBalance = $accRow ? round((float)$accRow['balance'] + $returned, 2) : 0.0;
            if ($accRow) {
                $uAcc = $conn->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
                $uAcc->bind_param("di", $newBalance, $accRow['id']);
                $uAcc->execute();
                $uAcc->close();
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ['ok' => false, 'code' => 500, 'message' => $e->getMessage()];
        }

        $updatedOpen = self::getRawPositionById($conn, $positionId);
        $closedRow = self::getRawPositionById($conn, $closedPid);
        return [
            'ok'          => true,
            'pos'         => self::formatPositionForClient($updatedOpen, $finalExit),
            'closed'      => self::formatPositionForClient($closedRow, $finalExit),
            'userId'      => (int)$row['user_id'],
            'account'     => (string)$row['account'],
            'accountType' => (string)$row['account_type'],
            'balance'     => $newBalance,
            'profit'      => $closedPnl,
        ];
    }

    public static function modifyPosition(int $userId, string $positionId, array $params, bool $isAdmin = false): array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1");
        $stmt->bind_param("s", $positionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['ok' => false, 'code' => 404, 'message' => 'Position not found.'];
        }
        if (!$isAdmin && (int)$row['user_id'] !== $userId) {
            return ['ok' => false, 'code' => 403, 'message' => 'Forbidden.'];
        }
        if (!in_array($row['status'], ['open', 'pending'], true)) {
            return ['ok' => false, 'code' => 422, 'message' => 'Only open or pending positions can be modified.'];
        }
        if (!$isAdmin) {
            $closedErr = self::checkMarketOpenForSymbol((string)$row['symbol']);
            if ($closedErr !== null) {
                return $closedErr;
            }
        }

        $digits = (int)$row['digits'];
        $market = CfdsMarketService::getMarketBySymbol((string)$row['symbol']);
        $side = strtolower((string)$row['side']) === 'sell' ? 'sell' : 'buy';
        $isPending = ($row['status'] === 'pending');

        $triggerPrice = $row['trigger_price'] !== null ? (float)$row['trigger_price'] : null;
        $orderType = (string)$row['order_type'];

        $live = self::getLiveMidForSymbol((string)$row['symbol']);
        $mid = $live ? $live['price'] : (float)($market['last_price'] ?? ($triggerPrice ?? $row['entry_price']));
        $quote = $market ? CfdsMarketService::buildQuote($market, $mid) : ['ask' => $mid, 'bid' => $mid, 'mid' => $mid, 'spread' => pow(10, -$digits), 'digits' => $digits, 'pipSize' => pow(10, -$digits)];

        $rawTrigger = array_key_exists('triggerPrice', $params)
            ? $params['triggerPrice']
            : (array_key_exists('trigger_price', $params) ? $params['trigger_price'] : null);
        if ($isPending && $rawTrigger !== null && $rawTrigger !== '') {
            if (!is_numeric($rawTrigger) || (float)$rawTrigger <= 0) {
                return ['ok' => false, 'code' => 422, 'message' => 'Invalid trigger price.'];
            }
            $triggerPrice = round((float)$rawTrigger, $digits);
            $ref = $side === 'buy' ? $quote['ask'] : $quote['bid'];
            $orderType = $side === 'buy'
                ? ($triggerPrice <= $ref ? 'limit' : 'stop')
                : ($triggerPrice >= $ref ? 'limit' : 'stop');
        }

        $stopLoss = $row['stop_loss'] !== null ? (float)$row['stop_loss'] : null;
        if (array_key_exists('stopLoss', $params) || array_key_exists('stop_loss', $params)) {
            $rawSl = array_key_exists('stopLoss', $params) ? $params['stopLoss'] : $params['stop_loss'];
            if ($rawSl === null || $rawSl === '') {
                $stopLoss = null;
            } elseif (!is_numeric($rawSl) || (float)$rawSl <= 0) {
                return ['ok' => false, 'code' => 422, 'errorCode' => 'INVALID_TP_SL', 'message' => 'Stop Loss must be a valid positive price.'];
            } else {
                $stopLoss = round((float)$rawSl, $digits);
            }
        }

        $takeProfit = $row['take_profit'] !== null ? (float)$row['take_profit'] : null;
        if (array_key_exists('takeProfit', $params) || array_key_exists('take_profit', $params)) {
            $rawTp = array_key_exists('takeProfit', $params) ? $params['takeProfit'] : $params['take_profit'];
            if ($rawTp === null || $rawTp === '') {
                $takeProfit = null;
            } elseif (!is_numeric($rawTp) || (float)$rawTp <= 0) {
                return ['ok' => false, 'code' => 422, 'errorCode' => 'INVALID_TP_SL', 'message' => 'Take Profit must be a valid positive price.'];
            } else {
                $takeProfit = round((float)$rawTp, $digits);
            }
        }

        $tpSlErr = self::validateTpSlLevels(
            $side,
            $isPending ? 'pending' : 'open',
            $market ?: ['digits' => $digits, 'category' => 'Forex'],
            $quote,
            $triggerPrice,
            $stopLoss,
            $takeProfit,
            $isPending ? null : (float)$row['entry_price']
        );
        if ($tpSlErr !== null) {
            return $tpSlErr;
        }

        $upd = $conn->prepare(
            "UPDATE cfds_positions SET order_type = ?, trigger_price = ?, stop_loss = ?, take_profit = ? WHERE id = ?"
        );
        $upd->bind_param("sdddi", $orderType, $triggerPrice, $stopLoss, $takeProfit, $row['id']);
        $upd->execute();
        $upd->close();

        $updated = self::getRawPositionById($conn, $positionId);
        $curMid = $live ? $live['price'] : (float)($updated['entry_price'] ?? $updated['trigger_price'] ?? 0);

        return [
            'ok'          => true,
            'position'    => self::formatPositionForClient($updated, $curMid),
            'isPending'   => $isPending,
            'userId'      => (int)$row['user_id'],
            'account'     => (string)$row['account'],
        ];
    }

    public static function validateTpSlLevels(
        string $side,
        string $context,
        array $market,
        array $quote,
        ?float $triggerPrice,
        ?float $stopLoss,
        ?float $takeProfit,
        ?float $entryPrice = null
    ): ?array {
        if ($stopLoss === null && $takeProfit === null) {
            return null;
        }

        $digits = max(0, (int)($quote['digits'] ?? ($market['digits'] ?? 2)));
        $pipSize = max(0.00001, (float)($quote['pipSize'] ?? (1 / pow(10, $digits))));
        $minStop = isset($quote['minStopDistance'])
            ? (float)$quote['minStopDistance']
            : CfdsMarketService::getMinStopDistance($market, $quote);
        $isBuy = (strtolower($side) !== 'sell');

        if ($context === 'pending') {
            $tpAnchor = (float)$triggerPrice;
            $slAnchor = (float)$triggerPrice;
        } elseif ($context === 'open') {
            $closeQuote = $isBuy ? (float)$quote['bid'] : (float)$quote['ask'];
            $entryRef = ($entryPrice !== null && $entryPrice > 0) ? $entryPrice : $closeQuote;
            $tpAnchor = $isBuy ? max($entryRef, $closeQuote) : min($entryRef, $closeQuote);
            $slAnchor = $isBuy ? min($entryRef, $closeQuote) : max($entryRef, $closeQuote);
        } else {
            // Market entry: Buy fills at Ask and closes at Bid; Sell fills at Bid and closes at Ask
            $tpAnchor = $isBuy ? (float)$quote['ask'] : (float)$quote['bid'];
            $slAnchor = $isBuy ? (float)$quote['bid'] : (float)$quote['ask'];
        }

        if ($takeProfit !== null) {
            if ($takeProfit <= 0) {
                return ['ok' => false, 'code' => 422, 'errorCode' => 'INVALID_TP_SL', 'message' => 'Take Profit must be greater than 0.'];
            }
            if ($isBuy) {
                $minTp = round($tpAnchor + $minStop, $digits);
                if ($takeProfit < $minTp - 1e-9) {
                    return [
                        'ok'        => false,
                        'code'      => 422,
                        'errorCode' => 'INVALID_TP_SL',
                        'message'   => 'Take Profit must be at least ' . number_format($minTp, $digits, '.', '') . '.',
                    ];
                }
            } else {
                $maxTp = round(max($pipSize, $tpAnchor - $minStop), $digits);
                if ($takeProfit < $pipSize - 1e-9 || $takeProfit > $maxTp + 1e-9) {
                    return [
                        'ok'        => false,
                        'code'      => 422,
                        'errorCode' => 'INVALID_TP_SL',
                        'message'   => 'Take Profit must be at most ' . number_format($maxTp, $digits, '.', '') . '.',
                    ];
                }
            }
        }

        if ($stopLoss !== null) {
            if ($stopLoss <= 0) {
                return ['ok' => false, 'code' => 422, 'errorCode' => 'INVALID_TP_SL', 'message' => 'Stop Loss must be greater than 0.'];
            }
            if ($isBuy) {
                $maxSl = round(max($pipSize, $slAnchor - $minStop), $digits);
                if ($stopLoss < $pipSize - 1e-9 || $stopLoss > $maxSl + 1e-9) {
                    return [
                        'ok'        => false,
                        'code'      => 422,
                        'errorCode' => 'INVALID_TP_SL',
                        'message'   => 'Stop Loss must be at most ' . number_format($maxSl, $digits, '.', '') . '.',
                    ];
                }
            } else {
                $minSl = round($slAnchor + $minStop, $digits);
                if ($stopLoss < $minSl - 1e-9) {
                    return [
                        'ok'        => false,
                        'code'      => 422,
                        'errorCode' => 'INVALID_TP_SL',
                        'message'   => 'Stop Loss must be at least ' . number_format($minSl, $digits, '.', '') . '.',
                    ];
                }
            }
        }

        return null;
    }

    public static function cancelPendingOrder(int $userId, string $positionId, bool $isAdmin = false): array
    {
        $conn = Database::ensureConnection();
        $nowMs = (int)round(microtime(true) * 1000);
        $nowSql = gmdate('Y-m-d H:i:s');
        $reason = $isAdmin ? 'Admin cancelled' : 'Cancelled by user';

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param("s", $positionId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'message' => 'Pending order not found.'];
            }
            if (!$isAdmin && (int)$row['user_id'] !== $userId) {
                $conn->rollback();
                return ['ok' => false, 'code' => 403, 'message' => 'Forbidden.'];
            }
            if ($row['status'] !== 'pending') {
                $conn->rollback();
                return ['ok' => false, 'code' => 409, 'message' => 'Order is no longer pending.'];
            }
            if (!$isAdmin) {
                $closedErr = self::checkMarketOpenForSymbol((string)$row['symbol']);
                if ($closedErr !== null) {
                    $conn->rollback();
                    return $closedErr;
                }
            }

            $margin = round((float)$row['margin'], 2);
            $upd = $conn->prepare(
                "UPDATE cfds_positions SET status = 'cancelled', close_reason = ?, closed_at_ms = ?, closed_at = ? WHERE id = ? AND status = 'pending'"
            );
            $upd->bind_param("sisi", $reason, $nowMs, $nowSql, $row['id']);
            $upd->execute();
            $upd->close();

            $aStmt = $conn->prepare("SELECT id, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            $aStmt->bind_param("si", $row['account'], $row['user_id']);
            $aStmt->execute();
            $accRow = $aStmt->get_result()->fetch_assoc();
            $aStmt->close();

            $newBalance = $accRow ? round((float)$accRow['balance'] + $margin, 2) : 0.0;
            if ($accRow) {
                $uAcc = $conn->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
                $uAcc->bind_param("di", $newBalance, $accRow['id']);
                $uAcc->execute();
                $uAcc->close();
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            return ['ok' => false, 'code' => 500, 'message' => $e->getMessage()];
        }

        $cancelled = self::getRawPositionById($conn, $positionId);
        return [
            'ok'          => true,
            'order'       => self::formatPositionForClient($cancelled, (float)($cancelled['trigger_price'] ?? 0)),
            'userId'      => (int)$row['user_id'],
            'account'     => (string)$row['account'],
            'accountType' => (string)$row['account_type'],
            'balance'     => $newBalance,
        ];
    }

    public static function closeAllPositions(int $userId, ?string $accountFilter = null): array
    {
        $conn = Database::ensureConnection();
        $acc = self::resolveUserCfdsAccount($conn, $userId, $accountFilter);
        if (!$acc) {
            return ['ok' => false, 'code' => 404, 'message' => 'CFD account not found.'];
        }
        $accountHash = (string)$acc['id_hash'];

        $stmt = $conn->prepare("SELECT position_id, symbol, side, entry_price FROM cfds_positions WHERE user_id = ? AND account = ? AND status = 'open'");
        $stmt->bind_param("is", $userId, $accountHash);
        $stmt->execute();
        $res = $stmt->get_result();
        $openRows = [];
        while ($r = $res->fetch_assoc()) {
            $openRows[] = $r;
        }
        $stmt->close();

        $settings = CfdsMarketService::getGlobalSettings();
        $closedCheckBySymbol = [];
        $skippedClosedCount = 0;
        $closedList = [];
        $finalBalance = round((float)$acc['balance'], 2);
        foreach ($openRows as $r) {
            $sym = (string)$r['symbol'];
            if (!array_key_exists($sym, $closedCheckBySymbol)) {
                $closedCheckBySymbol[$sym] = self::checkMarketOpenForSymbol($sym, $settings);
            }
            if ($closedCheckBySymbol[$sym] !== null) {
                $skippedClosedCount++;
                continue;
            }
            $market = CfdsMarketService::getMarketBySymbol($sym);
            $live = self::getLiveMidForSymbol($sym);
            $mid = $live ? $live['price'] : (float)($market['last_price'] ?? $r['entry_price']);
            $quote = $market ? CfdsMarketService::buildQuote($market, $mid) : ['bid' => $mid, 'ask' => $mid];
            $exitQuote = ($r['side'] === 'buy') ? $quote['bid'] : $quote['ask'];
            $resClose = self::closePosition((string)$r['position_id'], $exitQuote, 'Close all', $userId);
            if (!empty($resClose['ok'])) {
                $closedList[] = $resClose['position'];
                $finalBalance = (float)$resClose['balance'];
            } elseif (($resClose['errorCode'] ?? null) === 'MARKET_CLOSED') {
                $skippedClosedCount++;
            }
        }

        if (count($closedList) === 0 && $skippedClosedCount > 0) {
            return [
                'ok'                 => false,
                'code'               => 403,
                'errorCode'          => 'MARKET_CLOSED',
                'message'            => 'All open positions belong to currently closed markets and cannot be closed until their markets reopen.',
                'closed'             => [],
                'count'              => 0,
                'skippedClosedCount' => $skippedClosedCount,
            ];
        }

        return [
            'ok'                 => true,
            'closed'             => $closedList,
            'count'              => count($closedList),
            'skippedClosedCount' => $skippedClosedCount,
            'account'            => $accountHash,
            'accountType'        => (string)$acc['type'],
            'balance'            => $finalBalance,
        ];
    }

    public static function getUserPositions(int $userId, array $filters = []): array
    {
        $conn = Database::ensureConnection();
        $accRow = self::resolveUserCfdsAccount($conn, $userId, $filters['account'] ?? null);
        if (!$accRow) {
            return [
                'account'          => null,
                'accountType'      => 'demo',
                'balance'          => 0.0,
                'openPositions'    => [],
                'pendingOrders'    => [],
                'closedPositions'  => [],
            ];
        }

        $accountHash = (string)$accRow['id_hash'];
        $statusFilter = strtolower(trim((string)($filters['status'] ?? 'all')));
        $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 150;
        $liveCache = CfdsMarketService::getLiveSnapshotCache();

        $fetchByStatus = function (string $st) use ($conn, $userId, $accountHash, $limit, $liveCache): array {
            $orderCol = $st === 'closed' ? 'closed_at_ms DESC, id DESC' : 'id DESC';
            $stmt = $conn->prepare(
                "SELECT * FROM cfds_positions WHERE user_id = ? AND account = ? AND status = ? ORDER BY {$orderCol} LIMIT ?"
            );
            $items = [];
            if ($stmt) {
                $stmt->bind_param("issi", $userId, $accountHash, $st, $limit);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $sym = (string)$row['symbol'];
                    $liveMid = isset($liveCache[$sym]['price']) ? (float)$liveCache[$sym]['price'] : (float)($row['entry_price'] ?? $row['trigger_price'] ?? 0);
                    $items[] = self::formatPositionForClient($row, $liveMid);
                }
                $stmt->close();
            }
            return $items;
        };

        $openPositions = in_array($statusFilter, ['all', 'open'], true) ? $fetchByStatus('open') : [];
        $pendingOrders = in_array($statusFilter, ['all', 'pending'], true) ? $fetchByStatus('pending') : [];
        $closedPositions = in_array($statusFilter, ['all', 'closed'], true) ? $fetchByStatus('closed') : [];

        return [
            'account'         => $accountHash,
            'accountType'     => (string)$accRow['type'],
            'balance'         => round((float)$accRow['balance'], 2),
            'openPositions'   => $openPositions,
            'pendingOrders'   => $pendingOrders,
            'closedPositions' => $closedPositions,
        ];
    }

    public static function formatPositionForClient(array $row, float $liveMid = 0.0): array
    {
        $status = (string)$row['status'];
        $isPending = ($status === 'pending');
        $isOpen = ($status === 'open');
        $digits = max(0, (int)($row['digits'] ?? 2));
        $side = strtolower((string)$row['side']) === 'sell' ? 'sell' : 'buy';
        $entry = $row['entry_price'] !== null ? (float)$row['entry_price'] : null;
        $trigger = $row['trigger_price'] !== null ? (float)$row['trigger_price'] : null;

        $market = CfdsMarketService::getMarketBySymbol((string)$row['symbol']);
        if ($liveMid <= 0) {
            $liveMid = $entry ?? $trigger ?? ($market ? (float)$market['last_price'] : 0.0);
        }
        $quote = $market ? CfdsMarketService::buildQuote($market, $liveMid) : ['bid' => $liveMid, 'ask' => $liveMid];
        $exitQuoteNow = ($side === 'buy') ? $quote['bid'] : $quote['ask'];

        if ($isOpen && $entry !== null) {
            $pnl = self::computePositionPnl($row, $exitQuoteNow);
            $currentPrice = round($exitQuoteNow, $digits);
            $payout = round(max(0.0, (float)$row['margin'] + $pnl), 2);
        } elseif ($isPending) {
            $pnl = 0.0;
            $currentPrice = round($liveMid, $digits);
            $payout = 0.0;
        } else {
            $pnl = round((float)$row['pnl'], 2);
            $currentPrice = $row['exit_price'] !== null ? (float)$row['exit_price'] : round($liveMid, $digits);
            $payout = round((float)$row['payout'], 2);
        }

        $createdAtMs = $row['opened_at_ms'] !== null
            ? (int)$row['opened_at_ms']
            : (!empty($row['created_at']) ? (int)(strtotime($row['created_at'] . ' UTC') * 1000) : (int)round(microtime(true) * 1000));

        return [
            'id'             => (string)$row['position_id'],
            'dbId'           => (int)$row['id'],
            'contractId'     => (string)$row['position_id'],
            'positionId'     => (string)$row['position_id'],
            'userId'         => (int)$row['user_id'],
            'account'        => (string)$row['account'],
            'accountType'    => (string)$row['account_type'],
            'symbol'         => (string)$row['symbol'],
            'name'           => (string)$row['market_name'],
            'digits'         => $digits,
            'type'           => $side === 'buy' ? 'Rise' : 'Fall',
            'side'           => $side,
            'orderType'      => (string)$row['order_type'],
            'isCfd'          => true,
            'isPending'      => $isPending,
            'volume'         => round((float)$row['volume'], 2),
            'initialVolume'  => round((float)$row['initial_volume'], 2),
            'leverage'       => (int)$row['leverage'],
            'contractSize'   => (int)$row['contract_size'],
            'stake'          => round((float)$row['margin'], 2),
            'margin'         => round((float)$row['margin'], 2),
            'fees'           => round((float)$row['fees'], 2),
            'swap'           => round((float)$row['swap'], 2),
            'triggerPrice'   => $trigger,
            'entryPrice'     => $entry,
            'currentPrice'   => $currentPrice,
            'exitPrice'      => $row['exit_price'] !== null ? (float)$row['exit_price'] : null,
            'stopLoss'       => $row['stop_loss'] !== null ? (float)$row['stop_loss'] : null,
            'takeProfit'     => $row['take_profit'] !== null ? (float)$row['take_profit'] : null,
            'profit'         => $pnl,
            'profitLoss'     => $pnl,
            'pnl'            => $pnl,
            'payout'         => $payout,
            'startTime'      => $createdAtMs,
            'createdAt'      => $createdAtMs,
            'endTime'        => $row['closed_at_ms'] !== null ? (int)$row['closed_at_ms'] : null,
            'closedAt'       => $row['closed_at_ms'] !== null ? (int)$row['closed_at_ms'] : null,
            'closeReason'    => $row['close_reason'] ?? null,
            'status'         => $isOpen || $isPending ? $status : ($pnl >= 0 ? 'won' : 'lost'),
            'dbStatus'       => $status,
            'mode'           => 'manual',
        ];
    }

    public static function getAdminPositions(array $filters = []): array
    {
        $conn = Database::ensureConnection();
        $where = ['1 = 1'];
        $types = '';
        $params = [];

        $status = strtolower(trim((string)($filters['status'] ?? 'all')));
        if (in_array($status, ['pending', 'open', 'closed', 'cancelled'], true)) {
            $where[] = "p.status = ?";
            $types .= 's';
            $params[] = $status;
        }

        $accType = strtolower(trim((string)($filters['account_type'] ?? 'all')));
        if (in_array($accType, ['real', 'demo'], true)) {
            $where[] = "p.account_type = ?";
            $types .= 's';
            $params[] = $accType;
        }

        $symbol = trim((string)($filters['symbol'] ?? ''));
        if ($symbol !== '') {
            $where[] = "p.symbol = ?";
            $types .= 's';
            $params[] = $symbol;
        }

        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = "(p.position_id LIKE ? OR p.market_name LIKE ? OR p.symbol LIKE ? OR u.email LIKE ? OR p.account LIKE ?)";
            $types .= 'sssss';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $where);
        $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 100;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;

        $sql = "SELECT p.*, u.email AS user_email, u.fname, u.lname
                FROM cfds_positions p
                LEFT JOIN users u ON p.user_id = u.id
                WHERE {$whereSql}
                ORDER BY FIELD(p.status, 'open', 'pending', 'closed', 'cancelled'), p.id DESC
                LIMIT {$limit} OFFSET {$offset}";

        $stmt = $conn->prepare($sql);
        $liveCache = CfdsMarketService::getLiveSnapshotCache();
        $rows = [];
        if ($stmt) {
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $sym = (string)$row['symbol'];
                $liveMid = isset($liveCache[$sym]['price']) ? (float)$liveCache[$sym]['price'] : (float)($row['entry_price'] ?? $row['trigger_price'] ?? 0);
                $formatted = self::formatPositionForClient($row, $liveMid);
                $formatted['user_email'] = $row['user_email'] ?? '';
                $formatted['user_name'] = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));
                $rows[] = $formatted;
            }
            $stmt->close();
        }

        $kpiRes = $conn->query("
            SELECT
                SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_count,
                SUM(CASE WHEN account_type = 'real' AND status = 'open' THEN margin ELSE 0 END) AS real_open_margin,
                SUM(CASE WHEN account_type = 'real' AND status = 'closed' THEN pnl ELSE 0 END) AS real_trader_pnl,
                SUM(CASE WHEN account_type = 'demo' AND status = 'open' THEN margin ELSE 0 END) AS demo_open_margin
            FROM cfds_positions
        ");
        $kpi = $kpiRes ? ($kpiRes->fetch_assoc() ?: []) : [];

        return [
            'positions' => $rows,
            'stats'     => [
                'open_count'       => (int)($kpi['open_count'] ?? 0),
                'pending_count'    => (int)($kpi['pending_count'] ?? 0),
                'closed_count'     => (int)($kpi['closed_count'] ?? 0),
                'real_open_margin' => round((float)($kpi['real_open_margin'] ?? 0), 2),
                'real_trader_pnl'  => round((float)($kpi['real_trader_pnl'] ?? 0), 2),
                'demo_open_margin' => round((float)($kpi['demo_open_margin'] ?? 0), 2),
            ],
        ];
    }

    public static function getAdminPositionDetail(string $positionId): ?array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare(
            "SELECT p.*, u.email AS user_email, u.fname, u.lname
             FROM cfds_positions p
             LEFT JOIN users u ON p.user_id = u.id
             WHERE p.position_id = ?
             LIMIT 1"
        );
        if (!$stmt) return null;
        $stmt->bind_param("s", $positionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return null;

        $sym = (string)$row['symbol'];
        $liveCache = CfdsMarketService::getLiveSnapshotCache();
        $liveMid = isset($liveCache[$sym]['price']) ? (float)$liveCache[$sym]['price'] : (float)($row['entry_price'] ?? $row['trigger_price'] ?? 0);
        $formatted = self::formatPositionForClient($row, $liveMid);
        $formatted['user_email'] = $row['user_email'] ?? '';
        $formatted['user_name'] = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));

        return ['position' => $formatted];
    }

    public static function adminForceClose(string $positionId, ?float $customExitPrice = null): array
    {
        $conn = Database::ensureConnection();
        $row = self::getRawPositionById($conn, $positionId);
        if (!$row) {
            return ['ok' => false, 'code' => 404, 'message' => 'Position not found.'];
        }
        if ($row['status'] !== 'open') {
            return ['ok' => false, 'code' => 409, 'message' => 'Only open positions can be force-closed.'];
        }

        $exitPrice = $customExitPrice;
        if ($exitPrice === null || $exitPrice <= 0) {
            $market = CfdsMarketService::getMarketBySymbol((string)$row['symbol']);
            $live = self::getLiveMidForSymbol((string)$row['symbol']);
            $mid = $live ? $live['price'] : (float)($market['last_price'] ?? $row['entry_price']);
            $quote = $market ? CfdsMarketService::buildQuote($market, $mid) : ['bid' => $mid, 'ask' => $mid];
            $exitPrice = ($row['side'] === 'buy') ? $quote['bid'] : $quote['ask'];
        }

        $res = self::closePosition($positionId, (float)$exitPrice, 'Admin force close');
        if (!empty($res['ok'])) {
            WebSocketNotificationQueue::queueCfdsPositionEvent((int)$res['userId'], 'closed', [
                'position'    => $res['position'],
                'balance'     => $res['balance'],
                'account'     => $res['account'],
                'accountType' => $res['accountType'],
                'profit'      => $res['profit'],
            ]);
            WebSocketNotificationQueue::queueCfdsBalanceUpdate(
                (int)$res['userId'],
                (string)$res['account'],
                (string)$res['accountType'],
                (float)$res['balance']
            );
        }
        return $res;
    }

    private static function getRawPositionById(mysqli $conn, string $positionId): ?array
    {
        $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1");
        if (!$stmt) return null;
        $stmt->bind_param("s", $positionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

