<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/OptionsMarketService.php';
require_once __DIR__ . '/OptionsMarketScheduleService.php';
require_once __DIR__ . '/OptionsStatementService.php';
require_once __DIR__ . '/PlanService.php';
require_once __DIR__ . '/KycService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

class OptionsTradeService
{
    public static function resolveUserPlanAccount(mysqli $conn, int $userId, ?string $filter = null): ?array
    {
        PlanService::expireStalePlans($userId);
        $f = $filter !== null ? trim($filter) : '';
        $fLower = strtolower($f);

        $stmt = $conn->prepare(
            "SELECT up.*, p.name
             FROM user_plans up
             INNER JOIN plans p ON up.plan_id = p.id
             WHERE up.user_id = ? AND (up.status = 'active' OR (up.status = 'expired' AND up.balance > 0))
             ORDER BY (up.status = 'active') DESC, up.purchased_at DESC, up.id DESC
             LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        if (stripos($f, 'PLN') === 0 && strtoupper((string)$row['id_hash']) !== strtoupper($f)) {
            return null;
        }
        if (in_array($fLower, ['basic', 'premium', 'vip'], true) && strtolower((string)$row['plan_slug']) !== $fLower) {
            return null;
        }

        return [
            'id'           => (int)$row['id'],
            'user_plan_id' => (int)$row['id'],
            'user_id'      => (int)$row['user_id'],
            'id_hash'      => (string)$row['id_hash'],
            'type'         => 'plan',
            'plan_slug'    => (string)$row['plan_slug'],
            'plan_name'    => (string)$row['name'],
            'service'      => 'options',
            'balance'      => (float)$row['balance'],
            'profit'       => (float)$row['profit'],
            'status'       => (string)$row['status'],
        ];
    }

    /**
     * Resolve the user's active (or explicitly filtered) options account row, including disposable plan accounts.
     */
    public static function resolveUserOptionsAccount(mysqli $conn, int $userId, ?string $accountFilter = null): ?array
    {
        $filter = $accountFilter !== null ? trim($accountFilter) : '';
        $filterLower = strtolower($filter);

        if ($filter === 'real' || $filter === 'demo') {
            $stmt = $conn->prepare(
                "SELECT * FROM accounts WHERE user_id = ? AND service = 'options' AND type = ? ORDER BY date DESC LIMIT 1"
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

        if (in_array($filterLower, ['plan', 'basic', 'premium', 'vip'], true) || stripos($filter, 'PLN') === 0) {
            return self::resolveUserPlanAccount($conn, $userId, $filter);
        }

        if ($filter !== '') {
            $stmt = $conn->prepare(
                "SELECT * FROM accounts WHERE user_id = ? AND id_hash = ? AND service = 'options' LIMIT 1"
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
        $uStmt = $conn->prepare("SELECT current_options_account FROM users WHERE id = ? LIMIT 1");
        if ($uStmt) {
            $uStmt->bind_param("i", $userId);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();
            if ($uRow && !empty($uRow['current_options_account'])) {
                $targetHash = (string)$uRow['current_options_account'];
            }
        }

        if ($targetHash) {
            if (stripos($targetHash, 'PLN') === 0) {
                $planAcc = self::resolveUserPlanAccount($conn, $userId, $targetHash);
                if ($planAcc) {
                    return $planAcc;
                }
            } else {
                $stmt = $conn->prepare(
                    "SELECT * FROM accounts WHERE user_id = ? AND id_hash = ? AND service = 'options' LIMIT 1"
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
        }

        $fallback = $conn->prepare(
            "SELECT * FROM accounts WHERE user_id = ? AND service = 'options' ORDER BY FIELD(type, 'demo', 'real'), date DESC LIMIT 1"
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

    public static function getLivePriceForSymbol(string $symbol): ?array
    {
        $cache = OptionsMarketService::getLiveSnapshotCache();
        if (isset($cache[$symbol]['price'])) {
            return [
                'price' => (float)$cache[$symbol]['price'],
                'tsMs'  => isset($cache[$symbol]['tsMs']) ? (int)$cache[$symbol]['tsMs'] : (int)round(microtime(true) * 1000),
            ];
        }
        $market = OptionsMarketService::getMarketBySymbol($symbol);
        if ($market) {
            return [
                'price' => (float)$market['last_price'],
                'tsMs'  => (int)round(microtime(true) * 1000),
            ];
        }
        return null;
    }

    public static function buyContract(
        int $userId,
        array $params,
        ?float $authoritativePrice = null,
        ?int $authoritativeTimeMs = null
    ): array {
        $conn = Database::ensureConnection();
        $settings = OptionsMarketService::getGlobalSettings();

        if ((int)$settings['options_enabled'] !== 1) {
            return ['ok' => false, 'code' => 403, 'message' => 'Options trading is currently disabled by administrator.'];
        }

        $symbolOrName = trim((string)($params['symbol'] ?? ($params['market'] ?? '')));
        $market = OptionsMarketService::getMarketBySymbol($symbolOrName);
        if (!$market || (int)$market['is_active'] !== 1) {
            return ['ok' => false, 'code' => 404, 'message' => 'Selected market is unavailable.'];
        }

        $snapshots = OptionsMarketService::getLiveSnapshotCache();
        $meta = OptionsMarketService::getLiveSnapshotMeta();
        $symKey = (string)$market['symbol'];
        $symSnap = $snapshots[$symKey] ?? [];
        $feedState = [
            'lastFinnhubTickMs'       => (int)($symSnap['lastFinnhubTickMs'] ?? 0),
            'finnhubGlobalLastTickMs' => (int)($meta['finnhubGlobalLastTickMs'] ?? 0),
            'finnhubAliveSinceMs'     => (int)($meta['finnhubAliveSinceMs'] ?? 0),
        ];

        $schedule = OptionsMarketScheduleService::evaluateMarketStatus($market, $settings, null, $feedState);
        if (!empty($schedule['isClosed'])) {
            $reopenTxt = !empty($schedule['reopensAtLabel']) ? " Reopens at {$schedule['reopensAtLabel']}." : '';
            return ['ok' => false, 'code' => 403, 'message' => "Market is currently closed.{$reopenTxt}"];
        }

        $directionRaw = strtolower(trim((string)($params['direction'] ?? ($params['type'] ?? 'rise'))));
        if (!in_array($directionRaw, ['rise', 'fall'], true)) {
            return ['ok' => false, 'code' => 422, 'message' => 'Invalid trade direction.'];
        }
        $direction = $directionRaw === 'fall' ? 'Fall' : 'Rise';

        $mode = strtolower(trim((string)($params['mode'] ?? 'manual'))) === 'auto' ? 'auto' : 'manual';
        $allowEquals = !empty($params['allowEquals']);
        if ($allowEquals && ((int)$market['allow_equals'] !== 1 || $mode === 'auto')) {
            return ['ok' => false, 'code' => 422, 'message' => 'Allow equals is not available for this market or mode.'];
        }

        $durationUnit = strtolower(trim((string)($params['durationUnit'] ?? ($params['duration_unit'] ?? ''))));
        if ($durationUnit === 'tick') $durationUnit = 'ticks';
        if ($durationUnit === 'second' || $durationUnit === 'sec') $durationUnit = 'seconds';
        if ($durationUnit === 'minute' || $durationUnit === 'min') $durationUnit = 'minutes';
        if ($durationUnit === 'hour' || $durationUnit === 'hr') $durationUnit = 'hours';

        $durationValue = (int)($params['durationValue'] ?? ($params['duration_value'] ?? 0));
        $matchedRange = null;
        foreach ($market['durations'] as $durSpec) {
            if (($durSpec['unit'] ?? '') === $durationUnit) {
                $matchedRange = $durSpec;
                break;
            }
        }
        if (!$matchedRange) {
            return ['ok' => false, 'code' => 422, 'message' => 'Unsupported duration unit for this market.'];
        }
        $minVal = (int)($matchedRange['rangeStart'] ?? 1);
        $maxVal = (int)($matchedRange['rangeEnd'] ?? 60);
        if ($durationValue < $minVal || $durationValue > $maxVal) {
            return ['ok' => false, 'code' => 422, 'message' => "Duration must be between {$minVal} and {$maxVal} {$durationUnit}."];
        }

        $stake = round((float)($params['stake'] ?? 0), 2);
        $minStake = (float)$market['min_stake'];
        $maxStake = (float)$market['max_stake'];
        $maxPayout = (float)$market['max_payout'];

        if ($stake < $minStake) {
            return ['ok' => false, 'code' => 422, 'message' => "Minimum stake is $" . number_format($minStake, 2) . "."];
        }
        if ($stake > $maxStake) {
            return ['ok' => false, 'code' => 422, 'message' => "Maximum stake is $" . number_format($maxStake, 2) . "."];
        }

        $payoutRate = $allowEquals ? (float)$market['allow_equals_payout_rate'] : (float)$market['payout_rate'];
        $potentialPayout = round($stake * (1 + $payoutRate), 2);
        if ($potentialPayout > $maxPayout) {
            return ['ok' => false, 'code' => 422, 'message' => "Potential payout exceeds maximum limit of $" . number_format($maxPayout, 2) . "."];
        }

        $accountFilter = isset($params['account']) ? trim((string)$params['account']) : null;
        $accountRow = self::resolveUserOptionsAccount($conn, $userId, $accountFilter);
        if (!$accountRow) {
            return ['ok' => false, 'code' => 404, 'message' => 'Options account not found.'];
        }
        if (($accountRow['status'] ?? 'active') === 'suspended') {
            return ['ok' => false, 'code' => 403, 'message' => 'Your options account is suspended.'];
        }

        if (($accountRow['type'] ?? '') === 'plan') {
            if ($mode !== 'auto') {
                return [
                    'ok'      => false,
                    'code'    => 403,
                    'message' => 'Manual trading is disabled on automation plan accounts. Switch to your Demo or Real account to trade manually.',
                ];
            }
            if (($accountRow['status'] ?? '') !== 'active') {
                return ['ok' => false, 'code' => 403, 'message' => 'Your automation plan has expired.'];
            }
        }

        if (in_array(($accountRow['type'] ?? 'demo'), ['real', 'plan'], true)) {
            $kycStatus = KycService::checkUserKycPermission('trade', $userId);
            if (!$kycStatus['has_access']) {
                return [
                    'ok'           => false,
                    'code'         => 403,
                    'errorCode'    => 'KYC_REQUIRED',
                    'message'      => $kycStatus['error_message'] ?? 'Complete your profile setup to trade on a real account.',
                ];
            }
        }

        $entryPrice = $authoritativePrice;
        $entryTimeMs = $authoritativeTimeMs;
        if ($entryPrice === null || $entryTimeMs === null) {
            $live = self::getLivePriceForSymbol($market['symbol']);
            if (!$live) {
                return ['ok' => false, 'code' => 503, 'message' => 'Market price feed unavailable.'];
            }
            $entryPrice = $entryPrice ?? $live['price'];
            $entryTimeMs = $entryTimeMs ?? $live['tsMs'];
        }
        $entryPrice = round((float)$entryPrice, (int)$market['digits']);

        $isTick = ($durationUnit === 'ticks');
        $tickSec = max(0.25, ((int)$market['tick_interval_ms']) / 1000.0);
        if ($isTick) {
            $durationSeconds = max(1, (int)round($durationValue * $tickSec));
            $totalTicks = $durationValue;
            $expiresAtMs = null;
        } else {
            $mult = 1;
            if ($durationUnit === 'minutes') $mult = 60;
            elseif ($durationUnit === 'hours') $mult = 3600;
            $durationSeconds = $durationValue * $mult;
            $totalTicks = null;
            $expiresAtMs = $entryTimeMs + ($durationSeconds * 1000);
        }

        $accountHash = (string)$accountRow['id_hash'];
        $accountType = (string)$accountRow['type'];
        $automationSessionId = isset($params['automationSessionId']) && (int)$params['automationSessionId'] > 0
            ? (int)$params['automationSessionId']
            : null;
        $plannedOutcome = isset($params['plannedOutcome']) && in_array($params['plannedOutcome'], ['win', 'loss'], true)
            ? (string)$params['plannedOutcome']
            : null;
        $contractId = self::generateContractId();
        $createdAt = gmdate('Y-m-d H:i:s');
        $zero = 0.00;
        $allowEqualsInt = $allowEquals ? 1 : 0;

        $conn->begin_transaction();
        try {
            // Check open contract limit inside transaction
            $cntStmt = $conn->prepare(
                "SELECT COUNT(*) AS cnt FROM options_contracts WHERE user_id = ? AND account = ? AND status = 'open'"
            );
            $cntStmt->bind_param("is", $userId, $accountHash);
            $cntStmt->execute();
            $cntRow = $cntStmt->get_result()->fetch_assoc();
            $cntStmt->close();
            if ($cntRow && (int)$cntRow['cnt'] >= (int)$settings['max_open_contracts_per_user']) {
                $conn->rollback();
                return [
                    'ok'      => false,
                    'code'    => 429,
                    'message' => "Maximum concurrent open contracts ({$settings['max_open_contracts_per_user']}) reached.",
                ];
            }

            // Lock account or user_plan balance
            if ($accountType === 'plan') {
                $aStmt = $conn->prepare("SELECT id, balance, status FROM user_plans WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            } else {
                $aStmt = $conn->prepare("SELECT id, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            }
            $aStmt->bind_param("si", $accountHash, $userId);
            $aStmt->execute();
            $lockedAcc = $aStmt->get_result()->fetch_assoc();
            $aStmt->close();

            if (!$lockedAcc || ($accountType === 'plan' && ($lockedAcc['status'] ?? '') !== 'active')) {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'message' => 'Options account not found or inactive.'];
            }

            $balance = round((float)$lockedAcc['balance'], 2);
            if ($balance < $stake) {
                $conn->rollback();
                return [
                    'ok'          => false,
                    'code'        => 402,
                    'errorCode'   => 'INSUFFICIENT_BALANCE',
                    'accountType' => $accountType,
                    'balance'     => $balance,
                    'message'     => $accountType === 'real'
                        ? 'Insufficient funds in your Real Options account. Transfer funds from your wallet to continue.'
                        : ($accountType === 'plan'
                            ? 'Insufficient plan balance for this stake.'
                            : 'Insufficient Demo account balance. Reset your Demo balance to continue trading.'),
                ];
            }

            $newBalance = round($balance - $stake, 2);
            if ($accountType === 'plan') {
                $updAcc = $conn->prepare("UPDATE user_plans SET balance = ? WHERE id = ?");
            } else {
                $updAcc = $conn->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
            }
            $updAcc->bind_param("di", $newBalance, $lockedAcc['id']);
            if (!$updAcc->execute()) {
                $updAcc->close();
                throw new \RuntimeException('Failed to deduct account balance.');
            }
            $updAcc->close();

            $insSql = "INSERT INTO options_contracts
                (contract_id, user_id, account, account_type, symbol, market_name, direction, trade_mode, allow_equals, stake, payout_rate, potential_payout, payout, pnl, entry_price, entry_time, duration_unit, duration_value, duration_seconds, total_ticks, ticks_elapsed, expires_at_ms, status, automation_session_id, planned_outcome, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'open', ?, ?, ?)";
            $ins = $conn->prepare($insSql);
            if (!$ins) {
                throw new \RuntimeException('Failed to prepare options_contracts insert: ' . $conn->error);
            }

            $entryTimeStr = (string)$entryTimeMs;
            $expiresAtStr = $expiresAtMs !== null ? (string)$expiresAtMs : null;

            $ins->bind_param(
                "sissssssiddddddssiiissis",
                $contractId,
                $userId,
                $accountHash,
                $accountType,
                $market['symbol'],
                $market['name'],
                $direction,
                $mode,
                $allowEqualsInt,
                $stake,
                $payoutRate,
                $potentialPayout,
                $zero,
                $zero,
                $entryPrice,
                $entryTimeStr,
                $durationUnit,
                $durationValue,
                $durationSeconds,
                $totalTicks,
                $expiresAtStr,
                $automationSessionId,
                $plannedOutcome,
                $createdAt
            );

            if (!$ins->execute()) {
                $err = $ins->error;
                $ins->close();
                throw new \RuntimeException('Failed to insert contract: ' . $err);
            }
            $rowId = (int)$conn->insert_id;
            $ins->close();

            $buyAmount = -$stake;
            OptionsStatementService::createEntry(
                $userId,
                $accountHash,
                $contractId,
                'Buy',
                $buyAmount,
                $newBalance,
                $market['name'],
                $direction,
                $conn
            );

            $conn->commit();

            $contract = [
                'id'                  => $contractId,
                'dbId'                => $rowId,
                'contractId'          => $contractId,
                'userId'              => $userId,
                'account'             => $accountHash,
                'accountType'         => $accountType,
                'symbol'              => $market['symbol'],
                'name'                => $market['name'],
                'type'                => $direction,
                'mode'                => $mode,
                'allowEquals'         => $allowEquals,
                'stake'               => $stake,
                'payoutRate'          => $payoutRate,
                'payout'              => $potentialPayout,
                'potentialPayout'     => $potentialPayout,
                'entryPrice'          => $entryPrice,
                'currentPrice'        => $entryPrice,
                'entryTime'           => $entryTimeMs,
                'date'                => str_replace(' ', 'T', $createdAt) . 'Z',
                'durationUnit'        => $durationUnit,
                'durationValue'       => $durationValue,
                'totalTicks'          => $totalTicks,
                'currentTick'         => $isTick ? 0 : null,
                'durationSeconds'     => $durationSeconds,
                'remainingSeconds'    => $durationSeconds,
                'expiresAtMs'         => $expiresAtMs,
                'profitLoss'          => 0.0,
                'status'              => 'open',
                'isPending'           => false,
                'canSell'             => false,
                'digits'              => (int)$market['digits'],
                'automationSessionId' => $automationSessionId,
                'plannedOutcome'      => $plannedOutcome,
            ];

            $statementEntry = [
                'id'         => 'stmt-' . $contractId . '-buy',
                'refId'      => $contractId,
                'account'    => $accountHash,
                'type'       => 'Buy',
                'name'       => $market['name'],
                'marketType' => $direction,
                'amount'     => $buyAmount,
                'balance'    => $newBalance,
                'date'       => str_replace(' ', 'T', $createdAt) . 'Z',
            ];

            $buyPayload = [
                'ok'             => true,
                'contract'       => $contract,
                'balance'        => $newBalance,
                'statementEntry' => $statementEntry,
                'account'        => $accountHash,
                'accountType'    => $accountType,
            ];
            if (class_exists('HookManager')) {
                HookManager::doAction('options.contract.bought', $buyPayload);
            }
            if ($accountType === 'real' && $mode !== 'auto') {
                try {
                    require_once __DIR__ . '/TelegramService.php';
                    TelegramService::notifyUserAction(
                        'trading',
                        'Options Contract Opened',
                        "Market: {$market['name']} ({$market['symbol']})\nDirection: {$direction}\nStake: \$" . number_format($stake, 2) . "\nDuration: {$durationValue} {$durationUnit}\nNew Balance: \$" . number_format($newBalance, 2),
                        $userId
                    );
                } catch (\Throwable $te) {}
            }
            return $buyPayload;
        } catch (\Throwable $e) {
            $conn->rollback();
            error_log('OptionsTradeService::buyContract error: ' . $e->getMessage());
            return ['ok' => false, 'code' => 500, 'message' => 'Failed to open options contract.'];
        }
    }

    public static function isDirectionWinning(string $direction, float $entryPrice, float $exitPrice, bool $allowEquals, int $digits = 4): bool
    {
        $diff = round($exitPrice - $entryPrice, $digits);
        if ($allowEquals && $diff == 0.0) {
            return true;
        }
        return $direction === 'Rise' ? ($diff > 0.0) : ($diff < 0.0);
    }

    public static function calculateIndicativeSellValue(array $contract, float $currentPrice, int $nowMs, int $digits = 4): ?float
    {
        if (($contract['duration_unit'] ?? $contract['durationUnit'] ?? '') === 'ticks') {
            return null;
        }
        $expiresAt = (int)($contract['expires_at_ms'] ?? $contract['expiresAtMs'] ?? 0);
        $entryTime = (int)($contract['entry_time'] ?? $contract['entryTime'] ?? 0);
        $remainingMs = $expiresAt - $nowMs;
        if ($remainingMs < 5000) {
            return null;
        }

        $totalMs = max(1000, $expiresAt - $entryTime);
        $timeFracRemaining = max(0.0, min(1.0, $remainingMs / $totalMs));
        $elapsedFrac = 1.0 - $timeFracRemaining;

        $stake = (float)($contract['stake'] ?? 0);
        $potentialPayout = (float)($contract['potential_payout'] ?? $contract['potentialPayout'] ?? ($stake * 1.95));
        $entryPrice = (float)($contract['entry_price'] ?? $contract['entryPrice'] ?? 0);
        $direction = (string)($contract['direction'] ?? $contract['type'] ?? 'Rise');
        $allowEquals = !empty($contract['allow_equals'] ?? $contract['allowEquals']);

        $won = self::isDirectionWinning($direction, $entryPrice, $currentPrice, $allowEquals, $digits);
        if ($won) {
            // Converges toward 94% of potential payout as expiry approaches; early cashout near open pays ~0.92-1.15x stake
            $val = $stake * (0.94 + 0.85 * $elapsedFrac) * 0.96;
            $val = min($potentialPayout * 0.94, max($stake * 0.88, $val));
        } else {
            // Residual time value decays smoothly from ~0.82x stake near entry down toward 0.05x near expiry
            $val = $stake * max(0.05, 0.82 * $timeFracRemaining);
        }

        return round(max(0.0, min($potentialPayout * 0.95, $val)), 2);
    }

    public static function settleContract(
        string $contractId,
        float $exitPrice,
        int $exitTimeMs,
        string $closeReason = 'expiry',
        ?int $ticksElapsed = null,
        ?float $overridePayout = null,
        ?string $overrideStatus = null
    ): array {
        $conn = Database::ensureConnection();
        $closedAt = gmdate('Y-m-d H:i:s');

        $conn->begin_transaction();
        try {
            $cStmt = $conn->prepare("SELECT * FROM options_contracts WHERE contract_id = ? AND status = 'open' LIMIT 1 FOR UPDATE");
            $cStmt->bind_param("s", $contractId);
            $cStmt->execute();
            $cRow = $cStmt->get_result()->fetch_assoc();
            $cStmt->close();

            if (!$cRow) {
                $conn->rollback();
                return ['ok' => false, 'code' => 404, 'alreadySettled' => true, 'message' => 'Contract is already settled or not found.'];
            }

            $userId = (int)$cRow['user_id'];
            $accountHash = (string)$cRow['account'];
            $stake = round((float)$cRow['stake'], 2);
            $potentialPayout = round((float)$cRow['potential_payout'], 2);
            $entryPrice = (float)$cRow['entry_price'];
            $market = OptionsMarketService::getMarketBySymbol((string)$cRow['symbol']);
            $digits = $market ? (int)$market['digits'] : 4;
            $exitPriceRounded = round($exitPrice, $digits);

            if ($overrideStatus !== null && $overridePayout !== null) {
                $status = $overrideStatus;
                $payout = round($overridePayout, 2);
            } else {
                $won = self::isDirectionWinning(
                    (string)$cRow['direction'],
                    $entryPrice,
                    $exitPriceRounded,
                    ((int)$cRow['allow_equals'] === 1),
                    $digits
                );
                $status = $won ? 'won' : 'lost';
                $payout = $won ? $potentialPayout : 0.00;
            }

            $pnl = round($payout - $stake, 2);
            $finalTicks = $ticksElapsed !== null ? $ticksElapsed : (int)$cRow['ticks_elapsed'];
            if ($cRow['duration_unit'] === 'ticks' && $cRow['total_ticks'] !== null && $closeReason === 'expiry') {
                $finalTicks = (int)$cRow['total_ticks'];
            }

            if ((string)$cRow['account_type'] === 'plan') {
                $aStmt = $conn->prepare("SELECT id, balance, profit FROM user_plans WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
                $aStmt->bind_param("si", $accountHash, $userId);
                $aStmt->execute();
                $lockedAcc = $aStmt->get_result()->fetch_assoc();
                $aStmt->close();

                $newBalance = $lockedAcc ? round((float)$lockedAcc['balance'] + $payout, 2) : 0.00;
                $newProfit = $lockedAcc ? round((float)$lockedAcc['profit'] + $pnl, 2) : 0.00;
                if ($lockedAcc) {
                    $updAcc = $conn->prepare("UPDATE user_plans SET balance = ?, profit = ? WHERE id = ?");
                    $updAcc->bind_param("ddi", $newBalance, $newProfit, $lockedAcc['id']);
                    if (!$updAcc->execute()) {
                        $updAcc->close();
                        throw new \RuntimeException('Failed to credit plan payout.');
                    }
                    $updAcc->close();
                }
            } else {
                $aStmt = $conn->prepare("SELECT id, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
                $aStmt->bind_param("si", $accountHash, $userId);
                $aStmt->execute();
                $lockedAcc = $aStmt->get_result()->fetch_assoc();
                $aStmt->close();

                $newBalance = $lockedAcc ? round((float)$lockedAcc['balance'], 2) : 0.00;
                if ($lockedAcc && $payout > 0) {
                    $newBalance = round($newBalance + $payout, 2);
                    $updAcc = $conn->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
                    $updAcc->bind_param("di", $newBalance, $lockedAcc['id']);
                    if (!$updAcc->execute()) {
                        $updAcc->close();
                        throw new \RuntimeException('Failed to credit options payout.');
                    }
                    $updAcc->close();
                }
            }

            $updC = $conn->prepare(
                "UPDATE options_contracts SET
                    payout = ?,
                    pnl = ?,
                    exit_price = ?,
                    exit_time = ?,
                    ticks_elapsed = ?,
                    status = ?,
                    close_reason = ?,
                    closed_at = ?
                 WHERE id = ?"
            );
            $exitTimeStr = (string)$exitTimeMs;
            $updC->bind_param(
                "dddsisssi",
                $payout,
                $pnl,
                $exitPriceRounded,
                $exitTimeStr,
                $finalTicks,
                $status,
                $closeReason,
                $closedAt,
                $cRow['id']
            );
            if (!$updC->execute()) {
                $updC->close();
                throw new \RuntimeException('Failed to update settled contract.');
            }
            $updC->close();

            OptionsStatementService::createEntry(
                $userId,
                $accountHash,
                $contractId,
                'Sell',
                $payout,
                $newBalance,
                (string)$cRow['market_name'],
                (string)$cRow['direction'],
                $conn
            );

            $conn->commit();

            $closedIso = str_replace(' ', 'T', $closedAt) . 'Z';
            $createdIso = str_replace(' ', 'T', (string)$cRow['created_at']) . 'Z';

            $settledContract = [
                'id'               => $contractId,
                'dbId'             => (int)$cRow['id'],
                'contractId'       => $contractId,
                'userId'           => $userId,
                'account'          => $accountHash,
                'accountType'      => (string)$cRow['account_type'],
                'symbol'           => (string)$cRow['symbol'],
                'name'             => (string)$cRow['market_name'],
                'type'             => (string)$cRow['direction'],
                'mode'             => (string)$cRow['trade_mode'],
                'allowEquals'      => ((int)$cRow['allow_equals'] === 1),
                'stake'            => $stake,
                'payoutRate'       => (float)$cRow['payout_rate'],
                'potentialPayout'  => $potentialPayout,
                'payout'           => $payout,
                'pnl'              => $pnl,
                'profitLoss'       => $pnl,
                'entryPrice'       => $entryPrice,
                'exitPrice'        => $exitPriceRounded,
                'entryTime'        => (int)$cRow['entry_time'],
                'exitTime'         => $exitTimeMs,
                'durationUnit'     => (string)$cRow['duration_unit'],
                'durationValue'    => (int)$cRow['duration_value'],
                'durationSeconds'  => (int)$cRow['duration_seconds'],
                'totalTicks'       => $cRow['total_ticks'] !== null ? (int)$cRow['total_ticks'] : null,
                'currentTick'      => $finalTicks,
                'date'             => $createdIso,
                'sellDate'         => $closedIso,
                'status'              => $status,
                'closeReason'         => $closeReason,
                'closedAt'            => $exitTimeMs,
                'automationSessionId' => !empty($cRow['automation_session_id']) ? (int)$cRow['automation_session_id'] : null,
            ];

            $statementEntry = [
                'id'         => 'stmt-' . $contractId . '-sell',
                'refId'      => $contractId,
                'account'    => $accountHash,
                'type'       => 'Sell',
                'name'       => (string)$cRow['market_name'],
                'marketType' => (string)$cRow['direction'],
                'amount'     => $payout,
                'balance'    => $newBalance,
                'date'       => $closedIso,
            ];

            $settlePayload = [
                'ok'                  => true,
                'userId'              => $userId,
                'account'             => $accountHash,
                'accountType'         => (string)$cRow['account_type'],
                'contract'            => $settledContract,
                'balance'             => $newBalance,
                'statementEntry'      => $statementEntry,
                'automationSessionId' => !empty($cRow['automation_session_id']) ? (int)$cRow['automation_session_id'] : null,
            ];
            if (class_exists('HookManager')) {
                HookManager::doAction('options.contract.settled', $settlePayload);
            }
            return $settlePayload;
        } catch (\Throwable $e) {
            $conn->rollback();
            error_log("OptionsTradeService::settleContract({$contractId}) error: " . $e->getMessage());
            return ['ok' => false, 'code' => 500, 'message' => 'Settlement failed.'];
        }
    }

    public static function earlySellContract(
        int $userId,
        string $contractId,
        ?float $currentPrice = null,
        ?int $nowMs = null
    ): array {
        $settings = OptionsMarketService::getGlobalSettings();
        if ((int)$settings['early_sell_enabled'] !== 1) {
            return [
                'ok'      => false,
                'code'    => 403,
                'message' => 'Early closing is disabled. Contracts settle automatically at expiry.',
            ];
        }

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM options_contracts WHERE contract_id = ? AND user_id = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'code' => 500, 'message' => 'Database error.'];
        }
        $stmt->bind_param("si", $contractId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['ok' => false, 'code' => 404, 'message' => 'Contract not found.'];
        }
        if ($row['status'] !== 'open') {
            return ['ok' => false, 'code' => 400, 'message' => 'Contract is already closed.'];
        }
        if (($row['trade_mode'] ?? 'manual') === 'auto' || ($row['account_type'] ?? '') === 'plan') {
            return ['ok' => false, 'code' => 403, 'message' => 'Automated contracts cannot be closed before expiry.'];
        }

        $now = $nowMs ?? (int)round(microtime(true) * 1000);
        if ($currentPrice === null) {
            $live = self::getLivePriceForSymbol((string)$row['symbol']);
            $currentPrice = $live ? $live['price'] : (float)$row['entry_price'];
        }

        $market = OptionsMarketService::getMarketBySymbol((string)$row['symbol']);
        $digits = $market ? (int)$market['digits'] : 4;
        $sellValue = self::calculateIndicativeSellValue($row, (float)$currentPrice, $now, $digits);
        if ($sellValue === null) {
            return [
                'ok'      => false,
                'code'    => 400,
                'message' => 'This contract cannot be sold early right now.',
            ];
        }

        return self::settleContract($contractId, (float)$currentPrice, $now, 'early_sell', null, $sellValue, 'sold');
    }

    public static function adminSettleContract(string $contractId, string $outcome, ?float $customExitPrice = null): array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM options_contracts WHERE contract_id = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'code' => 500, 'message' => 'Database error.'];
        }
        $stmt->bind_param("s", $contractId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || $row['status'] !== 'open') {
            return ['ok' => false, 'code' => 404, 'message' => 'Open contract not found.'];
        }

        $normalized = strtolower(trim($outcome));
        if (!in_array($normalized, ['won', 'lost', 'refund'], true)) {
            return ['ok' => false, 'code' => 422, 'message' => 'Invalid settlement outcome. Allowed: won, lost, refund.'];
        }

        $live = self::getLivePriceForSymbol((string)$row['symbol']);
        $exitPrice = $customExitPrice !== null ? $customExitPrice : ($live ? $live['price'] : (float)$row['entry_price']);
        $nowMs = (int)round(microtime(true) * 1000);

        $overrideStatus = $normalized === 'refund' ? 'sold' : $normalized;
        $overridePayout = 0.00;
        if ($normalized === 'won') {
            $overridePayout = round((float)$row['potential_payout'], 2);
        } elseif ($normalized === 'refund') {
            $overridePayout = round((float)$row['stake'], 2);
        }

        $res = self::settleContract($contractId, (float)$exitPrice, $nowMs, 'admin', null, $overridePayout, $overrideStatus);
        if (!empty($res['ok'])) {
            WebSocketNotificationQueue::queueOptionsContractSettled((int)$res['userId'], [
                'contract'       => $res['contract'],
                'balance'        => $res['balance'],
                'statementEntry' => $res['statementEntry'],
            ]);
            WebSocketNotificationQueue::queueOptionsBalanceUpdate(
                (int)$res['userId'],
                (string)$res['account'],
                (string)$res['accountType'],
                (float)$res['balance']
            );
            WebSocketNotificationQueue::queueOptionsStatementEntry(
                (int)$res['userId'],
                (string)$res['account'],
                $res['statementEntry']
            );
        }

        return $res;
    }

    public static function getUserPositions(int $userId, array $filters = []): array
    {
        $conn = Database::ensureConnection();
        $settings = OptionsMarketService::getGlobalSettings();
        $earlySellEnabled = ((int)$settings['early_sell_enabled'] === 1);

        $accFilter = isset($filters['account']) ? trim((string)$filters['account']) : null;
        $accRow = self::resolveUserOptionsAccount($conn, $userId, $accFilter);
        if (!$accRow) {
            return [
                'account'     => null,
                'accountType' => 'demo',
                'balance'     => 0.0,
                'positions'   => [],
                'hasMore'     => false,
            ];
        }

        $accountHash = (string)$accRow['id_hash'];
        $where = "user_id = ? AND account = ?";
        $types = "is";
        $params = [$userId, $accountHash];

        $statusFilter = strtolower(trim((string)($filters['status'] ?? 'open')));
        if ($statusFilter === 'open') {
            $where .= " AND status = 'open'";
        } elseif ($statusFilter === 'closed') {
            $where .= " AND status != 'open'";
        }

        $modeFilter = strtolower(trim((string)($filters['mode'] ?? 'all')));
        if ($modeFilter === 'manual') {
            $where .= " AND trade_mode = 'manual'";
        } elseif ($modeFilter === 'auto' || $modeFilter === 'automatic') {
            $where .= " AND trade_mode = 'auto'";
        }

        if (!empty($filters['from'])) {
            $from = trim((string)$filters['from']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from .= ' 00:00:00';
            $where .= " AND created_at >= ?";
            $types .= "s";
            $params[] = $from;
        }
        if (!empty($filters['to'])) {
            $to = trim((string)$filters['to']);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to .= ' 23:59:59';
            $where .= " AND created_at <= ?";
            $types .= "s";
            $params[] = $to;
        }

        $limit = isset($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 150;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
        $fetchLimit = $limit + 1;

        $sql = "SELECT * FROM options_contracts WHERE {$where} ORDER BY entry_time DESC, id DESC LIMIT {$fetchLimit} OFFSET {$offset}";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [
                'account'     => $accountHash,
                'accountType' => (string)$accRow['type'],
                'balance'     => round((float)$accRow['balance'], 2),
                'positions'   => [],
                'hasMore'     => false,
            ];
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();

        $liveCache = OptionsMarketService::getLiveSnapshotCache();
        $nowMs = (int)round(microtime(true) * 1000);
        $positions = [];
        $count = 0;
        $hasMore = false;

        while ($row = $res->fetch_assoc()) {
            $count++;
            if ($count > $limit) {
                $hasMore = true;
                break;
            }
            $sym = (string)$row['symbol'];
            $livePrice = isset($liveCache[$sym]['price']) ? (float)$liveCache[$sym]['price'] : (float)$row['entry_price'];
            $positions[] = self::formatContractForClient($row, $livePrice, $nowMs, $earlySellEnabled);
        }
        $stmt->close();

        return [
            'account'     => $accountHash,
            'accountType' => (string)$accRow['type'],
            'balance'     => round((float)$accRow['balance'], 2),
            'positions'   => $positions,
            'hasMore'     => $hasMore,
        ];
    }

    public static function formatContractForClient(array $row, float $livePrice, int $nowMs, bool $earlySellEnabled = false): array
    {
        $isOpen = ($row['status'] === 'open');
        $stake = round((float)$row['stake'], 2);
        $potentialPayout = round((float)$row['potential_payout'], 2);
        $entryPrice = (float)$row['entry_price'];
        $currentPrice = $isOpen ? $livePrice : (float)($row['exit_price'] ?? $livePrice);

        if ($isOpen) {
            $wonNow = self::isDirectionWinning(
                (string)$row['direction'],
                $entryPrice,
                $currentPrice,
                ((int)$row['allow_equals'] === 1),
                4
            );
            $profitLoss = $wonNow ? round($potentialPayout - $stake, 2) : -$stake;
        } else {
            $profitLoss = round((float)$row['pnl'], 2);
        }

        $expiresAtMs = $row['expires_at_ms'] !== null ? (int)$row['expires_at_ms'] : null;
        $remainingSeconds = $isOpen && $expiresAtMs !== null
            ? max(0, (int)ceil(($expiresAtMs - $nowMs) / 1000))
            : 0;

        $canSell = false;
        $indicativeSellPrice = null;
        $isAutoContract = (($row['trade_mode'] ?? 'manual') === 'auto' || ($row['account_type'] ?? '') === 'plan');
        if ($isOpen && $earlySellEnabled && !$isAutoContract) {
            $indicativeSellPrice = self::calculateIndicativeSellValue($row, $currentPrice, $nowMs, 4);
            $canSell = ($indicativeSellPrice !== null);
        }

        $createdIso = str_replace(' ', 'T', (string)$row['created_at']) . 'Z';
        $closedIso = !empty($row['closed_at']) ? (str_replace(' ', 'T', (string)$row['closed_at']) . 'Z') : null;

        return [
            'id'                  => (string)$row['contract_id'],
            'dbId'                => (int)$row['id'],
            'contractId'          => (string)$row['contract_id'],
            'account'             => (string)$row['account'],
            'accountType'         => (string)$row['account_type'],
            'symbol'              => (string)$row['symbol'],
            'name'                => (string)$row['market_name'],
            'type'                => (string)$row['direction'],
            'mode'                => (string)$row['trade_mode'],
            'allowEquals'         => ((int)$row['allow_equals'] === 1),
            'stake'               => $stake,
            'payoutRate'          => (float)$row['payout_rate'],
            'payout'              => $isOpen ? $potentialPayout : round((float)$row['payout'], 2),
            'potentialPayout'     => $potentialPayout,
            'pnl'                 => $profitLoss,
            'profitLoss'          => $profitLoss,
            'entryPrice'          => $entryPrice,
            'currentPrice'        => $currentPrice,
            'exitPrice'           => $row['exit_price'] !== null ? (float)$row['exit_price'] : null,
            'entryTime'           => (int)$row['entry_time'],
            'exitTime'            => $row['exit_time'] !== null ? (int)$row['exit_time'] : null,
            'durationUnit'        => (string)$row['duration_unit'],
            'durationValue'       => (int)$row['duration_value'],
            'durationSeconds'     => (int)$row['duration_seconds'],
            'totalTicks'          => $row['total_ticks'] !== null ? (int)$row['total_ticks'] : null,
            'currentTick'         => (int)$row['ticks_elapsed'],
            'expiresAtMs'         => $expiresAtMs,
            'remainingSeconds'    => $remainingSeconds,
            'date'                => $createdIso,
            'sellDate'            => $closedIso,
            'status'              => (string)$row['status'],
            'closeReason'         => $row['close_reason'] ?? null,
            'isPending'           => false,
            'canSell'             => $canSell,
            'indicativeSellPrice' => $indicativeSellPrice,
        ];
    }

    public static function getAdminContracts(array $filters = []): array
    {
        $conn = Database::ensureConnection();

        $whereParts = ["1 = 1"];
        $types = "";
        $params = [];

        $status = strtolower(trim((string)($filters['status'] ?? 'all')));
        if (in_array($status, ['open', 'won', 'lost', 'sold'], true)) {
            $whereParts[] = "c.status = ?";
            $types .= "s";
            $params[] = $status;
        } elseif ($status === 'closed') {
            $whereParts[] = "c.status != 'open'";
        }

        $accType = strtolower(trim((string)($filters['account_type'] ?? 'all')));
        if (in_array($accType, ['real', 'demo'], true)) {
            $whereParts[] = "c.account_type = ?";
            $types .= "s";
            $params[] = $accType;
        }

        $symbol = trim((string)($filters['symbol'] ?? ''));
        if ($symbol !== '') {
            $whereParts[] = "c.symbol = ?";
            $types .= "s";
            $params[] = $symbol;
        }

        $search = trim((string)($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $whereParts[] = "(c.contract_id LIKE ? OR c.market_name LIKE ? OR u.email LIKE ? OR c.account LIKE ?)";
            $types .= "ssss";
            array_push($params, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $whereParts);
        $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 100;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;

        $sql = "SELECT c.*, u.email AS user_email, u.fname, u.lname
                FROM options_contracts c
                LEFT JOIN users u ON c.user_id = u.id
                WHERE {$whereSql}
                ORDER BY c.entry_time DESC, c.id DESC
                LIMIT {$limit} OFFSET {$offset}";

        $stmt = $conn->prepare($sql);
        $contracts = [];
        if ($stmt) {
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $contracts[] = $row;
            }
            $stmt->close();
        }

        // Real account + overall KPI summary
        $kpiRes = $conn->query("
            SELECT
                SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN status != 'open' THEN 1 ELSE 0 END) AS closed_count,
                SUM(CASE WHEN account_type = 'real' THEN stake ELSE 0 END) AS real_volume,
                SUM(CASE WHEN account_type = 'real' AND status != 'open' THEN payout ELSE 0 END) AS real_payout,
                SUM(CASE WHEN account_type = 'real' AND status != 'open' THEN (stake - payout) ELSE 0 END) AS real_house_pnl,
                SUM(CASE WHEN account_type = 'demo' THEN stake ELSE 0 END) AS demo_volume,
                SUM(CASE WHEN status = 'won' THEN 1 ELSE 0 END) AS won_count,
                SUM(CASE WHEN status = 'lost' THEN 1 ELSE 0 END) AS lost_count
            FROM options_contracts
        ");
        $kpi = $kpiRes ? ($kpiRes->fetch_assoc() ?: []) : [];

        return [
            'contracts' => $contracts,
            'stats'     => [
                'open_count'     => (int)($kpi['open_count'] ?? 0),
                'closed_count'   => (int)($kpi['closed_count'] ?? 0),
                'real_volume'    => round((float)($kpi['real_volume'] ?? 0), 2),
                'real_payout'    => round((float)($kpi['real_payout'] ?? 0), 2),
                'real_house_pnl' => round((float)($kpi['real_house_pnl'] ?? 0), 2),
                'demo_volume'    => round((float)($kpi['demo_volume'] ?? 0), 2),
                'won_count'      => (int)($kpi['won_count'] ?? 0),
                'lost_count'     => (int)($kpi['lost_count'] ?? 0),
            ],
        ];
    }

    public static function getAdminContractDetail(string $contractId): ?array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare(
            "SELECT c.*, u.email AS user_email, u.fname, u.lname
             FROM options_contracts c
             LEFT JOIN users u ON c.user_id = u.id
             WHERE c.contract_id = ?
             LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("s", $contractId);
        $stmt->execute();
        $contract = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$contract) {
            return null;
        }

        $txStmt = $conn->prepare(
            "SELECT * FROM options_transactions WHERE ref_id = ? ORDER BY date ASC, id ASC"
        );
        $txs = [];
        if ($txStmt) {
            $txStmt->bind_param("s", $contractId);
            $txStmt->execute();
            $res = $txStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $txs[] = $row;
            }
            $txStmt->close();
        }

        return [
            'contract'     => $contract,
            'transactions' => $txs,
        ];
    }

    public static function getAdminStatement(array $filters = []): array
    {
        $conn = Database::ensureConnection();
        $whereParts = ["1 = 1"];
        $types = "";
        $params = [];

        $type = trim((string)($filters['type'] ?? 'all'));
        if ($type !== '' && strtolower($type) !== 'all') {
            $whereParts[] = "LOWER(ot.type) = LOWER(?)";
            $types .= "s";
            $params[] = $type;
        }

        $accType = strtolower(trim((string)($filters['account_type'] ?? 'all')));
        if (in_array($accType, ['real', 'demo'], true)) {
            $whereParts[] = "a.type = ?";
            $types .= "s";
            $params[] = $accType;
        }

        $search = trim((string)($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $whereParts[] = "(ot.ref_id LIKE ? OR ot.market_name LIKE ? OR ot.account LIKE ? OR u.email LIKE ?)";
            $types .= "ssss";
            array_push($params, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $whereParts);
        $limit = isset($filters['limit']) ? max(1, min(300, (int)$filters['limit'])) : 150;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;

        $sql = "SELECT ot.*, u.email AS user_email, a.type AS account_type
                FROM options_transactions ot
                LEFT JOIN users u ON ot.user_id = u.id
                LEFT JOIN accounts a ON ot.account = a.id_hash AND ot.user_id = a.user_id
                WHERE {$whereSql}
                ORDER BY ot.date DESC, ot.id DESC
                LIMIT {$limit} OFFSET {$offset}";

        $stmt = $conn->prepare($sql);
        $entries = [];
        if ($stmt) {
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $entries[] = $row;
            }
            $stmt->close();
        }

        return ['entries' => $entries];
    }

    public static function generateContractId(): string
    {
        return (string)random_int(19000000000, 99999999999);
    }
}
