<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/PlanService.php';
require_once __DIR__ . '/OptionsMarketService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';
require_once __DIR__ . '/KycService.php';
require_once __DIR__ . '/NotificationService.php';

class OptionsAutomationService
{
    public const PLAN_MAX_STAKE = [
        'basic'   => 100.00,
        'premium' => 1000.00,
        'vip'     => 5000.00,
    ];

    public const PLAN_DURATIONS = [
        'basic' => [
            ['unit' => 'ticks',   'value' => 6,  'seconds' => 12, 'display' => '6 ticks'],
            ['unit' => 'ticks',   'value' => 10, 'seconds' => 20, 'display' => '10 ticks'],
            ['unit' => 'seconds', 'value' => 15, 'seconds' => 15, 'display' => '15 sec'],
        ],
        'premium' => [
            ['unit' => 'ticks',   'value' => 5,  'seconds' => 10, 'display' => '5 ticks'],
            ['unit' => 'ticks',   'value' => 6,  'seconds' => 12, 'display' => '6 ticks'],
            ['unit' => 'ticks',   'value' => 10, 'seconds' => 20, 'display' => '10 ticks'],
            ['unit' => 'seconds', 'value' => 15, 'seconds' => 15, 'display' => '15 sec'],
            ['unit' => 'seconds', 'value' => 30, 'seconds' => 30, 'display' => '30 sec'],
        ],
        'vip' => [
            ['unit' => 'ticks',   'value' => 5,  'seconds' => 10, 'display' => '5 ticks'],
            ['unit' => 'ticks',   'value' => 6,  'seconds' => 12, 'display' => '6 ticks'],
            ['unit' => 'ticks',   'value' => 10, 'seconds' => 20, 'display' => '10 ticks'],
            ['unit' => 'seconds', 'value' => 15, 'seconds' => 15, 'display' => '15 sec'],
            ['unit' => 'seconds', 'value' => 30, 'seconds' => 30, 'display' => '30 sec'],
            ['unit' => 'seconds', 'value' => 60, 'seconds' => 60, 'display' => '60 sec'],
        ],
    ];

    public const VOLATILITY_SYMBOLS = [
        '1HZ10V', '1HZ15V', '1HZ30V', '1HZ50V', '1HZ75V',
        'R_25', 'R_50', 'R_75', 'R_100',
    ];

    private static $schemaChecked = false;

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        $conn = Database::ensureConnection();

