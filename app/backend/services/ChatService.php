<?php
/**
 * ChatService.php
 * Core business logic and DB transactions for CRM Support Chat, Andy AI Assistant,
 * Persona Avatar Uploads, Attachments, Session Lifecycle, Escalations & Admin Notes.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/OnlineActivityService.php';

class ChatService {

    public static function formatIsoTimestamp(?string $ts): string {
        if (empty($ts)) {
            return date('c');
        }
        $clean = trim($ts);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/', $clean)) {
            $parsed = strtotime(preg_replace('/\.\d+$/', '', $clean));
        } else {
            $parsed = strtotime($clean);
        }
        if ($parsed === false) {
            return date('c');
        }
        return date('c', $parsed);
    }

    // ─────────────────────────────────────────────────
    // Image / Attachment Upload Helpers
    // ─────────────────────────────────────────────────

    public static function savePersonaAvatarImage(?string $fileData, string $prefix = 'persona'): ?string {
        if (empty($fileData) || !is_string($fileData)) {
            return null;
        }
        if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,(.+)$/is', trim($fileData), $matches)) {
            throw new Exception("Persona photo must be a valid JPG, PNG, or WEBP image.");
        }

        $mime = strtolower($matches[1]);
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/jpg'  => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        $ext = $extMap[$mime] ?? 'png';

        $binary = base64_decode($matches[2], true);
        if ($binary === false || strlen($binary) === 0) {
            throw new Exception("Invalid persona image encoding.");
        }
        if (strlen($binary) > 3 * 1024 * 1024) {
            throw new Exception("Persona photo must be 3 MB or smaller.");
        }

        $dir = __DIR__ . '/../uploads/personas';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new Exception("Failed to initialize persona photo directory.");
        }

        $filename = $prefix . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (file_put_contents($dir . '/' . $filename, $binary) === false) {
            throw new Exception("Failed to store persona photo.");
        }

        return 'uploads/personas/' . $filename;
    }

    public static function saveChatAttachment(?string $fileData, ?string $origName = null): ?array {
        if (empty($fileData) || !is_string($fileData)) {
            return null;
        }
        if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp)|application\/pdf);base64,(.+)$/is', trim($fileData), $matches)) {
            throw new Exception("Attachments must be JPG, PNG, WEBP, or PDF files.");
        }

        $mime = strtolower($matches[1]);
        $extMap = [
            'image/jpeg'      => 'jpg',
            'image/jpg'       => 'jpg',
            'image/png'       => 'png',
            'image/webp'      => 'webp',
            'application/pdf' => 'pdf',
        ];
        $ext = $extMap[$mime] ?? 'bin';

        $binary = base64_decode($matches[2], true);
        if ($binary === false || strlen($binary) === 0) {
            throw new Exception("Invalid attachment payload.");
        }
        $size = strlen($binary);
        if ($size > 5 * 1024 * 1024) {
            throw new Exception("Attachment size exceeds the 5 MB limit.");
        }

        $dir = __DIR__ . '/../uploads/chat';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new Exception("Failed to initialize chat attachment directory.");
        }

        $filename = 'chat_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (file_put_contents($dir . '/' . $filename, $binary) === false) {
            throw new Exception("Failed to save chat attachment.");
        }

        $safeName = $origName ? preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($origName)) : $filename;
        return [
            'url'  => 'uploads/chat/' . $filename,
            'name' => mb_substr($safeName ?: $filename, 0, 120),
            'mime' => $mime,
            'size' => $size,
        ];
    }

    // ─────────────────────────────────────────────────
    // Persona CRUD (with Avatar)
    // ─────────────────────────────────────────────────

    public static function getPersonas(): array {
        $conn = Database::ensureConnection();
        $result = $conn->query("SELECT id, name, role, avatar, is_default, created_at FROM chat_personas ORDER BY is_default DESC, created_at DESC");

        $personas = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $personas[] = [
                    'id'         => (int)$row['id'],
                    'name'       => $row['name'],
                    'role'       => $row['role'],
                    'avatar'     => $row['avatar'] ?? null,
                    'is_default' => (int)$row['is_default'],
                ];
            }
        }
        return $personas;
    }

    public static function getPersonaById(int $personaId): ?array {
        if ($personaId <= 0) {
            return null;
        }
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT id, name, role, avatar, is_default FROM chat_personas WHERE id = ? LIMIT 1");
        if (!$stmt) return null;
        $stmt->bind_param("i", $personaId);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            return [
                'id'         => (int)$row['id'],
                'name'       => $row['name'],
                'role'       => $row['role'],
                'avatar'     => $row['avatar'] ?? null,
                'is_default' => (int)$row['is_default'],
            ];
        }
        return null;
    }

    public static function savePersona(string $name, string $role, int $isDefault, ?string $avatarData = null): array {
        $conn = Database::ensureConnection();
        $name = mb_substr(trim($name), 0, 100);
        $role = mb_substr(trim($role), 0, 100);
        $isDefault = $isDefault ? 1 : 0;

        if ($name === '' || $role === '') {
            throw new Exception("Name and role are required");
        }

        $avatarPath = !empty($avatarData) ? self::savePersonaAvatarImage($avatarData) : null;

        if ($isDefault === 1) {
            $conn->query("UPDATE chat_personas SET is_default = 0");
        }

        $stmt = $conn->prepare("INSERT INTO chat_personas (name, role, avatar, is_default) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("sssi", $name, $role, $avatarPath, $isDefault);

        if ($stmt->execute()) {
            return [
                'id'         => (int)$conn->insert_id,
                'name'       => $name,
                'role'       => $role,
                'avatar'     => $avatarPath,
                'is_default' => $isDefault,
            ];
        }
        throw new Exception("Failed to insert persona");
    }

    public static function updatePersona(int $id, string $name, string $role, int $isDefault, ?string $avatarData = null, bool $removeAvatar = false): array {
        if ($id <= 0) {
            throw new Exception("Invalid persona ID");
        }
        $conn = Database::ensureConnection();
        $name = mb_substr(trim($name), 0, 100);
        $role = mb_substr(trim($role), 0, 100);
        $isDefault = $isDefault ? 1 : 0;

        if ($name === '' || $role === '') {
            throw new Exception("Name and role are required");
        }

        $existing = self::getPersonaById($id);
        if (!$existing) {
            throw new Exception("Persona not found");
        }

        $avatarPath = $existing['avatar'];
        if (!empty($avatarData)) {
            $newAvatar = self::savePersonaAvatarImage($avatarData);
            if (!empty($existing['avatar'])) {
                $oldDisk = __DIR__ . '/../' . ltrim($existing['avatar'], '/');
                if (is_file($oldDisk)) @unlink($oldDisk);
            }
            $avatarPath = $newAvatar;
        } elseif ($removeAvatar) {
            if (!empty($existing['avatar'])) {
                $oldDisk = __DIR__ . '/../' . ltrim($existing['avatar'], '/');
                if (is_file($oldDisk)) @unlink($oldDisk);
            }
            $avatarPath = null;
        }

        if ($isDefault === 1) {
            $conn->query("UPDATE chat_personas SET is_default = 0");
        }

        $stmt = $conn->prepare("UPDATE chat_personas SET name = ?, role = ?, avatar = ?, is_default = ? WHERE id = ?");
        $stmt->bind_param("sssii", $name, $role, $avatarPath, $isDefault, $id);
        if (!$stmt->execute()) {
            throw new Exception("Failed to update persona");
        }

        return [
            'id'         => $id,
            'name'       => $name,
            'role'       => $role,
            'avatar'     => $avatarPath,
            'is_default' => $isDefault,
        ];
    }

    public static function deletePersona(int $id): bool {
        if ($id <= 0) {
            throw new Exception("Invalid persona ID");
        }
        $conn = Database::ensureConnection();

        $cntRes = $conn->query("SELECT COUNT(*) AS cnt FROM chat_personas");
        $cntRow = $cntRes ? $cntRes->fetch_assoc() : null;
        if ((int)($cntRow['cnt'] ?? 0) <= 1) {
            throw new Exception("Cannot delete the only remaining support persona");
        }

        $existing = self::getPersonaById($id);
        if (!$existing) {
            throw new Exception("Persona not found");
        }

        $stmt = $conn->prepare("DELETE FROM chat_personas WHERE id = ?");
        $stmt->bind_param("i", $id);
        if (!$stmt->execute()) {
            throw new Exception("Failed to delete persona");
        }

        if (!empty($existing['avatar'])) {
            $oldDisk = __DIR__ . '/../' . ltrim($existing['avatar'], '/');
            if (is_file($oldDisk)) @unlink($oldDisk);
        }

        if ((int)$existing['is_default'] === 1) {
            $conn->query("UPDATE chat_personas SET is_default = 1 ORDER BY id ASC LIMIT 1");
        }

        return true;
    }

    public static function resolveActivePersonaId(int $userId, int $personaId = 0): int {
        $conn = Database::ensureConnection();

        if ($personaId > 0) {
            $check = self::getPersonaById($personaId);
            if ($check) {
                return (int)$check['id'];
            }
        }

        if ($userId > 0) {
            $lastStmt = $conn->prepare("SELECT persona_id FROM chat_messages WHERE user_id = ? AND persona_id > 0 AND is_ended = 0 ORDER BY created_at DESC, id DESC LIMIT 1");
            if ($lastStmt) {
                $lastStmt->bind_param("i", $userId);
                $lastStmt->execute();
                $lastRes = $lastStmt->get_result();
                if ($lastRes && $lastRes->num_rows > 0) {
                    $lastRow = $lastRes->fetch_assoc();
                    $resolvedId = (int)$lastRow['persona_id'];
                    if ($resolvedId > 0 && self::getPersonaById($resolvedId)) {
                        return $resolvedId;
                    }
                }
            }
        }

        $pRes = $conn->query("SELECT id FROM chat_personas WHERE is_default = 1 ORDER BY id DESC LIMIT 1");
        if ($pRes && $pRes->num_rows > 0) {
            return (int)$pRes->fetch_assoc()['id'];
        }

        $pRes2 = $conn->query("SELECT id FROM chat_personas ORDER BY id ASC LIMIT 1");
        if ($pRes2 && $pRes2->num_rows > 0) {
            return (int)$pRes2->fetch_assoc()['id'];
        }

        $seeded = self::savePersona('Sarah', 'Financial Advisor', 1);
        return (int)$seeded['id'];
    }

    // ─────────────────────────────────────────────────
    // Message Formatting & Sessions Lifecycle
    // ─────────────────────────────────────────────────

    private static function decodeMetadata(?string $raw): ?array {
        if (empty($raw)) return null;
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public static function formatMessageRow(array $row): array {
        $sender = (string)($row['sender'] ?? 'user');
        $meta = isset($row['metadata']) && is_string($row['metadata'])
            ? self::decodeMetadata($row['metadata'])
            : ($row['metadata'] ?? null);
        $isBot = ($sender === 'bot');
        $isSystemBot = ($sender === 'system' && (int)($row['persona_id'] ?? 0) === 0);

        return [
            'id'             => (int)$row['id'],
            'session_id'     => isset($row['session_id']) ? (int)$row['session_id'] : null,
            'user_id'        => isset($row['user_id']) ? (int)$row['user_id'] : null,
            'persona_id'     => (int)($row['persona_id'] ?? 0),
            'sender'         => $sender,
            'message'        => $row['message'],
            'metadata'       => $meta,
            'created_at'     => $row['created_at'],
            'created_at_iso' => self::formatIsoTimestamp($row['created_at']),
            'is_read'        => (int)($row['is_read'] ?? 0),
            'read_at'        => $row['read_at'] ?? null,
            'is_ended'       => (int)($row['is_ended'] ?? 0),
            'persona_name'   => $isBot
                ? 'Andy'
                : ($isSystemBot
                    ? ($meta['persona_name'] ?? 'Andy')
                    : ($row['persona_name'] ?? ($meta['persona_name'] ?? 'Support Agent'))),
            'persona_role'   => $isBot
                ? 'AI Support Assistant'
                : ($isSystemBot
                    ? ($meta['persona_role'] ?? 'AI Support Assistant')
                    : ($row['persona_role'] ?? ($meta['persona_role'] ?? 'Customer Representative'))),
            'persona_avatar' => $isBot
                ? 'static/images/suzi-avatar-nc.svg'
                : ($isSystemBot
                    ? ($meta['persona_avatar'] ?? 'static/images/suzi-avatar-nc.svg')
                    : ($row['persona_avatar'] ?? ($meta['persona_avatar'] ?? null))),
        ];
    }

    public static function getSessionById(int $sessionId): ?array {
        if ($sessionId <= 0) return null;
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            SELECT s.*, p.name AS persona_name, p.role AS persona_role, p.avatar AS persona_avatar
            FROM chat_sessions s
            LEFT JOIN chat_personas p ON p.id = s.persona_id
            WHERE s.id = ?
            LIMIT 1
        ");
        if (!$stmt) return null;
        $stmt->bind_param("i", $sessionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) return null;
        $row['id'] = (int)$row['id'];
        $row['user_id'] = $row['user_id'] !== null ? (int)$row['user_id'] : null;
        $row['persona_id'] = $row['persona_id'] !== null ? (int)$row['persona_id'] : null;
        $row['user_closed'] = (int)$row['user_closed'];
        $row['admin_ended'] = (int)$row['admin_ended'];
        return $row;
    }

    public static function getActiveUserSession(int $userId): ?array {
        if ($userId <= 0) return null;
        $conn = Database::ensureConnection();

        $stmt = $conn->prepare("
            SELECT s.*, p.name AS persona_name, p.role AS persona_role, p.avatar AS persona_avatar
            FROM chat_sessions s
            LEFT JOIN chat_personas p ON p.id = s.persona_id
            WHERE s.user_id = ? AND s.admin_ended = 0 AND s.user_closed = 0
            ORDER BY COALESCE(s.last_message_at, s.created_at) DESC, s.id DESC
            LIMIT 1
        ");
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if ($row) {
                $row['id'] = (int)$row['id'];
                $row['user_id'] = (int)$row['user_id'];
                $row['persona_id'] = $row['persona_id'] !== null ? (int)$row['persona_id'] : null;
                $row['user_closed'] = (int)$row['user_closed'];
                $row['admin_ended'] = (int)$row['admin_ended'];
                return $row;
            }
        }

        // Migrate any active legacy pre-session messages cleanly only if user has NO closed session after them
        $legRes = @$conn->query("SELECT MAX(persona_id) AS pid, COUNT(*) AS cnt FROM chat_messages WHERE user_id = " . (int)$userId . " AND session_id IS NULL AND is_ended = 0");
        if ($legRes && ($legRow = $legRes->fetch_assoc()) && (int)$legRow['cnt'] > 0) {
            $closedCheck = @$conn->query("SELECT COUNT(*) AS cnt FROM chat_sessions WHERE user_id = " . (int)$userId);
            $hasAnySession = $closedCheck ? ((int)$closedCheck->fetch_assoc()['cnt'] > 0) : false;
            if (!$hasAnySession) {
                $pid = max(0, (int)$legRow['pid']);
                $ins = $conn->prepare("INSERT INTO chat_sessions (user_id, handler_type, persona_id, last_message_at) VALUES (?, 'human', ?, NOW())");
                $ins->bind_param("ii", $userId, $pid);
                if ($ins->execute()) {
                    $sid = (int)$conn->insert_id;
                    $conn->query("UPDATE chat_messages SET session_id = {$sid} WHERE user_id = " . (int)$userId . " AND session_id IS NULL AND is_ended = 0");
                    return self::getSessionById($sid);
                }
            }
        }

        return null;
    }

    public static function getOrCreateUserSession(int $userId, ?string $page = null, ?string $topic = null): array {
        $existing = self::getActiveUserSession($userId);
        if ($existing) {
            if ($page || $topic) {
                $conn = Database::ensureConnection();
                $uStmt = $conn->prepare("UPDATE chat_sessions SET last_page = COALESCE(?, last_page), last_topic = COALESCE(?, last_topic) WHERE id = ?");
                if ($uStmt) {
                    $uStmt->bind_param("ssi", $page, $topic, $existing['id']);
                    $uStmt->execute();
                }
            }
            return $existing;
        }

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            INSERT INTO chat_sessions (user_id, handler_type, persona_id, user_closed, admin_ended, last_page, last_topic, last_message_at)
            VALUES (?, 'bot', 0, 0, 0, ?, ?, NOW())
        ");
        $stmt->bind_param("iss", $userId, $page, $topic);
        if (!$stmt->execute()) {
            throw new Exception("Failed to initialize chat session");
        }
        return self::getSessionById((int)$conn->insert_id);
    }

    public static function getSessionMessages(int $sessionId, int $limit = 120): array {
        if ($sessionId <= 0) return [];
        $conn = Database::ensureConnection();
        $limit = max(1, min(250, $limit));

        $stmt = $conn->prepare("
            SELECT m.*, p.name AS persona_name, p.role AS persona_role, p.avatar AS persona_avatar
            FROM chat_messages m
            LEFT JOIN chat_personas p ON m.persona_id = p.id
            WHERE m.session_id = ?
            ORDER BY m.id DESC
            LIMIT ?
        ");
        if (!$stmt) return [];
        $stmt->bind_param("ii", $sessionId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();

        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = self::formatMessageRow($row);
        }
        return array_reverse($rows);
    }

    /**
     * Get history of user logs (by sessionId if passed, or latest active session / legacy filter)
     */
    public static function getChatHistory(int $userId, int $personaId = 0, bool $includeEnded = false, int $limit = 120, int $sessionId = 0): array {
        $conn = Database::ensureConnection();
        $limit = max(1, min(250, $limit));

        if ($sessionId > 0) {
            $sess = self::getSessionById($sessionId);
            if (!$sess || ((int)$sess['user_id'] !== $userId && $userId > 0)) {
                return [];
            }
            return self::getSessionMessages($sessionId, $limit);
        }

        if ($userId <= 0) {
            return [];
        }

        if ($includeEnded) {
            $sql = "
                SELECT m.*, p.name AS persona_name, p.role AS persona_role, p.avatar AS persona_avatar
                FROM chat_messages m
                LEFT JOIN chat_personas p ON m.persona_id = p.id
                WHERE m.user_id = ?
                ORDER BY m.id DESC
                LIMIT ?
            ";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ii", $userId, $limit);
        } else {
            // Admin viewing active queue prefers the most recently active session (even if user_closed=1)
            $sessStmt = $conn->prepare("SELECT id FROM chat_sessions WHERE user_id = ? AND admin_ended = 0 ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC LIMIT 1");
            if ($sessStmt) {
                $sessStmt->bind_param("i", $userId);
                $sessStmt->execute();
                $sessRow = $sessStmt->get_result()->fetch_assoc();
                if ($sessRow) {
                    return self::getSessionMessages((int)$sessRow['id'], $limit);
                }
            }

            $resolvedPersona = $personaId > 0 ? self::resolveActivePersonaId($userId, $personaId) : 0;
            if ($resolvedPersona > 0) {
                $stmt = $conn->prepare("
                    SELECT m.*, p.name AS persona_name, p.role AS persona_role, p.avatar AS persona_avatar
                    FROM chat_messages m
                    LEFT JOIN chat_personas p ON m.persona_id = p.id
                    WHERE m.user_id = ? AND m.persona_id = ? AND m.is_ended = 0
                    ORDER BY m.id DESC
                    LIMIT ?
                ");
                $stmt->bind_param("iii", $userId, $resolvedPersona, $limit);
            } else {
                $stmt = $conn->prepare("
                    SELECT m.*, p.name AS persona_name, p.role AS persona_role, p.avatar AS persona_avatar
                    FROM chat_messages m
                    LEFT JOIN chat_personas p ON m.persona_id = p.id
                    WHERE m.user_id = ? AND m.is_ended = 0
                    ORDER BY m.id DESC
                    LIMIT ?
                ");
                $stmt->bind_param("ii", $userId, $limit);
            }
        }

        $stmt->execute();
        $result = $stmt->get_result();

        $messages = [];
        while ($row = $result->fetch_assoc()) {
            $messages[] = self::formatMessageRow($row);
        }
        return array_reverse($messages);
    }

    /**
     * User closes drawer -> ends for user (next open starts fresh welcome view)
     * while keeping session open on Admin CRM!
     */
    public static function userCloseSession(int $userId, int $sessionId = 0): bool {
        if ($userId <= 0) return false;
        $conn = Database::ensureConnection();

        if ($sessionId > 0) {
            $stmt = $conn->prepare("UPDATE chat_sessions SET user_closed = 1, user_closed_at = NOW() WHERE id = ? AND user_id = ? AND admin_ended = 0");
            if (!$stmt) return false;
            $stmt->bind_param("ii", $sessionId, $userId);
            $ok = $stmt->execute();
            if ($ok && class_exists('HookManager')) {
                HookManager::doAction('chat.session.user_closed', [
                    'user_id'    => $userId,
                    'session_id' => $sessionId,
                ]);
            }
            return $ok;
        }

        $stmt = $conn->prepare("UPDATE chat_sessions SET user_closed = 1, user_closed_at = NOW() WHERE user_id = ? AND admin_ended = 0 AND user_closed = 0");
        if (!$stmt) return false;
        $stmt->bind_param("i", $userId);
        $ok = $stmt->execute();
        if ($ok && class_exists('HookManager')) {
            HookManager::doAction('chat.session.user_closed', [
                'user_id'    => $userId,
                'session_id' => $sessionId,
            ]);
        }
        return $ok;
    }

    /**
     * Admin claims / replies on a session -> switches handler to human persona, clears user_closed=0
     * for high-priority takeover on the user's screen, marks escalations claimed, and persists an
     * agent_joined system event whenever the speaker changes.
     */
    public static function adminJoinSession(int $sessionId, int $userId, int $personaId, int $adminId = 0, string $source = 'web', bool $queueWs = true): array {
        $conn = Database::ensureConnection();
        $resolvedPersonaId = self::resolveActivePersonaId($userId, $personaId);

        $session = null;
        if ($sessionId > 0) {
            $session = self::getSessionById($sessionId);
            if ($session && !empty($session['admin_ended'])) {
                throw new Exception("Session #{$sessionId} has already ended.");
            }
        }
        if (!$session && $userId > 0) {
            // Prefer most recently active non-ended session for that user (even if user_closed=1!)
            $sStmt = $conn->prepare("SELECT id FROM chat_sessions WHERE user_id = ? AND admin_ended = 0 ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC LIMIT 1");
            if ($sStmt) {
                $sStmt->bind_param("i", $userId);
                $sStmt->execute();
                if ($sRow = $sStmt->get_result()->fetch_assoc()) {
                    $session = self::getSessionById((int)$sRow['id']);
                }
            }
        }

        if (!$session) {
            if ($userId <= 0) {
                throw new Exception("Session not found for guest/user");
            }
            $ins = $conn->prepare("INSERT INTO chat_sessions (user_id, handler_type, persona_id, user_closed, admin_ended, last_message_at) VALUES (?, 'human', ?, 0, 0, NOW())");
            $ins->bind_param("ii", $userId, $resolvedPersonaId);
            $ins->execute();
            $session = self::getSessionById((int)$conn->insert_id);
        }

        $resolvedSessionId = (int)$session['id'];
        $resolvedUserId = !empty($session['user_id']) ? (int)$session['user_id'] : $userId;
        $previousHandler = $session['handler_type'] ?? 'bot';
        $previousPersonaId = (int)($session['persona_id'] ?? 0);
        $previousSpeakerName = ($previousHandler === 'human' && $previousPersonaId > 0)
            ? (string)($session['persona_name'] ?: 'Support Agent')
            : 'Andy';
        $wasUserClosed = !empty($session['user_closed']);

        $up = $conn->prepare("
            UPDATE chat_sessions
            SET handler_type = 'human',
                persona_id = ?,
                user_closed = 0,
                admin_ended = 0,
                last_message_at = NOW()
            WHERE id = ?
        ");
        $up->bind_param("ii", $resolvedPersonaId, $resolvedSessionId);
        $up->execute();

        if ($resolvedUserId > 0) {
            $closeOthers = $conn->prepare("
                UPDATE chat_sessions
                SET user_closed = 1, user_closed_at = COALESCE(user_closed_at, NOW())
                WHERE user_id = ? AND id != ? AND admin_ended = 0 AND user_closed = 0
            ");
            if ($closeOthers) {
                $closeOthers->bind_param("ii", $resolvedUserId, $resolvedSessionId);
                $closeOthers->execute();
            }
        }

        self::claimEscalation($resolvedSessionId, $adminId, $resolvedPersonaId);

        $speakerChanged = ($previousHandler !== 'human') || ($previousPersonaId !== $resolvedPersonaId);
        $persona = self::getPersonaById($resolvedPersonaId) ?? [
            'id'     => $resolvedPersonaId,
            'name'   => 'Support Agent',
            'role'   => 'Customer Representative',
            'avatar' => null,
        ];

        $joinMessage = null;
        if ($speakerChanged) {
            $joinMessage = self::sendMessage(
                $resolvedUserId,
                $resolvedPersonaId,
                'system',
                "{$persona['name']} joined the chat",
                $resolvedSessionId,
                [
                    'event'                 => 'agent_joined',
                    'handler_type'          => 'human',
                    'persona_id'            => $resolvedPersonaId,
                    'persona_name'          => $persona['name'],
                    'persona_role'          => $persona['role'],
                    'persona_avatar'        => $persona['avatar'] ?? null,
                    'previous_handler'      => $previousHandler,
                    'previous_speaker_name' => $previousSpeakerName,
                    'source'                => $source,
                ]
            );
        }

        $updatedSession = self::getSessionById($resolvedSessionId);
        $fullHistory = self::getSessionMessages($resolvedSessionId, 120);

        if ($queueWs && $joinMessage !== null) {
            require_once __DIR__ . '/WebSocketNotificationQueue.php';
            WebSocketNotificationQueue::queueChatMessage(array_merge($joinMessage, [
                'handler_type'      => 'human',
                'priority_takeover' => true,
                'previous_handler'  => $previousHandler,
                'was_user_closed'   => $wasUserClosed,
                'history'           => $fullHistory,
            ]));
        }

        $payload = [
            'session'          => $updatedSession,
            'persona_id'       => $resolvedPersonaId,
            'previous_handler' => $previousHandler,
            'was_user_closed'  => $wasUserClosed,
            'join_message'     => $joinMessage,
            'history'          => $fullHistory,
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.admin.joined', array_merge($payload, [
                'user_id'  => $resolvedUserId,
                'admin_id' => $adminId,
            ]));
        }
        return $payload;
    }

    /**
     * Hand an active session back to Andy AI WITHOUT ending it or erasing chat history.
     */
    public static function adminHandbackToAndy(int $sessionId, int $userId = 0, int $adminId = 0, string $source = 'web', bool $queueWs = true): array {
        $conn = Database::ensureConnection();

        $session = $sessionId > 0 ? self::getSessionById($sessionId) : null;
        if (!$session && $userId > 0) {
            $sStmt = $conn->prepare("SELECT id FROM chat_sessions WHERE user_id = ? AND admin_ended = 0 ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC LIMIT 1");
            if ($sStmt) {
                $sStmt->bind_param("i", $userId);
                $sStmt->execute();
                if ($sRow = $sStmt->get_result()->fetch_assoc()) {
                    $session = self::getSessionById((int)$sRow['id']);
                }
            }
        }

        if (!$session) {
            throw new Exception("Chat session not found");
        }
        $resolvedSessionId = (int)$session['id'];
        if (!empty($session['admin_ended'])) {
            throw new Exception("Session #{$resolvedSessionId} is already ended.");
        }

        $resolvedUserId = !empty($session['user_id']) ? (int)$session['user_id'] : $userId;
        $previousHandler = $session['handler_type'] ?? 'bot';
        $previousPersonaId = (int)($session['persona_id'] ?? 0);
        $previousSpeakerName = ($previousHandler === 'human')
            ? (string)($session['persona_name'] ?: 'Support Agent')
            : 'Andy';

        $up = $conn->prepare("
            UPDATE chat_sessions
            SET handler_type = 'bot',
                persona_id = 0,
                user_closed = 0,
                admin_ended = 0,
                last_message_at = NOW()
            WHERE id = ?
        ");
        $up->bind_param("i", $resolvedSessionId);
        $up->execute();

        $escStmt = $conn->prepare("UPDATE chat_escalations SET status = 'resolved', resolved_at = NOW() WHERE session_id = ? AND status IN ('open', 'claimed')");
        if ($escStmt) {
            $escStmt->bind_param("i", $resolvedSessionId);
            $escStmt->execute();
        }

        $handbackMessage = null;
        if ($previousHandler === 'human') {
            $handbackMessage = self::sendMessage(
                $resolvedUserId,
                0,
                'system',
                'Andy joined the chat',
                $resolvedSessionId,
                [
                    'event'                 => 'handback_to_bot',
                    'handler_type'          => 'bot',
                    'persona_id'            => 0,
                    'persona_name'          => 'Andy',
                    'persona_role'          => 'AI Support Assistant',
                    'persona_avatar'        => 'static/images/suzi-avatar-nc.svg',
                    'previous_handler'      => 'human',
                    'previous_speaker_name' => $previousSpeakerName,
                    'source'                => $source,
                ]
            );
        }

        $updatedSession = self::getSessionById($resolvedSessionId);
        $fullHistory = self::getSessionMessages($resolvedSessionId, 120);

        if ($queueWs) {
            require_once __DIR__ . '/WebSocketNotificationQueue.php';
            $wsPayload = $handbackMessage ?? [
                'id'             => null,
                'session_id'     => $resolvedSessionId,
                'user_id'        => $resolvedUserId > 0 ? $resolvedUserId : null,
                'sender'         => 'system',
                'message'        => 'Andy joined the chat',
                'metadata'       => [
                    'event'                 => 'handback_to_bot',
                    'handler_type'          => 'bot',
                    'persona_id'            => 0,
                    'persona_name'          => 'Andy',
                    'persona_role'          => 'AI Support Assistant',
                    'persona_avatar'        => 'static/images/suzi-avatar-nc.svg',
                    'previous_handler'      => $previousHandler,
                    'previous_speaker_name' => $previousSpeakerName,
                    'source'                => $source,
                ],
                'created_at'     => date('Y-m-d H:i:s'),
                'created_at_iso' => date('c'),
            ];
            WebSocketNotificationQueue::queueChatMessage(array_merge($wsPayload, [
                'handler_type'      => 'bot',
                'priority_takeover' => false,
                'persona_id'        => 0,
                'persona_name'      => 'Andy',
                'persona_role'      => 'AI Support Assistant',
                'persona_avatar'    => 'static/images/suzi-avatar-nc.svg',
                'history'           => $fullHistory,
            ]));
        }

        $payload = [
            'session'          => $updatedSession,
            'previous_handler' => $previousHandler,
            'handback_message' => $handbackMessage,
            'history'          => $fullHistory,
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.admin.handback', array_merge($payload, [
                'user_id'  => $resolvedUserId,
                'admin_id' => $adminId,
            ]));
        }
        return $payload;
    }

    /**
     * Admin ends a session -> closed everywhere, resolves escalations, user resets to welcome screen
     */
    public static function adminEndSession(int $sessionId, int $userId, int $personaId = 0): array {
        $conn = Database::ensureConnection();

        $targetSession = $sessionId > 0 ? self::getSessionById($sessionId) : null;
        if (!$targetSession && $userId > 0) {
            $sStmt = $conn->prepare("SELECT id FROM chat_sessions WHERE user_id = ? AND admin_ended = 0 ORDER BY id DESC LIMIT 1");
            if ($sStmt) {
                $sStmt->bind_param("i", $userId);
                $sStmt->execute();
                if ($r = $sStmt->get_result()->fetch_assoc()) {
                    $targetSession = self::getSessionById((int)$r['id']);
                }
            }
        }

        $resolvedSessionId = $targetSession ? (int)$targetSession['id'] : 0;
        $resolvedUserId = $targetSession && !empty($targetSession['user_id']) ? (int)$targetSession['user_id'] : $userId;
        $resolvedPersonaId = $personaId > 0 ? $personaId : (int)($targetSession['persona_id'] ?? 0);

        if ($resolvedSessionId > 0) {
            $conn->query("UPDATE chat_sessions SET admin_ended = 1, admin_ended_at = NOW(), user_closed = 1 WHERE id = {$resolvedSessionId}");
            $conn->query("UPDATE chat_messages SET is_ended = 1 WHERE session_id = {$resolvedSessionId}");
            $conn->query("UPDATE chat_escalations SET status = 'resolved', resolved_at = NOW() WHERE session_id = {$resolvedSessionId} AND status != 'resolved'");
        } elseif ($resolvedUserId > 0) {
            if ($resolvedPersonaId > 0) {
                $stmt = $conn->prepare("UPDATE chat_messages SET is_ended = 1 WHERE user_id = ? AND persona_id = ? AND is_ended = 0");
                $stmt->bind_param("ii", $resolvedUserId, $resolvedPersonaId);
                $stmt->execute();
            } else {
                $stmt = $conn->prepare("UPDATE chat_messages SET is_ended = 1 WHERE user_id = ? AND is_ended = 0");
                $stmt->bind_param("i", $resolvedUserId);
                $stmt->execute();
            }
            $conn->query("UPDATE chat_sessions SET admin_ended = 1, admin_ended_at = NOW() WHERE user_id = {$resolvedUserId} AND admin_ended = 0");
        }

        $persona = $resolvedPersonaId > 0 ? self::getPersonaById($resolvedPersonaId) : null;
        $payload = [
            'session_id'     => $resolvedSessionId,
            'user_id'        => $resolvedUserId,
            'persona_id'     => $resolvedPersonaId,
            'persona_name'   => $persona['name'] ?? 'Support Agent',
            'persona_avatar' => $persona['avatar'] ?? null,
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.session.ended', $payload);
        }
        return $payload;
    }

    /**
     * Persist a raw message (supports user, bot, admin, system + session_id + metadata)
     */
    public static function sendMessage(
        int $userId,
        int $personaId,
        string $sender,
        string $message,
        ?int $sessionId = null,
        ?array $metadata = null
    ): array {
        if (!in_array($sender, ['user', 'bot', 'admin', 'system'], true)) {
            throw new Exception("Invalid sender");
        }

        $message = trim($message);
        $hasAttachment = !empty($metadata['attachment']);
        if (class_exists('HookManager')) {
            $filteredMsg = HookManager::applyFilters('chat.message.before_send', [
                'message'    => $message,
                'metadata'   => $metadata,
                'sender'     => $sender,
                'user_id'    => $userId,
                'persona_id' => $personaId,
                'session_id' => $sessionId,
            ]);
            if (is_array($filteredMsg)) {
                if (isset($filteredMsg['message'])) {
                    $message = trim((string)$filteredMsg['message']);
                }
                if (array_key_exists('metadata', $filteredMsg)) {
                    $metadata = $filteredMsg['metadata'];
                    $hasAttachment = !empty($metadata['attachment']);
                }
            }
        }
        if (($message === '' && !$hasAttachment) || mb_strlen($message) > 4000) {
            throw new Exception("Message must be between 1 and 4000 characters");
        }
        if ($message === '' && $hasAttachment) {
            $message = '[Attachment] ' . ($metadata['attachment']['name'] ?? 'File');
        }

        $conn = Database::ensureConnection();

        if ($sender === 'bot') {
            $personaId = 0;
            $persona = [
                'id'     => 0,
                'name'   => 'Andy',
                'role'   => 'AI Support Assistant',
                'avatar' => 'static/images/suzi-avatar-nc.svg',
            ];
        } else {
            if ($personaId > 0 || $sender === 'admin') {
                $personaId = self::resolveActivePersonaId($userId, $personaId);
                $persona = self::getPersonaById($personaId) ?? [
                    'id'     => $personaId,
                    'name'   => 'Support Agent',
                    'role'   => 'Customer Representative',
                    'avatar' => null,
                ];
            } else {
                $personaId = 0;
                $persona = [
                    'id'     => 0,
                    'name'   => 'Andy',
                    'role'   => 'AI Support Assistant',
                    'avatar' => 'static/images/suzi-avatar-nc.svg',
                ];
            }
        }

        $metaJson = $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null;
        $userIdVal = $userId > 0 ? $userId : null;

        $stmt = $conn->prepare("
            INSERT INTO chat_messages (session_id, user_id, persona_id, sender, message, metadata, created_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->bind_param("iiisss", $sessionId, $userIdVal, $personaId, $sender, $message, $metaJson);
        if (!$stmt->execute()) {
            throw new Exception("Failed to save chat message: " . $conn->error);
        }

        $msgId = (int)$conn->insert_id;

        if ($sessionId && $sessionId > 0) {
            $conn->query("UPDATE chat_sessions SET last_message_at = NOW() WHERE id = " . (int)$sessionId);
        }

        if ($userId > 0 && in_array($sender, ['user', 'admin'], true)) {
            self::markMessagesRead($userId, $personaId, $sender === 'user' ? 'user' : 'admin', $sessionId ?? 0);
        }

        $rowStmt = $conn->prepare("SELECT created_at FROM chat_messages WHERE id = ? LIMIT 1");
        $createdAt = date('Y-m-d H:i:s');
        if ($rowStmt) {
            $rowStmt->bind_param("i", $msgId);
            $rowStmt->execute();
            if ($rRow = $rowStmt->get_result()->fetch_assoc()) {
                $createdAt = $rRow['created_at'];
            }
        }

        $userEmail = null;
        if ($userId > 0) {
            $uStmt = $conn->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
            if ($uStmt) {
                $uStmt->bind_param("i", $userId);
                $uStmt->execute();
                if ($uRow = $uStmt->get_result()->fetch_assoc()) {
                    $userEmail = $uRow['email'];
                }
            }
        }

        $payload = [
            'id'             => $msgId,
            'session_id'     => $sessionId,
            'user_id'        => $userIdVal,
            'user_email'     => $userEmail,
            'persona_id'     => $personaId,
            'sender'         => $sender,
            'message'        => $message,
            'metadata'       => $metadata,
            'created_at'     => $createdAt,
            'created_at_iso' => self::formatIsoTimestamp($createdAt),
            'is_read'        => 0,
            'is_ended'       => 0,
            'persona_name'   => $persona['name'],
            'persona_role'   => $persona['role'],
            'persona_avatar' => $persona['avatar'],
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.message.after_saved', $payload);
        }
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::onChatMessageSaved($payload);
        } catch (\Throwable $e) {
            error_log("ChatService::sendMessage Telegram hook error: " . $e->getMessage());
        }
        return $payload;
    }

    // ─────────────────────────────────────────────────
    // Andy AI Authenticated User Flow
    // ─────────────────────────────────────────────────

    private static function isAndyEnabled(bool $isGuest = false): bool {
        try {
            $conn = Database::ensureConnection();
            $key = $isGuest ? 'andy_guest_enabled' : 'andy_ai_enabled';
            $res = @$conn->query("SELECT `key`, `value` FROM platform WHERE `key` IN ('andy_ai_enabled', '{$key}')");
            $vals = [];
            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $vals[$r['key']] = $r['value'];
                }
            }
            if (isset($vals['andy_ai_enabled']) && $vals['andy_ai_enabled'] === '0') {
                return false;
            }
            if ($isGuest && isset($vals['andy_guest_enabled']) && $vals['andy_guest_enabled'] === '0') {
                return false;
            }
        } catch (\Throwable $e) {}
        return true;
    }

    public static function processUserMessageWithAndy(int $userId, string $message, array $options = []): array {
        if ($userId <= 0) {
            throw new Exception("Authentication required");
        }

        $topic = !empty($options['topic']) ? mb_substr(trim((string)$options['topic']), 0, 120) : null;
        $currentPage = trim((string)($options['page_context'] ?? 'Dashboard Home'));
        $pagePurpose = trim((string)($options['page_purpose'] ?? ''));
        $recentBreadcrumbs = is_array($options['recent_actions'] ?? null) ? $options['recent_actions'] : [];
        $requestedSessionId = isset($options['session_id']) ? (int)$options['session_id'] : 0;

        $session = $requestedSessionId > 0 ? self::getSessionById($requestedSessionId) : null;
        if (!$session || (int)$session['user_id'] !== $userId || !empty($session['admin_ended']) || !empty($session['user_closed'])) {
            $session = self::getOrCreateUserSession($userId, $currentPage, $topic);
        }
        $sessionId = (int)$session['id'];

        $userMeta = [];
        if ($topic) {
            $userMeta['topic'] = $topic;
        }
        $hasAttachment = false;
        if (!empty($options['attachment_data'])) {
            $att = self::saveChatAttachment($options['attachment_data'], $options['attachment_name'] ?? null);
            if ($att) {
                $userMeta['attachment'] = $att;
                $hasAttachment = true;
            }
        }

        $personaId = $session['handler_type'] === 'human' && (int)$session['persona_id'] > 0
            ? (int)$session['persona_id']
            : 0;

        $userMsg = self::sendMessage(
            $userId,
            $personaId,
            'user',
            $message,
            $sessionId,
            !empty($userMeta) ? $userMeta : null
        );
        if (!empty($options['client_temp_id'])) {
            $userMsg['clientTempId'] = substr((string)$options['client_temp_id'], 0, 64);
        }

        $botMsg = null;
        $escalation = null;

        if (($session['handler_type'] ?? 'bot') === 'bot' && self::isAndyEnabled(false)) {
            require_once __DIR__ . '/DeepSeekService.php';
            $history = self::getSessionMessages($sessionId, 16);
            $userCtx = self::getFullUserContextForAndy($userId);
            if (class_exists('HookManager')) {
                $userCtx = HookManager::applyFilters('chat.andy.context', $userCtx, $userId, $sessionId, $currentPage);
            }

            $ai = DeepSeekService::generateAndyReply(
                $history,
                $userCtx,
                $currentPage,
                $pagePurpose,
                $recentBreadcrumbs,
                $topic,
                false,
                [],
                $hasAttachment
            );
            if (class_exists('HookManager')) {
                $ai = HookManager::applyFilters('chat.andy.reply', $ai, $userId, $sessionId, $message, $userCtx);
            }

            $botMeta = [];
            if (!empty($ai['actions'])) $botMeta['actions'] = $ai['actions'];
            if (!empty($ai['follow_up_chips'])) $botMeta['follow_up_chips'] = $ai['follow_up_chips'];
            if (!empty($ai['diagnostic_card'])) $botMeta['diagnostic_card'] = $ai['diagnostic_card'];

            if (!empty($ai['escalation']['should_escalate'])) {
                $esc = self::createEscalation([
                    'session_id'   => $sessionId,
                    'user_id'      => $userId,
                    'user_name'    => $userCtx['name'] ?? 'Client',
                    'user_email'   => $userCtx['email'] ?? '',
                    'reason'       => $ai['escalation']['reason'] ?: 'Assistance needed from specialist',
                    'summary'      => $ai['escalation']['admin_summary'] ?: "User inquired on {$currentPage}.",
                    'priority'     => $ai['escalation']['priority'] ?? 'normal',
                    'page_context' => $currentPage,
                ], $history);
                $escalation = $esc;
                $botMeta['escalation_id'] = $esc['id'] ?? null;
            }

            $botMsg = self::sendMessage(
                $userId,
                0,
                'bot',
                $ai['reply'],
                $sessionId,
                !empty($botMeta) ? $botMeta : null
            );
        }

        return [
            'session'      => self::getSessionById($sessionId),
            'user_message' => $userMsg,
            'bot_message'  => $botMsg,
            'escalation'   => $escalation,
        ];
    }

    // ─────────────────────────────────────────────────
    // Logged-Out Guest Auth-Page Chat Flow
    // ─────────────────────────────────────────────────

    public static function getOrCreateGuestSession(?string $guestToken = null, ?string $page = null): array {
        $conn = Database::ensureConnection();
        $cleanToken = $guestToken ? preg_replace('/[^a-zA-Z0-9_-]/', '', $guestToken) : '';

        if ($cleanToken !== '') {
            $stmt = $conn->prepare("
                SELECT * FROM chat_sessions
                WHERE guest_token = ? AND admin_ended = 0 AND user_closed = 0
                ORDER BY id DESC LIMIT 1
            ");
            if ($stmt) {
                $stmt->bind_param("s", $cleanToken);
                $stmt->execute();
                if ($row = $stmt->get_result()->fetch_assoc()) {
                    $row['id'] = (int)$row['id'];
                    $row['user_closed'] = (int)$row['user_closed'];
                    $row['admin_ended'] = (int)$row['admin_ended'];
                    return $row;
                }
            }
        }

        if ($cleanToken === '' || strlen($cleanToken) < 12) {
            $cleanToken = 'gst_' . bin2hex(random_bytes(16));
        }

        $ins = $conn->prepare("
            INSERT INTO chat_sessions (user_id, guest_token, handler_type, persona_id, user_closed, admin_ended, last_page, last_message_at)
            VALUES (NULL, ?, 'bot', 0, 0, 0, ?, NOW())
        ");
        $ins->bind_param("ss", $cleanToken, $page);
        $ins->execute();
        return self::getSessionById((int)$conn->insert_id);
    }

    public static function saveGuestDetails(string $guestToken, ?string $name, string $email): array {
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Please enter a valid email address.");
        }
        $name = $name !== null ? mb_substr(trim($name), 0, 100) : null;
        if ($name === '') $name = null;

        $session = self::getOrCreateGuestSession($guestToken);
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE chat_sessions SET guest_name = COALESCE(?, guest_name), guest_email = ? WHERE id = ?");
        $stmt->bind_param("ssi", $name, $email, $session['id']);
        $stmt->execute();

        // Update any open escalation for this session with submitted contact details
        $eStmt = $conn->prepare("UPDATE chat_escalations SET guest_name = COALESCE(?, guest_name), guest_email = ? WHERE session_id = ?");
        if ($eStmt) {
            $eStmt->bind_param("ssi", $name, $email, $session['id']);
            $eStmt->execute();
        }

        $updatedSession = self::getSessionById((int)$session['id']);
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.guest.details_saved', [
                'session'     => $updatedSession,
                'guest_token' => $guestToken,
                'name'        => $name,
                'email'       => $email,
            ]);
        }
        return $updatedSession;
    }

    public static function processGuestMessageWithAndy(?string $guestToken, string $message, array $options = []): array {
        if (!self::isAndyEnabled(true)) {
            throw new Exception("Live AI support is currently disabled for guest visitors.");
        }

        $currentPage = trim((string)($options['page_context'] ?? 'Login'));
        $pagePurpose = trim((string)($options['page_purpose'] ?? ''));
        $topic = !empty($options['topic']) ? mb_substr(trim((string)$options['topic']), 0, 120) : null;
        $recentBreadcrumbs = is_array($options['recent_actions'] ?? null) ? $options['recent_actions'] : [];

        $session = self::getOrCreateGuestSession($guestToken, $currentPage);
        $sessionId = (int)$session['id'];

        $userMeta = [];
        if ($topic) $userMeta['topic'] = $topic;
        $hasAttachment = false;
        if (!empty($options['attachment_data'])) {
            $att = self::saveChatAttachment($options['attachment_data'], $options['attachment_name'] ?? null);
            if ($att) {
                $userMeta['attachment'] = $att;
                $hasAttachment = true;
            }
        }

        $userMsg = self::sendMessage(0, 0, 'user', $message, $sessionId, !empty($userMeta) ? $userMeta : null);

        $botMsg = null;
        $escalation = null;

        if (($session['handler_type'] ?? 'bot') === 'bot') {
            require_once __DIR__ . '/DeepSeekService.php';
            $history = self::getSessionMessages($sessionId, 16);
            $guestDetails = [
                'name'  => $session['guest_name'] ?? '',
                'email' => $session['guest_email'] ?? '',
            ];

            $ai = DeepSeekService::generateAndyReply(
                $history,
                [],
                $currentPage,
                $pagePurpose,
                $recentBreadcrumbs,
                $topic,
                true,
                $guestDetails,
                $hasAttachment
            );

            $botMeta = [];
            if (!empty($ai['actions'])) $botMeta['actions'] = $ai['actions'];
            if (!empty($ai['follow_up_chips'])) $botMeta['follow_up_chips'] = $ai['follow_up_chips'];
            if (!empty($ai['show_guest_prompt'])) $botMeta['show_guest_prompt'] = true;

            if (!empty($ai['escalation']['should_escalate'])) {
                $esc = self::createEscalation([
                    'session_id'   => $sessionId,
                    'user_id'      => null,
                    'guest_token'  => $session['guest_token'],
                    'guest_name'   => $session['guest_name'] ?? 'Guest Visitor',
                    'guest_email'  => $session['guest_email'] ?? '',
                    'reason'       => $ai['escalation']['reason'] ?: 'Guest needs specialist follow-up',
                    'summary'      => $ai['escalation']['admin_summary'] ?: "Guest visitor on {$currentPage} requested help.",
                    'priority'     => $ai['escalation']['priority'] ?? 'normal',
                    'page_context' => $currentPage,
                ], $history);
                $escalation = $esc;
                $botMeta['escalation_id'] = $esc['id'] ?? null;
            }

            $botMsg = self::sendMessage(0, 0, 'bot', $ai['reply'], $sessionId, !empty($botMeta) ? $botMeta : null);
        }

        return [
            'session'      => self::getSessionById($sessionId),
            'guest_token'  => $session['guest_token'],
            'user_message' => $userMsg,
            'bot_message'  => $botMsg,
            'escalation'   => $escalation,
        ];
    }

    public static function closeGuestSession(string $guestToken): bool {
        $cleanToken = preg_replace('/[^a-zA-Z0-9_-]/', '', $guestToken);
        if ($cleanToken === '') return false;
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE chat_sessions SET user_closed = 1, user_closed_at = NOW() WHERE guest_token = ? AND admin_ended = 0");
        if (!$stmt) return false;
        $stmt->bind_param("s", $cleanToken);
        return $stmt->execute();
    }

    public static function linkGuestSessionToUser(string $guestToken, int $userId): ?array {
        $cleanToken = preg_replace('/[^a-zA-Z0-9_-]/', '', $guestToken);
        if ($cleanToken === '' || $userId <= 0) return null;
        $conn = Database::ensureConnection();

        $sStmt = $conn->prepare("SELECT * FROM chat_sessions WHERE guest_token = ? AND admin_ended = 0 ORDER BY id DESC LIMIT 1");
        if (!$sStmt) return null;
        $sStmt->bind_param("s", $cleanToken);
        $sStmt->execute();
        $sess = $sStmt->get_result()->fetch_assoc();
        if (!$sess) return null;

        $sid = (int)$sess['id'];
        $conn->query("UPDATE chat_sessions SET user_id = {$userId} WHERE id = {$sid} AND user_id IS NULL");
        $conn->query("UPDATE chat_messages SET user_id = {$userId} WHERE session_id = {$sid} AND user_id IS NULL");
        $conn->query("UPDATE chat_escalations SET user_id = {$userId} WHERE session_id = {$sid} AND user_id IS NULL");

        try {
            require_once __DIR__ . '/CrmTrackingService.php';
            CrmTrackingService::linkGuestVisitsToUser($cleanToken, $userId);
        } catch (\Throwable $e) {
            error_log("ChatService::linkGuestSessionToUser visit link error: " . $e->getMessage());
        }

        return self::getSessionById($sid);
    }

    // ─────────────────────────────────────────────────
    // Read Receipts, Inbox & Escalations
    // ─────────────────────────────────────────────────

    public static function markMessagesRead(int $userId, int $personaId, string $readerRole, int $sessionId = 0): int {
        if ($userId <= 0) return 0;
        $conn = Database::ensureConnection();
        $isAdminReader = ($readerRole === 'admin' || $readerRole === 'superadmin');

        if ($sessionId > 0) {
            $stmt = $isAdminReader
                ? $conn->prepare("UPDATE chat_messages SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE session_id = ? AND sender = 'user' AND is_read = 0 AND is_ended = 0")
                : $conn->prepare("UPDATE chat_messages SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE session_id = ? AND sender IN ('admin','bot') AND is_read = 0 AND is_ended = 0");
            if (!$stmt) return 0;
            $stmt->bind_param("i", $sessionId);
            $stmt->execute();
            return max(0, (int)$stmt->affected_rows);
        }

        if ($isAdminReader) {
            $stmt = $conn->prepare("UPDATE chat_messages SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE user_id = ? AND sender = 'user' AND is_read = 0 AND is_ended = 0");
            if (!$stmt) return 0;
            $stmt->bind_param("i", $userId);
        } else {
            $stmt = $conn->prepare("UPDATE chat_messages SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE user_id = ? AND sender IN ('admin','bot') AND is_read = 0 AND is_ended = 0");
            if (!$stmt) return 0;
            $stmt->bind_param("i", $userId);
        }

        $stmt->execute();
        return max(0, (int)$stmt->affected_rows);
    }

    public static function getUserUnreadCount(int $userId): int {
        if ($userId <= 0) return 0;
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS cnt
            FROM chat_messages m
            LEFT JOIN chat_sessions s ON s.id = m.session_id
            WHERE m.user_id = ?
              AND m.sender IN ('admin', 'bot')
              AND m.is_read = 0
              AND m.is_ended = 0
              AND (s.id IS NULL OR (s.admin_ended = 0 AND s.user_closed = 0))
        ");
        if (!$stmt) return 0;
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return (int)($row['cnt'] ?? 0);
    }

    public static function getAdminConversations(int $limit = 60): array {
        $conn = Database::ensureConnection();
        $limit = max(1, min(100, $limit));
        $onlineCutoff = OnlineActivityService::getCutoffUtc();

        $sql = "
            SELECT
                s.id AS session_id,
                s.user_id,
                s.guest_token,
                s.guest_name,
                s.guest_email,
                s.handler_type,
                s.persona_id,
                s.user_closed,
                s.admin_ended,
                s.last_page,
                s.last_message_at,
                u.email AS user_email,
                u.fname,
                u.lname,
                p.name AS persona_name,
                p.role AS persona_role,
                p.avatar AS persona_avatar,
                CASE
                    WHEN acc.online_status IN ('online', 'away')
                     AND acc.last_heartbeat IS NOT NULL
                     AND acc.last_heartbeat > '{$onlineCutoff}'
                    THEN acc.online_status
                    ELSE 'offline'
                END AS online_status,
                lm.sender AS last_sender,
                lm.message AS last_message,
                lm.created_at AS msg_created_at,
                (
                    SELECT COUNT(*) FROM chat_messages um
                    WHERE um.session_id = s.id AND um.sender = 'user' AND um.is_read = 0
                ) AS unread_count,
                esc.id AS escalation_id,
                esc.priority AS escalation_priority,
                esc.reason AS escalation_reason,
                esc.status AS escalation_status,
                esc.created_at AS escalation_created_at
            FROM chat_sessions s
            INNER JOIN (
                SELECT session_id, MAX(id) AS max_msg_id
                FROM chat_messages
                WHERE session_id IS NOT NULL
                GROUP BY session_id
            ) latest ON latest.session_id = s.id
            INNER JOIN chat_messages lm ON lm.id = latest.max_msg_id
            LEFT JOIN users u ON u.id = s.user_id
            LEFT JOIN chat_personas p ON p.id = s.persona_id
            LEFT JOIN accounts acc ON acc.user_id = u.id AND acc.id_hash = u.current_account
            LEFT JOIN chat_escalations esc ON esc.session_id = s.id AND esc.status IN ('open', 'claimed')
            WHERE s.admin_ended = 0
            ORDER BY (CASE WHEN esc.status = 'open' THEN 1 ELSE 0 END) DESC, COALESCE(lm.created_at, s.last_message_at) DESC, lm.id DESC
            LIMIT ?
        ";

        $stmt = $conn->prepare($sql);
        if (!$stmt) return [];
        $stmt->bind_param("i", $limit);
        $stmt->execute();
        $res = $stmt->get_result();

        $conversations = [];
        while ($row = $res->fetch_assoc()) {
            $isGuest = empty($row['user_id']);
            $isBotHandler = ($row['handler_type'] ?? 'bot') === 'bot';
            $ts = $row['msg_created_at'] ?: $row['last_message_at'];
            $conversations[] = [
                'session_id'            => (int)$row['session_id'],
                'is_guest'              => $isGuest,
                'user_id'               => $row['user_id'] ? (int)$row['user_id'] : null,
                'guest_token'           => $row['guest_token'],
                'guest_name'            => $row['guest_name'],
                'guest_email'           => $row['guest_email'],
                'email'                 => $isGuest
                    ? ($row['guest_email'] ?: ('Guest (' . substr((string)$row['guest_token'], 0, 10) . ')'))
                    : ($row['user_email'] ?? ("User #{$row['user_id']}")),
                'first_name'            => $isGuest ? ($row['guest_name'] ?: 'Guest') : ($row['fname'] ?? ''),
                'last_name'             => $isGuest ? '' : ($row['lname'] ?? ''),
                'handler_type'          => $row['handler_type'] ?? 'bot',
                'persona_id'            => (int)($row['persona_id'] ?? 0),
                'persona_name'          => $isBotHandler ? 'Andy' : ($row['persona_name'] ?? 'Support Agent'),
                'persona_role'          => $isBotHandler ? 'AI Assistant' : ($row['persona_role'] ?? 'Customer Representative'),
                'persona_avatar'        => $isBotHandler ? 'static/images/suzi-avatar-nc.svg' : ($row['persona_avatar'] ?? null),
                'last_message'          => $row['last_message'],
                'last_sender'           => $row['last_sender'],
                'last_page'             => $row['last_page'],
                'last_message_at'       => $ts,
                'last_message_at_iso'   => self::formatIsoTimestamp($ts),
                'user_closed'           => (int)$row['user_closed'],
                'admin_ended'           => (int)$row['admin_ended'],
                'is_ended'              => (int)$row['admin_ended'],
                'unread_count'          => (int)$row['unread_count'],
                'online_status'         => $isGuest ? 'away' : ($row['online_status'] ?? 'offline'),
                'escalation_id'         => $row['escalation_id'] ? (int)$row['escalation_id'] : null,
                'escalation_priority'   => $row['escalation_priority'] ?? null,
                'escalation_reason'     => $row['escalation_reason'] ?? null,
                'escalation_status'     => $row['escalation_status'] ?? null,
                'escalation_created_iso'=> $row['escalation_created_at'] ? self::formatIsoTimestamp($row['escalation_created_at']) : null,
            ];
        }

        return $conversations;
    }

    // ─────────────────────────────────────────────────
    // Escalation Queue & Email Notification
    // ─────────────────────────────────────────────────

    public static function createEscalation(array $data, array $transcript = []): array {
        $conn = Database::ensureConnection();
        $sessionId = (int)($data['session_id'] ?? 0);
        if ($sessionId <= 0) {
            throw new Exception("Session ID required for escalation");
        }

        // Prevent duplicate open escalation spam on same session
        $dup = $conn->prepare("SELECT * FROM chat_escalations WHERE session_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
        if ($dup) {
            $dup->bind_param("i", $sessionId);
            $dup->execute();
            if ($existing = $dup->get_result()->fetch_assoc()) {
                $existing['id'] = (int)$existing['id'];
                return $existing;
            }
        }

        $userId = !empty($data['user_id']) ? (int)$data['user_id'] : null;
        $guestToken = !empty($data['guest_token']) ? (string)$data['guest_token'] : null;
        $guestName = !empty($data['guest_name']) ? mb_substr((string)$data['guest_name'], 0, 100) : null;
        $guestEmail = !empty($data['guest_email']) ? mb_substr((string)$data['guest_email'], 0, 150) : null;
        $reason = mb_substr(trim((string)($data['reason'] ?? 'Human assistance requested')), 0, 120);
        $summary = trim((string)($data['summary'] ?? 'Andy escalated this conversation for human support.'));
        $priority = in_array($data['priority'] ?? 'normal', ['normal', 'high', 'urgent'], true)
            ? $data['priority']
            : 'normal';
        $pageCtx = !empty($data['page_context']) ? mb_substr((string)$data['page_context'], 0, 150) : null;

        $stmt = $conn->prepare("
            INSERT INTO chat_escalations (session_id, user_id, guest_token, guest_name, guest_email, reason, summary, priority, page_context, status, email_sent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', 0)
        ");
        $stmt->bind_param("iisssssss", $sessionId, $userId, $guestToken, $guestName, $guestEmail, $reason, $summary, $priority, $pageCtx);
        $stmt->execute();
        $escId = (int)$conn->insert_id;

        require_once __DIR__ . '/MailService.php';
        require_once __DIR__ . '/WebSocketNotificationQueue.php';

        $payload = [
            'id'           => $escId,
            'session_id'   => $sessionId,
            'user_id'      => $userId,
            'user_name'    => $data['user_name'] ?? $guestName ?? 'Visitor',
            'user_email'   => $data['user_email'] ?? '',
            'guest_token'  => $guestToken,
            'guest_name'   => $guestName,
            'guest_email'  => $guestEmail,
            'reason'       => $reason,
            'summary'      => $summary,
            'priority'     => $priority,
            'page_context' => $pageCtx,
            'status'       => 'open',
            'created_at'   => date('Y-m-d H:i:s'),
            'created_at_iso' => date('c'),
        ];

        $emailSent = MailService::sendCrmEscalationEmail($payload, $transcript);
        if ($emailSent) {
            $conn->query("UPDATE chat_escalations SET email_sent = 1 WHERE id = {$escId}");
            $payload['email_sent'] = 1;
        }

        WebSocketNotificationQueue::queueEscalationAlert($payload);
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::onEscalationCreated($payload, $transcript);
        } catch (\Throwable $e) {
            error_log("ChatService::createEscalation Telegram hook error: " . $e->getMessage());
        }
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.escalation.created', $payload, $transcript);
        }
        return $payload;
    }

    public static function getOpenEscalations(int $limit = 30): array {
        $conn = Database::ensureConnection();
        $limit = max(1, min(100, $limit));

        $stmt = $conn->prepare("
            SELECT e.*, u.fname, u.lname, u.email AS account_email, s.handler_type, s.user_closed
            FROM chat_escalations e
            LEFT JOIN users u ON u.id = e.user_id
            LEFT JOIN chat_sessions s ON s.id = e.session_id
            WHERE e.status = 'open' AND (s.id IS NULL OR s.admin_ended = 0)
            ORDER BY FIELD(e.priority, 'urgent', 'high', 'normal'), e.id DESC
            LIMIT ?
        ");
        if (!$stmt) return [];
        $stmt->bind_param("i", $limit);
        $stmt->execute();
        $res = $stmt->get_result();

        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $isGuest = empty($row['user_id']);
            $fullName = trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? ''));
            $rows[] = [
                'id'             => (int)$row['id'],
                'session_id'     => (int)$row['session_id'],
                'is_guest'       => $isGuest,
                'user_id'        => $row['user_id'] ? (int)$row['user_id'] : null,
                'user_name'      => $isGuest ? ($row['guest_name'] ?: 'Guest Visitor') : ($fullName !== '' ? $fullName : ($row['account_email'] ?? 'Client')),
                'user_email'     => $isGuest ? ($row['guest_email'] ?: 'No email provided') : ($row['account_email'] ?? ''),
                'guest_token'    => $row['guest_token'],
                'reason'         => $row['reason'],
                'summary'        => $row['summary'],
                'priority'       => $row['priority'],
                'page_context'   => $row['page_context'],
                'status'         => $row['status'],
                'user_closed'    => (int)($row['user_closed'] ?? 0),
                'created_at'     => $row['created_at'],
                'created_at_iso' => self::formatIsoTimestamp($row['created_at']),
            ];
        }
        return $rows;
    }

    public static function claimEscalation(int $sessionId, int $adminId = 0, int $personaId = 0): void {
        if ($sessionId <= 0) return;
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            UPDATE chat_escalations
            SET status = 'claimed', claimed_by_admin_id = ?, claimed_persona_id = ?, claimed_at = NOW()
            WHERE session_id = ? AND status = 'open'
        ");
        if ($stmt) {
            $stmt->bind_param("iii", $adminId, $personaId, $sessionId);
            $stmt->execute();
            if (class_exists('HookManager')) {
                HookManager::doAction('chat.escalation.claimed', [
                    'session_id' => $sessionId,
                    'admin_id'   => $adminId,
                    'persona_id' => $personaId,
                ]);
            }
        }
    }

    public static function resolveEscalation(int $escalationId): bool {
        if ($escalationId <= 0) return false;
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE chat_escalations SET status = 'resolved', resolved_at = NOW() WHERE id = ?");
        if (!$stmt) return false;
        $stmt->bind_param("i", $escalationId);
        $ok = $stmt->execute();
        if ($ok && class_exists('HookManager')) {
            HookManager::doAction('chat.escalation.resolved', [
                'escalation_id' => $escalationId,
            ]);
        }
        return $ok;
    }

    // ─────────────────────────────────────────────────
    // Internal Admin Whisper Notes
    // ─────────────────────────────────────────────────

    public static function getUserNotes(int $userId, int $limit = 30): array {
        if ($userId <= 0) return [];
        $conn = Database::ensureConnection();
        $limit = max(1, min(100, $limit));
        $stmt = $conn->prepare("SELECT * FROM crm_user_notes WHERE user_id = ? ORDER BY id DESC LIMIT ?");
        if (!$stmt) return [];
        $stmt->bind_param("ii", $userId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        $notes = [];
        while ($row = $res->fetch_assoc()) {
            $notes[] = [
                'id'             => (int)$row['id'],
                'user_id'        => (int)$row['user_id'],
                'admin_id'       => $row['admin_id'] ? (int)$row['admin_id'] : null,
                'admin_email'    => $row['admin_email'] ?? 'Admin',
                'note'           => $row['note'],
                'created_at'     => $row['created_at'],
                'created_at_iso' => self::formatIsoTimestamp($row['created_at']),
            ];
        }
        return $notes;
    }

    public static function addUserNote(int $userId, int $adminId, ?string $adminEmail, string $note): array {
        $note = trim($note);
        if ($userId <= 0 || $note === '') {
            throw new Exception("User ID and note text are required.");
        }
        $note = mb_substr($note, 0, 2000);
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("INSERT INTO crm_user_notes (user_id, admin_id, admin_email, note) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("iiss", $userId, $adminId, $adminEmail, $note);
        if (!$stmt->execute()) {
            throw new Exception("Failed to save note.");
        }
        $noteData = [
            'id'             => (int)$conn->insert_id,
            'user_id'        => $userId,
            'admin_id'       => $adminId,
            'admin_email'    => $adminEmail ?? 'Admin',
            'note'           => $note,
            'created_at'     => date('Y-m-d H:i:s'),
            'created_at_iso' => date('c'),
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('crm.note.added', $noteData);
        }
        return $noteData;
    }

    public static function deleteUserNote(int $noteId): bool {
        if ($noteId <= 0) return false;
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("DELETE FROM crm_user_notes WHERE id = ?");
        if (!$stmt) return false;
        $stmt->bind_param("i", $noteId);
        $ok = $stmt->execute();
        if ($ok && class_exists('HookManager')) {
            HookManager::doAction('crm.note.deleted', [
                'note_id' => $noteId,
            ]);
        }
        return $ok;
    }

    // ─────────────────────────────────────────────────
    // Feedback & Rich AI Context Loaders
    // ─────────────────────────────────────────────────

    public static function saveFeedback(int $userId, int $personaId, string $rating, ?string $comment = null): array {
        if ($userId <= 0) {
            throw new Exception("Invalid user ID");
        }
        $rating = strtolower(trim($rating));
        if (!in_array($rating, ['up', 'down'], true)) {
            throw new Exception("Rating must be 'up' or 'down'");
        }
        $resolvedPersonaId = $personaId > 0 ? self::resolveActivePersonaId($userId, $personaId) : 0;
        $comment = $comment !== null ? mb_substr(trim($comment), 0, 1000) : null;
        if ($comment === '') $comment = null;

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("INSERT INTO chat_feedback (user_id, persona_id, rating, comment) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("iiss", $userId, $resolvedPersonaId, $rating, $comment);
        if (!$stmt->execute()) {
            throw new Exception("Failed to save chat feedback");
        }

        $feedbackData = [
            'id'         => (int)$conn->insert_id,
            'user_id'    => $userId,
            'persona_id' => $resolvedPersonaId,
            'rating'     => $rating,
            'comment'    => $comment,
            'created_at' => date('c'),
        ];
        if (class_exists('HookManager')) {
            HookManager::doAction('chat.feedback.saved', $feedbackData);
        }
        return $feedbackData;
    }

    public static function getRecentFeedback(int $userId, int $limit = 5): array {
        if ($userId <= 0) return [];
        $conn = Database::ensureConnection();
        $limit = max(1, min(20, $limit));

        $stmt = @$conn->prepare("
            SELECT f.*, p.name AS persona_name
            FROM chat_feedback f
            LEFT JOIN chat_personas p ON p.id = f.persona_id
            WHERE f.user_id = ?
            ORDER BY f.id DESC
            LIMIT ?
        ");
        if (!$stmt) return [];
        $stmt->bind_param("ii", $userId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = [
                'id'             => (int)$row['id'],
                'persona_id'     => (int)$row['persona_id'],
                'persona_name'   => ((int)$row['persona_id'] === 0) ? 'Andy (AI)' : ($row['persona_name'] ?? 'Support Agent'),
                'rating'         => $row['rating'],
                'comment'        => $row['comment'],
                'created_at'     => $row['created_at'],
                'created_at_iso' => self::formatIsoTimestamp($row['created_at']),
            ];
        }
        return $rows;
    }

    public static function getFullUserContextForAndy(int $userId): array {
        require_once __DIR__ . '/PlatformService.php';
        require_once __DIR__ . '/PlanService.php';
        $cfdsEnabled = PlatformService::isCfdsEnabled(true);
        $optionsEnabled = PlatformService::isOptionsEnabled(true);

        $context = [
            'user_id'                        => $userId,
            'name'                           => 'Guest',
            'email'                          => '',
            'country'                        => '',
            'wallet_balance'                 => 0.0,
            'first_deposit'                  => 'no',
            'basic_kyc_completed'            => false,
            'financial_assessment_completed' => false,
            'kyc_status'                     => 'unknown',
            'poi_status'                     => 'unverified',
            'poi_reject_reason'              => null,
            'poa_status'                     => 'unverified',
            'poa_reject_reason'              => null,
            'tax_info_required'              => false,
            'tax_info_filled'                => false,
            'kyc_gates'                      => [],
            'active_plan'                    => null,
            'active_plan_detail'             => null,
            'expired_plan_detail'            => null,
            'pending_deposits'               => 0,
            'pending_withdrawals'            => 0,
            'recent_payments'                => [],
            'plans'                          => [],
        ];
        if ($optionsEnabled) {
            $context['options_balance'] = 0.0;
            $context['options_demo_balance'] = 0.0;
            $context['automation_status'] = 'none';
            $context['automation_symbol'] = null;
            $context['automation_contracts_count'] = 0;
            $context['automation_realized_profit'] = 0.0;
            $context['recent_options_trades'] = [];
            $context['open_options_count'] = 0;
        }
        if ($cfdsEnabled) {
            $context['cfd_balance'] = 0.0;
            $context['cfd_demo_balance'] = 0.0;
            $context['cfd_real_leverage'] = null;
            $context['cfd_limits'] = null;
            $context['open_cfd_count'] = 0;
            $context['pending_cfd_count'] = 0;
        }
        if ($userId <= 0) return $context;

        try {
            $conn = Database::ensureConnection();
            require_once __DIR__ . '/EmailRiskService.php';
            EmailRiskService::ensureSchema($conn);

            $uStmt = @$conn->prepare("
                SELECT fname, lname, email, country, wallet_balance, first_deposit, kyc_status,
                       poi_status, poi_reject_reason, poa_status, poa_reject_reason,
                       basic_kyc_completed, financial_assessment_completed, tax_info_required, tax_info_filled,
                       COALESCE(is_suspicious, 0) AS is_suspicious,
                       COALESCE(risk_score, 0) AS risk_score,
                       risk_reasons_json, risk_source
                FROM users WHERE id = ? LIMIT 1
            ");
            if ($uStmt) {
                $uStmt->bind_param("i", $userId);
                $uStmt->execute();
                if ($uRow = $uStmt->get_result()->fetch_assoc()) {
                    $fullName = trim(($uRow['fname'] ?? '') . ' ' . ($uRow['lname'] ?? ''));
                    $context['name'] = $fullName !== '' ? $fullName : ($uRow['email'] ?? 'Client');
                    $context['email'] = $uRow['email'] ?? '';
                    $context['country'] = $uRow['country'] ?? '';
                    $context['wallet_balance'] = round((float)($uRow['wallet_balance'] ?? 0), 2);
                    $context['first_deposit'] = $uRow['first_deposit'] ?? 'no';
                    $context['kyc_status'] = $uRow['kyc_status'] ?? 'pending';
                    $context['poi_status'] = $uRow['poi_status'] ?? 'unverified';
                    $context['poi_reject_reason'] = $uRow['poi_reject_reason'] ?? null;
                    $context['poa_status'] = $uRow['poa_status'] ?? 'unverified';
                    $context['poa_reject_reason'] = $uRow['poa_reject_reason'] ?? null;
                    $context['basic_kyc_completed'] = !empty($uRow['basic_kyc_completed']);
                    $context['financial_assessment_completed'] = !empty($uRow['financial_assessment_completed']);
                    $context['tax_info_required'] = !empty($uRow['tax_info_required']);
                    $context['tax_info_filled'] = !empty($uRow['tax_info_filled']);
                    $context['is_suspicious'] = !empty($uRow['is_suspicious']);
                    $context['risk_score'] = (int)($uRow['risk_score'] ?? 0);
                    $context['risk_source'] = $uRow['risk_source'] ?? null;
                    $context['risk_reasons'] = !empty($uRow['risk_reasons_json']) ? (json_decode((string)$uRow['risk_reasons_json'], true) ?: []) : [];
                    $context['is_full_verified'] = (
                        !empty($uRow['basic_kyc_completed']) &&
                        ($uRow['poi_status'] ?? '') === 'verified' &&
                        ($uRow['poa_status'] ?? '') === 'verified' &&
                        !empty($uRow['financial_assessment_completed'])
                    );
                }
            }

            $kRes = @$conn->query("SELECT `key`, `value` FROM kyc_data");
            if ($kRes) {
                while ($kRow = $kRes->fetch_assoc()) {
                    $context['kyc_gates'][$kRow['key']] = $kRow['value'];
                }
            }

            $aStmt = @$conn->prepare("SELECT service, type, balance, leverage FROM accounts WHERE user_id = ?");
            if ($aStmt) {
                $aStmt->bind_param("i", $userId);
                $aStmt->execute();
                $aRes = $aStmt->get_result();
                while ($aRow = $aRes->fetch_assoc()) {
                    $svc = (string)($aRow['service'] ?? '');
                    $typ = (string)($aRow['type'] ?? '');
                    if ($optionsEnabled && $svc === 'options' && $typ === 'real') {
                        $context['options_balance'] += round((float)$aRow['balance'], 2);
                    } elseif ($optionsEnabled && $svc === 'options' && $typ === 'demo') {
                        $context['options_demo_balance'] += round((float)$aRow['balance'], 2);
                    } elseif ($cfdsEnabled && ($svc === 'cfds' || $svc === '')) {
                        if ($typ === 'real') {
                            $context['cfd_balance'] += round((float)$aRow['balance'], 2);
                            if (isset($aRow['leverage']) && $aRow['leverage'] !== null && (int)$aRow['leverage'] > 0) {
                                $context['cfd_real_leverage'] = (int)$aRow['leverage'];
                            }
                        } elseif ($typ === 'demo') {
                            $context['cfd_demo_balance'] += round((float)$aRow['balance'], 2);
                        }
                    }
                }
            }

            $plStmt = @$conn->prepare("SELECT id, plan_slug, funded_amount, balance, profit, status, purchased_at, expires_at FROM user_plans WHERE user_id = ? AND status IN ('active', 'expired') ORDER BY id DESC LIMIT 3");
            if ($plStmt) {
                $plStmt->bind_param("i", $userId);
                $plStmt->execute();
                $plRes = $plStmt->get_result();
                while ($plRow = $plRes->fetch_assoc()) {
                    $daysRemaining = null;
                    if (!empty($plRow['expires_at'])) {
                        $daysRemaining = max(0, (int)ceil((strtotime($plRow['expires_at']) - time()) / 86400));
                    }
                    $detail = [
                        'id'             => (int)$plRow['id'],
                        'plan_slug'      => $plRow['plan_slug'],
                        'funded_amount'  => round((float)$plRow['funded_amount'], 2),
                        'balance'        => round((float)$plRow['balance'], 2),
                        'profit'         => round((float)$plRow['profit'], 2),
                        'status'         => $plRow['status'],
                        'expires_at'     => $plRow['expires_at'],
                        'days_remaining' => $daysRemaining,
                    ];
                    if ($plRow['status'] === 'active' && !$context['active_plan_detail']) {
                        $context['active_plan_detail'] = $detail;
                        $context['active_plan'] = ucfirst((string)$plRow['plan_slug'])
                            . ' ($' . number_format((float)$plRow['balance'], 2)
                            . ($plRow['expires_at'] ? ', exp ' . substr($plRow['expires_at'], 0, 10) : '') . ')';
                    } elseif ($plRow['status'] === 'expired' && (float)$plRow['balance'] > 0 && !$context['expired_plan_detail']) {
                        $context['expired_plan_detail'] = $detail;
                    }
                }
            }

            if ($optionsEnabled) {
                $auStmt = @$conn->prepare("SELECT status, symbol, contracts_count, realized_profit FROM options_automation_sessions WHERE user_id = ? ORDER BY id DESC LIMIT 1");
                if ($auStmt) {
                    $auStmt->bind_param("i", $userId);
                    $auStmt->execute();
                    if ($auRow = $auStmt->get_result()->fetch_assoc()) {
                        $context['automation_status'] = $auRow['status'];
                        $context['automation_symbol'] = $auRow['symbol'];
                        $context['automation_contracts_count'] = (int)($auRow['contracts_count'] ?? 0);
                        $context['automation_realized_profit'] = round((float)($auRow['realized_profit'] ?? 0), 2);
                    }
                }
            }

            if ($cfdsEnabled) {
                try {
                    $context['cfd_limits'] = PlanService::getEffectiveCfdLimits($userId);
                } catch (\Throwable $e) {
                    // ignore
                }
                try {
                    $cpStmt = @$conn->prepare("SELECT status, COUNT(*) AS cnt FROM cfds_positions WHERE user_id = ? AND status IN ('open', 'pending') GROUP BY status");
                    if ($cpStmt) {
                        $cpStmt->bind_param("i", $userId);
                        $cpStmt->execute();
                        $cpRes = $cpStmt->get_result();
                        while ($cpRow = $cpRes->fetch_assoc()) {
                            if ($cpRow['status'] === 'open') {
                                $context['open_cfd_count'] = (int)$cpRow['cnt'];
                            } elseif ($cpRow['status'] === 'pending') {
                                $context['pending_cfd_count'] = (int)$cpRow['cnt'];
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // ignore
                }
            }

            $payStmt = @$conn->prepare("SELECT method, type, amount, status, coin, date FROM payments WHERE user_id = ? ORDER BY id DESC LIMIT 6");
            if ($payStmt) {
                $payStmt->bind_param("i", $userId);
                $payStmt->execute();
                $pRes = $payStmt->get_result();
                while ($pRow = $pRes->fetch_assoc()) {
                    if ($pRow['status'] === 'pending' && $pRow['type'] === 'credit') {
                        $context['pending_deposits']++;
                    }
                    $context['recent_payments'][] = [
                        'method' => $pRow['method'],
                        'type'   => $pRow['type'],
                        'amount' => round((float)$pRow['amount'], 2),
                        'status' => $pRow['status'],
                        'coin'   => $pRow['coin'],
                        'date'   => $pRow['date'],
                    ];
                }
            }

            $wStmt = @$conn->prepare("SELECT COUNT(*) AS cnt FROM pending_withdrawals WHERE user_id = ?");
            if ($wStmt) {
                $wStmt->bind_param("i", $userId);
                $wStmt->execute();
                if ($wRow = $wStmt->get_result()->fetch_assoc()) {
                    $context['pending_withdrawals'] = (int)$wRow['cnt'];
                }
            }

            if ($optionsEnabled) {
                $ocStmt = @$conn->prepare("SELECT symbol, direction, stake, status, pnl, created_at FROM options_contracts WHERE user_id = ? ORDER BY id DESC LIMIT 5");
                if ($ocStmt) {
                    $ocStmt->bind_param("i", $userId);
                    $ocStmt->execute();
                    $ocRes = $ocStmt->get_result();
                    while ($ocRow = $ocRes->fetch_assoc()) {
                        if ($ocRow['status'] === 'open') {
                            $context['open_options_count']++;
                        }
                        $context['recent_options_trades'][] = [
                            'symbol'    => $ocRow['symbol'],
                            'direction' => $ocRow['direction'],
                            'stake'     => round((float)$ocRow['stake'], 2),
                            'status'    => $ocRow['status'],
                            'pnl'       => round((float)($ocRow['pnl'] ?? 0), 2),
                        ];
                    }
                }
            }

            $planCols = $optionsEnabled
                ? "slug, name, min_amount, duration_days, daily_profit_min, daily_profit_max, ai_auto_trading, max_leverage, min_spread"
                : "slug, name, min_amount, duration_days, max_leverage, min_spread";
            $catRes = @$conn->query("SELECT {$planCols} FROM plans WHERE is_active = 1 ORDER BY sort_order ASC");
            $entryPaidSlug = 'basic';
            if ($catRes) {
                $firstPaidFound = false;
                while ($catRow = $catRes->fetch_assoc()) {
                    $slugLower = strtolower(trim((string)($catRow['slug'] ?? '')));
                    $isFreeTier = ($slugLower === 'free');
                    $catRow['is_default_free'] = $isFreeTier;
                    $catRow['is_purchasable'] = !$isFreeTier;
                    if ($isFreeTier) {
                        $catRow['purchase_required'] = false;
                        $catRow['note'] = 'Default tier on registration (not purchasable; nominal DB value is not a purchase price).';
                    } elseif (!$firstPaidFound) {
                        $entryPaidSlug = $slugLower;
                        $firstPaidFound = true;
                    }
                    $context['plans'][] = $catRow;
                }
            }

            // Cross-channel CRM 360° context (visited pages + recent support mails + AI summary)
            $crmRes = @$conn->query("SELECT ai_summary, recommended_plan_slug, plan_funding_gap, plan_readiness_score, lifecycle_stage FROM crm_client_profiles WHERE user_id = {$userId} LIMIT 1");
            if ($crmRes && ($crmRow = $crmRes->fetch_assoc())) {
                $context['crm_ai_summary'] = (string)($crmRow['ai_summary'] ?? '');
                $recSlug = strtolower(trim((string)($crmRow['recommended_plan_slug'] ?? '')));
                $context['recommended_plan_slug'] = ($recSlug === '' || $recSlug === 'free') ? $entryPaidSlug : $recSlug;
                $context['plan_funding_gap'] = round((float)($crmRow['plan_funding_gap'] ?? 0), 2);
                $context['plan_readiness_score'] = (int)($crmRow['plan_readiness_score'] ?? 0);
                $context['lifecycle_stage'] = (string)($crmRow['lifecycle_stage'] ?? '');
            }
            $pvRes = @$conn->query("SELECT page_title, page_category, event_type, dwell_seconds, visited_at FROM crm_page_visits WHERE user_id = {$userId} ORDER BY visited_at DESC, id DESC LIMIT 6");
            if ($pvRes) {
                $context['recent_visited_pages'] = [];
                while ($pvr = $pvRes->fetch_assoc()) {
                    $context['recent_visited_pages'][] = $pvr;
                }
            }
            $smRes = @$conn->query("SELECT direction, subject, mail_date FROM support_mail_messages WHERE linked_user_id = {$userId} AND folder != 'trash' ORDER BY mail_date DESC, id DESC LIMIT 3");
            if ($smRes) {
                $context['recent_support_mails'] = [];
                while ($smr = $smRes->fetch_assoc()) {
                    $context['recent_support_mails'][] = $smr;
                }
            }
        } catch (\Throwable $e) {
            error_log("ChatService::getFullUserContextForAndy warning: " . $e->getMessage());
        }

        return $context;
    }

    public static function sendProactiveAiNudge(int $userId, string $message, array $meta = []): array
    {
        $message = trim($message);
        if ($userId <= 0 || $message === '') {
            return ['ok' => false, 'error' => 'Valid user ID and message are required.'];
        }
        $conn = Database::ensureConnection();

        // Never hijack an active live human persona conversation
        $hRes = $conn->query("SELECT id, handler_type, persona_id FROM chat_sessions WHERE user_id = {$userId} AND admin_ended = 0 ORDER BY id DESC LIMIT 1");
        $session = $hRes ? $hRes->fetch_assoc() : null;
        if ($session && ($session['handler_type'] ?? '') === 'human') {
            return ['ok' => false, 'error' => 'Client is currently chatting with a live human agent. Reply in the CRM chat instead.'];
        }

        if (!$session) {
            $now = gmdate('Y-m-d H:i:s');
            $insSess = $conn->prepare("INSERT INTO chat_sessions (user_id, handler_type, user_closed, admin_ended, last_message_at, created_at) VALUES (?, 'bot', 0, 0, ?, ?)");
            if (!$insSess) {
                return ['ok' => false, 'error' => 'Failed to create Andy AI session.'];
            }
            $insSess->bind_param('iss', $userId, $now, $now);
            $insSess->execute();
            $sessionId = (int)$conn->insert_id;
            $insSess->close();
        } else {
            $sessionId = (int)$session['id'];
        }

        // Note: Intentionally inserts directly into chat_messages (does NOT call TelegramService::onChatMessageSaved)
        // and tags proactive_crm_nudge=true so unsolicited Andy nudges never spam Telegram before the user replies.
        $metaPayload = array_merge(['proactive_crm_nudge' => true], $meta);
        $metaJson = json_encode($metaPayload, JSON_UNESCAPED_SLASHES);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $conn->prepare("INSERT INTO chat_messages (session_id, user_id, sender, message, metadata, is_read, created_at) VALUES (?, ?, 'bot', ?, ?, 0, ?)");
        if (!$stmt) {
            return ['ok' => false, 'error' => 'Failed to save Andy AI nudge message.'];
        }
        $stmt->bind_param('iisss', $sessionId, $userId, $message, $metaJson, $now);
        $stmt->execute();
        $msgId = (int)$conn->insert_id;
        $stmt->close();

        $conn->query("UPDATE chat_sessions SET last_message_at = '{$now}', user_closed = 0 WHERE id = {$sessionId}");

        try {
            $wsPayload = [
                'id'               => $msgId,
                'session_id'       => $sessionId,
                'user_id'          => $userId,
                'sender'           => 'bot',
                'message'          => $message,
                'handler_type'     => 'bot',
                'persona_id'       => 0,
                'created_at'       => $now,
                'created_at_iso'   => gmdate('c', strtotime($now . ' UTC') ?: time()),
                'priority_takeover'=> false,
                'metadata'         => $metaPayload,
            ];
            WebSocketNotificationQueue::queueChatMessage($wsPayload);
        } catch (\Throwable $e) {
            error_log('ChatService::sendProactiveAiNudge WS queue warning: ' . $e->getMessage());
        }

        return ['ok' => true, 'session_id' => $sessionId, 'message_id' => $msgId];
    }

    public static function getClientContextForCopilot(int $userId): array {
        return self::getFullUserContextForAndy($userId);
    }
}
