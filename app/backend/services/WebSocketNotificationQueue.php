<?php

/**
 * WebSocket Notification Queue
 *
 * Enables HTTP processes to send notifications to WebSocket-connected users
 * Uses a simple file-based queue that the WebSocket server monitors.
 */
class WebSocketNotificationQueue
{
    private static $queueFile = __DIR__ . '/../cache/websocket_notifications_queue.json';

    public static function queueTradeClosureNotification($trade, $reason)
    {
        try {
            $notification = [
                'type'        => 'trade_closed',
                'trade_id'    => $trade['id'] ?? null,
                'ref'         => $trade['ref'] ?? null,
                'pair'        => $trade['pair'] ?? null,
                'trade_type'  => $trade['type'] ?? null,
                'reason'      => $reason,
                'profit'      => $trade['profit'] ?? '0.00',
                'close_price' => $trade['price'] ?? null,
                'userid'      => $trade['userid'],
                'timestamp'   => time(),
                'queued_at'   => microtime(true)
            ];

            self::addToQueue($notification);
            error_log("[QUEUE] Queued trade_closed notification for user {$trade['userid']} (reason: {$reason})");
        } catch (Exception $e) {
            error_log("WebSocketNotificationQueue::queueTradeClosureNotification - " . $e->getMessage());
        }
    }

    public static function queueTradeSuggestionNotification(array $suggestion, string $targetType, ?string $targetValue)
    {
        try {
            $notification = [
                'type'         => 'trade_suggestion',
                'suggestion'   => $suggestion,
                'target_type'  => $targetType,
                'target_value' => $targetValue,
                'timestamp'    => time(),
                'queued_at'    => microtime(true),
            ];

            self::addToQueue($notification);
            error_log("[QUEUE] Queued trade_suggestion notification (target: {$targetType} / {$targetValue})");
        } catch (Exception $e) {
            error_log("WebSocketNotificationQueue::queueTradeSuggestionNotification - " . $e->getMessage());
        }
    }

    public static function queueAiCommentary(int $userId, int $personaId, string $commentary, array $smartReplies)
    {
        try {
            $notification = [
                'type'          => 'crm_ai_commentary',
                'user_id'       => $userId,
                'persona_id'    => $personaId,
                'commentary'    => $commentary,
                'smart_replies' => $smartReplies,
                'timestamp'     => time(),
                'queued_at'     => microtime(true),
            ];
            self::addToQueue($notification);
        } catch (Exception $e) {
            error_log("WebSocketNotificationQueue::queueAiCommentary - " . $e->getMessage());
        }
    }

