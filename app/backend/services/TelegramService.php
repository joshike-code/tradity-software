<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/WebhookHelper.php';
require_once __DIR__ . '/ApiKeysService.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

class TelegramService
{
    private static $metaCacheFile = __DIR__ . '/../cache/telegram_chat_meta.json';
    private static $metaCacheTtl = 600;
    private static $metaFalseTtl = 15;
    private static $tablesEnsured = false;

    private static function getEnvFresh(string $key): string
    {
        $val = $_ENV[$key] ?? getenv($key);
        return trim((string)($val === false ? '' : $val));
    }

    public static function getConfig(): array
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $tg = is_array($keys['telegram'] ?? null) ? $keys['telegram'] : [];
        return [
            'bot_token'      => trim((string)($tg['bot_token'] ?? self::getEnvFresh('TELEGRAM_BOT_TOKEN'))),
            'chat_id'        => trim((string)($tg['chat_id'] ?? self::getEnvFresh('TELEGRAM_CHAT_ID'))),
            'webhook_secret' => trim((string)($tg['webhook_secret'] ?? self::getEnvFresh('TELEGRAM_WEBHOOK_SECRET'))),
        ];
    }

    public static function hasBotToken(): bool
    {
        return self::getConfig()['bot_token'] !== '';
    }

    public static function isConfigured(): bool
    {
        $cfg = self::getConfig();
        return $cfg['bot_token'] !== '' && $cfg['chat_id'] !== '';
    }

    public static function ensureTables($conn): void
    {
        if (self::$tablesEnsured) {
            return;
        }
        $conn->query("CREATE TABLE IF NOT EXISTS telegram_topics (
            id INT AUTO_INCREMENT PRIMARY KEY,
            chat_id VARCHAR(64) NOT NULL,
            topic_key VARCHAR(100) NOT NULL,
            thread_id BIGINT NOT NULL DEFAULT 0,
            title VARCHAR(128) NOT NULL,
            session_id INT DEFAULT NULL,
            user_id INT DEFAULT NULL,
            persona_id INT DEFAULT NULL,
            is_closed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uniq_chat_topic_key (chat_id, topic_key),
            KEY idx_chat_thread (chat_id, thread_id),
            KEY idx_session (session_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $conn->query("CREATE TABLE IF NOT EXISTS telegram_message_map (
            id INT AUTO_INCREMENT PRIMARY KEY,
            chat_id VARCHAR(64) NOT NULL,
            telegram_message_id BIGINT NOT NULL,
            thread_id BIGINT DEFAULT NULL,
            session_id INT NOT NULL,
            user_id INT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_chat_msg (chat_id, telegram_message_id),
            KEY idx_session (session_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        self::$tablesEnsured = true;
    }

    private static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function neutralizeSlashCommands(string $text): string
    {
        // Insert a zero-width space (U+200B) after standalone '/' followed by [A-Za-z0-9_]
        // so Telegram does not turn app routes like /transfer into clickable bot commands,
        // while preserving full URLs (https://example.com/transfer) and ratios (BTC/USD).
        return (string)preg_replace('/(?<![A-Za-z0-9:\/])\/(?=[A-Za-z0-9_])/u', "/\xE2\x80\x8B", $text);
    }

    private static function formatPlainText(string $text): string
    {
        return self::escapeHtml(self::neutralizeSlashCommands($text));
    }

    private static function truncate(string $text, int $max = 3500): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return mb_substr($text, 0, $max - 3) . '...';
    }

    public static function ensureWebhookSecret(): string
    {
        $cfg = self::getConfig();
        if ($cfg['webhook_secret'] !== '') {
            return $cfg['webhook_secret'];
        }
        $secret = bin2hex(random_bytes(20));
        ApiKeysService::setEnvValue('TELEGRAM_WEBHOOK_SECRET', $secret);
        return $secret;
    }

    public static function apiRequest(string $method, array $params = [], int $timeout = 4): array
    {
        $cfg = self::getConfig();
        if ($cfg['bot_token'] === '') {
            return ['ok' => false, 'description' => 'Telegram bot token is not configured.', 'error_code' => 400];
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'description' => 'PHP cURL extension is not enabled.', 'error_code' => 500];
        }

        $url = "https://api.telegram.org/bot{$cfg['bot_token']}/{$method}";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => max(2, $timeout),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            error_log("TelegramService::apiRequest($method) curl error: $curlErr");
            return ['ok' => false, 'description' => $curlErr ?: 'Network error', 'error_code' => 0];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'description' => 'Invalid JSON response from Telegram.', 'error_code' => 0];
        }
        return $decoded;
    }

    private static function loadChatMetaCache(string $chatId, bool $forceRefresh = false): ?array
    {
        if (!$forceRefresh && is_file(self::$metaCacheFile)) {
            $raw = @file_get_contents(self::$metaCacheFile);
            $decoded = $raw ? json_decode($raw, true) : null;
            if (is_array($decoded) && ($decoded['chat_id'] ?? '') === $chatId) {
                $ttl = (!empty($decoded['is_forum']) && !empty($decoded['can_manage_topics']))
                    ? self::$metaCacheTtl
                    : self::$metaFalseTtl;
                if ((time() - (int)($decoded['fetched_at'] ?? 0)) < $ttl) {
                    return $decoded;
                }
            }
        }
        return null;
    }

    private static function saveChatMetaCache(array $meta): void
    {
        $dir = dirname(self::$metaCacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(self::$metaCacheFile, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function buildTopicUrl(string $chatId, int $threadId): string
    {
        if ($threadId <= 0 || strpos($chatId, '-100') !== 0) {
            return '';
        }
        return 'https://t.me/c/' . substr($chatId, 4) . '/' . $threadId;
    }

    public static function getChatMeta(string $chatId, bool $forceRefresh = false): array
    {
        $cached = self::loadChatMetaCache($chatId, $forceRefresh);
        if ($cached !== null) {
            return $cached;
        }

        $res = self::apiRequest('getChat', ['chat_id' => $chatId], 4);
        if (!empty($res['ok']) && is_array($res['result'] ?? null)) {
            $chat = $res['result'];
            $isForum = !empty($chat['is_forum']);
            $canManageTopics = false;
            $botId = 0;

            if ($isForum) {
                $prevMeta = is_file(self::$metaCacheFile) ? json_decode((string)@file_get_contents(self::$metaCacheFile), true) : null;
                $botId = (int)($prevMeta['bot_id'] ?? 0);
                if ($botId <= 0 || $forceRefresh) {
                    $me = self::apiRequest('getMe', [], 4);
                    $botId = (int)($me['result']['id'] ?? 0);
                }
                if ($botId > 0) {
                    $memberRes = self::apiRequest('getChatMember', [
                        'chat_id' => $chatId,
                        'user_id' => $botId,
                    ], 4);
                    if (!empty($memberRes['ok']) && is_array($memberRes['result'] ?? null)) {
                        $m = $memberRes['result'];
                        $status = (string)($m['status'] ?? '');
                        $canManageTopics = ($status === 'creator')
                            || ($status === 'administrator' && !empty($m['can_manage_topics']));
                    }
                }
            }

            $meta = [
                'chat_id'           => $chatId,
                'title'             => trim((string)($chat['title'] ?? ($chat['username'] ?? $chat['first_name'] ?? $chatId))),
                'type'              => (string)($chat['type'] ?? 'unknown'),
                'is_forum'          => $isForum,
                'can_manage_topics' => $canManageTopics,
                'bot_id'            => $botId,
                'fetched_at'        => time(),
            ];
            self::saveChatMetaCache($meta);
            return $meta;
        }

        return [
            'chat_id'           => $chatId,
            'title'             => '',
            'type'              => 'unknown',
            'is_forum'          => false,
            'can_manage_topics' => false,
            'bot_id'            => 0,
            'fetched_at'        => time(),
        ];
    }

    public static function isForumGroup(string $chatId, bool $forceRefresh = false): bool
    {
        $meta = self::getChatMeta($chatId, $forceRefresh);
        return !empty($meta['is_forum']);
    }

    public static function isForumReady(string $chatId, bool $forceRefresh = false): bool
    {
        $meta = self::getChatMeta($chatId, $forceRefresh);
        return !empty($meta['is_forum']) && !empty($meta['can_manage_topics']);
    }

    private static function getStoredSessionThreadId(string $chatId, int $sessionId): ?int
    {
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $topicKey = 'chat_session_' . $sessionId;
            $stmt = $conn->prepare("SELECT thread_id FROM telegram_topics WHERE chat_id = ? AND topic_key = ? LIMIT 1");
            if (!$stmt) return null;
            $stmt->bind_param("ss", $chatId, $topicKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $tid = (int)($row['thread_id'] ?? 0);
            return $tid > 0 ? $tid : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function ensureSessionTopic(string $chatId, int $sessionId, bool $backfillRecent = true): array
    {
        $result = [
            'thread_id' => null,
            'url'       => '',
            'created'   => false,
            'title'     => "Chat #{$sessionId}",
            'error'     => null,
        ];

        $meta = self::getChatMeta($chatId);
        if (empty($meta['is_forum'])) {
            $result['error'] = 'Topics are not enabled in this Telegram group.';
            return $result;
        }
        if (empty($meta['can_manage_topics'])) {
            $result['error'] = 'Grant the bot "Manage Topics" admin permission.';
            return $result;
        }

        $session = ChatService::getSessionById($sessionId);
        if (!$session) {
            $result['error'] = 'Session not found.';
            return $result;
        }

        $userId = !empty($session['user_id']) ? (int)$session['user_id'] : null;
        $isGuest = !$userId;
        $clientName = $isGuest
            ? trim((string)($session['guest_name'] ?? '')) ?: 'Guest'
            : self::getUserLabel($userId);
        $shortName = mb_substr($isGuest ? ($session['guest_name'] ?? 'Guest') : (explode(' (', $clientName)[0] ?? 'Client'), 0, 32);
        $topicTitle = "💬 {$shortName} (#{$sessionId})";
        $result['title'] = $topicTitle;

        $existingTid = self::getStoredSessionThreadId($chatId, $sessionId);
        if ($existingTid && $existingTid > 0) {
            $result['thread_id'] = $existingTid;
            $result['url'] = self::buildTopicUrl($chatId, $existingTid);
            return $result;
        }

        $threadId = self::getOrCreateTopicThreadId($chatId, "chat_session_{$sessionId}", $topicTitle, $sessionId, $userId);
        if (!$threadId || $threadId <= 0) {
            $result['error'] = 'Telegram rejected createForumTopic. Check bot Manage Topics permission.';
            return $result;
        }

        $result['thread_id'] = $threadId;
        $result['url'] = self::buildTopicUrl($chatId, $threadId);
        $result['created'] = true;

        if ($backfillRecent) {
            $clientDisplay = $isGuest && !empty($session['guest_email'])
                ? "{$clientName} ({$session['guest_email']})"
                : ($isGuest ? "Guest #{$sessionId}" : $clientName);
            $isHuman = (($session['handler_type'] ?? 'bot') === 'human');
            $messages = array_slice(ChatService::getSessionMessages($sessionId, 6), -6);

            $lines = [
                "<b>💬 Chat Thread Started — #S{$sessionId}</b>",
                "<b>Client:</b> " . self::escapeHtml($clientDisplay),
                "<b>Handler:</b> " . ($isHuman ? '🎧 Human Admin' : '🤖 Andy AI'),
            ];
            if (!empty($messages)) {
                $lines[] = "";
                $lines[] = "<b>Recent messages:</b>";
                foreach ($messages as $m) {
                    $mSender = (string)($m['sender'] ?? 'user');
                    $who = $mSender === 'user' ? '👤 Client' : ($mSender === 'bot' ? '🤖 Andy AI' : ($mSender === 'system' ? 'ℹ️' : '🎧 Agent'));
                    $txt = self::truncate(trim((string)($m['message'] ?? '')), 260);
                    $lines[] = "{$who}: " . self::formatPlainText($txt);
                }
            }
            $lines[] = "";
            $lines[] = "<i>Reply directly in this thread to message the client.</i>";

            $sendRes = self::apiRequest('sendMessage', [
                'chat_id'                  => $chatId,
                'message_thread_id'        => $threadId,
                'text'                     => self::truncate(implode("\n", $lines), 3900),
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => true,
                'disable_notification'     => true,
                'reply_markup'             => self::buildSessionButtons($sessionId, $isHuman, ''),
            ], 4);
            if (!empty($sendRes['ok']) && !empty($sendRes['result']['message_id'])) {
                self::recordMessageMap($chatId, (int)$sendRes['result']['message_id'], $threadId, $sessionId, $userId);
            }
        }

        return $result;
    }

    private static function getOrCreateTopicThreadId(
        string $chatId,
        string $topicKey,
        string $title,
        ?int $sessionId = null,
        ?int $userId = null
    ): ?int {
        if (!self::isForumGroup($chatId)) {
            return null;
        }

        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $stmt = $conn->prepare("SELECT id, thread_id, is_closed FROM telegram_topics WHERE chat_id = ? AND topic_key = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("ss", $chatId, $topicKey);
            $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($existing && (int)$existing['thread_id'] > 0) {
                if (!empty($existing['is_closed'])) {
                    self::apiRequest('reopenForumTopic', [
                        'chat_id'           => $chatId,
                        'message_thread_id' => (int)$existing['thread_id'],
                    ], 3);
                    $reopen = $conn->prepare("UPDATE telegram_topics SET is_closed = 0, updated_at = NOW() WHERE id = ?");
                    if ($reopen) {
                        $tid = (int)$existing['id'];
                        $reopen->bind_param("i", $tid);
                        $reopen->execute();
                        $reopen->close();
                    }
                }
                return (int)$existing['thread_id'];
            }
        }

        $safeTitle = mb_substr(trim($title) ?: $topicKey, 0, 120);
        $res = self::apiRequest('createForumTopic', [
            'chat_id' => $chatId,
            'name'    => $safeTitle,
        ], 4);

        if (empty($res['ok']) || empty($res['result']['message_thread_id'])) {
            error_log("TelegramService::createForumTopic failed for {$topicKey}: " . ($res['description'] ?? 'unknown'));
            return null;
        }

        $threadId = (int)$res['result']['message_thread_id'];
        $now = gmdate('Y-m-d H:i:s');
        $upsert = $conn->prepare(
            "INSERT INTO telegram_topics (chat_id, topic_key, thread_id, title, session_id, user_id, persona_id, is_closed, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NULL, 0, ?, ?)
             ON DUPLICATE KEY UPDATE thread_id = VALUES(thread_id), title = VALUES(title), session_id = COALESCE(VALUES(session_id), session_id), user_id = COALESCE(VALUES(user_id), user_id), is_closed = 0, updated_at = VALUES(updated_at)"
        );
        if ($upsert) {
            $upsert->bind_param("ssisiiss", $chatId, $topicKey, $threadId, $safeTitle, $sessionId, $userId, $now, $now);
            $upsert->execute();
            $upsert->close();
        }

        return $threadId;
    }

    private static function recordMessageMap(string $chatId, int $msgId, ?int $threadId, int $sessionId, ?int $userId): void
    {
        if ($msgId <= 0 || $sessionId <= 0) {
            return;
        }
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $now = gmdate('Y-m-d H:i:s');
            $stmt = $conn->prepare(
                "INSERT INTO telegram_message_map (chat_id, telegram_message_id, thread_id, session_id, user_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE session_id = VALUES(session_id), user_id = VALUES(user_id)"
            );
            if ($stmt) {
                $stmt->bind_param("siiiis", $chatId, $msgId, $threadId, $sessionId, $userId, $now);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log("TelegramService::recordMessageMap error: " . $e->getMessage());
        }
    }

    public static function sendToTopic(string $topicKey, string $topicTitle, string $htmlText, array $options = []): array
    {
        $cfg = self::getConfig();
        if ($cfg['bot_token'] === '' || $cfg['chat_id'] === '') {
            return ['ok' => false, 'description' => 'Telegram not configured'];
        }

        $chatId = $cfg['chat_id'];
        $sessionId = isset($options['session_id']) ? (int)$options['session_id'] : null;
        $userId = isset($options['user_id']) ? (int)$options['user_id'] : null;
        $silent = !empty($options['silent']);

        $threadId = !empty($options['skip_topic'])
            ? null
            : self::getOrCreateTopicThreadId($chatId, $topicKey, $topicTitle, $sessionId, $userId);

        $params = [
            'chat_id'                  => $chatId,
            'text'                     => self::truncate($htmlText, 3900),
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
            'disable_notification'     => $silent,
        ];
        if ($threadId !== null && $threadId > 0) {
            $params['message_thread_id'] = $threadId;
        }
        if (!empty($options['reply_markup'])) {
            $params['reply_markup'] = $options['reply_markup'];
        }

        $res = self::apiRequest('sendMessage', $params, (int)($options['timeout'] ?? 4));

        // Retry once if a forum topic was deleted manually in Telegram
        if (
            empty($res['ok'])
            && $threadId !== null
            && (int)($res['error_code'] ?? 0) === 400
            && stripos((string)($res['description'] ?? ''), 'message thread not found') !== false
        ) {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $del = $conn->prepare("DELETE FROM telegram_topics WHERE chat_id = ? AND topic_key = ?");
            if ($del) {
                $del->bind_param("ss", $chatId, $topicKey);
                $del->execute();
                $del->close();
            }
            $newThreadId = self::getOrCreateTopicThreadId($chatId, $topicKey, $topicTitle, $sessionId, $userId);
            if ($newThreadId !== null && $newThreadId > 0) {
                $params['message_thread_id'] = $newThreadId;
                $threadId = $newThreadId;
            } else {
                unset($params['message_thread_id']);
                $threadId = null;
            }
            $res = self::apiRequest('sendMessage', $params, (int)($options['timeout'] ?? 4));
        }

        if (!empty($res['ok']) && $sessionId && $sessionId > 0 && !empty($res['result']['message_id'])) {
            self::recordMessageMap($chatId, (int)$res['result']['message_id'], $threadId, $sessionId, $userId);
        }

        return $res;
    }

    private static function getDefaultPersonaId(string $chatId): ?int
    {
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $stmt = $conn->prepare("SELECT persona_id FROM telegram_topics WHERE chat_id = ? AND topic_key = '__default_persona__' LIMIT 1");
            if (!$stmt) return null;
            $stmt->bind_param("s", $chatId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $pid = (int)($row['persona_id'] ?? 0);
            return $pid > 0 ? $pid : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function setSessionPersona(string $chatId, int $sessionId, int $personaId, ?int $userId = null): void
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $topicKey = 'chat_session_' . $sessionId;
        $now = gmdate('Y-m-d H:i:s');
        $title = "Chat #{$sessionId}";
        $stmt = $conn->prepare(
            "INSERT INTO telegram_topics (chat_id, topic_key, thread_id, title, session_id, user_id, persona_id, is_closed, created_at, updated_at)
             VALUES (?, ?, 0, ?, ?, ?, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE persona_id = VALUES(persona_id), session_id = VALUES(session_id), user_id = COALESCE(VALUES(user_id), user_id), updated_at = VALUES(updated_at)"
        );
        if ($stmt) {
            $stmt->bind_param("sssiiiss", $chatId, $topicKey, $title, $sessionId, $userId, $personaId, $now, $now);
            $stmt->execute();
            $stmt->close();
        }
    }

    private static function setDefaultPersona(string $chatId, int $personaId): void
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $topicKey = '__default_persona__';
        $title = 'Default Persona';
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $conn->prepare(
            "INSERT INTO telegram_topics (chat_id, topic_key, thread_id, title, session_id, user_id, persona_id, is_closed, created_at, updated_at)
             VALUES (?, ?, 0, ?, NULL, NULL, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE persona_id = VALUES(persona_id), updated_at = VALUES(updated_at)"
        );
        if ($stmt) {
            $stmt->bind_param("sssiss", $chatId, $topicKey, $title, $personaId, $now, $now);
            $stmt->execute();
            $stmt->close();
        }
    }

    private static function getSessionSelectedPersonaId(string $chatId, int $sessionId): ?int
    {
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $topicKey = 'chat_session_' . $sessionId;
            $stmt = $conn->prepare("SELECT persona_id FROM telegram_topics WHERE chat_id = ? AND topic_key = ? LIMIT 1");
            if (!$stmt) return null;
            $stmt->bind_param("ss", $chatId, $topicKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $pid = (int)($row['persona_id'] ?? 0);
            return $pid > 0 ? $pid : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ─────────────────────────────────────────────────
    // Admin Setup Endpoints
    // ─────────────────────────────────────────────────

    public static function getAdminInfo(): array
    {
        $cfg = self::getConfig();
        $meta = ['title' => '', 'type' => 'unknown', 'is_forum' => false, 'can_manage_topics' => false];
        if ($cfg['bot_token'] !== '' && $cfg['chat_id'] !== '') {
            $meta = self::loadChatMetaCache($cfg['chat_id'], false) ?? self::getChatMeta($cfg['chat_id'], false);
        }

        return [
            'bot_configured'     => $cfg['bot_token'] !== '',
            'chat_configured'    => $cfg['chat_id'] !== '',
            'chat_id'            => $cfg['chat_id'],
            'webhook_url'        => WebhookHelper::getBackendBaseUrl() . 'api/webhook/telegram',
            'webhook_secret_set' => $cfg['webhook_secret'] !== '',
            'is_forum'           => !empty($meta['is_forum']),
            'can_manage_topics'  => !empty($meta['can_manage_topics']),
            'chat_title'         => (string)($meta['title'] ?? ''),
            'chat_type'          => (string)($meta['type'] ?? 'unknown'),
            'default_persona_id' => $cfg['chat_id'] !== '' ? self::getDefaultPersonaId($cfg['chat_id']) : null,
        ];
    }

    public static function testConnection(): void
    {
        $cfg = self::getConfig();
        if ($cfg['bot_token'] === '') {
            Response::error('Save your Telegram Bot Token first.', 400);
            return;
        }

        $me = self::apiRequest('getMe', [], 6);
        if (empty($me['ok'])) {
            Response::error('Telegram getMe failed: ' . ($me['description'] ?? 'Invalid bot token'), 400);
            return;
        }

        $botUsername = $me['result']['username'] ?? 'bot';
        $meta = ['title' => '', 'type' => 'unknown', 'is_forum' => false, 'can_manage_topics' => false];

        if ($cfg['chat_id'] !== '') {
            $meta = self::getChatMeta($cfg['chat_id'], true);
            $platformName = self::getPlatformName();
            if (!empty($meta['is_forum']) && !empty($meta['can_manage_topics'])) {
                $modeLabel = 'Supergroup — Auto-Threads Active ✅';
            } elseif (!empty($meta['is_forum'])) {
                $modeLabel = 'Supergroup (Topics ON) — ⚠️ Grant bot "Manage Topics" admin right for auto-threads!';
            } else {
                $modeLabel = ucfirst((string)($meta['type'] ?? 'chat')) . ' — ⚠️ Enable "Topics" in Group Settings for separate chat threads';
            }
            $sendRes = self::apiRequest('sendMessage', [
                'chat_id'                  => $cfg['chat_id'],
                'text'                     => "<b>✅ {$platformName} Connected!</b>\nBot: @{$botUsername}\nChat Mode: {$modeLabel}\n\nSend /help to view admin commands.",
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => true,
            ], 6);

            if (empty($sendRes['ok'])) {
                Response::error('Bot verified (@' . $botUsername . '), but sending to Chat ID failed: ' . ($sendRes['description'] ?? 'Unknown error'), 400);
                return;
            }
        }

        Response::success([
            'bot_username'      => $botUsername,
            'chat_id'           => $cfg['chat_id'],
            'chat_title'        => $meta['title'] ?? '',
            'chat_type'         => $meta['type'] ?? 'unknown',
            'is_forum'          => !empty($meta['is_forum']),
            'can_manage_topics' => !empty($meta['can_manage_topics']),
            'message'           => 'Telegram connection verified.',
        ]);
    }

    public static function detectChats(): void
    {
        $cfg = self::getConfig();
        if ($cfg['bot_token'] === '') {
            Response::error('Save your Telegram Bot Token first.', 400);
            return;
        }

        $chats = [];
        $whInfo = self::apiRequest('getWebhookInfo', [], 5);
        $webhookActive = !empty($whInfo['result']['url']);

        if (!$webhookActive) {
            $updates = self::apiRequest('getUpdates', ['limit' => 50, 'timeout' => 0], 6);
            if (!empty($updates['ok']) && is_array($updates['result'] ?? null)) {
                foreach ($updates['result'] as $u) {
                    $chat = $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? $u['channel_post']['chat'] ?? null;
                    if (!is_array($chat) || empty($chat['id'])) continue;
                    $cid = (string)$chat['id'];
                    if (!isset($chats[$cid])) {
                        $chats[$cid] = [
                            'chat_id'  => $cid,
                            'title'    => trim((string)($chat['title'] ?? ($chat['username'] ?? ($chat['first_name'] ?? $cid)))),
                            'type'     => (string)($chat['type'] ?? 'unknown'),
                            'is_forum' => !empty($chat['is_forum']),
                        ];
                    }
                }
            }
        }

        if ($cfg['chat_id'] !== '' && !isset($chats[$cfg['chat_id']])) {
            $meta = self::getChatMeta($cfg['chat_id'], true);
            if (!empty($meta['title'])) {
                $chats[$cfg['chat_id']] = [
                    'chat_id'  => $cfg['chat_id'],
                    'title'    => $meta['title'],
                    'type'     => $meta['type'],
                    'is_forum' => !empty($meta['is_forum']),
                ];
            }
        }

        $message = $webhookActive && empty($chats)
            ? 'Webhook is active, so Telegram disables getUpdates polling. Enter your Group/Chat ID manually or view saved chat.'
            : (empty($chats) ? 'No recent chats found. Add your bot to your Telegram group (or message it), send "hi", and click Detect again.' : 'Chats detected.');

        Response::success([
            'chats'          => array_values($chats),
            'webhook_active' => $webhookActive,
            'message'        => $message,
        ]);
    }

    public static function syncWebhook(): void
    {
        $cfg = self::getConfig();
        if ($cfg['bot_token'] === '') {
            Response::error('Save your Telegram Bot Token first.', 400);
            return;
        }

        $secret = self::ensureWebhookSecret();
        $webhookUrl = WebhookHelper::getBackendBaseUrl() . 'api/webhook/telegram';

        $whRes = self::apiRequest('setWebhook', [
            'url'             => $webhookUrl,
            'secret_token'    => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ], 8);

        if (empty($whRes['ok'])) {
            Response::error('Failed to register Telegram webhook: ' . ($whRes['description'] ?? 'Unknown error') . ' (Note: Telegram requires a public HTTPS URL.)', 400);
            return;
        }

        $commands = [
            ['command' => 'stats', 'description' => 'Live platform summary'],
            ['command' => 'pending', 'description' => 'Pending deposits, withdrawals & KYC'],
            ['command' => 'chats', 'description' => 'Active user & Andy AI chats'],
            ['command' => 'personas', 'description' => 'Select support persona for replies'],
            ['command' => 'join', 'description' => 'Take over current chat from Andy AI'],
            ['command' => 'ai', 'description' => 'Hand active chat back to Andy AI'],
            ['command' => 'end', 'description' => 'Completely end & close chat session'],
            ['command' => 'info', 'description' => 'Show client balances, plan & KYC'],
            ['command' => 'help', 'description' => 'Show Telegram admin guide'],
        ];
        self::apiRequest('setMyCommands', ['commands' => $commands], 5);

        $meta = ['title' => '', 'type' => 'unknown', 'is_forum' => false, 'can_manage_topics' => false];
        if ($cfg['chat_id'] !== '') {
            $meta = self::getChatMeta($cfg['chat_id'], true);
        }

        Response::success([
            'webhook_url'       => $webhookUrl,
            'is_forum'          => !empty($meta['is_forum']),
            'can_manage_topics' => !empty($meta['can_manage_topics']),
            'chat_title'        => $meta['title'] ?? '',
            'chat_type'         => $meta['type'] ?? 'unknown',
            'message'           => 'Telegram webhook & commands synced.',
        ]);
    }

    // ─────────────────────────────────────────────────
    // Outgoing Alerts (User Actions & Andy AI)
    // ─────────────────────────────────────────────────

    private static function getPlatformName(): string
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $name = trim((string)($keys['platform']['name'] ?? ''));
        return $name !== '' ? $name : 'Traditi';
    }

    private static function getUserLabel(?int $userId): string
    {
        if (!$userId || $userId <= 0) {
            return '';
        }
        try {
            $conn = Database::ensureConnection();
            $stmt = $conn->prepare("SELECT fname, lname, email FROM users WHERE id = ? LIMIT 1");
            if (!$stmt) return "User #{$userId}";
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) return "User #{$userId}";
            $fullName = trim(((string)($row['fname'] ?? '')) . ' ' . ((string)($row['lname'] ?? '')));
            $email = trim((string)($row['email'] ?? ''));
            if ($fullName !== '' && $email !== '') return "{$fullName} ({$email})";
            return $email !== '' ? $email : "User #{$userId}";
        } catch (\Throwable $e) {
            return "User #{$userId}";
        }
    }

    private static function getUserRoleAndExclusion(int $userId): array
    {
        if ($userId <= 0) {
            return ['role' => 'guest', 'excluded' => false];
        }
        try {
            $conn = Database::ensureConnection();
            $stmt = $conn->prepare("SELECT role, COALESCE(excluded_from_system, 0) AS excluded_from_system FROM users WHERE id = ? LIMIT 1");
            if (!$stmt) {
                return ['role' => 'user', 'excluded' => false];
            }
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                return ['role' => 'user', 'excluded' => false];
            }
            return [
                'role'     => strtolower(trim((string)($row['role'] ?? 'user'))),
                'excluded' => !empty($row['excluded_from_system']),
            ];
        } catch (\Throwable $e) {
            return ['role' => 'user', 'excluded' => false];
        }
    }

    public static function shouldSuppressUserTelegramAlert(?int $userId): bool
    {
        if (!$userId || $userId <= 0) {
            return false;
        }
        $info = self::getUserRoleAndExclusion((int)$userId);
        return in_array($info['role'], ['superadmin', 'admin'], true) || !empty($info['excluded']);
    }

    public static function shouldSuppressChatTelegramMessage(array $payload, int $userMsgCount = -1): bool
    {
        $sender = (string)($payload['sender'] ?? '');
        $meta = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];

        // Never echo admin/system actions initiated from Telegram back to Telegram
        if (($sender === 'admin' || $sender === 'system') && ($meta['source'] ?? '') === 'telegram') {
            return true;
        }

        // Suppress welcome / greeting / summary / proactive CRM nudges before a real user conversation
        $suppressedMetaKeys = [
            'is_welcome', 'is_greeting', 'post_auth_greeting',
            'proactive_crm_nudge', 'manual_crm_nudge', 'is_summary', 'is_auto_welcome',
        ];
        foreach ($suppressedMetaKeys as $k) {
            if (!empty($meta[$k])) {
                return true;
            }
        }

        $userId = isset($payload['user_id']) ? (int)$payload['user_id'] : 0;
        if ($userId > 0 && self::shouldSuppressUserTelegramAlert($userId)) {
            return true;
        }

        // Bulletproof active-conversation gate: never send Andy AI / unsolicited system messages
        // if the user has sent 0 messages in this session.
        $event = (string)($meta['event'] ?? '');
        if ($sender === 'bot' || ($sender === 'system' && !in_array($event, ['agent_joined', 'handback_to_bot'], true))) {
            if ($userMsgCount >= 0 && $userMsgCount === 0) {
                return true;
            }
        }

        return false;
    }

    public static function notifyUserAction(string $category, string $title, string $details, ?int $userId = null, array $meta = []): void
    {
        try {
            if (!self::isConfigured()) {
                return;
            }
            if ($userId && self::shouldSuppressUserTelegramAlert((int)$userId)) {
                return;
            }

            $topicMap = [
                'payments'     => ['key' => 'alerts_payments',     'title' => '💰 Payments & Withdrawals', 'icon' => '💰'],
                'trading'      => ['key' => 'alerts_trading',      'title' => '📈 Trading Activity',       'icon' => '📈'],
                'escalations'  => ['key' => 'alerts_escalations',  'title' => '🚨 Escalations & Support',  'icon' => '🚨'],
                'support_mail' => ['key' => 'alerts_support_mail', 'title' => '📧 Support Mail',           'icon' => '📧'],
                'users'        => ['key' => 'alerts_users',        'title' => '👤 Users & KYC',            'icon' => '👤'],
            ];
            $topic = $topicMap[$category] ?? $topicMap['users'];
            $userLabel = $userId ? self::getUserLabel($userId) : '';

            $lines = ["<b>{$topic['icon']} " . self::escapeHtml($title) . "</b>"];
            if ($userLabel !== '') {
                $lines[] = "<b>User:</b> " . self::escapeHtml($userLabel);
            }
            $cleanDetails = trim(strip_tags($details));
            if ($cleanDetails !== '') {
                $lines[] = self::formatPlainText(self::truncate($cleanDetails, 800));
            }
            if (!empty($meta['ip'])) {
                $lines[] = "<i>IP: " . self::escapeHtml((string)$meta['ip']) . "</i>";
            }
            $lines[] = "<i>" . gmdate('Y-m-d H:i:s') . " UTC</i>";

            self::sendToTopic($topic['key'], $topic['title'], implode("\n", $lines), [
                'silent' => !empty($meta['silent']),
            ]);
        } catch (\Throwable $e) {
            error_log("TelegramService::notifyUserAction error: " . $e->getMessage());
        }
    }

    public static function notifySupportMailReceived(array $mail, ?string $linkedUserLabel = null): void
    {
        try {
            if (!self::isConfigured()) {
                return;
            }
            $fromName = trim((string)($mail['from_name'] ?? ''));
            $fromEmail = trim((string)($mail['from_email'] ?? 'Unknown'));
            $fromDisplay = $fromName !== '' ? "{$fromName} <{$fromEmail}>" : $fromEmail;
            $subject = trim((string)($mail['subject'] ?? '(No Subject)'));
            $snippet = self::truncate(trim((string)($mail['snippet'] ?? '')), 500);
            $platformName = self::getPlatformName();

            $lines = [
                "<b>📧 New Support Email — " . self::escapeHtml($platformName) . "</b>",
                "<b>From:</b> " . self::escapeHtml($fromDisplay),
            ];
            if ($linkedUserLabel !== null && trim($linkedUserLabel) !== '') {
                $lines[] = "<b>User:</b> " . self::escapeHtml(trim($linkedUserLabel));
            }
            if (!empty($mail['relevance_topic'])) {
                $lines[] = "<b>Topic:</b> " . self::escapeHtml(ucwords(str_replace('_', ' ', (string)$mail['relevance_topic'])));
            }
            $lines[] = "<b>Subject:</b> " . self::formatPlainText($subject);
            if ($snippet !== '') {
                $lines[] = "";
                $lines[] = self::formatPlainText($snippet);
            }
            $lines[] = "";
            $lines[] = "<i>🔒 Read-only alert — Sign in to Admin → Mail to read &amp; reply.</i>";

            // Strictly read-only: NO session_id, NO telegram_message_map, NO reply_markup!
            self::sendToTopic('alerts_support_mail', '📧 Support Mail', implode("\n", $lines), [
                'silent' => false,
            ]);
        } catch (\Throwable $e) {
            error_log("TelegramService::notifySupportMailReceived error: " . $e->getMessage());
        }
    }

    public static function notifyCrmVipAlert(array $profile, string $title, string $details, string $recommendedAction = ''): void
    {
        try {
            if (!self::isConfigured()) {
                return;
            }
            $name = trim((string)($profile['name'] ?? ($profile['email'] ?? 'VIP Client')));
            $email = trim((string)($profile['email'] ?? ''));
            $netDep = isset($profile['net_deposits']) ? '$' . number_format((float)$profile['net_deposits'], 2) : '$0.00';
            $plan = !empty($profile['active_plan_slug']) ? ucfirst((string)$profile['active_plan_slug']) : 'None';

            $lines = [
                "🚨 <b>" . self::escapeHtml($title) . "</b>",
                "",
                "<b>Client:</b> " . self::escapeHtml($name) . ($email !== '' ? " (" . self::escapeHtml($email) . ")" : ""),
                "<b>Net Deposits:</b> " . self::escapeHtml($netDep) . "  |  <b>Plan:</b> " . self::escapeHtml($plan),
                "",
                self::formatPlainText($details),
            ];
            if ($recommendedAction !== '') {
                $lines[] = "";
                $lines[] = "<b>Recommended:</b> " . self::formatPlainText($recommendedAction);
            }
            $lines[] = "";
            $lines[] = "<i>Open Admin Home → Client 360° Drawer to take action immediately.</i>";

            self::sendToTopic('alerts_crm_ai', '🤖 AI CRM Intelligence', implode("\n", $lines), [
                'silent' => false,
            ]);
        } catch (\Throwable $e) {
            error_log("TelegramService::notifyCrmVipAlert error: " . $e->getMessage());
        }
    }

    public static function sendDailyCrmExecutiveBriefing(array $briefing, array $kpis = []): bool
    {
        try {
            if (!self::isConfigured()) {
                return false;
            }
            $headline = trim((string)($briefing['headline'] ?? 'Daily CRM Executive Briefing'));
            $summary = trim((string)($briefing['summary'] ?? ''));
            $planCallout = trim((string)($briefing['plan_focus_callout'] ?? ''));
            $priorities = is_array($briefing['priorities'] ?? null) ? $briefing['priorities'] : [];

            $lines = [
                "✨ <b>" . self::escapeHtml($headline) . "</b>",
                "",
                self::formatPlainText($summary),
            ];

            if (!empty($kpis)) {
                $lines[] = "";
                $lines[] = "<b>📊 Key Metrics</b>";
                $lines[] = "• Paid Plans: <b>" . (int)($kpis['paid_plan_users'] ?? 0) . "</b> (" . number_format((float)($kpis['plan_conversion_rate'] ?? 0), 1) . "% conv)";
                $lines[] = "• Plan-Ready Leads: <b>" . (int)($kpis['ready_for_plan_count'] ?? 0) . "</b> ($" . number_format((float)($kpis['ready_for_plan_wallet'] ?? 0), 0) . " in wallets)";
                $lines[] = "• Net Deposits (30d): <b>$" . number_format((float)($kpis['period_net_deposits'] ?? 0), 2) . "</b>";
                $lines[] = "• Pending Reviews: " . (int)($kpis['pending_deposits_count'] ?? 0) . " dep · " . (int)($kpis['pending_withdrawals_count'] ?? 0) . " wd · " . (int)($kpis['pending_kyc_count'] ?? 0) . " KYC";
                $lines[] = "• Dormant (14d+): " . (int)($kpis['dormant_traders_14d'] ?? 0) . " · Expiring Plans: " . (int)($kpis['expiring_plans_5d'] ?? 0);
            }

            if ($planCallout !== '') {
                $lines[] = "";
                $lines[] = "🎯 <b>Plan Focus:</b> " . self::formatPlainText($planCallout);
            }

            if (!empty($priorities)) {
                $lines[] = "";
                $lines[] = "<b>Top Priorities Today</b>";
                foreach (array_slice($priorities, 0, 5) as $p) {
                    $lines[] = "• " . self::formatPlainText((string)$p);
                }
            }

            $res = self::sendToTopic('alerts_crm_ai', '🤖 AI CRM Intelligence', implode("\n", $lines), [
                'silent' => false,
            ]);
            return !empty($res['ok']);
        } catch (\Throwable $e) {
            error_log("TelegramService::sendDailyCrmExecutiveBriefing error: " . $e->getMessage());
            return false;
        }
    }

    public static function notifyFromNotificationService(int $userId, string $type, string $title, string $message): void
    {
        try {
            if (!self::isConfigured()) {
                return;
            }
            if (strtolower(trim($type)) === 'admin_message') {
                return;
            }
            if ($userId > 0 && self::shouldSuppressUserTelegramAlert($userId)) {
                return;
            }
            // Skip automated registration welcome copy so Telegram stays noise-free
            if (preg_match('/^welcome to /i', trim($title))) {
                return;
            }
            $haystack = strtolower($title . ' ' . $message);
            if (preg_match('/deposit|withdraw|payment|transfer|plan|referral/', $haystack)) {
                $category = 'payments';
            } elseif (preg_match('/trade|bot|automation|options|cfd|leverage/', $haystack)) {
                $category = 'trading';
            } else {
                $category = 'users';
            }

            self::notifyUserAction($category, $title, $message, $userId);
        } catch (\Throwable $e) {
            error_log("TelegramService::notifyFromNotificationService error: " . $e->getMessage());
        }
    }

    private static function setActiveDmSession(string $chatId, int $sessionId, ?int $userId = null): void
    {
        if ($sessionId <= 0) {
            return;
        }
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $topicKey = '__active_dm_session__';
            $title = 'Active DM Session';
            $now = gmdate('Y-m-d H:i:s');
            $stmt = $conn->prepare(
                "INSERT INTO telegram_topics (chat_id, topic_key, thread_id, title, session_id, user_id, persona_id, is_closed, created_at, updated_at)
                 VALUES (?, ?, 0, ?, ?, ?, NULL, 0, ?, ?)
                 ON DUPLICATE KEY UPDATE session_id = VALUES(session_id), user_id = VALUES(user_id), is_closed = 0, updated_at = VALUES(updated_at)"
            );
            if ($stmt) {
                $stmt->bind_param("sssiiss", $chatId, $topicKey, $title, $sessionId, $userId, $now, $now);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log("TelegramService::setActiveDmSession error: " . $e->getMessage());
        }
    }

    private static function clearActiveDmSession(string $chatId, ?int $onlyIfSessionId = null): void
    {
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $topicKey = '__active_dm_session__';
            if ($onlyIfSessionId !== null && $onlyIfSessionId > 0) {
                $stmt = $conn->prepare("DELETE FROM telegram_topics WHERE chat_id = ? AND topic_key = ? AND session_id = ?");
                if ($stmt) {
                    $stmt->bind_param("ssi", $chatId, $topicKey, $onlyIfSessionId);
                    $stmt->execute();
                    $stmt->close();
                }
            } else {
                $stmt = $conn->prepare("DELETE FROM telegram_topics WHERE chat_id = ? AND topic_key = ?");
                if ($stmt) {
                    $stmt->bind_param("ss", $chatId, $topicKey);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        } catch (\Throwable $e) {
            error_log("TelegramService::clearActiveDmSession error: " . $e->getMessage());
        }
    }

    private static function getActiveDmSession(string $chatId): int
    {
        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $topicKey = '__active_dm_session__';
            $stmt = $conn->prepare("SELECT session_id FROM telegram_topics WHERE chat_id = ? AND topic_key = ? AND session_id IS NOT NULL LIMIT 1");
            if (!$stmt) return 0;
            $stmt->bind_param("ss", $chatId, $topicKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $sid = (int)($row['session_id'] ?? 0);
            if ($sid <= 0) {
                return 0;
            }
            $sess = ChatService::getSessionById($sid);
            if ($sess && empty($sess['admin_ended']) && ($sess['handler_type'] ?? 'bot') === 'human') {
                return $sid;
            }
            return 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private static function buildSessionButtons(int $sessionId, bool $isHuman = false, string $topicUrl = ''): array
    {
        $rows = [];
        if ($topicUrl !== '') {
            $rows[] = [
                ['text' => '💬 Open Chat Thread', 'url' => $topicUrl],
            ];
        }
        $rows[] = [
            ['text' => $isHuman ? '👤 Switch Persona' : '👤 Select Persona & Join', 'callback_data' => "pick_persona:{$sessionId}"],
            ['text' => 'ℹ️ Client Info', 'callback_data' => "client_info:{$sessionId}"],
        ];
        if ($isHuman) {
            $rows[] = [
                ['text' => '🤖 Return to Andy AI', 'callback_data' => "handback_bot:{$sessionId}"],
                ['text' => '🛑 End Chat Completely', 'callback_data' => "end_session:{$sessionId}"],
            ];
        } else {
            $rows[] = [
                ['text' => '🛑 End Chat Completely', 'callback_data' => "end_session:{$sessionId}"],
            ];
        }
        return ['inline_keyboard' => $rows];
    }

    public static function onChatMessageSaved(array $payload): void
    {
        try {
            if (!self::isConfigured()) {
                return;
            }

            // Prevent echo loops, welcome/greeting noise, admin/excluded users, and 0-user-message bot messages
            $sender = (string)($payload['sender'] ?? '');
            $meta = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
            $sessionId = (int)($payload['session_id'] ?? 0);
            if ($sessionId <= 0) {
                return;
            }

            $session = ChatService::getSessionById($sessionId);
            if (!$session) {
                return;
            }

            $userId = !empty($session['user_id']) ? (int)$session['user_id'] : null;
            $checkPayload = $payload;
            if (!isset($checkPayload['user_id']) && $userId) {
                $checkPayload['user_id'] = $userId;
            }

            $conn = Database::ensureConnection();
            $userMsgCount = -1;
            $event = (string)($meta['event'] ?? '');
            if ($sender === 'bot' || ($sender === 'system' && !in_array($event, ['agent_joined', 'handback_to_bot'], true))) {
                $cntStmt = $conn->prepare("SELECT COUNT(*) AS c FROM chat_messages WHERE session_id = ? AND sender = 'user'");
                if ($cntStmt) {
                    $cntStmt->bind_param("i", $sessionId);
                    $cntStmt->execute();
                    $cntRow = $cntStmt->get_result()->fetch_assoc();
                    $cntStmt->close();
                    $userMsgCount = (int)($cntRow['c'] ?? 0);
                }
            }

            if (self::shouldSuppressChatTelegramMessage($checkPayload, $userMsgCount)) {
                return;
            }

            $isGuest = !$userId;
            $clientName = $isGuest
                ? trim((string)($session['guest_name'] ?? '')) ?: 'Guest'
                : self::getUserLabel($userId);
            $clientDisplay = $isGuest && !empty($session['guest_email'])
                ? "{$clientName} ({$session['guest_email']})"
                : ($isGuest ? "Guest #{$sessionId}" : $clientName);

            $topicKey = 'chat_session_' . $sessionId;
            $shortName = mb_substr($isGuest ? ($session['guest_name'] ?? 'Guest') : (explode(' (', $clientName)[0] ?? 'Client'), 0, 32);
            $topicTitle = "💬 {$shortName} (#{$sessionId})";

            $hasOpenEscalation = false;
            $eStmt = $conn->prepare("SELECT id FROM chat_escalations WHERE session_id = ? AND status IN ('open', 'claimed') LIMIT 1");
            if ($eStmt) {
                $eStmt->bind_param("i", $sessionId);
                $eStmt->execute();
                $hasOpenEscalation = (bool)$eStmt->get_result()->fetch_assoc();
                $eStmt->close();
            }

            $isHuman = (($session['handler_type'] ?? 'bot') === 'human');

            if ($sender === 'system') {
                $event = (string)($meta['event'] ?? '');
                if ($event === 'agent_joined') {
                    $pName = (string)($meta['persona_name'] ?? ($payload['persona_name'] ?? 'Support Agent'));
                    $text = "🎧 <b>" . self::escapeHtml($pName) . "</b> joined <code>#S{$sessionId}</code> from Web CRM";
                    $btnHuman = true;
                } elseif ($event === 'handback_to_bot') {
                    $text = "🤖 Handed <code>#S{$sessionId}</code> back to <b>Andy AI</b> from Web CRM";
                    $btnHuman = false;
                } else {
                    $text = "ℹ️ " . self::formatPlainText(self::truncate((string)($payload['message'] ?? ''), 500)) . " • <code>#S{$sessionId}</code>";
                    $btnHuman = $isHuman;
                }
                self::sendToTopic($topicKey, $topicTitle, $text, [
                    'silent'       => true,
                    'session_id'   => $sessionId,
                    'user_id'      => $userId,
                    'reply_markup' => self::buildSessionButtons($sessionId, $btnHuman),
                ]);
                return;
            }

            $isDirectToAdmin = ($sender === 'user') && ($isHuman || $hasOpenEscalation);
            $silent = !$isDirectToAdmin;

            if ($sender === 'user') {
                $badge = $isDirectToAdmin ? '🔔 <b>Client (Direct to Admin)</b>' : '👤 <b>Client (to Andy AI)</b>';
            } elseif ($sender === 'bot') {
                $badge = '🤖 <b>Andy AI</b>';
            } elseif ($sender === 'admin') {
                $personaName = (string)($payload['persona_name'] ?? 'Support Agent');
                $badge = '🎧 <b>' . self::escapeHtml($personaName) . ' (Web CRM)</b>';
            } else {
                $badge = 'ℹ️ <b>System</b>';
            }

            $msgText = self::formatPlainText(self::truncate((string)($payload['message'] ?? ''), 2500));
            $lines = [
                "{$badge} • <code>#S{$sessionId}</code>",
                "<b>From:</b> " . self::escapeHtml($clientDisplay),
                "",
                $msgText,
            ];
            if (!empty($meta['attachment']['url'])) {
                $attUrl = rtrim(WebhookHelper::getBackendBaseUrl(), '/') . '/' . ltrim((string)$meta['attachment']['url'], '/');
                $lines[] = "\n📎 <a href=\"" . self::escapeHtml($attUrl) . "\">" . self::escapeHtml((string)($meta['attachment']['name'] ?? 'Attachment')) . "</a>";
            }

            $options = [
                'silent'     => $silent,
                'session_id' => $sessionId,
                'user_id'    => $userId,
            ];
            if ($sender === 'user') {
                $options['reply_markup'] = self::buildSessionButtons($sessionId, $isHuman);
            }

            self::sendToTopic($topicKey, $topicTitle, implode("\n", $lines), $options);
        } catch (\Throwable $e) {
            error_log("TelegramService::onChatMessageSaved error: " . $e->getMessage());
        }
    }

    public static function onEscalationCreated(array $escalation, array $transcript = []): void
    {
        try {
            if (!self::isConfigured()) {
                return;
            }

            $cfg = self::getConfig();
            $sessionId = (int)($escalation['session_id'] ?? 0);
            $userId = !empty($escalation['user_id']) ? (int)$escalation['user_id'] : null;
            $priority = strtoupper((string)($escalation['priority'] ?? 'normal'));
            $pIcon = $priority === 'URGENT' ? '🔴' : ($priority === 'HIGH' ? '🟠' : '🟡');

            $clientLabel = !empty($escalation['user_email'])
                ? (($escalation['user_name'] ?? 'Client') . " ({$escalation['user_email']})")
                : (($escalation['guest_name'] ?? 'Guest Visitor') . (!empty($escalation['guest_email']) ? " ({$escalation['guest_email']})" : ''));

            $lines = [
                "<b>🚨 Escalation from Andy AI [{$pIcon} {$priority}]</b>",
                "<b>Session:</b> <code>#S{$sessionId}</code>",
                "<b>Client:</b> " . self::escapeHtml($clientLabel),
                "<b>Page:</b> " . self::escapeHtml((string)($escalation['page_context'] ?? 'Unknown')),
                "<b>Reason:</b> " . self::formatPlainText((string)($escalation['reason'] ?? 'Assistance requested')),
                "<b>Summary:</b> " . self::formatPlainText((string)($escalation['summary'] ?? '')),
            ];

            $recent = array_slice($transcript, -3);
            if (!empty($recent)) {
                $lines[] = "";
                $lines[] = "<b>Recent messages:</b>";
                foreach ($recent as $m) {
                    $who = ($m['sender'] ?? 'user') === 'user' ? 'Client' : (($m['sender'] ?? '') === 'bot' ? 'Andy' : 'Agent');
                    $txt = self::truncate(trim((string)($m['message'] ?? '')), 180);
                    $lines[] = "• <b>{$who}:</b> " . self::formatPlainText($txt);
                }
            }

            $topicUrl = '';
            if (self::isForumReady($cfg['chat_id'])) {
                $topicInfo = self::ensureSessionTopic($cfg['chat_id'], $sessionId, false);
                $topicUrl = (string)($topicInfo['url'] ?? '');
            }

            $markup = self::buildSessionButtons($sessionId, false, $topicUrl);
            $html = implode("\n", $lines);

            // 1. Audible alert in Escalations topic (with 1-tap Open Chat Thread button!)
            self::sendToTopic('alerts_escalations', '🚨 Escalations & Support', $html, [
                'silent'       => false,
                'session_id'   => $sessionId,
                'user_id'      => $userId,
                'reply_markup' => $markup,
            ]);

            // 2. Also ping inside the session's Forum Topic when Forum Topics are active
            if ($topicUrl !== '' || self::isForumReady($cfg['chat_id'])) {
                $shortName = mb_substr(explode(' (', $clientLabel)[0] ?: 'Client', 0, 32);
                self::sendToTopic("chat_session_{$sessionId}", "💬 {$shortName} (#{$sessionId})", $html, [
                    'silent'       => false,
                    'session_id'   => $sessionId,
                    'user_id'      => $userId,
                    'reply_markup' => self::buildSessionButtons($sessionId, false, ''),
                ]);
            }
        } catch (\Throwable $e) {
            error_log("TelegramService::onEscalationCreated error: " . $e->getMessage());
        }
    }

    // ─────────────────────────────────────────────────
    // Incoming Webhook Handler
    // ─────────────────────────────────────────────────

    public static function handleWebhook(): void
    {
        $cfg = self::getConfig();
        if ($cfg['bot_token'] === '' || $cfg['chat_id'] === '') {
            http_response_code(200);
            echo json_encode(['ok' => true, 'ignored' => 'not_configured']);
            return;
        }

        // Verify secret token header
        if ($cfg['webhook_secret'] !== '') {
            $incomingSecret = WebhookHelper::getHeader('X-Telegram-Bot-Api-Secret-Token');
            if ($incomingSecret === '' || !hash_equals($cfg['webhook_secret'], $incomingSecret)) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Invalid webhook secret']);
                return;
            }
        }

        $update = json_decode(file_get_contents('php://input'), true);
        if (!is_array($update)) {
            http_response_code(200);
            echo json_encode(['ok' => true]);
            return;
        }

        try {
            if (!empty($update['callback_query'])) {
                self::handleCallbackQuery($update['callback_query'], $cfg['chat_id']);
            } elseif (!empty($update['message'])) {
                self::handleIncomingMessage($update['message'], $cfg['chat_id']);
            }
        } catch (\Throwable $e) {
            error_log("TelegramService::handleWebhook error: " . $e->getMessage());
        }

        http_response_code(200);
        echo json_encode(['ok' => true]);
    }

    private static function sendReply(string $chatId, ?int $threadId, string $html, array $options = []): void
    {
        $params = [
            'chat_id'                  => $chatId,
            'text'                     => self::truncate($html, 3900),
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
            'disable_notification'     => !empty($options['silent']),
        ];
        if ($threadId !== null && $threadId > 0) {
            $params['message_thread_id'] = $threadId;
        }
        if (!empty($options['reply_markup'])) {
            $params['reply_markup'] = $options['reply_markup'];
        }
        if (!empty($options['reply_to_message_id'])) {
            $params['reply_to_message_id'] = (int)$options['reply_to_message_id'];
        }
        $res = self::apiRequest('sendMessage', $params, 4);
        $sessionId = isset($options['session_id']) ? (int)$options['session_id'] : 0;
        $userId = isset($options['user_id']) ? (int)$options['user_id'] : null;
        if (!empty($res['ok']) && $sessionId > 0 && !empty($res['result']['message_id'])) {
            self::recordMessageMap($chatId, (int)$res['result']['message_id'], $threadId, $sessionId, $userId ?: null);
        }
    }

    private static function handleCallbackQuery(array $cb, string $allowedChatId): void
    {
        $cbId = (string)($cb['id'] ?? '');
        $data = (string)($cb['data'] ?? '');
        $msg = is_array($cb['message'] ?? null) ? $cb['message'] : [];
        $chatId = (string)($msg['chat']['id'] ?? '');
        $chatType = (string)($msg['chat']['type'] ?? '');
        $threadId = isset($msg['message_thread_id']) ? (int)$msg['message_thread_id'] : null;

        if ($chatId !== $allowedChatId) {
            self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Unauthorized chat'], 3);
            return;
        }

        if (preg_match('/^pick_persona:(\d+)$/', $data, $m)) {
            $sessionId = (int)$m[1];
            self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId], 3);
            self::sendPersonaPicker($chatId, $threadId, $sessionId);
            return;
        }

        if (preg_match('/^set_persona:(\d+):(\d+)$/', $data, $m)) {
            $sessionId = (int)$m[1];
            $personaId = (int)$m[2];
            $persona = ChatService::getPersonaById($personaId);
            $session = ChatService::getSessionById($sessionId);
            if (!$persona || !$session) {
                self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Persona or session not found', 'show_alert' => true], 3);
                return;
            }
            if (!empty($session['admin_ended'])) {
                self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => "Session #S{$sessionId} has already ended.", 'show_alert' => true], 3);
                self::sendReply($chatId, $threadId, "⚠️ Session <code>#S{$sessionId}</code> has already ended. Run /chats to open an active conversation.", ['silent' => true]);
                return;
            }
            $userId = !empty($session['user_id']) ? (int)$session['user_id'] : 0;
            $topicInfo = self::ensureSessionTopic($chatId, $sessionId, true);
            $targetThreadId = !empty($topicInfo['thread_id']) ? (int)$topicInfo['thread_id'] : $threadId;
            $topicUrl = (string)($topicInfo['url'] ?? '');

            self::setSessionPersona($chatId, $sessionId, $personaId, $userId ?: null);
            ChatService::adminJoinSession($sessionId, $userId, $personaId, 0, 'telegram');
            if ($chatType === 'private') {
                self::setActiveDmSession($chatId, $sessionId, $userId ?: null);
            }

            self::apiRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => "Joined #S{$sessionId} as {$persona['name']}",
            ], 3);

            $joinedHint = ($targetThreadId !== null && $targetThreadId > 0 && !empty($topicInfo['thread_id']))
                ? "Andy AI is now paused. Reply directly in this thread to message the user."
                : ($chatType === 'private'
                    ? "Andy AI is now paused. Type your reply directly or swipe-reply to any message from this user."
                    : "Andy AI is now paused. Swipe-reply to any message from this user to respond.");
            self::sendReply(
                $chatId,
                $targetThreadId,
                "✅ Joined #S{$sessionId} as <b>" . self::escapeHtml($persona['name']) . "</b> (" . self::escapeHtml($persona['role']) . ").\n{$joinedHint}",
                [
                    'silent'       => true,
                    'session_id'   => $sessionId,
                    'user_id'      => $userId,
                    'reply_markup' => self::buildSessionButtons($sessionId, true, ''),
                ]
            );

            if ($topicUrl !== '' && (int)($threadId ?? 0) !== (int)$targetThreadId) {
                self::sendReply(
                    $chatId,
                    $threadId,
                    "✅ Joined #S{$sessionId} as <b>" . self::escapeHtml($persona['name']) . "</b>. Tap below to open the chat thread:",
                    [
                        'silent'       => true,
                        'session_id'   => $sessionId,
                        'user_id'      => $userId,
                        'reply_markup' => ['inline_keyboard' => [[['text' => '💬 Open Chat Thread', 'url' => $topicUrl]]]],
                    ]
                );
            }
            return;
        }

        if (preg_match('/^set_default_persona:(\d+)$/', $data, $m)) {
            $personaId = (int)$m[1];
            $persona = ChatService::getPersonaById($personaId);
            if (!$persona) {
                self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Persona not found', 'show_alert' => true], 3);
                return;
            }
            self::setDefaultPersona($chatId, $personaId);
            self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => "Default set: {$persona['name']}"], 3);
            self::sendReply($chatId, $threadId, "✅ Default Telegram reply persona set to <b>" . self::escapeHtml($persona['name']) . "</b> (" . self::escapeHtml($persona['role']) . ").", ['silent' => true]);
            return;
        }

        if (preg_match('/^client_info:(\d+)$/', $data, $m)) {
            $sessionId = (int)$m[1];
            self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId], 3);
            self::sendClientInfo($chatId, $threadId, $sessionId);
            return;
        }

        if (preg_match('/^handback_bot:(\d+)$/', $data, $m)) {
            $sessionId = (int)$m[1];
            self::handbackSessionToAndy($chatId, $threadId, $sessionId);
            self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => "Returned #S{$sessionId} to Andy AI"], 3);
            return;
        }

        if (preg_match('/^end_session:(\d+)$/', $data, $m)) {
            $sessionId = (int)$m[1];
            self::endSessionFromTelegram($chatId, $threadId, $sessionId);
            self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => "Session #S{$sessionId} ended completely"], 3);
            return;
        }

        self::apiRequest('answerCallbackQuery', ['callback_query_id' => $cbId], 3);
    }

    private static function handleIncomingMessage(array $msg, string $allowedChatId): void
    {
        if (!empty($msg['from']['is_bot'])) {
            return;
        }

        $chatId = (string)($msg['chat']['id'] ?? '');
        $chatType = (string)($msg['chat']['type'] ?? '');
        if ($chatId !== $allowedChatId) {
            return;
        }

        // Auto-handle Telegram upgrading a regular group to a Supergroup (when Topics are turned ON)
        if (!empty($msg['migrate_to_chat_id'])) {
            $newChatId = (string)$msg['migrate_to_chat_id'];
            ApiKeysService::setEnvValue('TELEGRAM_CHAT_ID', $newChatId);
            $newMeta = self::getChatMeta($newChatId, true);
            $modeNote = !empty($newMeta['is_forum']) && !empty($newMeta['can_manage_topics'])
                ? 'Auto-Threads are now active ✅'
                : 'Make sure Topics are ON and the bot has "Manage Topics" admin permission.';
            self::sendReply(
                $newChatId,
                null,
                "<b>✅ Group upgraded to Supergroup!</b>\nUpdated saved Chat ID automatically to <code>{$newChatId}</code>.\n{$modeNote}",
                ['silent' => true]
            );
            return;
        }

        // Refresh chat meta cache immediately if Telegram indicates this group now has Topics
        if (!empty($msg['chat']['is_forum']) || !empty($msg['message_thread_id'])) {
            $cachedMeta = self::loadChatMetaCache($chatId, false);
            if ($cachedMeta === null || empty($cachedMeta['is_forum'])) {
                self::getChatMeta($chatId, true);
            }
        }

        $text = trim((string)($msg['text'] ?? ($msg['caption'] ?? '')));
        if ($text === '') {
            return;
        }

        $threadId = isset($msg['message_thread_id']) ? (int)$msg['message_thread_id'] : null;
        $replyToId = isset($msg['reply_to_message']['message_id']) ? (int)$msg['reply_to_message']['message_id'] : null;
        $replyToText = (string)($msg['reply_to_message']['text'] ?? ($msg['reply_to_message']['caption'] ?? ''));
        $msgId = isset($msg['message_id']) ? (int)$msg['message_id'] : null;

        // Slash commands (support /cmd@BotUsername)
        if ($text[0] === '/') {
            $parts = preg_split('/\s+/', $text, 2);
            $cmd = strtolower((string)preg_replace('/@.+$/', '', $parts[0]));
            $arg = trim((string)($parts[1] ?? ''));

            switch ($cmd) {
                case '/stats':
                    self::sendStats($chatId, $threadId);
                    return;
                case '/pending':
                    self::sendPending($chatId, $threadId);
                    return;
                case '/chats':
                    self::sendActiveChats($chatId, $threadId);
                    return;
                case '/personas':
                case '/persona':
                    $sid = ctype_digit($arg) ? (int)$arg : self::resolveSessionId($chatId, $threadId, $replyToId, $text, $replyToText, $chatType)['session_id'];
                    self::sendPersonaPicker($chatId, $threadId, $sid);
                    return;
                case '/join':
                    $sid = ctype_digit($arg) ? (int)$arg : self::resolveSessionId($chatId, $threadId, $replyToId, $text, $replyToText, $chatType)['session_id'];
                    if ($sid <= 0) {
                        self::sendReply($chatId, $threadId, "Open a chat topic, swipe-reply to a chat message, or use <code>/join 123</code>.", ['silent' => true]);
                        return;
                    }
                    $session = ChatService::getSessionById($sid);
                    if (!$session) {
                        self::sendReply($chatId, $threadId, "Session <code>#S{$sid}</code> not found.", ['silent' => true]);
                        return;
                    }
                    if (!empty($session['admin_ended'])) {
                        self::sendReply($chatId, $threadId, "⚠️ Session <code>#S{$sid}</code> has already ended. Run /chats to open an active conversation.", ['silent' => true]);
                        return;
                    }
                    $userId = !empty($session['user_id']) ? (int)$session['user_id'] : 0;
                    $topicInfo = self::ensureSessionTopic($chatId, $sid, true);
                    $targetThreadId = !empty($topicInfo['thread_id']) ? (int)$topicInfo['thread_id'] : $threadId;
                    $topicUrl = (string)($topicInfo['url'] ?? '');
                    $personaId = self::resolvePersonaForSession($chatId, $sid, $userId, $session);
                    $join = ChatService::adminJoinSession($sid, $userId, $personaId, 0, 'telegram');
                    if ($chatType === 'private') {
                        self::setActiveDmSession($chatId, $sid, $userId ?: null);
                    }
                    $persona = ChatService::getPersonaById((int)$join['persona_id']);
                    self::sendReply($chatId, $targetThreadId, "✅ Took over #S{$sid} as <b>" . self::escapeHtml($persona['name'] ?? 'Support Agent') . "</b>. Andy AI is paused.", [
                        'silent'       => true,
                        'session_id'   => $sid,
                        'user_id'      => $userId,
                        'reply_markup' => self::buildSessionButtons($sid, true, ''),
                    ]);
                    if ($topicUrl !== '' && (int)($threadId ?? 0) !== (int)$targetThreadId) {
                        self::sendReply($chatId, $threadId, "✅ Took over #S{$sid}. Tap below to open the thread:", [
                            'silent'       => true,
                            'session_id'   => $sid,
                            'user_id'      => $userId,
                            'reply_markup' => ['inline_keyboard' => [[['text' => '💬 Open Chat Thread', 'url' => $topicUrl]]]],
                        ]);
                    }
                    return;
                case '/ai':
                    $sid = ctype_digit($arg) ? (int)$arg : self::resolveSessionId($chatId, $threadId, $replyToId, $text, $replyToText, $chatType)['session_id'];
                    if ($sid <= 0) {
                        self::sendReply($chatId, $threadId, "Open a chat topic, swipe-reply to a chat message, or use <code>/ai 123</code>.", ['silent' => true]);
                        return;
                    }
                    self::handbackSessionToAndy($chatId, $threadId, $sid);
                    return;
                case '/end':
                    $sid = ctype_digit($arg) ? (int)$arg : self::resolveSessionId($chatId, $threadId, $replyToId, $text, $replyToText, $chatType)['session_id'];
                    if ($sid <= 0) {
                        self::sendReply($chatId, $threadId, "Open a chat topic, swipe-reply to a chat message, or use <code>/end 123</code>.", ['silent' => true]);
                        return;
                    }
                    self::endSessionFromTelegram($chatId, $threadId, $sid);
                    return;
                case '/info':
                    $sid = ctype_digit($arg) ? (int)$arg : self::resolveSessionId($chatId, $threadId, $replyToId, $text, $replyToText, $chatType)['session_id'];
                    if ($sid <= 0) {
                        self::sendReply($chatId, $threadId, "Open a chat topic, swipe-reply to a chat message, or use <code>/info 123</code>.", ['silent' => true]);
                        return;
                    }
                    self::sendClientInfo($chatId, $threadId, $sid);
                    return;
                case '/help':
                case '/start':
                    self::sendHelp($chatId, $threadId);
                    return;
                default:
                    return;
            }
        }

        // Non-command message: check if it maps to a live chat session
        $resolved = self::resolveSessionId($chatId, $threadId, $replyToId, $text, $replyToText, $chatType);
        $sessionId = $resolved['session_id'];
        $cleanText = $resolved['clean_text'];

        if ($sessionId <= 0 || $cleanText === '') {
            // Silently ignore normal admin group chatter
            return;
        }

        $session = ChatService::getSessionById($sessionId);
        if (!$session) {
            return;
        }
        if (!empty($session['admin_ended'])) {
            self::sendReply($chatId, $threadId, "⚠️ Session <code>#S{$sessionId}</code> has already ended. Check /chats for active sessions.", ['silent' => true]);
            return;
        }

        $userId = !empty($session['user_id']) ? (int)$session['user_id'] : 0;
        $personaId = self::resolvePersonaForSession($chatId, $sessionId, $userId, $session);

        $join = ChatService::adminJoinSession($sessionId, $userId, $personaId, 0, 'telegram');
        if ($chatType === 'private') {
            self::setActiveDmSession($chatId, $sessionId, $userId ?: null);
        }
        $resolvedPersonaId = (int)$join['persona_id'];
        $wasBot = (($join['previous_handler'] ?? 'bot') === 'bot');

        $saved = ChatService::sendMessage($userId, $resolvedPersonaId, 'admin', $cleanText, $sessionId, ['source' => 'telegram']);
        $saved['handler_type'] = 'human';
        $saved['priority_takeover'] = true;
        $saved['previous_handler'] = $join['previous_handler'];
        $saved['was_user_closed'] = $join['was_user_closed'];
        $saved['history'] = ChatService::getSessionMessages($sessionId, 120);

        WebSocketNotificationQueue::queueChatMessage($saved);

        // Immediate non-blocking visual confirmation on admin's message in Telegram
        if ($msgId !== null && $msgId > 0) {
            self::apiRequest('setMessageReaction', [
                'chat_id'    => $chatId,
                'message_id' => $msgId,
                'reaction'   => [['type' => 'emoji', 'emoji' => '👍']],
            ], 3);
        }

        if ($wasBot) {
            $personaName = (string)($saved['persona_name'] ?? 'Support Agent');
            self::sendReply($chatId, $threadId, "✅ Sent as <b>" . self::escapeHtml($personaName) . "</b> (took over from Andy AI) → <code>#S{$sessionId}</code>", [
                'silent'              => true,
                'reply_to_message_id' => $msgId,
                'session_id'          => $sessionId,
                'user_id'             => $userId,
                'reply_markup'        => self::buildSessionButtons($sessionId, true, ''),
            ]);
        }
    }

    private static function resolveSessionId(
        string $chatId,
        ?int $threadId,
        ?int $replyToId,
        string $text,
        string $replyToText = '',
        string $chatType = ''
    ): array {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        // 1. Check Forum Topic mapping
        if ($threadId !== null && $threadId > 0) {
            $stmt = $conn->prepare("SELECT session_id FROM telegram_topics WHERE chat_id = ? AND thread_id = ? AND session_id IS NOT NULL LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("si", $chatId, $threadId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row && (int)$row['session_id'] > 0) {
                    return ['session_id' => (int)$row['session_id'], 'clean_text' => $text];
                }
            }
        }

        // 2. Check swipe-reply mapping
        if ($replyToId !== null && $replyToId > 0) {
            $stmt = $conn->prepare("SELECT session_id FROM telegram_message_map WHERE chat_id = ? AND telegram_message_id = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("si", $chatId, $replyToId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row && (int)$row['session_id'] > 0) {
                    return ['session_id' => (int)$row['session_id'], 'clean_text' => $text];
                }
            }
        }

        // 2b. Check "#S123" inside the message being replied to
        if ($replyToText !== '' && preg_match('/#S(\d+)\b/i', $replyToText, $rm)) {
            return ['session_id' => (int)$rm[1], 'clean_text' => $text];
        }

        // 3. Check explicit "#S123 message" or "#123 message" prefix
        if (preg_match('/^#S?(\d+)\s+(.+)$/is', $text, $m)) {
            return ['session_id' => (int)$m[1], 'clean_text' => trim($m[2])];
        }

        // 4. Private DM fallback: use last joined active session
        if ($chatType === 'private') {
            $dmSid = self::getActiveDmSession($chatId);
            if ($dmSid > 0) {
                return ['session_id' => $dmSid, 'clean_text' => $text];
            }
        }

        return ['session_id' => 0, 'clean_text' => $text];
    }

    private static function resolvePersonaForSession(string $chatId, int $sessionId, int $userId, array $session): int
    {
        $selected = self::getSessionSelectedPersonaId($chatId, $sessionId);
        if ($selected && $selected > 0) {
            return $selected;
        }
        $sessPid = (int)($session['persona_id'] ?? 0);
        if ($sessPid > 0) {
            return $sessPid;
        }
        $defaultPid = self::getDefaultPersonaId($chatId);
        if ($defaultPid && $defaultPid > 0) {
            return $defaultPid;
        }
        return ChatService::resolveActivePersonaId($userId, 0);
    }

    private static function sendPersonaPicker(string $chatId, ?int $threadId, int $sessionId = 0): void
    {
        $personas = ChatService::getPersonas();
        if (empty($personas)) {
            self::sendReply($chatId, $threadId, "No support personas found. Create personas in Admin → CRM Dashboard first.", ['silent' => true]);
            return;
        }

        $buttons = [];
        foreach ($personas as $p) {
            $pid = (int)$p['id'];
            $label = trim($p['name'] . (!empty($p['role']) ? " ({$p['role']})" : ''));
            $cb = $sessionId > 0 ? "set_persona:{$sessionId}:{$pid}" : "set_default_persona:{$pid}";
            $buttons[] = [['text' => mb_substr("👤 {$label}", 0, 60), 'callback_data' => $cb]];
        }

        $header = $sessionId > 0
            ? "<b>Select persona for <code>#S{$sessionId}</code>:</b>\nChoosing a persona will take over this chat from Andy AI."
            : "<b>Select default persona for Telegram replies:</b>";

        self::sendReply($chatId, $threadId, $header, [
            'silent'       => true,
            'session_id'   => $sessionId,
            'reply_markup' => ['inline_keyboard' => $buttons],
        ]);
    }

    private static function handbackSessionToAndy(string $chatId, ?int $threadId, int $sessionId): void
    {
        $session = ChatService::getSessionById($sessionId);
        if (!$session) {
            self::sendReply($chatId, $threadId, "Session <code>#S{$sessionId}</code> not found.", ['silent' => true]);
            return;
        }
        if (!empty($session['admin_ended'])) {
            self::sendReply($chatId, $threadId, "⚠️ Session <code>#S{$sessionId}</code> is already ended.", ['silent' => true]);
            return;
        }

        $userId = !empty($session['user_id']) ? (int)$session['user_id'] : 0;
        ChatService::adminHandbackToAndy($sessionId, $userId, 0, 'telegram');
        self::clearActiveDmSession($chatId, $sessionId);

        self::sendReply(
            $chatId,
            $threadId,
            "🤖 Handed <code>#S{$sessionId}</code> back to <b>Andy AI</b>. Chat history is preserved and Andy will handle the client's next message.",
            [
                'silent'       => true,
                'session_id'   => $sessionId,
                'user_id'      => $userId,
                'reply_markup' => self::buildSessionButtons($sessionId, false, ''),
            ]
        );
    }

    private static function endSessionFromTelegram(string $chatId, ?int $threadId, int $sessionId): void
    {
        $session = ChatService::getSessionById($sessionId);
        if (!$session) {
            self::sendReply($chatId, $threadId, "Session <code>#S{$sessionId}</code> not found.", ['silent' => true]);
            return;
        }

        $userId = !empty($session['user_id']) ? (int)$session['user_id'] : 0;
        $personaId = (int)($session['persona_id'] ?? 0);
        $ended = ChatService::adminEndSession($sessionId, $userId, $personaId);
        WebSocketNotificationQueue::queueChatEnded($ended);
        self::clearActiveDmSession($chatId, $sessionId);

        $storedThreadId = self::getStoredSessionThreadId($chatId, $sessionId);

        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $topicKey = 'chat_session_' . $sessionId;
        $stmt = $conn->prepare("UPDATE telegram_topics SET is_closed = 1, updated_at = NOW() WHERE chat_id = ? AND topic_key = ?");
        if ($stmt) {
            $stmt->bind_param("ss", $chatId, $topicKey);
            $stmt->execute();
            $stmt->close();
        }

        if ($storedThreadId && $storedThreadId > 0 && self::isForumReady($chatId)) {
            self::apiRequest('closeForumTopic', [
                'chat_id'           => $chatId,
                'message_thread_id' => $storedThreadId,
            ], 3);
        }

        self::sendReply($chatId, $threadId, "🛑 Session <code>#S{$sessionId}</code> completely ended. The user's chat has been closed and reset.", [
            'silent'     => true,
            'session_id' => $sessionId,
            'user_id'    => $userId,
        ]);
    }

    private static function sendClientInfo(string $chatId, ?int $threadId, int $sessionId): void
    {
        $session = ChatService::getSessionById($sessionId);
        if (!$session) {
            self::sendReply($chatId, $threadId, "Session <code>#S{$sessionId}</code> not found.", ['silent' => true]);
            return;
        }

        if (empty($session['user_id'])) {
            $lines = [
                "<b>ℹ️ Guest Session <code>#S{$sessionId}</code></b>",
                "<b>Name:</b> " . self::escapeHtml((string)($session['guest_name'] ?? 'Guest')),
                "<b>Email:</b> " . self::escapeHtml((string)($session['guest_email'] ?? 'Not provided')),
                "<b>Page:</b> " . self::escapeHtml((string)($session['last_page'] ?? 'Unknown')),
                "<b>Handler:</b> " . strtoupper((string)($session['handler_type'] ?? 'bot')),
            ];
            self::sendReply($chatId, $threadId, implode("\n", $lines), [
                'silent'     => true,
                'session_id' => $sessionId,
            ]);
            return;
        }

        $ctx = ChatService::getFullUserContextForAndy((int)$session['user_id']);
        $wallet = number_format((float)($ctx['wallet_balance'] ?? 0), 2);
        $optBal = number_format((float)($ctx['options_balance'] ?? 0), 2);
        $cfdBal = number_format((float)($ctx['cfd_balance'] ?? 0), 2);
        $activePlan = $ctx['active_plan_detail'] ?? null;
        $planText = $activePlan
            ? ucfirst((string)$activePlan['plan_slug']) . ' ($' . number_format((float)$activePlan['balance'], 2) . ')'
            : 'Free / None';

        $lines = [
            "<b>ℹ️ Client Info — <code>#S{$sessionId}</code></b>",
            "<b>Name:</b> " . self::escapeHtml((string)($ctx['name'] ?? 'Client')),
            "<b>Email:</b> " . self::escapeHtml((string)($ctx['email'] ?? '')),
            "<b>Central Wallet:</b> \${$wallet}",
            "<b>Options Real:</b> \${$optBal} | <b>CFDs Real:</b> \${$cfdBal}",
            "<b>Active Plan:</b> " . self::escapeHtml($planText),
            "<b>KYC:</b> Basic " . (!empty($ctx['basic_kyc_completed']) ? '✅' : '❌')
                . " | POI: " . self::escapeHtml((string)($ctx['poi_status'] ?? 'unverified'))
                . " | POA: " . self::escapeHtml((string)($ctx['poa_status'] ?? 'unverified')),
            "<b>Pending Withdrawals:</b> " . (int)($ctx['pending_withdrawals'] ?? 0),
            "<b>Handler:</b> " . strtoupper((string)($session['handler_type'] ?? 'bot')),
        ];
        self::sendReply($chatId, $threadId, implode("\n", $lines), [
            'silent'       => true,
            'session_id'   => $sessionId,
            'user_id'      => (int)$session['user_id'],
            'reply_markup' => self::buildSessionButtons($sessionId, ($session['handler_type'] ?? 'bot') === 'human'),
        ]);
    }

    private static function sendStats(string $chatId, ?int $threadId): void
    {
        $conn = Database::ensureConnection();
        $usersCount = (int)($conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'user'")->fetch_assoc()['c'] ?? 0);
        $depRow = @$conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM payments WHERE status = 'pending' AND type = 'credit'")?->fetch_assoc() ?: ['c' => 0, 's' => 0];
        $wdRow = @$conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM pending_withdrawals")?->fetch_assoc() ?: ['c' => 0, 's' => 0];
        $kycCount = (int)(@$conn->query("SELECT COUNT(*) AS c FROM users WHERE (poi_submitted_at IS NOT NULL AND poi_status = 'unverified') OR (poa_submitted_at IS NOT NULL AND poa_status = 'unverified')")?->fetch_assoc()['c'] ?? 0);
        $escCount = (int)(@$conn->query("SELECT COUNT(*) AS c FROM chat_escalations WHERE status IN ('open','claimed')")?->fetch_assoc()['c'] ?? 0);
        $chatCount = (int)(@$conn->query("SELECT COUNT(*) AS c FROM chat_sessions WHERE admin_ended = 0")?->fetch_assoc()['c'] ?? 0);

        $platformName = self::getPlatformName();
        $lines = [
            "<b>📊 {$platformName} Live Stats</b>",
            "• <b>Total Users:</b> {$usersCount}",
            "• <b>Pending Deposits:</b> " . (int)$depRow['c'] . " ($" . number_format((float)$depRow['s'], 2) . ")",
            "• <b>Pending Withdrawals:</b> " . (int)$wdRow['c'] . " ($" . number_format((float)$wdRow['s'], 2) . ")",
            "• <b>Pending KYC Reviews:</b> {$kycCount}",
            "• <b>Open Escalations:</b> {$escCount}",
            "• <b>Active Chats:</b> {$chatCount}",
        ];
        self::sendReply($chatId, $threadId, implode("\n", $lines), ['silent' => true]);
    }

    private static function sendPending(string $chatId, ?int $threadId): void
    {
        $conn = Database::ensureConnection();
        $lines = ["<b>⏳ Pending Admin Queue</b>"];

        $deps = @$conn->query("SELECT p.id, p.amount, p.method, u.email FROM payments p LEFT JOIN users u ON u.id = p.user_id WHERE p.status = 'pending' AND p.type = 'credit' ORDER BY p.id DESC LIMIT 8");
        $depLines = [];
        if ($deps) {
            while ($r = $deps->fetch_assoc()) {
                $depLines[] = "• $" . number_format((float)$r['amount'], 2) . " ({$r['method']}) — " . self::escapeHtml((string)($r['email'] ?? 'User'));
            }
        }
        $lines[] = "\n<b>Deposits (" . count($depLines) . "):</b>\n" . (empty($depLines) ? 'None' : implode("\n", $depLines));

        $wds = @$conn->query("SELECT w.id, w.amount, w.coin, w.network, w.bank_name, w.upi_id, u.email FROM pending_withdrawals w LEFT JOIN users u ON u.id = w.user_id ORDER BY w.id DESC LIMIT 8");
        $wdLines = [];
        if ($wds) {
            while ($r = $wds->fetch_assoc()) {
                $methodParts = [];
                if (!empty($r['coin'])) {
                    $methodParts[] = strtoupper((string)$r['coin']) . (!empty($r['network']) ? ' ' . $r['network'] : '');
                } elseif (!empty($r['bank_name'])) {
                    $methodParts[] = (string)$r['bank_name'];
                } elseif (!empty($r['upi_id'])) {
                    $methodParts[] = 'UPI';
                }
                $methodLabel = !empty($methodParts) ? implode(' ', $methodParts) : 'Withdrawal';
                $wdLines[] = "• $" . number_format((float)$r['amount'], 2) . " (" . self::escapeHtml($methodLabel) . ") — " . self::escapeHtml((string)($r['email'] ?? 'User'));
            }
        }
        $lines[] = "\n<b>Withdrawals (" . count($wdLines) . "):</b>\n" . (empty($wdLines) ? 'None' : implode("\n", $wdLines));

        $kycs = @$conn->query("SELECT email, poi_status, poa_status, poi_submitted_at, poa_submitted_at FROM users WHERE (poi_submitted_at IS NOT NULL AND poi_status = 'unverified') OR (poa_submitted_at IS NOT NULL AND poa_status = 'unverified') ORDER BY id DESC LIMIT 8");
        $kycLines = [];
        if ($kycs) {
            while ($r = $kycs->fetch_assoc()) {
                $docs = [];
                if (!empty($r['poi_submitted_at']) && $r['poi_status'] === 'unverified') $docs[] = 'POI';
                if (!empty($r['poa_submitted_at']) && $r['poa_status'] === 'unverified') $docs[] = 'POA';
                $kycLines[] = "• " . self::escapeHtml((string)$r['email']) . " — " . implode(', ', $docs);
            }
        }
        $lines[] = "\n<b>KYC Reviews (" . count($kycLines) . "):</b>\n" . (empty($kycLines) ? 'None' : implode("\n", $kycLines));

        self::sendReply($chatId, $threadId, implode("\n", $lines), ['silent' => true]);
    }

    private static function sendActiveChats(string $chatId, ?int $threadId): void
    {
        $convs = ChatService::getAdminConversations(8);
        if (empty($convs)) {
            self::sendReply($chatId, $threadId, "No active chats right now.", ['silent' => true]);
            return;
        }

        $meta = self::getChatMeta($chatId, false);
        $forumReady = !empty($meta['is_forum']) && !empty($meta['can_manage_topics']);

        $lines = ["<b>💬 Active Conversations (" . count($convs) . ")</b>"];
        if (!$forumReady) {
            if (empty($meta['is_forum'])) {
                $lines[] = "<i>⚠️ Auto-threads are OFF because Topics are not enabled in this Telegram group.\nTo enable separate threads: Group Info → Edit → Topics ON (and give bot Admin → Manage Topics).</i>";
            } else {
                $lines[] = "<i>⚠️ Topics are ON, but the bot needs the \"Manage Topics\" admin permission to auto-create chat threads.</i>";
            }
            $lines[] = "<i>Meanwhile, tap a chat below or swipe-reply to any user message.</i>";
        } else {
            $lines[] = "<i>Tap \"Open\" to jump directly into each user's thread:</i>";
        }

        $buttons = [];
        foreach ($convs as $c) {
            $sid = (int)$c['session_id'];
            $who = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) ?: ($c['email'] ?? "Session #{$sid}");
            $shortWho = mb_substr($who, 0, 18);
            $mode = ($c['handler_type'] ?? 'bot') === 'human' ? '🎧 Human' : (!empty($c['escalation_id']) ? '🚨 Escalated' : '🤖 Andy');
            $snippet = self::truncate(trim((string)($c['last_message'] ?? '')), 70);
            $lines[] = "\n• <b>" . self::escapeHtml($who) . "</b> (#S{$sid}) [{$mode}]\n  " . self::formatPlainText($snippet);

            $rowBtns = [];
            if ($forumReady) {
                $topicInfo = self::ensureSessionTopic($chatId, $sid, true);
                if (!empty($topicInfo['url'])) {
                    $rowBtns[] = ['text' => "💬 Open {$shortWho}", 'url' => $topicInfo['url']];
                }
            }
            $rowBtns[] = ['text' => "👤 Persona ({$shortWho})", 'callback_data' => "pick_persona:{$sid}"];
            if (!$forumReady) {
                $rowBtns[] = ['text' => "ℹ️ Info", 'callback_data' => "client_info:{$sid}"];
            }
            $buttons[] = $rowBtns;
        }

        self::sendReply($chatId, $threadId, implode("\n", $lines), [
            'silent'       => true,
            'reply_markup' => ['inline_keyboard' => array_slice($buttons, 0, 10)],
        ]);
    }

    private static function sendHelp(string $chatId, ?int $threadId): void
    {
        $lines = [
            "<b>🤖 Admin Bot Commands</b>",
            "/stats — Live platform counts & totals",
            "/pending — Pending deposits, withdrawals & KYC",
            "/chats — Active user & Andy AI conversations",
            "/personas — Pick default persona (or session persona in a topic)",
            "/join [id] — Take over a chat from Andy AI",
            "/ai [id] — Hand chat back to Andy AI (keeps history)",
            "/end [id] — Completely end & close chat session",
            "/info [id] — View client wallet, plan & KYC status",
            "/help — Show this help",
            "",
            "<b>💬 Live Chat Replies:</b>",
            "• <b>Forum Topics Group:</b> Just type directly in the user's topic thread.",
            "• <b>Standard Group / DM:</b> Swipe-reply to any chat alert, or start with <code>#S123 your message</code>.",
        ];
        self::sendReply($chatId, $threadId, implode("\n", $lines), ['silent' => true]);
    }
}
