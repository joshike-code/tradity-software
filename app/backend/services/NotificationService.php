<?php

ini_set('display_errors', 0);
ini_set('log_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

class NotificationService
{
    /**
     * Send notification to user (email + in-app)
     * 
     * @param int $userId User ID
     * @param string $type Notification type: 'info', 'success', 'warning', 'alert'
     * @param string $title Notification title
     * @param string $message Notification message
     * @param bool $sendEmail Whether to send email notification
     * @param string|null $cta Call-to-action text
     * @param string|null $ctaLink Call-to-action link
     * @return array
     */
    public static function sendNotification(
        int $userId,
        string $type,
        string $title,
        string $message,
        bool $sendEmail = true,
        ?string $cta = null,
        ?string $ctaLink = null
    ): array {
        try {
            if (class_exists('HookManager')) {
                $notifPayload = HookManager::applyFilters('notification.before_send', [
                    'user_id'    => $userId,
                    'type'       => $type,
                    'title'      => $title,
                    'message'    => $message,
                    'send_email' => $sendEmail,
                    'cta'        => $cta,
                    'cta_link'   => $ctaLink,
                    'cancel'     => false,
                ]);
                if (is_array($notifPayload)) {
                    if (!empty($notifPayload['cancel'])) {
                        return ['success' => true, 'in_app' => false, 'email' => false, 'cancelled' => true];
                    }
                    $type = (string)($notifPayload['type'] ?? $type);
                    $title = (string)($notifPayload['title'] ?? $title);
                    $message = (string)($notifPayload['message'] ?? $message);
                    $sendEmail = (bool)($notifPayload['send_email'] ?? $sendEmail);
                    $cta = $notifPayload['cta'] ?? $cta;
                    $ctaLink = $notifPayload['cta_link'] ?? $ctaLink;
                }
            }

            // Save in-app notification to database
            $inAppResult = self::saveInAppNotification($userId, $type, $title, $message, $cta, $ctaLink);
            
            // Send email if requested
            $emailResult = true;
            if ($sendEmail) {
                $emailResult = self::sendEmailNotification($userId, $type, $title, $message, $cta, $ctaLink);
            }

            if (class_exists('HookManager')) {
                HookManager::doAction('notification.sent', [
                    'user_id'    => $userId,
                    'type'       => $type,
                    'title'      => $title,
                    'message'    => $message,
                    'send_email' => $sendEmail,
                    'cta'        => $cta,
                    'cta_link'   => $ctaLink,
                    'in_app'     => $inAppResult,
                    'email'      => $emailResult,
                ]);
            }

            try {
                require_once __DIR__ . '/TelegramService.php';
                TelegramService::notifyFromNotificationService($userId, $type, $title, $message);
            } catch (\Throwable $e) {
                error_log("NotificationService::sendNotification Telegram hook error: " . $e->getMessage());
            }
            
            return [
                'success' => $inAppResult && $emailResult,
                'in_app' => $inAppResult,
                'email' => $emailResult
            ];
            
        } catch (Exception $e) {
            error_log("NotificationService::sendNotification - " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Queue email notification for asynchronous sending (non-blocking)
     * Emails are saved to queue and processed by cron job (cron/process_email_queue.php)
     * No manual commands needed - just set up cPanel cron job once
     */
    private static function queueEmailNotification(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?string $cta,
        ?string $ctaLink
    ): void {
        try {
            // Prepare data for cron processing
            $data = json_encode([
                'userId' => $userId,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'cta' => $cta,
                'ctaLink' => $ctaLink
            ]);
            
            // Save to queue file - cron will process it automatically
            $queueDir = __DIR__ . '/../queue/';
            
            if (!is_dir($queueDir)) {
                mkdir($queueDir, 0755, true);
            }
            
            $queueFile = $queueDir . 'email_queue_' . time() . '_' . uniqid() . '.json';
            file_put_contents($queueFile, $data);
            
            // That's it! The cron job will pick it up and send the emails
            
        } catch (Exception $e) {
            error_log("NotificationService::queueEmailNotification - " . $e->getMessage());
            // Don't throw - email failure shouldn't break the main process
        }
    }
    
    private const ALLOWED_TYPES = ['info', 'success', 'warning', 'alert', 'admin_message'];
    private const ALLOWED_FILTERS = ['all', 'unread', 'snoozed', 'archived'];

    private static function normalizeType(string $type): string
    {
        $normalized = strtolower(trim($type));
        return in_array($normalized, self::ALLOWED_TYPES, true) ? $normalized : 'info';
    }

    private static function formatRow(array $row): array
    {
        $nowTs = isset($row['db_now_ts']) ? (int)$row['db_now_ts'] : time();
        $createdAtTs = isset($row['created_at_ts']) && $row['created_at_ts'] !== null
            ? (int)$row['created_at_ts']
            : (!empty($row['created_at']) ? (int)strtotime((string)$row['created_at']) : $nowTs);
        $snoozedUntilTs = isset($row['snoozed_until_ts']) && $row['snoozed_until_ts'] !== null
            ? (int)$row['snoozed_until_ts']
            : (!empty($row['snoozed_until']) ? (int)strtotime((string)$row['snoozed_until']) : null);
        $isSnoozed = ($snoozedUntilTs !== null && $snoozedUntilTs > $nowTs);

        $metadata = null;
        if (isset($row['metadata']) && is_string($row['metadata']) && $row['metadata'] !== '') {
            $decoded = json_decode($row['metadata'], true);
            $metadata = (json_last_error() === JSON_ERROR_NONE) ? $decoded : null;
        } elseif (isset($row['metadata']) && is_array($row['metadata'])) {
            $metadata = $row['metadata'];
        }

        return [
            'id'               => (int)$row['id'],
            'type'             => (string)($row['type'] ?? 'info'),
            'title'            => (string)($row['title'] ?? ''),
            'msg'              => (string)($row['message'] ?? $row['msg'] ?? ''),
            'cta'              => $row['cta'] ?? null,
            'cta_link'         => $row['cta_link'] ?? null,
            'is_read'          => (bool)($row['is_read'] ?? false),
            'is_archived'      => (bool)($row['is_archived'] ?? false),
            'read_at'          => $row['read_at'] ?? null,
            'archived_at'      => $row['archived_at'] ?? null,
            'snoozed_until'    => $row['snoozed_until'] ?? null,
            'snoozed_until_ts' => $snoozedUntilTs,
            'is_snoozed'       => $isSnoozed,
            'metadata'         => $metadata,
            'created_at'       => $row['created_at'] ?? date('Y-m-d H:i:s', $createdAtTs),
            'created_at_ts'    => $createdAtTs,
        ];
    }

    /**
     * Clear expired snoozes for user so notifications automatically resurface
     */
    public static function unsnoozeExpired(int $userId): void
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET snoozed_until = NULL
                WHERE user_id = ? AND snoozed_until IS NOT NULL AND snoozed_until <= NOW()
            ");
            if ($stmt) {
                $stmt->bind_param("i", $userId);
                $stmt->execute();
            }
        } catch (Exception $e) {
            error_log("NotificationService::unsnoozeExpired - " . $e->getMessage());
        }
    }

    /**
     * Save in-app notification to database and push real-time WS event
     */
    public static function saveInAppNotification(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?string $cta,
        ?string $ctaLink,
        ?array $metadata = null
    ): bool {
        try {
            $conn = Database::getConnection();
            $safeType = self::normalizeType($type);
            $metadataJson = $metadata !== null ? json_encode($metadata) : null;

            $stmt = $conn->prepare("
                INSERT INTO notifications (user_id, type, title, message, cta, cta_link, is_read, is_archived, metadata, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, NOW())
            ");

            $stmt->bind_param("issssss", $userId, $safeType, $title, $message, $cta, $ctaLink, $metadataJson);
            $ok = $stmt->execute();

            if ($ok) {
                $insertId = (int)$conn->insert_id;
                $nowTs = time();
                $payload = [
                    'id'               => $insertId,
                    'type'             => $safeType,
                    'title'            => $title,
                    'msg'              => $message,
                    'cta'              => $cta,
                    'cta_link'         => $ctaLink,
                    'is_read'          => false,
                    'is_archived'      => false,
                    'read_at'          => null,
                    'archived_at'      => null,
                    'snoozed_until'    => null,
                    'snoozed_until_ts' => null,
                    'is_snoozed'       => false,
                    'metadata'         => $metadata,
                    'created_at'       => date('Y-m-d H:i:s', $nowTs),
                    'created_at_ts'    => $nowTs,
                ];
                $unreadCount = self::getUnreadCount($userId);
                WebSocketNotificationQueue::queueInAppNotification($userId, $payload, $unreadCount);
            }

            return $ok;

        } catch (Exception $e) {
            error_log("NotificationService::saveInAppNotification - " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Send email notification (queues for background processing - NON-BLOCKING)
     */
    private static function sendEmailNotification(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?string $cta,
        ?string $ctaLink
    ): bool {
        // Queue the email for background processing (instant return, no blocking)
        self::queueEmailNotification($userId, $type, $title, $message, $cta, $ctaLink);
        
        // Return true immediately - actual email sending happens in background via cron
        return true;
    }

    /**
     * Get bucket counts for inbox filters
     */
    public static function getCounts(int $userId): array
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                SELECT
                    COALESCE(SUM(CASE WHEN is_archived = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW()) THEN 1 ELSE 0 END), 0) AS all_cnt,
                    COALESCE(SUM(CASE WHEN is_archived = 0 AND is_read = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW()) THEN 1 ELSE 0 END), 0) AS unread_cnt,
                    COALESCE(SUM(CASE WHEN is_archived = 0 AND snoozed_until IS NOT NULL AND snoozed_until > NOW() THEN 1 ELSE 0 END), 0) AS snoozed_cnt,
                    COALESCE(SUM(CASE WHEN is_archived = 1 THEN 1 ELSE 0 END), 0) AS archived_cnt
                FROM notifications
                WHERE user_id = ?
            ");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();

            return [
                'all'      => (int)($row['all_cnt'] ?? 0),
                'unread'   => (int)($row['unread_cnt'] ?? 0),
                'snoozed'  => (int)($row['snoozed_cnt'] ?? 0),
                'archived' => (int)($row['archived_cnt'] ?? 0),
            ];
        } catch (Exception $e) {
            error_log("NotificationService::getCounts - " . $e->getMessage());
            return ['all' => 0, 'unread' => 0, 'snoozed' => 0, 'archived' => 0];
        }
    }

    /**
     * Get paginated inbox notifications for v2 UI
     */
    public static function getInboxNotifications(int $userId, string $filter = 'all', int $limit = 30, int $offset = 0): array
    {
        $safeFilter = in_array($filter, self::ALLOWED_FILTERS, true) ? $filter : 'all';
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);

        self::unsnoozeExpired($userId);

        try {
            $conn = Database::getConnection();

            switch ($safeFilter) {
                case 'unread':
                    $whereClause = "WHERE user_id = ? AND is_archived = 0 AND is_read = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW())";
                    $orderBy = "created_at DESC, id DESC";
                    break;
                case 'snoozed':
                    $whereClause = "WHERE user_id = ? AND is_archived = 0 AND snoozed_until IS NOT NULL AND snoozed_until > NOW()";
                    $orderBy = "snoozed_until ASC, created_at DESC";
                    break;
                case 'archived':
                    $whereClause = "WHERE user_id = ? AND is_archived = 1";
                    $orderBy = "COALESCE(archived_at, created_at) DESC, id DESC";
                    break;
                case 'all':
                default:
                    $whereClause = "WHERE user_id = ? AND is_archived = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW())";
                    $orderBy = "created_at DESC, id DESC";
                    break;
            }

            $fetchLimit = $safeLimit + 1;
            $stmt = $conn->prepare("
                SELECT
                    id, type, title, message, cta, cta_link, is_read, is_archived,
                    read_at, archived_at, snoozed_until, metadata, created_at,
                    UNIX_TIMESTAMP(created_at) AS created_at_ts,
                    UNIX_TIMESTAMP(snoozed_until) AS snoozed_until_ts,
                    UNIX_TIMESTAMP(NOW()) AS db_now_ts
                FROM notifications
                $whereClause
                ORDER BY $orderBy
                LIMIT ? OFFSET ?
            ");

            $stmt->bind_param("iii", $userId, $fetchLimit, $safeOffset);
            $stmt->execute();
            $result = $stmt->get_result();

            $rows = [];
            while ($row = $result->fetch_assoc()) {
                $rows[] = self::formatRow($row);
            }

            $hasMore = count($rows) > $safeLimit;
            if ($hasMore) {
                $rows = array_slice($rows, 0, $safeLimit);
            }

            $counts = self::getCounts($userId);

            return [
                'notifications' => $rows,
                'unread_count'  => $counts['unread'],
                'counts'        => $counts,
                'has_more'      => $hasMore,
                'filter'        => $safeFilter,
            ];
        } catch (Exception $e) {
            error_log("NotificationService::getInboxNotifications - " . $e->getMessage());
            return [
                'notifications' => [],
                'unread_count'  => 0,
                'counts'        => ['all' => 0, 'unread' => 0, 'snoozed' => 0, 'archived' => 0],
                'has_more'      => false,
                'filter'        => $safeFilter,
            ];
        }
    }
    
    /**
     * Get user notifications (v1 backward-compatible list)
     */
    public static function getUserNotifications(int $userId, bool $unreadOnly = true, int $limit = 50): array
    {
        try {
            $conn = Database::getConnection();
            
            $whereClause = $unreadOnly 
                ? "WHERE user_id = ? AND is_read = 0 AND is_archived = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW())" 
                : "WHERE user_id = ? AND is_archived = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW())";
            
            $stmt = $conn->prepare("
                SELECT id, type, title, message, cta, cta_link, is_read, is_archived, read_at, archived_at, snoozed_until, metadata, created_at,
                       UNIX_TIMESTAMP(created_at) AS created_at_ts,
                       UNIX_TIMESTAMP(snoozed_until) AS snoozed_until_ts,
                       UNIX_TIMESTAMP(NOW()) AS db_now_ts
                FROM notifications
                $whereClause
                ORDER BY created_at DESC, id DESC
                LIMIT ?
            ");
            
            $stmt->bind_param("ii", $userId, $limit);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $notifications = [];
            while ($row = $result->fetch_assoc()) {
                $notifications[] = self::formatRow($row);
            }
            
            return $notifications;
            
        } catch (Exception $e) {
            error_log("NotificationService::getUserNotifications - " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * Mark notification as read
     */
    public static function markAsRead(array $input, int $userId): bool
    {
        try {
            $notificationId = (int)$input['notification_id'];
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_read = 1, read_at = NOW()
                WHERE id = ? AND user_id = ?
            ");
            
            $stmt->bind_param("ii", $notificationId, $userId);
            return $stmt->execute();
            
        } catch (Exception $e) {
            error_log("NotificationService::markAsRead - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Mark notification as unread
     */
    public static function markAsUnread(int $notificationId, int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_read = 0, read_at = NULL
                WHERE id = ? AND user_id = ?
            ");
            $stmt->bind_param("ii", $notificationId, $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::markAsUnread - " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Mark all notifications as read
     */
    public static function markAllAsRead(int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_read = 1, read_at = NOW()
                WHERE user_id = ? AND is_read = 0 AND is_archived = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW())
            ");
            
            $stmt->bind_param("i", $userId);
            return $stmt->execute();
            
        } catch (Exception $e) {
            error_log("NotificationService::markAllAsRead - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Archive single notification
     */
    public static function archiveOne(int $notificationId, int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_archived = 1, archived_at = NOW(), snoozed_until = NULL
                WHERE id = ? AND user_id = ?
            ");
            $stmt->bind_param("ii", $notificationId, $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::archiveOne - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Unarchive single notification
     */
    public static function unarchiveOne(int $notificationId, int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_archived = 0, archived_at = NULL
                WHERE id = ? AND user_id = ?
            ");
            $stmt->bind_param("ii", $notificationId, $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::unarchiveOne - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Archive all active notifications for user
     */
    public static function archiveAll(int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_archived = 1, archived_at = NOW(), snoozed_until = NULL
                WHERE user_id = ? AND is_archived = 0
            ");
            $stmt->bind_param("i", $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::archiveAll - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Archive all read notifications for user
     */
    public static function archiveRead(int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_archived = 1, archived_at = NOW(), snoozed_until = NULL
                WHERE user_id = ? AND is_archived = 0 AND is_read = 1 AND (snoozed_until IS NULL OR snoozed_until <= NOW())
            ");
            $stmt->bind_param("i", $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::archiveRead - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Snooze a notification until a future ISO timestamp
     */
    public static function snoozeOne(int $notificationId, int $userId, string $snoozedUntil): bool
    {
        try {
            $dt = new \DateTimeImmutable($snoozedUntil);
            $secondsAhead = $dt->getTimestamp() - time();
            if ($secondsAhead <= 0 || $secondsAhead > 31536000) {
                return false;
            }

            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET snoozed_until = DATE_ADD(NOW(), INTERVAL ? SECOND), is_archived = 0, archived_at = NULL
                WHERE id = ? AND user_id = ?
            ");
            $stmt->bind_param("iii", $secondsAhead, $notificationId, $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::snoozeOne - " . $e->getMessage());
            return false;
        }
    }

    /**
     * Unsnooze a single notification
     */
    public static function unsnoozeOne(int $notificationId, int $userId): bool
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                UPDATE notifications
                SET snoozed_until = NULL
                WHERE id = ? AND user_id = ?
            ");
            $stmt->bind_param("ii", $notificationId, $userId);
            return $stmt->execute();
        } catch (Exception $e) {
            error_log("NotificationService::unsnoozeOne - " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Get unread notification count
     */
    public static function getUnreadCount(int $userId): int
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                SELECT COUNT(*) as count
                FROM notifications
                WHERE user_id = ? AND is_read = 0 AND is_archived = 0 AND (snoozed_until IS NULL OR snoozed_until <= NOW())
            ");
            
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result->fetch_assoc();
            
            return (int)$row['count'];
            
        } catch (Exception $e) {
            error_log("NotificationService::getUnreadCount - " . $e->getMessage());
            return 0;
        }
    }
    
    // ==================== PRESET NOTIFICATION METHODS ====================
    // NOTE: All methods below are safe to call without try-catch
    // They delegate to sendNotification() which handles all errors gracefully
    
    /**
     * Send welcome notification on registration
     */
    public static function sendWelcomeNotification(int $userId): void
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $platformName = $keys['platform']['name'];
        
        $title = "Welcome to $platformName!";
        $message = "Start your trading journey with confidence. Fund your account, practice with our demo mode, and explore the markets. Our platform offers real-time charts, advanced tools, and 24/7 support to help you succeed.";
        
        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Get Started',
            'trade'
        );
    }
    
    /**
     * Send deposit pending notification
     */
    public static function sendDepositPendingNotification(int $userId, float $amount, string $method): void
    {
        $title = "Deposit Request Received";
        $message = "Your deposit of $" . number_format($amount, 2) . " via $method has been received and is pending approval. We'll notify you once it's processed.";
        
        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            true,
            'View Transactions',
            'transaction-history'
        );
    }
    
    /**
     * Send deposit approved notification
     */
    public static function sendDepositApprovedNotification(int $userId, float $amount, string $method): void
    {
        $title = "Deposit Approved!";
        $message = "Great news! Your deposit of $" . number_format($amount, 2) . " via $method has been approved and added to your account. You can start trading now!";
        
        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Start Trading',
            'trade'
        );
    }
    
    /**
     * Send deposit rejected notification
     */
    public static function sendDepositRejectedNotification(int $userId, float $amount, string $reason = ''): void
    {
        $title = "Deposit Failed";
        $message = "Your deposit of $" . number_format($amount, 2) . " could not be completed.";
        if (!empty($reason)) {
            $message .= " Reason: $reason";
        }
        $message .= " Please contact support if you have questions.";
        
        self::sendNotification(
            $userId,
            'alert',
            $title,
            $message,
            true,
            'View Transactions',
            'transaction-history'
        );
    }
    
    /**
     * Send withdrawal pending notification
     */
    public static function sendWithdrawalPendingNotification(int $userId, float $amount, string $method): void
    {
        $title = "Withdrawal Request Received";
        $message = "Your withdrawal request of $" . number_format($amount, 2) . " via $method is being processed. You'll receive the funds once approved.";
        
        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            true,
            'View Transactions',
            'transaction-history'
        );
    }
    
    /**
     * Send withdrawal approved notification
     */
    public static function sendWithdrawalApprovedNotification(int $userId, float $amount, string $method): void
    {
        $title = "Withdrawal Approved!";
        $message = "Your withdrawal of $" . number_format($amount, 2) . " via $method has been approved and processed. Funds should arrive shortly.";
        
        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'View Transactions',
            'transaction-history'
        );
    }
    
    /**
     * Send withdrawal rejected notification
     */
    public static function sendWithdrawalRejectedNotification(int $userId, float $amount, string $reason = ''): void
    {
        $title = "Withdrawal Not Approved";
        $message = "Your withdrawal request of $" . number_format($amount, 2) . " could not be approved.";
        if (!empty($reason)) {
            $message .= " Reason: $reason";
        }
        $message .= " The amount has been returned to your account.";
        
        self::sendNotification(
            $userId,
            'alert',
            $title,
            $message,
            true,
            'View Transactions',
            'transaction-history'
        );
    }
    
    /**
     * Send user account suspended notification
     */
    public static function sendUserAccountSuspendedNotification(int $userId, string $reason = ''): void
    {
        $title = "Account Suspended";
        $message = "Your account has been temporarily suspended.";
        if (!empty($reason)) {
            $message .= " Reason: $reason";
        }
        $message .= " Please contact support for assistance.";
        
        self::sendNotification(
            $userId,
            'alert',
            $title,
            $message,
            true,
            'Contact Support',
            'support'
        );
    }

    /**
     * Send trade account suspended notification
     */
    public static function sendTradeAccountSuspendedNotification(int $userId, string $type, string $id_hash, string $reason = ''): void
    {
        $title = "Trade Account Suspended";
        $message = "Your $type trade account ($id_hash) has been temporarily suspended.";
        if (!empty($reason)) {
            $message .= " Reason: $reason";
        }
        $message .= " Please contact support for assistance.";
        
        self::sendNotification(
            $userId,
            'alert',
            $title,
            $message,
            true,
            'Contact Support',
            'support'
        );
    }
    
    /**
     * Send user account reactivated notification
     */
    public static function sendUserAccountReactivatedNotification(int $userId): void
    {
        $title = "Account Reactivated";
        $message = "Good news! Your account has been reactivated. You can now have full access to your account.";
        
        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Go to Dashboard',
            'traderhub'
        );
    }

    /**
     * Send trade account reactivated notification
     */
    public static function sendTradeAccountReactivatedNotification(int $userId, string $type, string $id_hash,): void
    {
        $title = "Account Reactivated";
        $message = "Good news! Your $type trade account ($id_hash) has been reactivated. You can now access all trading features again.";
        
        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            "Start Trading",
            'trade'
        );
    }

    /**
     * Send bot trade start notification
     */
    public static function sendBotTradeStartNotification(int $userId, float $amount): void
    {
        $title = "Bot Trade Started";
        $message = "Your bot trade of $" . number_format($amount, 2) . " stake is now live and active. You can monitor its performance in your trading dashboard and quit at any time.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Bot Trades',
            'bot-trading'
        );
    }

    /**
     * Send bot trade end notification
     */
    public static function sendBotTradeEndNotification(int $userId, float $amount): void
    {
        $title = "Bot Trade Ended";
        $message = "Your bot trade has ended with a total profit of $" . number_format($amount, 2) . ". You can view the results in your trading dashboard.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Bot Trades',
            'bot-trading'
        );
    }
    
    /**
     * Send large trade notification (risk management)
     */
    public static function sendLargeTradeNotification(int $userId, float $amount, string $pair): void
    {
        $title = "Large Trade Opened";
        $message = "You've opened a large position of $" . number_format($amount, 2) . " on $pair. Please monitor your margin levels closely.";
        
        self::sendNotification(
            $userId,
            'warning',
            $title,
            $message,
            false, // Don't send email for this
            'View Trade',
            'trade'
        );
    }
    
    /**
     * Send margin call notification
     */
    public static function sendMarginCallNotification(int $userId, float $marginLevel): void
    {
        $title = "Margin Call Warning";
        $message = "Your margin level is at " . number_format($marginLevel, 2) . "%. Please deposit funds or close positions to avoid liquidation.";
        
        self::sendNotification(
            $userId,
            'alert',
            $title,
            $message,
            true,
            'Manage Positions',
            'trade'
        );
    }
    
    /**
     * Send basic KYC completed notification
     */
    public static function sendBasicKycCompletedNotification(int $userId): void
    {
        $title = "Profile Setup Complete!";
        $message = "Your basic KYC setup is complete. Visit your profile anytime to manage or complete full identity and address verification.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'View Profile',
            'profile'
        );
    }

    /**
     * Send reverification required notification (POI or POA) via queued email + in-app
     */
    public static function sendReverificationRequiredNotification(int $userId, string $docType, string $reason = ''): void
    {
        $label = ($docType === 'poi') ? 'Proof of Identity' : 'Proof of Address';
        $ctaLink = ($docType === 'poi') ? 'proof-of-identity' : 'proof-of-address';

        $title = "Action Required: {$label} Reverification";
        $message = "We need you to reverify your {$label}.";
        if (!empty($reason)) {
            $message .= " Reason: {$reason}";
        }
        $message .= " Please log in and resubmit your verification details.";

        self::sendNotification(
            $userId,
            'warning',
            $title,
            $message,
            true,
            'Reverify Now',
            $ctaLink
        );
    }

    /**
     * Send verification approved notification (POI or POA) via queued email + in-app
     */
    public static function sendVerificationApprovedNotification(int $userId, string $docType): void
    {
        $label = ($docType === 'poi') ? 'Proof of Identity' : 'Proof of Address';

        $title = "{$label} Verified";
        $message = "Great news! Your {$label} has been verified successfully.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'View Profile',
            'profile'
        );
    }

    /**
     * Send tax information requested notification via queued email + in-app
     */
    public static function sendTaxInfoRequestedNotification(int $userId): void
    {
        $title = "Action Required: Tax Information Requested";
        $message = "Our compliance team requires you to submit your tax information. Please visit your profile to complete your tax details.";

        self::sendNotification(
            $userId,
            'warning',
            $title,
            $message,
            true,
            'Complete Tax Info',
            'tax-info'
        );
    }
    
    /**
     * Send password changed notification
     */
    public static function sendPasswordChangedNotification(int $userId, bool $sendEmail = true): void
    {
        $title = "Password Changed";
        $message = "Your password was recently changed. If you didn't make this change, please contact support immediately.";
        
        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            $sendEmail,
            'View Security',
            'change-password'
        );
    }

    /**
     * Send email address changed notification
     */
    public static function sendEmailChangedNotification(int $userId, string $newEmail, bool $sendEmail = false): void
    {
        $title = "Email Address Updated";
        $message = "Your account email address was updated to {$newEmail}. If you didn't make this change, please contact support immediately.";

        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            $sendEmail,
            'Security Settings',
            'profile'
        );
    }

    /**
     * Send completed internal transfer notification (Wallet <-> CFDs / Options)
     */
    public static function sendTransferNotification(
        int $userId,
        string $fromLabel,
        string $toLabel,
        float $amount,
        string $ref,
        string $ctaText = 'View Portfolio',
        string $ctaLink = 'portfolio'
    ): void {
        $isFromWallet = stripos($fromLabel, 'wallet') !== false;
        $title = $isFromWallet
            ? "Transfer to {$toLabel} Completed"
            : "Transfer from {$fromLabel} Completed";
        $message = "You transferred $" . number_format($amount, 2) . " from {$fromLabel} to {$toLabel} (Ref: {$ref}).";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            $ctaText,
            $ctaLink
        );
    }

    /**
     * Send new plan activation notification
     */
    public static function sendPlanActivatedNotification(
        int $userId,
        string $planName,
        string $planSlug,
        float $amount,
        int $durationDays,
        string $expiresAt
    ): void {
        $expiryFormatted = date('M j, Y', strtotime($expiresAt));
        $dayWord = ($durationDays === 1) ? 'day' : 'days';
        $title = "{$planName} Plan Activated";
        $message = "Your {$planName} plan is now active with $" . number_format($amount, 2) . " funded for {$durationDays} {$dayWord} (expires {$expiryFormatted}). You can start your automation bot anytime.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Manage Plan',
            "{$planSlug}-plan"
        );
    }

    /**
     * Send plan top-up notification
     */
    public static function sendPlanTopUpNotification(
        int $userId,
        string $planName,
        string $planSlug,
        float $amount,
        float $newBalance,
        string $ref
    ): void {
        $title = "{$planName} Plan Top-Up Completed";
        $message = "You transferred $" . number_format($amount, 2) . " from your Central Wallet to top up your {$planName} plan. New plan balance: $" . number_format($newBalance, 2) . " (Ref: {$ref}).";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            'View Plan',
            "{$planSlug}-plan"
        );
    }

    /**
     * Send expired plan funds withdrawn back to wallet notification
     */
    public static function sendPlanWithdrawnNotification(
        int $userId,
        string $planName,
        float $amount,
        string $ref
    ): void {
        $title = "{$planName} Plan Funds Transferred";
        $message = "$" . number_format($amount, 2) . " from your expired {$planName} plan has been transferred to your Central Wallet (Ref: {$ref}).";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            'View Portfolio',
            'portfolio'
        );
    }

    /**
     * Send plan expired notification
     */
    public static function sendPlanExpiredNotification(
        int $userId,
        string $planName,
        string $planSlug,
        float $remainingBalance
    ): void {
        $title = "{$planName} Plan Expired";
        if ($remainingBalance > 0) {
            $message = "Your {$planName} plan has completed its duration. Transfer your remaining balance ($" . number_format($remainingBalance, 2) . ") back to your Central Wallet.";
            $cta = 'Transfer Funds';
            $ctaLink = 'transfer';
        } else {
            $message = "Your {$planName} plan duration has ended.";
            $cta = 'View Plans';
            $ctaLink = 'home';
        }

        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            true,
            $cta,
            $ctaLink
        );
    }

    /**
     * Send automation bot started notification
     */
    public static function sendAutomationStartedNotification(
        int $userId,
        string $planName,
        string $marketName,
        float $maxStake
    ): void {
        $title = "{$planName} Bot Started";
        $message = "Your {$planName} automation bot is now running on {$marketName} with a max stake of $" . number_format($maxStake, 2) . ".";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            'Manage Bot',
            'automate'
        );
    }

    /**
     * Send automation bot resumed notification
     */
    public static function sendAutomationResumedNotification(
        int $userId,
        string $planName,
        string $marketName
    ): void {
        $title = "{$planName} Bot Resumed";
        $message = "Your {$planName} automation bot has resumed running on {$marketName}.";

        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            false,
            'Manage Bot',
            'automate'
        );
    }

    /**
     * Send automation bot paused notification
     */
    public static function sendAutomationPausedNotification(
        int $userId,
        string $planName,
        string $marketName,
        ?string $reason = null
    ): void {
        if (!empty($reason)) {
            $title = "{$planName} Bot Paused — Action Required";
            $message = "Your {$planName} automation bot on {$marketName} was paused: {$reason}";
            $cta = 'Verify Account';
            $ctaLink = 'profile';
        } else {
            $title = "{$planName} Bot Paused";
            $message = "Your {$planName} automation bot on {$marketName} has been paused. Resume anytime to continue.";
            $cta = 'Resume Bot';
            $ctaLink = 'automate';
        }

        self::sendNotification(
            $userId,
            'warning',
            $title,
            $message,
            false,
            $cta,
            $ctaLink
        );
    }

    /**
     * Send automation bot stopped notification
     */
    public static function sendAutomationStoppedNotification(
        int $userId,
        string $planName,
        string $marketName,
        float $realizedProfit = 0.0
    ): void {
        $title = "{$planName} Bot Stopped";
        $message = "Your {$planName} automation bot on {$marketName} has been stopped.";
        if (abs($realizedProfit) >= 0.01) {
            $pnlPrefix = ($realizedProfit >= 0) ? '+$' : '-$';
            $message .= " Session P/L: {$pnlPrefix}" . number_format(abs($realizedProfit), 2) . ".";
        }

        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            false,
            'View Automation',
            'automate'
        );
    }

    /**
     * Send passkey added notification
     */
    public static function sendPasskeyAddedNotification(int $userId, string $deviceName): void
    {
        $cleanDevice = trim($deviceName) ?: 'Passkey';
        $title = "Passkey Added";
        $message = "A new passkey ({$cleanDevice}) was added to your account for faster, passwordless sign-in.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            true,
            'Manage Passkeys',
            'passkeys'
        );
    }

    /**
     * Send passkey removed notification
     */
    public static function sendPasskeyRemovedNotification(int $userId, string $deviceName): void
    {
        $cleanDevice = trim($deviceName) ?: 'Passkey';
        $title = "Passkey Removed";
        $message = "Passkey ({$cleanDevice}) was removed from your account. If you didn't authorize this, secure your account immediately.";

        self::sendNotification(
            $userId,
            'warning',
            $title,
            $message,
            true,
            'Manage Passkeys',
            'passkeys'
        );
    }

    /**
     * Send KYC document submission notification (POI or POA)
     */
    public static function sendVerificationSubmittedNotification(int $userId, string $docType): void
    {
        $label = ($docType === 'poi') ? 'Proof of Identity' : 'Proof of Address';
        $title = "{$label} Submitted";
        $message = "We've received your {$label} submission. Our team will review it and notify you once verified.";

        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            false,
            'View Profile',
            'profile'
        );
    }

    /**
     * Send tax information updated notification
     */
    public static function sendTaxInfoSubmittedNotification(int $userId): void
    {
        $title = "Tax Information Updated";
        $message = "Your tax information has been saved successfully.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            'View Profile',
            'profile'
        );
    }

    /**
     * Send financial assessment completed/updated notification
     */
    public static function sendFinancialAssessmentCompletedNotification(int $userId, bool $isUpdate = false): void
    {
        $title = $isUpdate ? "Financial Assessment Updated" : "Financial Assessment Completed";
        $message = $isUpdate ? "Your financial assessment details have been updated." : "Your financial assessment is complete.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            'View Profile',
            'profile'
        );
    }

    /**
     * Send phone number updated notification
     */
    public static function sendPhoneUpdatedNotification(int $userId): void
    {
        $title = "Phone Number Updated";
        $message = "Your account phone number has been updated.";

        self::sendNotification(
            $userId,
            'info',
            $title,
            $message,
            false,
            'Phone Settings',
            'phone-number'
        );
    }

    /**
     * Send referral bonus converted to wallet notification
     */
    public static function sendReferralConvertedNotification(int $userId, float $amount): void
    {
        $title = "Referral Bonus Credited";
        $message = "Your referral bonus of $" . number_format($amount, 2) . " has been transferred to your Central Wallet.";

        self::sendNotification(
            $userId,
            'success',
            $title,
            $message,
            false,
            'View Portfolio',
            'portfolio'
        );
    }
    
    /**
     * Send new login notification
     */
    public static function sendNewLoginNotification(int $userId, string $ipAddress, string $device): void
    {
        $title = "New Login Detected";
        $message = "A new login was detected from $device at IP: $ipAddress. If this wasn't you, please secure your account immediately.";
        
        self::sendNotification(
            $userId,
            'warning',
            $title,
            $message,
            true,
            'View Activity',
            'login-history'
        );
    }
}