    public static function queueChatMessage(array $payload)
    {
        try {
            self::addToQueue([
                'type'      => 'crm_chat_message',
                'payload'   => $payload,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueChatMessage - " . $e->getMessage());
        }
    }

    public static function queueEscalationAlert(array $escalation)
    {
        try {
            self::addToQueue([
                'type'       => 'crm_escalation_alert',
                'escalation' => $escalation,
                'timestamp'  => time(),
                'queued_at'  => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueEscalationAlert - " . $e->getMessage());
        }
    }

    public static function queueChatEnded(array $ended)
    {
        try {
            self::addToQueue([
                'type'      => 'crm_chat_ended',
                'ended'     => $ended,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueChatEnded - " . $e->getMessage());
        }
    }

    public static function queueSupportMailAlert(array $mail)
    {
        try {
            self::addToQueue([
                'type'      => 'crm_support_mail_alert',
                'mail'      => $mail,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueSupportMailAlert - " . $e->getMessage());
        }
    }

    public static function queueOptionsBalanceUpdate(int $userId, string $accountHash, string $accountType, float $balance)
    {
        try {
            self::addToQueue([
                'type'        => 'options_balance_update',
                'user_id'     => $userId,
                'account'     => $accountHash,
                'accountType' => $accountType,
                'balance'     => round($balance, 2),
                'timestamp'   => time(),
                'queued_at'   => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueOptionsBalanceUpdate - " . $e->getMessage());
        }
    }

    public static function queueOptionsStatementEntry(int $userId, string $accountHash, array $entry)
    {
        try {
            self::addToQueue([
                'type'      => 'options_statement_entry',
                'user_id'   => $userId,
                'account'   => $accountHash,
                'entry'     => $entry,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueOptionsStatementEntry - " . $e->getMessage());
        }
    }

    public static function queueOptionsContractSettled(int $userId, array $payload)
    {
        try {
            self::addToQueue([
                'type'      => 'options_contract_settled',
                'user_id'   => $userId,
                'payload'   => $payload,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueOptionsContractSettled - " . $e->getMessage());
        }
    }

    public static function queueOptionsConfigReload()
    {
        try {
            self::addToQueue([
                'type'      => 'options_config_reload',
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueOptionsConfigReload - " . $e->getMessage());
        }
    }

    public static function queueOptionsAutomationReload(int $userId)
    {
        try {
            self::addToQueue([
                'type'      => 'options_automation_reload',
                'user_id'   => $userId,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueOptionsAutomationReload - " . $e->getMessage());
        }
    }

    public static function queueCfdsConfigReload()
    {
        try {
            self::addToQueue([
                'type'      => 'cfds_config_reload',
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueCfdsConfigReload - " . $e->getMessage());
        }
    }

    public static function queueCfdsAlterReload()
    {
        try {
            self::addToQueue([
                'type'      => 'cfds_alter_reload',
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueCfdsAlterReload - " . $e->getMessage());
        }
    }

    public static function queueCfdsBalanceUpdate(int $userId, string $accountHash, string $accountType, float $balance)
    {
        try {
            self::addToQueue([
                'type'        => 'cfds_balance_update',
                'user_id'     => $userId,
                'account'     => $accountHash,
                'accountType' => $accountType,
                'balance'     => round($balance, 2),
                'timestamp'   => time(),
                'queued_at'   => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueCfdsBalanceUpdate - " . $e->getMessage());
        }
    }

    public static function queueCfdsPositionEvent(int $userId, string $eventType, array $payload)
    {
        try {
            self::addToQueue([
                'type'      => 'cfds_position_event',
                'event'     => $eventType,
                'user_id'   => $userId,
                'payload'   => $payload,
                'timestamp' => time(),
                'queued_at' => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueCfdsPositionEvent - " . $e->getMessage());
        }
    }

    public static function queueInAppNotification(int $userId, array $notification, ?int $unreadCount = null)
    {
        try {
            self::addToQueue([
                'type'         => 'in_app_notification',
                'user_id'      => $userId,
                'notification' => $notification,
                'unread_count' => $unreadCount,
                'timestamp'    => time(),
                'queued_at'    => microtime(true),
            ]);
        } catch (\Throwable $e) {
            error_log("WebSocketNotificationQueue::queueInAppNotification - " . $e->getMessage());
        }
    }

    private static function addToQueue($notification)
    {
        $dir = dirname(self::$queueFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $lockFile = self::$queueFile . '.lock';
        $fp = fopen($lockFile, 'w');
        if (!$fp) {
            return;
        }

        if (flock($fp, LOCK_EX)) {
            $queue = [];
            if (file_exists(self::$queueFile)) {
                $content = file_get_contents(self::$queueFile);
                if ($content) {
                    $queue = json_decode($content, true) ?? [];
                }
            }

            $queue[] = $notification;

            if (count($queue) > 1000) {
                $queue = array_slice($queue, -1000);
            }

            file_put_contents(self::$queueFile, json_encode($queue, JSON_PRETTY_PRINT));
            flock($fp, LOCK_UN);
        }

        fclose($fp);
    }

    public static function getAndClearQueue()
    {
        $lockFile = self::$queueFile . '.lock';
        $fp = @fopen($lockFile, 'w');
        if (!$fp) {
            return [];
        }
        $notifications = [];

        if (flock($fp, LOCK_EX)) {
            if (file_exists(self::$queueFile)) {
                $content = file_get_contents(self::$queueFile);
                if ($content) {
                    $notifications = json_decode($content, true) ?? [];
                }

                file_put_contents(self::$queueFile, json_encode([], JSON_PRETTY_PRINT));
            }

            flock($fp, LOCK_UN);
        }

        fclose($fp);

        return $notifications;
    }
}
