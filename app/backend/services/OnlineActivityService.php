<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';

class OnlineActivityService
{
    public const ONLINE_TTL_SECONDS = 150;

    public static function getCutoffUtc(int $ttlSeconds = self::ONLINE_TTL_SECONDS): string
    {
        return gmdate('Y-m-d H:i:s', time() - max(30, $ttlSeconds));
    }

    /**
     * Authoritative, quiet presence writer for WebSocket, HTTP fallback & multi-account safety.
     * - On 'offline': marks ALL account rows for the user offline.
     * - On 'online'/'away': updates the active account row and marks any other account rows offline
     *   so switching accounts never leaves orphan 'online' records behind.
     */
    public static function touchUserPresence(int $userId, string $status = 'online'): void
    {
        if ($userId <= 0) {
            return;
        }
        $normalized = in_array($status, ['online', 'away', 'offline'], true) ? $status : 'online';
        $conn = Database::ensureConnection();
        $now = gmdate('Y-m-d H:i:s');

        if ($normalized === 'offline') {
            $st = $conn->prepare("UPDATE accounts SET online_status = 'offline', last_heartbeat = ? WHERE user_id = ?");
            if ($st) {
                $st->bind_param('si', $now, $userId);
                $st->execute();
                $st->close();
            }
            return;
        }

        $targetHash = '';
        $isExcluded = false;
        $uSt = $conn->prepare("SELECT current_account, current_options_account, COALESCE(excluded_from_system, 0) AS excluded_from_system FROM users WHERE id = ? LIMIT 1");
        if ($uSt) {
            $uSt->bind_param('i', $userId);
            $uSt->execute();
            $uRow = $uSt->get_result()->fetch_assoc();
            $uSt->close();
            $isExcluded = !empty($uRow['excluded_from_system']);
            $targetHash = trim((string)($uRow['current_account'] ?? ''));
            if ($targetHash === '') {
                $targetHash = trim((string)($uRow['current_options_account'] ?? ''));
            }
        }
        if ($isExcluded) {
            // Keep excluded test users permanently offline
            $off = $conn->prepare("UPDATE accounts SET online_status = 'offline' WHERE user_id = ? AND online_status != 'offline'");
            if ($off) {
                $off->bind_param('i', $userId);
                $off->execute();
                $off->close();
            }
            return;
        }
        if ($targetHash === '') {
            $aSt = $conn->prepare("SELECT id_hash FROM accounts WHERE user_id = ? ORDER BY id ASC LIMIT 1");
            if ($aSt) {
                $aSt->bind_param('i', $userId);
                $aSt->execute();
                $aRow = $aSt->get_result()->fetch_assoc();
                $aSt->close();
                $targetHash = trim((string)($aRow['id_hash'] ?? ''));
            }
        }

        if ($targetHash !== '') {
            $up = $conn->prepare("UPDATE accounts SET online_status = ?, last_heartbeat = ?, last_activity = ? WHERE user_id = ? AND id_hash = ?");
            if ($up) {
                $up->bind_param('sssis', $normalized, $now, $now, $userId, $targetHash);
                $up->execute();
                $up->close();
            }
            $cl = $conn->prepare("UPDATE accounts SET online_status = 'offline' WHERE user_id = ? AND id_hash != ? AND online_status != 'offline'");
            if ($cl) {
                $cl->bind_param('is', $userId, $targetHash);
                $cl->execute();
                $cl->close();
            }
        }

        try {
            $conn->query("UPDATE crm_client_profiles SET last_seen_at = '{$now}', updated_at = '{$now}' WHERE user_id = {$userId}");
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }

    public static function cleanupStaleStatusesQuiet(int $ttlSeconds = 180): int
    {
        try {
            $conn = Database::ensureConnection();
            $cutoff = self::getCutoffUtc($ttlSeconds);
            $stmt = $conn->prepare(
                "UPDATE accounts
                 SET online_status = 'offline'
                 WHERE online_status != 'offline'
                   AND (last_heartbeat IS NULL OR last_heartbeat < ?)"
            );
            if (!$stmt) {
                return 0;
            }
            $stmt->bind_param('s', $cutoff);
            $stmt->execute();
            $affected = (int)$stmt->affected_rows;
            $stmt->close();
            return $affected;
        } catch (\Throwable $e) {
            error_log('OnlineActivityService::cleanupStaleStatusesQuiet error: ' . $e->getMessage());
            return 0;
        }
    }

    public static function resetAllOnlineStatusesOnServerBoot(): int
    {
        try {
            $conn = Database::ensureConnection();
            $conn->query("UPDATE accounts SET online_status = 'offline' WHERE online_status != 'offline'");
            return (int)$conn->affected_rows;
        } catch (\Throwable $e) {
            error_log('OnlineActivityService::resetAllOnlineStatusesOnServerBoot error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Update account's online status
     * 
     * @param int $user_id
     * @param string $status - 'online', 'away', or 'offline'
     * @param int|null $last_activity_timestamp - Optional timestamp of last activity
     */
    public static function updateOnlineStatus($user_id, $status, $last_activity_timestamp = null) {
        try {
            $conn = Database::getConnection();
            
            // Validate status
            $valid_statuses = ['online', 'away', 'offline'];
            if (!in_array($status, $valid_statuses)) {
                Response::error('Invalid status. Must be online, away, or offline', 400);
                return;
            }

            // Get user's current account
            $stmt = $conn->prepare("SELECT current_account FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                Response::error('User not found', 404);
                return;
            }
            
            $user = $result->fetch_assoc();
            $account_id_hash = $user['current_account'];

            $current_time = gmdate('Y-m-d H:i:s');
            
            // If last_activity_timestamp is provided, convert it to MySQL datetime
            $last_activity = $current_time;
            if ($last_activity_timestamp) {
                $last_activity = gmdate('Y-m-d H:i:s', intval($last_activity_timestamp / 1000));
            }

            $stmt = $conn->prepare("UPDATE accounts SET online_status = ?, last_heartbeat = ?, last_activity = ? WHERE id_hash = ? AND user_id = ?");
            $stmt->bind_param("ssssi", $status, $current_time, $last_activity, $account_id_hash, $user_id);
            
            if ($stmt->execute()) {
                if (class_exists('HookManager')) {
                    HookManager::doAction('user.online_status.changed', [
                        'user_id'       => $user_id,
                        'account_hash'  => $account_id_hash,
                        'status'        => $status,
                        'last_activity' => $last_activity,
                    ]);
                }
                Response::success('Account online status updated successfully');
            } else {
                Response::error('Failed to update account online status', 500);
            }
        } catch (Exception $e) {
            error_log("OnlineActivityService::updateOnlineStatus - " . $e->getMessage());
            Response::error('Failed to update online status', 500);
        }
    }

    /**
     * Send heartbeat (update last_heartbeat timestamp for current account)
     * 
     * @param int $user_id
     * @param int|null $last_activity_timestamp
     */
    public static function sendHeartbeat($user_id, $last_activity_timestamp = null) {
        try {
            $conn = Database::getConnection();
            
            // Get user's current account
            $stmt = $conn->prepare("SELECT current_account FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                Response::error('User not found', 404);
                return;
            }
            
            $user = $result->fetch_assoc();
            $account_id_hash = $user['current_account'];
            
            $current_time = gmdate('Y-m-d H:i:s');
            
            // Get current account status
            $stmt = $conn->prepare("SELECT online_status, last_activity FROM accounts WHERE id_hash = ? AND user_id = ?");
            $stmt->bind_param("si", $account_id_hash, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                Response::error('Account not found', 404);
                return;
            }
            
            $account = $result->fetch_assoc();
            
            // Calculate time since last activity
            $last_activity = $current_time;
            if ($last_activity_timestamp) {
                $last_activity = gmdate('Y-m-d H:i:s', intval($last_activity_timestamp / 1000));
            }
            
            // Determine status based on activity (5 minutes = 300 seconds)
            $time_diff = strtotime($current_time) - strtotime($last_activity);
            $new_status = $time_diff > 300 ? 'away' : 'online';
            
            $stmt = $conn->prepare("UPDATE accounts SET online_status = ?, last_heartbeat = ?, last_activity = ? WHERE id_hash = ? AND user_id = ?");
            $stmt->bind_param("ssssi", $new_status, $current_time, $last_activity, $account_id_hash, $user_id);
            
            if ($stmt->execute()) {
                if ($new_status !== ($account['online_status'] ?? '') && class_exists('HookManager')) {
                    HookManager::doAction('user.online_status.changed', [
                        'user_id'       => $user_id,
                        'account_hash'  => $account_id_hash,
                        'status'        => $new_status,
                        'last_activity' => $last_activity,
                    ]);
                }
                Response::success('Heartbeat recorded');
            } else {
                Response::error('Failed to send heartbeat', 500);
            }
        } catch (Exception $e) {
            error_log("OnlineActivityService::sendHeartbeat - " . $e->getMessage());
            Response::error('Failed to send heartbeat', 500);
        }
    }

    /**
     * Get account's current online status
     * 
     * @param int $user_id
     */
    public static function getUserOnlineStatus($user_id) {
        try {
            $conn = Database::getConnection();
            
            // Get user's current account
            $stmt = $conn->prepare("SELECT current_account FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                Response::error('User not found', 404);
                return;
            }
            
            $user = $result->fetch_assoc();
            $account_id_hash = $user['current_account'];
            
            // Consider accounts offline if no heartbeat in last 2 minutes
            $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));
            
            $stmt = $conn->prepare("
                SELECT 
                    id_hash, 
                    type, 
                    online_status, 
                    last_activity, 
                    last_heartbeat,
                    CASE 
                        WHEN online_status IN ('online', 'away') 
                        AND last_heartbeat IS NOT NULL
                        AND last_heartbeat > ? 
                        THEN online_status
                        ELSE 'offline'
                    END as current_online_status
                FROM accounts 
                WHERE id_hash = ? AND user_id = ?
            ");
            $stmt->bind_param("ssi", $two_minutes_ago, $account_id_hash, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('Account not found', 404);
                return null;
            }

            $account = $result->fetch_assoc();
            
            Response::success([
                'account_id' => $account['id_hash'],
                'account_type' => $account['type'],
                'status' => $account['current_online_status'],
                'last_activity' => $account['last_activity'],
                'last_heartbeat' => $account['last_heartbeat']
            ]);
        } catch (Exception $e) {
            error_log("OnlineActivityService::getOnlineStatus - " . $e->getMessage());
            Response::error('Failed to get online status', 500);
        }
    }

    /**
     * Get account's current online status by account id_hash
     * 
     * @param string $account_id_hash
     */
    public static function getAccountOnlineStatus($account_id_hash) {
        try {
            $conn = Database::getConnection();
            
            // Consider accounts offline if no heartbeat in last 2 minutes
            $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));
            
            $stmt = $conn->prepare("
                SELECT 
                    id_hash, 
                    type, 
                    online_status, 
                    last_activity, 
                    last_heartbeat,
                    CASE 
                        WHEN online_status IN ('online', 'away') 
                        AND last_heartbeat IS NOT NULL
                        AND last_heartbeat > ? 
                        THEN online_status
                        ELSE 'offline'
                    END as current_online_status
                FROM accounts 
                WHERE id_hash = ?
            ");
            $stmt->bind_param("ss", $two_minutes_ago, $account_id_hash);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('Account not found', 404);
                return null;
            }

            $account = $result->fetch_assoc();
            
            Response::success([
                'account_id' => $account['id_hash'],
                'account_type' => $account['type'],
                'status' => $account['current_online_status'],
                'last_activity' => $account['last_activity'],
                'last_heartbeat' => $account['last_heartbeat']
            ]);
        } catch (Exception $e) {
            error_log("OnlineActivityService::getAccountOnlineStatus - " . $e->getMessage());
            Response::error('Failed to get account online status', 500);
        }
    }

    public static function getOnlineUsersCount() {
        try {
            $conn = Database::getConnection();

            // Consider accounts offline if no heartbeat within ONLINE_TTL_SECONDS (and exclude admins)
            $cutoff = self::getCutoffUtc(self::ONLINE_TTL_SECONDS);

            $stmt = $conn->prepare("
                SELECT COUNT(DISTINCT a.user_id) as count
                FROM accounts a
                INNER JOIN users u ON u.id = a.user_id
                WHERE u.role = 'user'
                  AND COALESCE(u.excluded_from_system, 0) = 0
                  AND a.online_status IN ('online', 'away')
                  AND a.last_heartbeat IS NOT NULL
                  AND a.last_heartbeat > ?
            ");
            $stmt->bind_param("s", $cutoff);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result->fetch_assoc();

            return (int)($row['count'] ?? 0);
        } catch (Exception $e) {
            error_log("OnlineActivityService::getOnlineUsersCount - " . $e->getMessage());
            return 0;
        }
    }

    public static function markOffline($user_id) {
        try {
            $conn = Database::getConnection();

            $stmt = $conn->prepare("SELECT current_account FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('User not found', 404);
                return;
            }

            $user = $result->fetch_assoc();
            $account_id_hash = $user['current_account'];

            $current_time = gmdate('Y-m-d H:i:s');
            $status = 'offline';

            // Mark ALL accounts for this user offline so no orphan rows remain online
            $stmt = $conn->prepare("UPDATE accounts SET online_status = ?, last_heartbeat = ? WHERE user_id = ?");
            $stmt->bind_param("ssi", $status, $current_time, $user_id);
            
            if ($stmt->execute()) {
                if (class_exists('HookManager')) {
                    HookManager::doAction('user.online_status.changed', [
                        'user_id'       => $user_id,
                        'account_hash'  => $account_id_hash,
                        'status'        => $status,
                        'last_activity' => $current_time,
                    ]);
                }
                Response::success('Account marked as offline');
            } else {
                Response::error('Failed to mark account as offline', 500);
            }
        } catch (Exception $e) {
            error_log("OnlineActivityService::markOffline - " . $e->getMessage());
            Response::error('Failed to mark account as offline', 500);
        }
    }

    /**
     * Cleanup stale online statuses (run via cron)
     * Marks accounts as offline if no heartbeat in last 5 minutes
     */
    public static function cleanupStaleStatuses() {
        try {
            $conn = Database::getConnection();
            
            // Mark as offline if no heartbeat in last 5 minutes
            $five_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-5 minutes'));
            
            $status = 'offline';
            $stmt = $conn->prepare("
                UPDATE accounts 
                SET online_status = ? 
                WHERE online_status != 'offline' 
                AND (last_heartbeat < ? OR last_heartbeat IS NULL)
            ");
            $stmt->bind_param("ss", $status, $five_minutes_ago);
            
            if ($stmt->execute()) {
                $affected_rows = $stmt->affected_rows;
                Response::success([
                    'cleaned_up' => $affected_rows,
                    'threshold_minutes' => 5
                ], "Cleaned up $affected_rows stale account statuses");
            } else {
                Response::error('Failed to cleanup stale statuses', 500);
            }
        } catch (Exception $e) {
            error_log("OnlineActivityService::cleanupStaleStatuses - " . $e->getMessage());
            Response::error('Failed to cleanup stale statuses', 500);
        }
    }
}