<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/NotificationService.php';

class PlanService
{
    public static function expireStalePlans(?int $user_id = null): void
    {
        $conn = Database::getConnection();
        $now = gmdate('Y-m-d H:i:s');

        $expiringRows = [];
        if ($user_id !== null) {
            $selStmt = $conn->prepare(
                "SELECT up.id, up.user_id, up.plan_slug, up.balance, p.name
                 FROM user_plans up
                 LEFT JOIN plans p ON p.id = up.plan_id
                 WHERE up.user_id = ? AND up.status = 'active' AND up.expires_at <= ?"
            );
            if ($selStmt) {
                $selStmt->bind_param("is", $user_id, $now);
                $selStmt->execute();
                $res = $selStmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $expiringRows[] = $r;
                }
                $selStmt->close();
            }

            $stmt = $conn->prepare(
                "UPDATE user_plans SET status = 'expired' WHERE user_id = ? AND status = 'active' AND expires_at <= ?"
            );
            $affected = 0;
            if ($stmt) {
                $stmt->bind_param("is", $user_id, $now);
                $stmt->execute();
                $affected = $stmt->affected_rows;
                $stmt->close();
            }

            $closeStmt = $conn->prepare(
                "UPDATE user_plans SET status = 'closed', closed_at = COALESCE(closed_at, ?) WHERE user_id = ? AND status = 'expired' AND balance <= 0"
            );
            if ($closeStmt) {
                $closeStmt->bind_param("si", $now, $user_id);
                $closeStmt->execute();
                $closeStmt->close();
            }

            if ($affected > 0 && !empty($expiringRows)) {
                foreach ($expiringRows as $row) {
                    $slug = strtolower((string)($row['plan_slug'] ?? ''));
                    $planName = ($slug === 'vip') ? 'VIP' : ((string)($row['name'] ?? '') ?: ucfirst($slug));
                    NotificationService::sendPlanExpiredNotification(
                        (int)$row['user_id'],
                        $planName,
                        $slug,
                        round((float)($row['balance'] ?? 0), 2)
                    );
                    if (class_exists('HookManager')) {
                        HookManager::doAction('plan.expired', [
                            'user_plan_id' => (int)$row['id'],
                            'user_id'      => (int)$row['user_id'],
                            'plan_slug'    => $slug,
                            'plan_name'    => $planName,
                            'balance'      => round((float)($row['balance'] ?? 0), 2),
                        ]);
                    }
                }
            }
            return;
        }

