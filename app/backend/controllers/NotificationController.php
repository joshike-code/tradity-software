<?php

use Core\SanitizationService;

require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class NotificationController {

    private static function validateNotificationId(): array {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize(is_array($rawInput) ? $rawInput : []);

        $rules = [
            'notification_id' => 'required|integer',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }
        return $input;
    }

    private static function respondWithCounts(int $user_id, string $message): void {
        $counts = NotificationService::getCounts($user_id);
        Response::success([
            'message'      => $message,
            'unread_count' => $counts['unread'],
            'counts'       => $counts,
        ]);
    }

    public static function getNotifications($user_id) {
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;

        if (isset($_GET['filter'])) {
            $filter = (string)$_GET['filter'];
            $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
            $data = NotificationService::getInboxNotifications($user_id, $filter, $limit, $offset);
            Response::success($data);
        }

        $unreadOnly = isset($_GET['unread_only']) ? filter_var($_GET['unread_only'], FILTER_VALIDATE_BOOLEAN) : true;
        $notifications = NotificationService::getUserNotifications($user_id, $unreadOnly, $limit);
        Response::success($notifications);
    }

    public static function getUnreadCount($user_id) {
        NotificationService::unsnoozeExpired($user_id);
        $counts = NotificationService::getCounts($user_id);
        Response::success([
            'count'  => $counts['unread'],
            'counts' => $counts,
        ]);
    }

    public static function markAsRead($user_id) {
        $input = self::validateNotificationId();
        $result = NotificationService::markAsRead($input, $user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'Notification marked as read');
        } else {
            Response::error('Failed to mark notification as read', 500);
        }
    }

    public static function markAsUnread($user_id) {
        $input = self::validateNotificationId();
        $result = NotificationService::markAsUnread((int)$input['notification_id'], $user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'Notification marked as unread');
        } else {
            Response::error('Failed to mark notification as unread', 500);
        }
    }

    public static function markAllAsRead($user_id) {
        $result = NotificationService::markAllAsRead($user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'All notifications marked as read');
        } else {
            Response::error('Failed to mark notifications as read', 500);
        }
    }

    public static function archiveOne($user_id) {
        $input = self::validateNotificationId();
        $result = NotificationService::archiveOne((int)$input['notification_id'], $user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'Notification archived');
        } else {
            Response::error('Failed to archive notification', 500);
        }
    }

    public static function unarchiveOne($user_id) {
        $input = self::validateNotificationId();
        $result = NotificationService::unarchiveOne((int)$input['notification_id'], $user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'Notification unarchived');
        } else {
            Response::error('Failed to unarchive notification', 500);
        }
    }

    public static function archiveAll($user_id) {
        $result = NotificationService::archiveAll($user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'All notifications archived');
        } else {
            Response::error('Failed to archive notifications', 500);
        }
    }

    public static function archiveRead($user_id) {
        $result = NotificationService::archiveRead($user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'Read notifications archived');
        } else {
            Response::error('Failed to archive read notifications', 500);
        }
    }

    public static function snoozeOne($user_id) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize(is_array($rawInput) ? $rawInput : []);

        $rules = [
            'notification_id' => 'required|integer',
            'snoozed_until'   => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $result = NotificationService::snoozeOne(
            (int)$input['notification_id'],
            $user_id,
            (string)$input['snoozed_until']
        );

        if ($result) {
            self::respondWithCounts($user_id, 'Notification snoozed');
        } else {
            Response::error('Invalid snooze duration or failed to snooze notification', 400);
        }
    }

    public static function unsnoozeOne($user_id) {
        $input = self::validateNotificationId();
        $result = NotificationService::unsnoozeOne((int)$input['notification_id'], $user_id);

        if ($result) {
            self::respondWithCounts($user_id, 'Notification unsnoozed');
        } else {
            Response::error('Failed to unsnooze notification', 500);
        }
    }
}