        $conn->query("
            CREATE TABLE IF NOT EXISTS options_automation_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                user_plan_id INT UNSIGNED NOT NULL,
                plan_hash VARCHAR(100) NOT NULL,
                plan_slug ENUM('basic','premium','vip') NOT NULL,
                symbol VARCHAR(32) NOT NULL,
                status ENUM('running','paused','stopped','completed') NOT NULL DEFAULT 'stopped',
                max_stake DECIMAL(15,2) NOT NULL DEFAULT 100.00,
                target_daily_pct DECIMAL(6,3) NOT NULL DEFAULT 5.000,
                funded_snapshot DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                daily_target_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                period_start_at DATETIME NULL,
                period_end_at DATETIME NULL,
                period_target_profit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                period_realized_profit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                realized_profit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                contracts_count INT UNSIGNED NOT NULL DEFAULT 0,
                current_stake DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                current_duration_display VARCHAR(32) NULL,
                next_trade_at_ms BIGINT UNSIGNED NOT NULL DEFAULT 0,
                plot_json LONGTEXT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uniq_user_plan (user_plan_id),
                KEY idx_status_next (status, next_trade_at_ms),
                KEY idx_user_status (user_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $colRes = $conn->query("SHOW COLUMNS FROM options_contracts WHERE Field IN ('account_type','automation_session_id','planned_outcome')");
        $cols = [];
        if ($colRes) {
            while ($r = $colRes->fetch_assoc()) {
                $cols[(string)$r['Field']] = $r;
            }
        }

        if (isset($cols['account_type']) && stripos((string)$cols['account_type']['Type'], "'plan'") === false) {
            $conn->query("ALTER TABLE options_contracts MODIFY COLUMN account_type ENUM('demo','real','plan') NOT NULL DEFAULT 'demo'");
        }
        if (!isset($cols['automation_session_id'])) {
            $conn->query("ALTER TABLE options_contracts ADD COLUMN automation_session_id BIGINT UNSIGNED NULL AFTER close_reason");
        }
        if (!isset($cols['planned_outcome'])) {
            $conn->query("ALTER TABLE options_contracts ADD COLUMN planned_outcome ENUM('win','loss') NULL AFTER automation_session_id");
        }

        self::$schemaChecked = true;
    }

    private static function formatPlanName(string $slug, ?string $name = null): string
    {
        $key = strtolower(trim($slug));
        if ($key === 'vip') {
            return 'VIP';
        }
        return !empty($name) ? trim((string)$name) : ucfirst($key ?: 'Basic');
    }

    public static function getPlanMaxStake(?string $slug): float
    {
        $key = strtolower(trim((string)$slug));
        $maxStake = self::PLAN_MAX_STAKE[$key] ?? 100.00;
        if (class_exists('HookManager')) {
            $filtered = HookManager::applyFilters('options.automation.plan_max_stake', $maxStake, ['plan_slug' => $key]);
            if (is_numeric($filtered) && (float)$filtered > 0) {
                $maxStake = (float)$filtered;
            }
        }
        return $maxStake;
    }

    public static function getRiskThresholdLabel(?string $slug): string
    {
        $key = strtolower(trim((string)$slug));
        return in_array($key, ['premium', 'vip'], true) ? 'Auto' : '-';
    }

    public static function getSessionByPlanId(int $userPlanId): ?array
    {
        self::ensureSchema();
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM options_automation_sessions WHERE user_plan_id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $userPlanId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    public static function getSessionById(int $sessionId): ?array
    {
        self::ensureSchema();
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM options_automation_sessions WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $sessionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    public static function formatSessionForClient(?array $row): ?array
    {
        if (!$row) {
            return null;
        }
        $slug = strtolower((string)$row['plan_slug']);
        return [
            'id'                     => (int)$row['id'],
            'userId'                 => (int)$row['user_id'],
            'userPlanId'             => (int)$row['user_plan_id'],
            'planHash'               => (string)$row['plan_hash'],
            'planSlug'               => $slug,
            'symbol'                 => (string)$row['symbol'],
            'status'                 => (string)$row['status'],
            'maxStake'               => round((float)$row['max_stake'], 2),
            'planMaxStake'           => self::getPlanMaxStake($slug),
            'riskThresholdLabel'     => self::getRiskThresholdLabel($slug),
            'targetDailyPct'         => round((float)$row['target_daily_pct'], 3),
            'dailyTargetAmount'      => round((float)$row['daily_target_amount'], 2),
            'periodTargetProfit'     => round((float)$row['period_target_profit'], 2),
            'periodRealizedProfit'   => round((float)$row['period_realized_profit'], 2),
            'realizedProfit'         => round((float)$row['realized_profit'], 2),
            'contractsCount'         => (int)$row['contracts_count'],
            'currentStake'           => round((float)$row['current_stake'], 2),
            'currentDurationDisplay' => $row['current_duration_display'] ?? null,
            'nextTradeAtMs'          => (int)$row['next_trade_at_ms'],
        ];
    }

    public static function getStatusPayload(int $userId): array
    {
        self::ensureSchema();
        $activePlan = PlanService::getActiveUserPlan($userId);
        $expiredPlan = $activePlan ? null : PlanService::getExpiredPlanWithBalance($userId);

        $sessionRow = null;
        if ($activePlan) {
            $sessionRow = self::getSessionByPlanId((int)$activePlan['id']);
        }

        $slug = $activePlan['plan_slug'] ?? ($expiredPlan['plan_slug'] ?? null);
        return [
            'ok'                 => true,
            'hasActivePlan'      => $activePlan !== null,
            'plan'               => $activePlan,
            'expiredPlan'        => $expiredPlan,
            'planMaxStake'       => self::getPlanMaxStake($slug),
            'riskThresholdLabel' => self::getRiskThresholdLabel($slug),
            'session'            => self::formatSessionForClient($sessionRow),
        ];
    }

    public static function clampMaxStake(?float $requested, string $planSlug, float $minStake = 0.35): float
    {
        $cap = self::getPlanMaxStake($planSlug);
        if ($requested === null || $requested <= 0) {
            return $cap;
        }
        return round(max($minStake, min($cap, $requested)), 2);
    }

    public static function pickTargetDailyPct(float $minPct, float $maxPct): float
    {
        $lo = max(0.01, min($minPct, $maxPct));
        $hi = max($lo, $maxPct);
        $basisLo = (int)round($lo * 100);
        $basisHi = (int)round($hi * 100);
        if ($basisHi <= $basisLo) {
            return round($lo, 2);
        }
        return round(random_int($basisLo, $basisHi) / 100.0, 2);
    }

    public static function pickRandomVolatilitySymbol(): string
    {
        return self::VOLATILITY_SYMBOLS[array_rand(self::VOLATILITY_SYMBOLS)];
    }

    public static function pickRandomDuration(string $planSlug): array
    {
        $key = strtolower(trim($planSlug));
        $pool = self::PLAN_DURATIONS[$key] ?? self::PLAN_DURATIONS['basic'];
        return $pool[array_rand($pool)];
    }

    public static function getMarketMinStakeAndPayout(string $symbol): array
    {
        $m = OptionsMarketService::getMarketBySymbol($symbol);
        return [
            'minStake'   => $m ? max(0.35, (float)$m['min_stake']) : 0.35,
            'maxStake'   => $m ? (float)$m['max_stake'] : 5000.0,
            'payoutRate' => $m ? max(0.10, (float)$m['payout_rate']) : 0.95,
            'marketName' => $m ? (string)$m['name'] : $symbol,
            'digits'     => $m ? (int)$m['digits'] : 2,
        ];
    }

    /**
     * Generate a realistic shuffled queue of winning & losing trades whose cumulative net P/L hits $sliceTargetProfit.
     */
    public static function generateTradeBatch(
        float $sliceTargetProfit,
        float $maxStake,
        float $availableBalance,
        string $planSlug,
        float $payoutRate = 0.95,
        float $minStake = 0.35,
        int $targetBatchCount = 14
    ): array {
        $effectiveMax = round(min($maxStake, max($minStake, $availableBalance * 0.30)), 2);
        if ($effectiveMax < $minStake) {
            $effectiveMax = min($maxStake, max(0.35, $availableBalance));
        }
        if ($effectiveMax < 0.35) {
            return [];
        }

        $p = max(0.10, $payoutRate);
        $target = round($sliceTargetProfit, 2);
        $batchSize = max(6, min(28, $targetBatchCount));

        // Ensure at least ~30% losses when feasible for organic trading curve
        $lossCount = max(2, (int)round($batchSize * 0.35));
        $winCount = max(3, $batchSize - $lossCount);

        $trades = [];
        $lossSum = 0.0;

        // Bound random loss stakes proportionally to target scale + effectiveMax
        $targetScale = max($minStake * 2.0, min($effectiveMax, abs($target) * 0.35 + $minStake * 2.0));
        for ($i = 0; $i < $lossCount; $i++) {
            $hiLoss = min($effectiveMax * 0.70, max($minStake, $targetScale));
            $s = self::randomStake($minStake, max($minStake, $hiLoss));
            $lossSum += $s;
            $trades[] = ['outcome' => 'loss', 'stake' => $s];
        }

        // Total gross winning stake needed so: p * winStakeSum - lossSum = target
        $requiredWinStakeSum = ($target + $lossSum) / $p;
        if ($requiredWinStakeSum < $minStake) {
            // Very negative correction needed -> just schedule small losses
            $trades = [];
            $remLoss = max($minStake, abs($target));
            while ($remLoss > 0.05 && count($trades) < 12) {
                $s = min($effectiveMax, max($minStake, round($remLoss, 2)));
                $trades[] = ['outcome' => 'loss', 'stake' => $s];
                $remLoss = round($remLoss - $s, 2);
            }
            return self::decorateTrades($trades, $planSlug);
        }

        // Expand winCount if needed so average win stake stays <= effectiveMax
        $minWinsForCap = (int)ceil($requiredWinStakeSum / max($minStake, $effectiveMax));
        if ($minWinsForCap > $winCount) {
            $winCount = $minWinsForCap;
        }

        // Distribute $requiredWinStakeSum randomly across $winCount trades within [$minStake, $effectiveMax]
        $remaining = $requiredWinStakeSum;
        for ($i = 0; $i < $winCount; $i++) {
            $slotsLeft = $winCount - $i - 1;
            if ($slotsLeft === 0) {
                $s = round(max($minStake, min($effectiveMax, $remaining)), 2);
            } else {
                $minHere = max($minStake, $remaining - ($slotsLeft * $effectiveMax));
                $maxHere = min($effectiveMax, $remaining - ($slotsLeft * $minStake));
                if ($maxHere <= $minHere) {
                    $s = round(max($minStake, min($effectiveMax, $minHere)), 2);
                } else {
                    $avg = $remaining / ($slotsLeft + 1);
                    $lowBound = max($minHere, $avg * 0.65);
                    $highBound = min($maxHere, $avg * 1.35);
                    $s = self::randomStake($lowBound, max($lowBound, $highBound));
                }
            }
            $remaining = round($remaining - $s, 2);
            $trades[] = ['outcome' => 'win', 'stake' => $s];
        }

        // If rounding/clamping left positive remainder, split into extra wins
        while ($remaining >= ($minStake * 0.6) && count($trades) < 120) {
            $s = round(min($effectiveMax, max($minStake, $remaining)), 2);
            $trades[] = ['outcome' => 'win', 'stake' => $s];
            $remaining = round($remaining - $s, 2);
        }

        shuffle($trades);
        return self::decorateTrades($trades, $planSlug);
    }

    private static function randomStake(float $min, float $max): float
    {
        $lo = (int)round(max(0.35, $min) * 100);
        $hi = (int)round(max($min, $max) * 100);
        if ($hi <= $lo) {
            return round($lo / 100.0, 2);
        }
        return round(random_int($lo, $hi) / 100.0, 2);
    }

    private static function decorateTrades(array $rawTrades, string $planSlug): array
    {
        $out = [];
        foreach ($rawTrades as $t) {
            $dur = self::pickRandomDuration($planSlug);
            $out[] = [
                'outcome'         => $t['outcome'],
                'stake'           => round((float)$t['stake'], 2),
                'direction'       => random_int(0, 1) === 1 ? 'Rise' : 'Fall',
                'durationUnit'    => $dur['unit'],
                'durationValue'   => (int)$dur['value'],
                'durationSeconds' => (int)$dur['seconds'],
                'durationDisplay' => $dur['display'],
            ];
        }
        return $out;
    }

    public static function computeSliceTarget(array $session, int $nowSec): float
    {
        $periodStart = !empty($session['period_start_at']) ? strtotime((string)$session['period_start_at'] . ' UTC') : $nowSec;
        $periodEnd = !empty($session['period_end_at']) ? strtotime((string)$session['period_end_at'] . ' UTC') : ($nowSec + 86400);
        $totalDur = max(60, $periodEnd - $periodStart);
        $elapsed = max(0, min($totalDur, $nowSec - $periodStart));
        $lookaheadSec = min($totalDur, $elapsed + 900); // next 15 min horizon

        $periodTarget = (float)$session['period_target_profit'];
        $expectedAtHorizon = $periodTarget * ($lookaheadSec / $totalDur);
        $realizedInPeriod = (float)$session['period_realized_profit'];
        $delta = round($expectedAtHorizon - $realizedInPeriod, 2);

        $dailyTarget = max(1.0, (float)$session['daily_target_amount']);
        $maxSlice = max(2.0, round($dailyTarget * 0.15, 2));
        $minSlice = -max(1.0, round($dailyTarget * 0.05, 2));
        return max($minSlice, min($maxSlice, $delta));
    }

    private static function checkTradeKycGate(int $userId): ?array
    {
        $kycStatus = KycService::checkUserKycPermission('trade', $userId);
        if (empty($kycStatus['has_access'])) {
            return [
                'ok'        => false,
                'code'      => 403,
                'errorCode' => 'KYC_REQUIRED',
                'kycStatus' => $kycStatus['status'] ?? 'required',
                'message'   => $kycStatus['error_message'] ?? 'KYC_BASIC_REQUIRED',
            ];
        }
        return null;
    }

    public static function startSession(int $userId, ?float $requestedMaxStake = null, bool $isResume = false): array
    {
        self::ensureSchema();
        $kycErr = self::checkTradeKycGate($userId);
        if ($kycErr !== null) {
            return $kycErr;
        }
        $plan = PlanService::getActiveUserPlan($userId);
        if (!$plan) {
            return ['ok' => false, 'code' => 403, 'errorCode' => 'PLAN_REQUIRED', 'message' => 'An active Basic, Premium, or VIP plan is required to run automation.'];
        }

        $planSlug = strtolower((string)$plan['plan_slug']);
        $userPlanId = (int)$plan['id'];
        $planHash = (string)$plan['id_hash'];
        $fundedAmount = (float)$plan['funded_amount'];
        $availBalance = (float)$plan['balance'];
        $minPct = (float)$plan['daily_profit_min'];
        $maxPct = (float)$plan['daily_profit_max'];

        $existing = self::getSessionByPlanId($userPlanId);
        $prevStatus = $existing ? (string)($existing['status'] ?? '') : null;
        $symbol = ($existing && !empty($existing['symbol'])) ? (string)$existing['symbol'] : self::pickRandomVolatilitySymbol();
        $mktInfo = self::getMarketMinStakeAndPayout($symbol);
        $maxStake = self::clampMaxStake($requestedMaxStake ?? ($existing ? (float)$existing['max_stake'] : null), $planSlug, $mktInfo['minStake']);

        $targetPct = ($existing && (float)$existing['target_daily_pct'] > 0)
            ? (float)$existing['target_daily_pct']
            : self::pickTargetDailyPct($minPct, $maxPct);

        $dailyTarget = round($fundedAmount * ($targetPct / 100.0), 2);
        $nowSec = time();
        $nowStr = gmdate('Y-m-d H:i:s', $nowSec);
        $endTs = strtotime((string)$plan['expires_at'] . ' UTC') ?: ($nowSec + 86400);
        $remSec = max(60, $endTs - $nowSec);
        $periodTargetProfit = round($dailyTarget * ($remSec / 86400.0), 2);
        $initialSlice = max(0.50, round(min($dailyTarget * 0.05, $dailyTarget * (900.0 / $remSec)), 2));

        $queue = self::generateTradeBatch($initialSlice, $maxStake, $availBalance, $planSlug, $mktInfo['payoutRate'], $mktInfo['minStake']);
        $nextTradeMs = (int)(microtime(true) * 1000) + 1200;
        $firstStake = !empty($queue[0]['stake']) ? (float)$queue[0]['stake'] : min($maxStake, 1.00);
        $firstDur = $queue[0]['durationDisplay'] ?? '10 ticks';
        $plotJson = json_encode(['queue' => $queue]);

        $conn = Database::ensureConnection();
        if ($existing) {
            $stmt = $conn->prepare("
                UPDATE options_automation_sessions
                SET status = 'running',
                    max_stake = ?,
                    target_daily_pct = ?,
                    funded_snapshot = ?,
                    daily_target_amount = ?,
                    period_start_at = ?,
                    period_end_at = ?,
                    period_target_profit = ?,
                    period_realized_profit = 0.00,
                    current_stake = ?,
                    current_duration_display = ?,
                    next_trade_at_ms = ?,
                    plot_json = ?,
                    updated_at = ?
                WHERE id = ?
            ");
            $stmt->bind_param(
                "ddddssddsissi",
                $maxStake,
                $targetPct,
                $fundedAmount,
                $dailyTarget,
                $nowStr,
                $plan['expires_at'],
                $periodTargetProfit,
                $firstStake,
                $firstDur,
                $nextTradeMs,
                $plotJson,
                $nowStr,
                $existing['id']
            );
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $conn->prepare("
                INSERT INTO options_automation_sessions
                    (user_id, user_plan_id, plan_hash, plan_slug, symbol, status, max_stake, target_daily_pct,
                     funded_snapshot, daily_target_amount, period_start_at, period_end_at, period_target_profit,
                     period_realized_profit, realized_profit, contracts_count, current_stake, current_duration_display,
                     next_trade_at_ms, plot_json, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, 'running', ?, ?, ?, ?, ?, ?, ?, 0.00, 0.00, 0, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param(
                "iisssddddssddsisss",
                $userId,
                $userPlanId,
                $planHash,
                $planSlug,
                $symbol,
                $maxStake,
                $targetPct,
                $fundedAmount,
                $dailyTarget,
                $nowStr,
                $plan['expires_at'],
                $periodTargetProfit,
                $firstStake,
                $firstDur,
                $nextTradeMs,
                $plotJson,
                $nowStr,
                $nowStr
            );
            $stmt->execute();
            $stmt->close();
        }

        WebSocketNotificationQueue::queueOptionsAutomationReload($userId);

        $planName = self::formatPlanName($planSlug, $plan['name'] ?? null);
        $marketName = $mktInfo['marketName'] ?? $symbol;
        if ($isResume) {
            if ($prevStatus !== 'running') {
                NotificationService::sendAutomationResumedNotification($userId, $planName, $marketName);
                if (class_exists('HookManager')) {
                    HookManager::doAction('options.automation.resumed', [
                        'user_id'          => $userId,
                        'user_plan_id'     => $userPlanId,
                        'plan_slug'        => $planSlug,
                        'plan_name'        => $planName,
                        'symbol'           => $symbol,
                        'market_name'      => $marketName,
                        'max_stake'        => $maxStake,
                        'target_daily_pct' => $targetPct,
                        'daily_target'     => $dailyTarget,
                        'is_resume'        => true,
                    ]);
                }
            }
        } elseif ($prevStatus !== 'running') {
            NotificationService::sendAutomationStartedNotification($userId, $planName, $marketName, $maxStake);
            if (class_exists('HookManager')) {
                HookManager::doAction('options.automation.started', [
                    'user_id'          => $userId,
                    'user_plan_id'     => $userPlanId,
                    'plan_slug'        => $planSlug,
                    'plan_name'        => $planName,
                    'symbol'           => $symbol,
                    'market_name'      => $marketName,
                    'max_stake'        => $maxStake,
                    'target_daily_pct' => $targetPct,
                    'daily_target'     => $dailyTarget,
                    'is_resume'        => false,
                ]);
            }
        }

        return self::getStatusPayload($userId);
    }

    public static function pauseSession(int $userId): array
    {
        self::ensureSchema();
        $plan = PlanService::getActiveUserPlan($userId);
        if (!$plan) {
            return ['ok' => false, 'code' => 404, 'message' => 'No active plan found.'];
        }
        $existing = self::getSessionByPlanId((int)$plan['id']);
        $wasRunning = ($existing && ($existing['status'] ?? '') === 'running');

        $nowStr = gmdate('Y-m-d H:i:s');
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE options_automation_sessions SET status = 'paused', updated_at = ? WHERE user_plan_id = ? AND user_id = ?");
        $stmt->bind_param("sii", $nowStr, $plan['id'], $userId);
        $stmt->execute();
        $stmt->close();

        WebSocketNotificationQueue::queueOptionsAutomationReload($userId);

        if ($wasRunning) {
            $planName = self::formatPlanName((string)$plan['plan_slug'], $plan['name'] ?? null);
            $mktInfo = self::getMarketMinStakeAndPayout((string)$existing['symbol']);
            NotificationService::sendAutomationPausedNotification($userId, $planName, $mktInfo['marketName']);
            if (class_exists('HookManager')) {
                HookManager::doAction('options.automation.paused', [
                    'user_id'      => $userId,
                    'user_plan_id' => (int)$plan['id'],
                    'plan_slug'    => (string)$plan['plan_slug'],
                    'plan_name'    => $planName,
                    'symbol'       => (string)$existing['symbol'],
                    'market_name'  => $mktInfo['marketName'],
                ]);
            }
        }

        return self::getStatusPayload($userId);
    }

    public static function resumeSession(int $userId): array
    {
        self::ensureSchema();
        $kycErr = self::checkTradeKycGate($userId);
        if ($kycErr !== null) {
            return $kycErr;
        }
        $plan = PlanService::getActiveUserPlan($userId);
        if (!$plan) {
            return ['ok' => false, 'code' => 403, 'errorCode' => 'PLAN_REQUIRED', 'message' => 'Active plan not found or expired.'];
        }
        $existing = self::getSessionByPlanId((int)$plan['id']);
        if (!$existing) {
            return self::startSession($userId);
        }
        // Recalculate strictly from NOW() to expires_at with no retroactive catch-up
        return self::startSession($userId, (float)$existing['max_stake'], true);
    }

    public static function stopSession(int $userId): array
    {
        self::ensureSchema();
        $plan = PlanService::getActiveUserPlan($userId);
        if (!$plan) {
            return ['ok' => false, 'code' => 404, 'message' => 'No active plan found.'];
        }
        $existing = self::getSessionByPlanId((int)$plan['id']);
        $wasActive = ($existing && in_array((string)($existing['status'] ?? ''), ['running', 'paused'], true));

        $nowStr = gmdate('Y-m-d H:i:s');
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE options_automation_sessions SET status = 'stopped', updated_at = ? WHERE user_plan_id = ? AND user_id = ?");
        $stmt->bind_param("sii", $nowStr, $plan['id'], $userId);
        $stmt->execute();
        $stmt->close();

        WebSocketNotificationQueue::queueOptionsAutomationReload($userId);

        if ($wasActive) {
            $planName = self::formatPlanName((string)$plan['plan_slug'], $plan['name'] ?? null);
            $mktInfo = self::getMarketMinStakeAndPayout((string)$existing['symbol']);
            $realizedProfit = round((float)($existing['realized_profit'] ?? 0), 2);
            NotificationService::sendAutomationStoppedNotification($userId, $planName, $mktInfo['marketName'], $realizedProfit);
            if (class_exists('HookManager')) {
                HookManager::doAction('options.automation.stopped', [
                    'user_id'         => $userId,
                    'user_plan_id'    => (int)$plan['id'],
                    'plan_slug'       => (string)$plan['plan_slug'],
                    'plan_name'       => $planName,
                    'symbol'          => (string)$existing['symbol'],
                    'market_name'     => $mktInfo['marketName'],
                    'realized_profit' => $realizedProfit,
                ]);
            }
        }

        return self::getStatusPayload($userId);
    }

    public static function recalculateForTopUp(int $userId, int $userPlanId): void
    {
        self::ensureSchema();
        $session = self::getSessionByPlanId($userPlanId);
        if (!$session) {
            return;
        }
        $plan = PlanService::getActiveUserPlan($userId);
        if (!$plan || (int)$plan['id'] !== $userPlanId) {
            return;
        }

        $fundedAmount = (float)$plan['funded_amount'];
        $availBalance = (float)$plan['balance'];
        $targetPct = (float)$session['target_daily_pct'];
        $dailyTarget = round($fundedAmount * ($targetPct / 100.0), 2);
        $nowSec = time();
        $nowStr = gmdate('Y-m-d H:i:s', $nowSec);
        $endTs = strtotime((string)$plan['expires_at'] . ' UTC') ?: ($nowSec + 86400);
        $remSec = max(60, $endTs - $nowSec);
        $periodTargetProfit = round($dailyTarget * ($remSec / 86400.0), 2);
        $sliceTarget = max(0.50, round(min($dailyTarget * 0.05, $dailyTarget * (900.0 / $remSec)), 2));

        $mktInfo = self::getMarketMinStakeAndPayout((string)$session['symbol']);
        $queue = self::generateTradeBatch($sliceTarget, (float)$session['max_stake'], $availBalance, (string)$session['plan_slug'], $mktInfo['payoutRate'], $mktInfo['minStake']);
        $plotJson = json_encode(['queue' => $queue]);

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            UPDATE options_automation_sessions
            SET funded_snapshot = ?,
                daily_target_amount = ?,
                period_start_at = ?,
                period_end_at = ?,
                period_target_profit = ?,
                period_realized_profit = 0.00,
                plot_json = ?,
                updated_at = ?
            WHERE id = ?
        ");
        $stmt->bind_param("ddssdssi", $fundedAmount, $dailyTarget, $nowStr, $plan['expires_at'], $periodTargetProfit, $plotJson, $nowStr, $session['id']);
        $stmt->execute();
        $stmt->close();

        WebSocketNotificationQueue::queueOptionsAutomationReload($userId);

        if (class_exists('HookManager')) {
            HookManager::doAction('options.automation.topup_recalculated', [
                'user_id'              => $userId,
                'user_plan_id'         => $userPlanId,
                'session_id'           => (int)$session['id'],
                'funded_amount'        => $fundedAmount,
                'daily_target'         => $dailyTarget,
                'period_target_profit' => $periodTargetProfit,
            ]);
        }
    }

    public static function getAdminAutomations(array $filters = []): array
    {
        self::ensureSchema();
        $conn = Database::ensureConnection();

        $whereParts = ["1 = 1"];
        $types = "";
        $params = [];

        $status = strtolower(trim((string)($filters['status'] ?? 'all')));
        if (in_array($status, ['running', 'paused', 'stopped', 'completed'], true)) {
            $whereParts[] = "s.status = ?";
            $types .= "s";
            $params[] = $status;
        }

        $planSlug = strtolower(trim((string)($filters['plan_slug'] ?? 'all')));
        if (in_array($planSlug, ['basic', 'premium', 'vip'], true)) {
            $whereParts[] = "s.plan_slug = ?";
            $types .= "s";
            $params[] = $planSlug;
        }

        $search = trim((string)($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $whereParts[] = "(u.email LIKE ? OR u.fname LIKE ? OR u.lname LIKE ? OR s.plan_hash LIKE ? OR s.symbol LIKE ? OR m.name LIKE ?)";
            $types .= "ssssss";
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $whereParts);
        $limit = isset($filters['limit']) ? max(1, min(200, (int)$filters['limit'])) : 100;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;

        $sql = "SELECT s.*,
                       u.email AS user_email, u.fname, u.lname,
                       up.funded_amount AS plan_funded_amount,
                       up.balance AS plan_balance,
                       up.profit AS plan_profit,
                       up.status AS plan_status,
                       up.expires_at AS plan_expires_at,
                       m.name AS market_name
                FROM options_automation_sessions s
                LEFT JOIN users u ON s.user_id = u.id
                LEFT JOIN user_plans up ON s.user_plan_id = up.id
                LEFT JOIN options_markets m ON s.symbol = m.symbol
                WHERE {$whereSql}
                ORDER BY FIELD(s.status, 'running', 'paused', 'stopped', 'completed'), s.updated_at DESC, s.id DESC
                LIMIT {$limit} OFFSET {$offset}";

        $stmt = $conn->prepare($sql);
        $automations = [];
        if ($stmt) {
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $automations[] = $row;
            }
            $stmt->close();
        }

        $statsSql = "SELECT
                        COUNT(*) AS total_count,
                        SUM(CASE WHEN s.status = 'running' THEN 1 ELSE 0 END) AS running_count,
                        SUM(CASE WHEN s.status = 'paused' THEN 1 ELSE 0 END) AS paused_count,
                        SUM(CASE WHEN s.status = 'stopped' THEN 1 ELSE 0 END) AS stopped_count,
                        SUM(CASE WHEN s.status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
                        COALESCE(SUM(s.contracts_count), 0) AS total_contracts,
                        COALESCE(SUM(COALESCE(up.funded_amount, s.funded_snapshot)), 0) AS total_funded,
                        COALESCE(SUM(CASE WHEN s.status = 'running' THEN COALESCE(up.funded_amount, s.funded_snapshot) ELSE 0 END), 0) AS active_funded,
                        COALESCE(SUM(s.realized_profit), 0) AS total_realized_profit
                     FROM options_automation_sessions s
                     LEFT JOIN user_plans up ON s.user_plan_id = up.id";
        $statsRes = $conn->query($statsSql);
        $statsRow = $statsRes ? $statsRes->fetch_assoc() : [];

        return [
            'automations' => $automations,
            'stats' => [
                'total_count'           => (int)($statsRow['total_count'] ?? 0),
                'running_count'         => (int)($statsRow['running_count'] ?? 0),
                'paused_count'          => (int)($statsRow['paused_count'] ?? 0),
                'stopped_count'         => (int)($statsRow['stopped_count'] ?? 0),
                'completed_count'       => (int)($statsRow['completed_count'] ?? 0),
                'total_contracts'       => (int)($statsRow['total_contracts'] ?? 0),
                'total_funded'          => round((float)($statsRow['total_funded'] ?? 0), 2),
                'active_funded'         => round((float)($statsRow['active_funded'] ?? 0), 2),
                'total_realized_profit' => round((float)($statsRow['total_realized_profit'] ?? 0), 2),
            ],
        ];
    }

    public static function adminControlSession(int $sessionId, string $action): array
    {
        self::ensureSchema();
        $session = self::getSessionById($sessionId);
        if (!$session) {
            return ['ok' => false, 'code' => 404, 'message' => 'Automation session not found.'];
        }

        $act = strtolower(trim($action));
        $userId = (int)$session['user_id'];

        if ($act === 'pause') {
            return self::pauseSession($userId);
        }
        if ($act === 'stop') {
            return self::stopSession($userId);
        }
        if (in_array($act, ['play', 'resume'], true)) {
            return self::startSession($userId, (float)$session['max_stake'], true);
        }

        return ['ok' => false, 'code' => 422, 'message' => 'Unsupported automation action.'];
    }
}
