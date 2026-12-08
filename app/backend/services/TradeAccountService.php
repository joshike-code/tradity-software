<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/PlatformService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../services/PlanService.php';
require_once __DIR__ . '/../services/KycService.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';

class TradeAccountService
{
    public static function getUserAccounts($user_id) {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT * FROM accounts WHERE user_id = ? ORDER BY date DESC");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            $accounts = [];
            while ($row = $result->fetch_assoc()) {
                $accounts[] = $row;
            }

            return $accounts;
        } catch (Exception $e) {
            error_log("TradeAccountService::getUserAccounts - " . $e->getMessage());
            Response::error('Failed to retrieve accounts', 500);
        }
    }

    public static function findServiceAccount(int $user_id, string $type, string $service): ?array {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT * FROM accounts WHERE user_id = ? AND type = ? AND service = ? ORDER BY date DESC LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("iss", $user_id, $type, $service);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    public static function ensureDemoOptionsAccount(int $user_id): ?array {
        $existing = self::findServiceAccount($user_id, 'demo', 'options');
        if ($existing) {
            $acc = $existing;
        } else {
            $default_balance = PlatformService::getSetting('demo_account_balance', 10000);
            $acc = self::createAccount($user_id, 'demo', $default_balance, 'options');
        }

        if ($acc && !empty($acc['id_hash'])) {
            $conn = Database::getConnection();
            $uStmt = $conn->prepare("SELECT current_options_account FROM users WHERE id = ? LIMIT 1");
            if ($uStmt) {
                $uStmt->bind_param("i", $user_id);
                $uStmt->execute();
                $uRow = $uStmt->get_result()->fetch_assoc();
                $uStmt->close();
                if ($uRow && empty($uRow['current_options_account'])) {
                    $upd = $conn->prepare("UPDATE users SET current_options_account = ? WHERE id = ?");
                    if ($upd) {
                        $hashStr = (string)$acc['id_hash'];
                        $upd->bind_param("si", $hashStr, $user_id);
                        $upd->execute();
                        $upd->close();
                    }
                }
            }
        }

        return $acc;
    }

    public static function ensureDemoCfdsAccount(int $user_id): ?array {
        $existing = self::findServiceAccount($user_id, 'demo', 'cfds');
        if ($existing) {
            $acc = $existing;
        } else {
            $default_balance = PlatformService::getSetting('demo_account_balance', 10000);
            $acc = self::createAccount($user_id, 'demo', $default_balance, 'cfds');
        }

        if ($acc && !empty($acc['id_hash'])) {
            $conn = Database::getConnection();
            $uStmt = $conn->prepare("SELECT current_account FROM users WHERE id = ? LIMIT 1");
            if ($uStmt) {
                $uStmt->bind_param("i", $user_id);
                $uStmt->execute();
                $uRow = $uStmt->get_result()->fetch_assoc();
                $uStmt->close();
                if ($uRow && empty($uRow['current_account'])) {
                    $upd = $conn->prepare("UPDATE users SET current_account = ? WHERE id = ?");
                    if ($upd) {
                        $hashStr = (string)$acc['id_hash'];
                        $upd->bind_param("si", $hashStr, $user_id);
                        $upd->execute();
                        $upd->close();
                    }
                }
            }
        }

        return $acc;
    }

    public static function createAccount($user_id, $type, $balance = '0', $service = 'cfds') {
        try {
            $conn = Database::getConnection();
            $uid = (int)$user_id;
            $normalizedService = in_array(strtolower((string)$service), ['cfds', 'options'], true)
                ? strtolower((string)$service)
                : 'cfds';

            $existing = self::findServiceAccount($uid, (string)$type, $normalizedService);
            if ($existing) {
                return $existing;
            }

            // Generate unique 10-digit account hash
            $checkHashStmt = $conn->prepare("SELECT id FROM accounts WHERE id_hash = ? LIMIT 1");
            do {
                $id_hash = mt_rand(1000000000, 9999999999);
                $hashStr = (string)$id_hash;
                $checkHashStmt->bind_param("s", $hashStr);
                $checkHashStmt->execute();
                $existsHash = $checkHashStmt->get_result()->num_rows > 0;
            } while ($existsHash);
            $checkHashStmt->close();

            $date = gmdate('Y-m-d H:i:s');

            $stmt = $conn->prepare("INSERT INTO accounts (user_id, id_hash, type, service, leverage, balance, date) VALUES (?, ?, ?, ?, NULL, ?, ?)");
            $stmt->bind_param("isssds", $uid, $hashStr, $type, $normalizedService, $balance, $date);
            
            if ($stmt->execute()) {
                $account_id = $conn->insert_id;
                $stmt->close();
                
                // Get the created account
                $stmt = $conn->prepare("SELECT * FROM accounts WHERE id = ?");
                $stmt->bind_param("i", $account_id);
                $stmt->execute();
                $result = $stmt->get_result();
                $account = $result->fetch_assoc();
                $stmt->close();

                return $account;
            } else {
                $stmt->close();
                Response::error('Failed to create account', 500);
            }
        } catch (Exception $e) {
            error_log("TradeAccountService::createAccount - " . $e->getMessage());
            Response::error('Failed to create account', 500);
        }
    }

    public static function getAccountById($user_id, $id_hash) {
        try {
            $conn = Database::ensureConnection();
            $hashStr = (string)$id_hash;

            $stmt = $conn->prepare("SELECT id_hash, type, service, balance, leverage, first_deposit, status, date FROM accounts WHERE id_hash = ? AND user_id = ?");
            $stmt->bind_param("si", $hashStr, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('Account not found', 404);
                return null;
            }

            return $result->fetch_assoc();
        } catch (Exception $e) {
            error_log("TradeAccountService::getAccountById - " . $e->getMessage());
            Response::error('Failed to retrieve account', 500);
            return null;
        }
    }

    public static function getUserCurrentAccount($user_id) {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT current_account FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('User not found', 404);
                return null;
            }

            $user = $result->fetch_assoc();
            $id_hash = $user['current_account'];
            return self::getAccountById($user_id, $id_hash);
        } catch (Exception $e) {
            error_log("TradeAccountService::getUserCurrentAccount - " . $e->getMessage());
            Response::error('Failed to retrieve account', 500);
            return null;
        }
    }

    public static function updateAccountLeverage($user_id, $input)
    {
        $requestedHash = isset($input['id_hash']) ? trim((string)$input['id_hash']) : '';
        $account = $requestedHash !== ''
            ? self::getAccountById($user_id, $requestedHash)
            : self::getUserCurrentAccount($user_id);
        if (!$account) {
            Response::error('Account not found', 404);
        }
        $id_hash = (string)$account['id_hash'];

        $conn = Database::getConnection();
        $leverage = intval($input['leverage']);
        if ($leverage < 50 || $leverage > 2000) {
            Response::error('Leverage must be between 1:50 and 1:2000.', 422);
        }

        if (($account['type'] ?? '') === 'real' && ($account['service'] ?? 'cfds') === 'cfds') {
            $limits = PlanService::getEffectiveCfdLimits((int)$user_id);
            if ($leverage > (int)$limits['max_leverage']) {
                Response::error(
                    "Maximum leverage allowed on your {$limits['plan_name']} plan is 1:{$limits['max_leverage']}.",
                    422
                );
            }
        }

        $stmt = $conn->prepare("UPDATE accounts SET leverage = ? WHERE id_hash = ?");
        $stmt->bind_param("is", $leverage, $id_hash);

        if (!$stmt->execute()) {
            Response::error('Leverage update failed', 500);
        };

        $updated_account = self::getAccountById($user_id, $id_hash);
        Response::success($updated_account);
    }

    public static function updateAccountBalance($user_id, $amount, $checks = true) {
        try {
            $user_account = self::getUserCurrentAccount($user_id);
            return self::updateSpecificAccountBalance($user_id, $user_account['id_hash'], $amount, $checks);
            
        } catch (Exception $e) {
            error_log("TradeAccountService::updateAccountBalance - " . $e->getMessage());
            Response::error('Failed to update account balance', 500);
        }
    }

    public static function updateSpecificAccountBalance($user_id, $id_hash, $amount, $checks = true) {
        try {
            $user_account = self::getAccountById($user_id, $id_hash);
            $amount_value = floatval($amount);

            if($checks === true) {
                $current_balance = floatval($user_account['balance']);

                // Check if it's a withdrawal and if there are sufficient funds
                if($amount_value < 0 && abs($amount_value) > $current_balance) {
                    Response::error('Insufficient funds', 400);
                    return;
                }
            }

            $conn = Database::getConnection();

            $stmt = $conn->prepare("UPDATE accounts SET balance = balance + ? WHERE id_hash = ?");
            $stmt->bind_param("di", $amount_value, $user_account['id_hash']); // Fixed: id_hash is integer
            
            if ($stmt->execute()) {
                // Get the updated account data
                return self::getAccountById($user_id, $user_account['id_hash']);
            } else {
                Response::error('Failed to update account balance', 500);
            }
        } catch (Exception $e) {
            error_log("TradeAccountService::updateAccountBalance - " . $e->getMessage());
            Response::error('Failed to update account balance', 500);
        }
    }

    public static function resetAccountBalance($user_id, $service = 'cfds') {
        try {
            $normalizedService = in_array(strtolower((string)$service), ['cfds', 'options'], true)
                ? strtolower((string)$service)
                : 'cfds';
            $default_balance = PlatformService::getSetting('demo_account_balance', 10000);
            $conn = Database::getConnection();

            if ($normalizedService === 'options') {
                $demoOptions = self::findServiceAccount((int)$user_id, 'demo', 'options');
                if (!$demoOptions) {
                    $demoOptions = self::ensureDemoOptionsAccount((int)$user_id);
                }
                if (!$demoOptions) {
                    Response::error('Demo options account not found', 404);
                }

                $alreadyDefault = (abs((float)$demoOptions['balance'] - (float)$default_balance) < 0.005);
                if (!$alreadyDefault) {
                    $hashStr = (string)$demoOptions['id_hash'];
                    $stmt = $conn->prepare("UPDATE accounts SET balance = ? WHERE id_hash = ?");
                    $stmt->bind_param("ds", $default_balance, $hashStr);
                    if (!$stmt->execute()) {
                        $stmt->close();
                        Response::error('Failed to update options demo balance', 500);
                    }
                    $stmt->close();
                }

                $updated = self::getAccountById($user_id, $demoOptions['id_hash']);
                WebSocketNotificationQueue::queueOptionsBalanceUpdate(
                    (int)$user_id,
                    (string)$updated['id_hash'],
                    (string)$updated['type'],
                    round((float)$updated['balance'], 2)
                );
                $accounts = self::getUserAccounts($user_id);
                Response::success([
                    'options_account' => $updated,
                    'accounts'        => $accounts,
                    'balance'         => $updated['balance'],
                    'default_balance' => (float)$default_balance,
                    'already_default' => $alreadyDefault,
                ]);
                return;
            }

            $account = self::getUserCurrentAccount($user_id);
            if($account['type'] === 'real') {
                $demoCfds = self::findServiceAccount((int)$user_id, 'demo', 'cfds');
                if (!$demoCfds) {
                    Response::error('Real account balance cannot be reset', 400);
                }
                $account = $demoCfds;
            }

            $alreadyDefault = (abs((float)$account['balance'] - (float)$default_balance) < 0.005);
            if (!$alreadyDefault) {
                $hashStr = (string)$account['id_hash'];
                $stmt = $conn->prepare("UPDATE accounts SET balance = ? WHERE id_hash = ?");
                $stmt->bind_param("ds", $default_balance, $hashStr);

                if (!$stmt->execute()) {
                    $stmt->close();
                    Response::error('Failed to update account balance', 500);
                }
                $stmt->close();
            }

            $updated_account = self::getAccountById($user_id, $account['id_hash']);
            WebSocketNotificationQueue::queueCfdsBalanceUpdate(
                (int)$user_id,
                (string)$updated_account['id_hash'],
                (string)($updated_account['type'] ?? 'demo'),
                round((float)$updated_account['balance'], 2)
            );
            $accounts = self::getUserAccounts($user_id);
            Response::success(array_merge($updated_account, [
                'cfds_account'    => $updated_account,
                'accounts'        => $accounts,
                'balance'         => $updated_account['balance'],
                'default_balance' => (float)$default_balance,
                'already_default' => $alreadyDefault,
            ]));
        } catch (Exception $e) {
            error_log("TradeAccountService::resetAccountBalance - " . $e->getMessage());
            Response::error('Failed to update account balance', 500);
        }
    }

    public static function getAccountByUniqueId($id) {
        try {
            $conn = Database::getConnection();
            
            // Consider accounts offline if no heartbeat in last 2 minutes
            $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));
            
            $stmt = $conn->prepare("
                SELECT 
                    a.*,
                    u.id AS user_id, 
                    u.fname, 
                    u.lname, 
                    u.email,
                    CASE 
                        WHEN a.online_status IN ('online', 'away') 
                        AND a.last_heartbeat IS NOT NULL
                        AND a.last_heartbeat > ? 
                        THEN a.online_status
                        ELSE 'offline'
                    END as current_online_status
                FROM accounts a
                INNER JOIN users u ON a.user_id = u.id
                WHERE a.id = ?
            ");
            $stmt->bind_param("si", $two_minutes_ago, $id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('Account not found', 404);
                return null;
            }

            return $result->fetch_assoc();
        } catch (Exception $e) {
            error_log("TradeAccountService::getAccountByUniqueId - " . $e->getMessage());
            Response::error('Failed to retrieve account', 500);
            return null;
        }
    }

    public static function getAllAccounts($filter = 'all') {
        try {
            $conn = Database::getConnection();
            
            // Consider accounts offline if no heartbeat in last 2 minutes
            $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));
            $filterNorm = strtolower(trim((string)($filter ?? 'all')));
            $filterByType = in_array($filterNorm, ['real', 'demo'], true);

            $sql = "
                SELECT 
                    a.*, 
                    u.email,
                    u.fname,
                    u.lname,
                    CASE 
                        WHEN a.online_status IN ('online', 'away') 
                        AND a.last_heartbeat IS NOT NULL
                        AND a.last_heartbeat > ? 
                        THEN a.online_status
                        ELSE 'offline'
                    END as current_online_status
                FROM accounts a 
                JOIN users u ON a.user_id = u.id 
                " . ($filterByType ? "WHERE a.type = ?" : "") . "
                ORDER BY a.last_heartbeat DESC, a.date DESC
            ";

            $stmt = $conn->prepare($sql);
            if ($filterByType) {
                $stmt->bind_param("ss", $two_minutes_ago, $filterNorm);
            } else {
                $stmt->bind_param("s", $two_minutes_ago);
            }
            $stmt->execute();
            $result = $stmt->get_result();

            $accounts = [];
            while ($row = $result->fetch_assoc()) {
                $accounts[] = $row;
            }

            Response::success($accounts);
        } catch (Exception $e) {
            error_log("TradeAccountService::getAllAccounts - " . $e->getMessage());
            Response::error('Failed to retrieve accounts', 500);
        }
    }

    public static function updateAccountStatus($id, $input)
    {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT user_id, id_hash, type, balance, leverage, first_deposit, status, date FROM accounts WHERE id = ?");
        $stmt->bind_param("s", $id);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            Response::error('Account not found', 404);
        }

        $account = $result->fetch_assoc();

        $status = $input['status'];
        if($status !== 'active' && $status !== 'suspended') {
            Response::error('Invalid input', 422);
        };

        if($account['type'] === 'demo' && $status === 'suspended') {
            Response::error('Demo accounts cannot be suspended', 400);
        }

        $stmt = $conn->prepare("UPDATE accounts SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $status, $id);

        if (!$stmt->execute()) {
            Response::error('Status update failed', 500);
        };

        if($status === 'active') {
            NotificationService::sendTradeAccountReactivatedNotification($account['user_id'], $account['type'], $account['id_hash']);
        }
        if($status === 'suspended') {
            NotificationService::sendTradeAccountSuspendedNotification($account['user_id'], $account['type'], $account['id_hash']);
        }

        return true;
    }

    public static function deleteAccount($account_id) {
        try {
            $conn = Database::getConnection();

            // get account info
            $check = $conn->prepare("SELECT * FROM accounts WHERE id = ?");
            $check->bind_param("s", $account_id);
            $check->execute();
            $account = $check->get_result()->fetch_assoc();

            if(!$account) {
                Response::error('Account not found', 404);
            }

            if($account['type'] === 'demo') {
                Response::error('Demo accounts cannot be deleted', 400);
            }

            $stmt = $conn->prepare("DELETE FROM accounts WHERE id = ?");
            $stmt->bind_param("i", $account_id);
            
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                Response::success('Account deleted successfully');
            } else {
                Response::error('Account not found', 404);
            }
        } catch (Exception $e) {
            error_log("TradeAccountService::deleteAccount - " . $e->getMessage());
            Response::error('Failed to delete account', 500);
        }
    }

    public static function switchCurrentAccount($user_id, $id_hash) {
        try {
            $conn = Database::getConnection();
            
            // Verify account belongs to user
            $hashStr = (string)$id_hash;
            $stmt = $conn->prepare("SELECT id_hash, status, service FROM accounts WHERE id_hash = ? AND user_id = ?");
            $stmt->bind_param("si", $hashStr, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('Account not found or unauthorized', 404);
                return;
            }

            $account = $result->fetch_assoc();
            $id_hash = $account['id_hash'];
            $service = strtolower((string)($account['service'] ?? 'cfds'));

            // Check it is not suspended
            if($account['status'] === 'suspended') {
                Response::error('Trade account suspended', 400);
            }

            // Update user's current account column for the matching service
            if ($service === 'options') {
                $stmt = $conn->prepare("UPDATE users SET current_options_account = ? WHERE id = ?");
                $hashStr = (string)$id_hash;
                $stmt->bind_param("si", $hashStr, $user_id);
            } else {
                $stmt = $conn->prepare("UPDATE users SET current_account = ? WHERE id = ?");
                $stmt->bind_param("ii", $id_hash, $user_id);
            }
            
            if ($stmt->execute()) {
                return $id_hash;
            } else {
                Response::error('Failed to update current account', 500);
            }
        } catch (Exception $e) {
            error_log("TradeAccountService::switchCurrentAccount - " . $e->getMessage());
            Response::error('Failed to switch current account', 500);
        }
    }

    public static function switchOptionsMode(int $user_id, string $targetType): array {
        $typeRaw = trim($targetType);
        $type = strtolower($typeRaw);
        $isPlanTarget = in_array($type, ['plan', 'basic', 'premium', 'vip'], true) || stripos($typeRaw, 'PLN') === 0;

        if (!$isPlanTarget && !in_array($type, ['demo', 'real'], true)) {
            Response::error('Invalid options account mode. Allowed: demo, real, or active plan.', 422);
        }

        if ($isPlanTarget) {
            require_once __DIR__ . '/PlanService.php';
            $plan = PlanService::getActiveUserPlan($user_id);
            if (!$plan) {
                $plan = PlanService::getExpiredPlanWithBalance($user_id);
            }
            if (!$plan) {
                Response::error('No active plan account available.', 404);
            }
            if (stripos($typeRaw, 'PLN') === 0 && strtoupper((string)$plan['id_hash']) !== strtoupper($typeRaw)) {
                Response::error('Requested plan account not found.', 404);
            }
            if (in_array($type, ['basic', 'premium', 'vip'], true) && strtolower((string)$plan['plan_slug']) !== $type) {
                Response::error('Requested plan tier does not match your current plan.', 404);
            }

            $conn = Database::getConnection();
            $hashStr = (string)$plan['id_hash'];
            $upd = $conn->prepare("UPDATE users SET current_options_account = ? WHERE id = ?");
            if ($upd) {
                $upd->bind_param("si", $hashStr, $user_id);
                $upd->execute();
                $upd->close();
            }

            $planAcc = [
                'id_hash'   => $hashStr,
                'type'      => 'plan',
                'plan_slug' => (string)$plan['plan_slug'],
                'plan_name' => (string)$plan['name'],
                'service'   => 'options',
                'balance'   => number_format((float)$plan['balance'], 2, '.', ''),
                'profit'    => number_format((float)$plan['profit'], 2, '.', ''),
                'status'    => (string)$plan['status'],
            ];

            $payload = PlanService::getUserPlansPayload($user_id);
            return [
                'options_account'         => $planAcc,
                'current_options_account' => $hashStr,
                'accounts'                => self::getUserAccounts($user_id),
                'active_plan'             => $payload['active_plan'],
                'expired_plan'            => $payload['expired_plan'],
            ];
        }

        if ($type === 'demo') {
            $acc = self::ensureDemoOptionsAccount($user_id);
        } else {
            $acc = self::findServiceAccount($user_id, 'real', 'options');
            if (!$acc) {
                // First time switching from demo to real options account: check KYC trade permission
                $kycStatus = KycService::checkUserKycPermission('trade', $user_id);
                if (!$kycStatus['has_access']) {
                    Response::error($kycStatus['error_message'] ?? 'KYC verification required to open a real options account.', 403);
                }
                $acc = self::createAccount($user_id, 'real', '0', 'options');
            }
        }

        if (!$acc) {
            Response::error('Unable to resolve options account.', 500);
        }
        if (($acc['status'] ?? 'active') === 'suspended') {
            Response::error('Options trading account is suspended.', 403);
        }

        $conn = Database::getConnection();
        $hashStr = (string)$acc['id_hash'];
        $upd = $conn->prepare("UPDATE users SET current_options_account = ? WHERE id = ?");
        if ($upd) {
            $upd->bind_param("si", $hashStr, $user_id);
            $upd->execute();
            $upd->close();
        }

        return [
            'options_account'         => $acc,
            'current_options_account' => $hashStr,
            'accounts'                => self::getUserAccounts($user_id),
        ];
    }

    public static function switchCfdsMode(int $user_id, string $targetType): array {
        $type = strtolower(trim($targetType));
        if (!in_array($type, ['demo', 'real'], true)) {
            Response::error('Invalid CFDs account mode. Allowed: demo or real.', 422);
        }

        if ($type === 'demo') {
            $acc = self::ensureDemoCfdsAccount($user_id);
        } else {
            $acc = self::findServiceAccount($user_id, 'real', 'cfds');
            if (!$acc) {
                $kycStatus = KycService::checkUserKycPermission('trade', $user_id);
                if (!$kycStatus['has_access']) {
                    Response::error($kycStatus['error_message'] ?? 'KYC verification required to open a real CFDs account.', 403);
                }
                $acc = self::createAccount($user_id, 'real', '0', 'cfds');
            }
        }

        if (!$acc) {
            Response::error('Unable to resolve CFDs account.', 500);
        }
        if (($acc['status'] ?? 'active') === 'suspended') {
            Response::error('CFDs trading account is suspended.', 403);
        }

        $conn = Database::getConnection();
        $hashStr = (string)$acc['id_hash'];
        $upd = $conn->prepare("UPDATE users SET current_account = ? WHERE id = ?");
        if ($upd) {
            $upd->bind_param("si", $hashStr, $user_id);
            $upd->execute();
            $upd->close();
        }

        return [
            'cfds_account'    => $acc,
            'current_account' => $hashStr,
            'accounts'        => self::getUserAccounts($user_id),
        ];
    }

    public static function updateFirstDeposit($account)
    {
      $firstDeposit = $account['first_deposit'];
      $account_id = $account['id_hash'];
      if($firstDeposit === 'no') {
        $conn = Database::getConnection();

        $stmt = $conn->prepare("UPDATE accounts SET first_deposit = 'yes' WHERE id_hash = ?");
        $stmt->bind_param("i", $account_id); // Fixed: id_hash is integer

        if(!$stmt->execute()) {
          Response::error('Status update failed', 500);
        }

      }
    }

    public static function topUpBalance($input)
    {
        $conn = Database::getConnection();

        $amount = $input['amount'];
        $account_id = $input['account_id'];

        $stmt = $conn->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
        $stmt->bind_param("ds", $amount, $account_id);

        if ($stmt->execute()) {
            Response::success('Balance topup successful');
        } else {
            Response::error('Balance update failed', 500);
        }
    }

    public static function deductBalance($input)
    {
        $conn = Database::getConnection();

        $amount = $input['amount'];
        $account_id = $input['account_id'];

        // Check that balance is sufficient
        $check = $conn->prepare("SELECT balance FROM accounts WHERE id = ?");
        $check->bind_param("s", $account_id);
        $check->execute();
        
        $result = $check->get_result()->fetch_assoc();
        if(!$result) {
            Response::error('User not found', 404);
        }

        $currentBalance = $result['balance'];
        if($amount > $currentBalance) {
            Response::error('Insufficient balance', 412);
        }

        $stmt = $conn->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
        $stmt->bind_param("ds", $amount, $account_id);

        if ($stmt->execute()) {
            Response::success('Balance topup successful');
        } else {
            Response::error('Balance update failed', 500);
        }
    }
}