        $selStmt = $conn->prepare(
            "SELECT up.id, up.user_id, up.plan_slug, up.balance, p.name
             FROM user_plans up
             LEFT JOIN plans p ON p.id = up.plan_id
             WHERE up.status = 'active' AND up.expires_at <= ?"
        );
        if ($selStmt) {
            $selStmt->bind_param("s", $now);
            $selStmt->execute();
            $res = $selStmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $expiringRows[] = $r;
            }
            $selStmt->close();
        }

        $stmt = $conn->prepare(
            "UPDATE user_plans SET status = 'expired' WHERE status = 'active' AND expires_at <= ?"
        );
        $affected = 0;
        if ($stmt) {
            $stmt->bind_param("s", $now);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
        }

        $closeStmt = $conn->prepare(
            "UPDATE user_plans SET status = 'closed', closed_at = COALESCE(closed_at, ?) WHERE status = 'expired' AND balance <= 0"
        );
        if ($closeStmt) {
            $closeStmt->bind_param("s", $now);
            $closeStmt->execute();
            $closeStmt->close();
        }

        if ($affected > 0 && !empty($expiringRows)) {
            foreach ($expiringRows as $row) {
                $slug = strtolower((string)($row['plan_slug'] ?? ''));
                $planName = ($slug === 'vip') ? 'VIP' : ((string)($row['name'] ?? '') ?: ucfirst($slug));
                NotificationService::sendPlanExpiredNotification(
                    (int)$row['user_id'],
                    $planName,
                    $slug,
                    round((float)($row['balance'] ?? 0), 2)
                );
                if (class_exists('HookManager')) {
                    HookManager::doAction('plan.expired', [
                        'user_plan_id' => (int)$row['id'],
                        'user_id'      => (int)$row['user_id'],
                        'plan_slug'    => $slug,
                        'plan_name'    => $planName,
                        'balance'      => round((float)($row['balance'] ?? 0), 2),
                    ]);
                }
            }
        }
    }

    public static function formatPlanRow(array $row): array
    {
        return [
            'id'               => (int)$row['id'],
            'slug'             => (string)$row['slug'],
            'name'             => (string)$row['name'],
            'description'      => (string)($row['description'] ?? ''),
            'icon'             => (string)($row['icon'] ?? ''),
            'daily_profit_min' => round((float)$row['daily_profit_min'], 2),
            'daily_profit_max' => round((float)$row['daily_profit_max'], 2),
            'max_leverage'     => (int)$row['max_leverage'],
            'min_spread'       => round((float)$row['min_spread'], 2),
            'min_amount'       => round((float)$row['min_amount'], 2),
            'duration_days'    => (int)$row['duration_days'],
            'ai_auto_trading'  => (bool)$row['ai_auto_trading'],
            'managed_account'  => (bool)$row['managed_account'],
            'is_active'        => (bool)$row['is_active'],
            'sort_order'       => (int)$row['sort_order'],
            'updated_at'       => $row['updated_at'] ?? null,
        ];
    }

    public static function formatUserPlanRow(array $row): array
    {
        return [
            'id'               => (int)$row['id'],
            'user_id'          => (int)$row['user_id'],
            'id_hash'          => (string)$row['id_hash'],
            'plan_id'          => (int)$row['plan_id'],
            'plan_slug'        => (string)$row['plan_slug'],
            'name'             => (string)($row['name'] ?? ucfirst((string)$row['plan_slug'])),
            'icon'             => (string)($row['icon'] ?? ('static/images/' . $row['plan_slug'] . '_plan.png')),
            'funded_amount'    => round((float)$row['funded_amount'], 2),
            'balance'          => round((float)$row['balance'], 2),
            'profit'           => round((float)$row['profit'], 2),
            'daily_profit_min' => round((float)$row['daily_profit_min'], 2),
            'daily_profit_max' => round((float)$row['daily_profit_max'], 2),
            'max_leverage'     => (int)$row['max_leverage'],
            'min_spread'       => round((float)$row['min_spread'], 2),
            'live_max_leverage'=> isset($row['live_max_leverage']) ? (int)$row['live_max_leverage'] : (int)$row['max_leverage'],
            'live_min_spread'  => isset($row['live_min_spread']) ? round((float)$row['live_min_spread'], 2) : round((float)$row['min_spread'], 2),
            'status'           => (string)$row['status'],
            'purchased_at'     => $row['purchased_at'],
            'expires_at'       => $row['expires_at'],
            'closed_at'        => $row['closed_at'] ?? null,
        ];
    }

    public static function getAllPlans(bool $onlyActive = false): array
    {
        $conn = Database::getConnection();
        $sql = "SELECT * FROM plans";
        if ($onlyActive) {
            $sql .= " WHERE is_active = 1";
        }
        $sql .= " ORDER BY sort_order ASC, id ASC";

        $res = $conn->query($sql);
        $plans = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $plans[] = self::formatPlanRow($row);
            }
        }
        return $plans;
    }

    public static function getPlanById(int $id): ?array
    {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT * FROM plans WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::formatPlanRow($row) : null;
    }

    public static function getPlanBySlug(string $slug): ?array
    {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT * FROM plans WHERE slug = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $normalized = strtolower(trim($slug));
        $stmt->bind_param("s", $normalized);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::formatPlanRow($row) : null;
    }

    public static function updatePlan(int $id, array $input): array
    {
        $existing = self::getPlanById($id);
        if (!$existing) {
            Response::error('Plan not found', 404);
        }

        $isFree = ($existing['slug'] === 'free');
        $name = array_key_exists('name', $input) && trim((string)$input['name']) !== ''
            ? trim((string)$input['name'])
            : $existing['name'];
        $description = array_key_exists('description', $input)
            ? trim((string)$input['description'])
            : $existing['description'];

        $dailyMin = array_key_exists('daily_profit_min', $input)
            ? round((float)$input['daily_profit_min'], 2)
            : $existing['daily_profit_min'];
        $dailyMax = array_key_exists('daily_profit_max', $input)
            ? round((float)$input['daily_profit_max'], 2)
            : $existing['daily_profit_max'];

        $maxLeverage = array_key_exists('max_leverage', $input)
            ? (int)$input['max_leverage']
            : $existing['max_leverage'];
        $minSpread = array_key_exists('min_spread', $input)
            ? round((float)$input['min_spread'], 2)
            : $existing['min_spread'];
        $minAmount = array_key_exists('min_amount', $input)
            ? round((float)$input['min_amount'], 2)
            : $existing['min_amount'];
        $durationDays = array_key_exists('duration_days', $input)
            ? (int)$input['duration_days']
            : $existing['duration_days'];

        $aiAuto = array_key_exists('ai_auto_trading', $input)
            ? ((filter_var($input['ai_auto_trading'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? ((int)$input['ai_auto_trading'] === 1)) ? 1 : 0)
            : ($existing['ai_auto_trading'] ? 1 : 0);
        $managedAcc = array_key_exists('managed_account', $input)
            ? ((filter_var($input['managed_account'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? ((int)$input['managed_account'] === 1)) ? 1 : 0)
            : ($existing['managed_account'] ? 1 : 0);
        $isActive = array_key_exists('is_active', $input)
            ? ((filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? ((int)$input['is_active'] === 1)) ? 1 : 0)
            : ($existing['is_active'] ? 1 : 0);

        if ($maxLeverage < 1) {
            Response::error('Max leverage must be at least 1.', 422);
        }
        if ($minSpread < 0) {
            Response::error('Minimum spread cannot be negative.', 422);
        }

        if ($isFree) {
            $dailyMin = 0.00;
            $dailyMax = 0.00;
            $durationDays = 0;
            $aiAuto = 0;
            $isActive = 1;
        } else {
            if ($dailyMin < 0 || $dailyMax < $dailyMin) {
                Response::error('Daily profit max percentage must be greater than or equal to min percentage.', 422);
            }
            if ($minAmount <= 0) {
                Response::error('Minimum amount must be greater than zero.', 422);
            }
            if ($durationDays < 1) {
                Response::error('Plan duration (days) must be at least 1.', 422);
            }
        }

        $conn = Database::getConnection();
        $stmt = $conn->prepare(
            "UPDATE plans
             SET name = ?, description = ?, daily_profit_min = ?, daily_profit_max = ?,
                 max_leverage = ?, min_spread = ?, min_amount = ?, duration_days = ?,
                 ai_auto_trading = ?, managed_account = ?, is_active = ?
             WHERE id = ?"
        );
        if (!$stmt) {
            Response::error('Failed to prepare plan update', 500);
        }

        $stmt->bind_param(
            "ssddiddiiiii",
            $name,
            $description,
            $dailyMin,
            $dailyMax,
            $maxLeverage,
            $minSpread,
            $minAmount,
            $durationDays,
            $aiAuto,
            $managedAcc,
            $isActive,
            $id
        );

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update plan', 500);
        }
        $stmt->close();

        $updatedPlan = self::getPlanById($id);
        if (class_exists('HookManager')) {
            HookManager::doAction('plan.updated', [
                'plan_id'  => $id,
                'previous' => $existing,
                'plan'     => $updatedPlan,
            ]);
        }

        return $updatedPlan;
    }

    public static function getActiveUserPlan(int $user_id): ?array
    {
        self::expireStalePlans($user_id);

        $conn = Database::getConnection();
        $stmt = $conn->prepare(
            "SELECT up.*, p.name, p.icon, p.max_leverage AS live_max_leverage, p.min_spread AS live_min_spread
             FROM user_plans up
             INNER JOIN plans p ON up.plan_id = p.id
             WHERE up.user_id = ? AND up.status = 'active'
             ORDER BY up.purchased_at DESC, up.id DESC
             LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::formatUserPlanRow($row) : null;
    }

    public static function getExpiredPlanWithBalance(int $user_id): ?array
    {
        self::expireStalePlans($user_id);

        $conn = Database::getConnection();
        $stmt = $conn->prepare(
            "SELECT up.*, p.name, p.icon, p.max_leverage AS live_max_leverage, p.min_spread AS live_min_spread
             FROM user_plans up
             INNER JOIN plans p ON up.plan_id = p.id
             WHERE up.user_id = ? AND up.status = 'expired' AND up.balance > 0
             ORDER BY up.expires_at DESC, up.id DESC
             LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::formatUserPlanRow($row) : null;
    }

    public static function getUserPlanHistory(int $user_id): array
    {
        self::expireStalePlans($user_id);

        $conn = Database::getConnection();
        $stmt = $conn->prepare(
            "SELECT up.*, p.name, p.icon, p.max_leverage AS live_max_leverage, p.min_spread AS live_min_spread
             FROM user_plans up
             INNER JOIN plans p ON up.plan_id = p.id
             WHERE up.user_id = ?
             ORDER BY up.purchased_at DESC, up.id DESC
             LIMIT 25"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $res = $stmt->get_result();
        $items = [];
        while ($row = $res->fetch_assoc()) {
            $items[] = self::formatUserPlanRow($row);
        }
        $stmt->close();

        return $items;
    }

    public static function getEffectiveCfdLimits(int $user_id): array
    {
        $active = self::getActiveUserPlan($user_id);
        if ($active) {
            $limits = [
                'max_leverage' => (int)($active['live_max_leverage'] ?? $active['max_leverage']),
                'min_spread'   => round((float)($active['live_min_spread'] ?? $active['min_spread']), 2),
                'plan_slug'    => $active['plan_slug'],
                'plan_name'    => $active['name'],
            ];
        } else {
            $free = self::getPlanBySlug('free');
            $limits = [
                'max_leverage' => $free ? (int)$free['max_leverage'] : 100,
                'min_spread'   => $free ? round((float)$free['min_spread'], 2) : 2.50,
                'plan_slug'    => 'free',
                'plan_name'    => $free['name'] ?? 'Free',
            ];
        }

        if (class_exists('HookManager')) {
            $filtered = HookManager::applyFilters('plan.cfd_limits', $limits, [
                'user_id'     => $user_id,
                'active_plan' => $active,
            ]);
            if (is_array($filtered)) {
                $limits = $filtered;
            }
        }

        return $limits;
    }

    public static function getUserPlansPayload(int $user_id): array
    {
        return [
            'plans'        => self::getAllPlans(true),
            'active_plan'  => self::getActiveUserPlan($user_id),
            'expired_plan' => self::getExpiredPlanWithBalance($user_id),
            'plan_history' => self::getUserPlanHistory($user_id),
            'cfd_limits'   => self::getEffectiveCfdLimits($user_id),
        ];
    }
}
