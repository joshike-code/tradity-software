<?php
/**
 * ChatController.php
 * Handles request validation and forwards to ChatService / DeepSeekService.
 */

require_once __DIR__ . '/../services/ChatService.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';

use Core\SanitizationService;

class ChatController {

    public static function getPersonas() {
        try {
            $personas = ChatService::getPersonas();
            Response::success($personas);
        } catch (Exception $e) {
            error_log("ChatController::getPersonas - " . $e->getMessage());
            Response::error("Failed to retrieve personas", 500);
        }
    }

    public static function savePersona() {
        try {
            $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
            $avatarData = $rawInput['avatar_data'] ?? null;
            $safeCopy = $rawInput;
            unset($safeCopy['avatar_data']);
            $input = SanitizationService::sanitize($safeCopy);

            $name = trim((string)($input['name'] ?? ''));
            $role = trim((string)($input['role'] ?? ''));
            $is_default = !empty($input['is_default']) ? 1 : 0;

            if ($name === '' || $role === '') {
                Response::error("Name and Role are required fields", 400);
                return;
            }

            $persona = ChatService::savePersona($name, $role, $is_default, is_string($avatarData) ? $avatarData : null);
            Response::success($persona);
        } catch (Exception $e) {
            error_log("ChatController::savePersona - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function updatePersona() {
        try {
            $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
            $avatarData = $rawInput['avatar_data'] ?? null;
            $removeAvatar = !empty($rawInput['remove_avatar']);
            $safeCopy = $rawInput;
            unset($safeCopy['avatar_data']);
            $input = SanitizationService::sanitize($safeCopy);

            $id = isset($input['id']) ? (int)$input['id'] : 0;
            $name = trim((string)($input['name'] ?? ''));
            $role = trim((string)($input['role'] ?? ''));
            $isDefault = !empty($input['is_default']) ? 1 : 0;

            if ($id <= 0 || $name === '' || $role === '') {
                Response::error("ID, Name and Role are required", 400);
                return;
            }

            $persona = ChatService::updatePersona(
                $id,
                $name,
                $role,
                $isDefault,
                is_string($avatarData) ? $avatarData : null,
                $removeAvatar
            );
            Response::success($persona);
        } catch (Exception $e) {
            error_log("ChatController::updatePersona - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function deletePersona() {
        try {
            $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
            $id = isset($rawInput['id']) ? (int)$rawInput['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);

            if ($id <= 0) {
                Response::error("Invalid persona ID", 400);
                return;
            }

            ChatService::deletePersona($id);
            Response::success(['deleted' => true, 'id' => $id]);
        } catch (Exception $e) {
            error_log("ChatController::deletePersona - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    /**
     * Get active session + messages for logged-in user (returns null session if user closed or none active)
     */
    public static function getActiveSession($userId) {
        try {
            $session = ChatService::getActiveUserSession((int)$userId);
            $messages = $session ? ChatService::getSessionMessages((int)$session['id'], 120) : [];
            Response::success([
                'session'  => $session,
                'messages' => $messages,
            ]);
        } catch (Exception $e) {
            error_log("ChatController::getActiveSession - " . $e->getMessage());
            Response::error("Failed to fetch active session", 500);
        }
    }

    public static function getChatHistory($userId, $isAdmin = false) {
        try {
            $personaId = isset($_GET['persona_id']) ? (int)$_GET['persona_id'] : 0;
            $sessionId = isset($_GET['session_id']) ? (int)$_GET['session_id'] : 0;
            $includeEnded = $isAdmin && !empty($_GET['include_ended']);
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 120;

            if ($sessionId > 0) {
                $sess = ChatService::getSessionById($sessionId);
                if (!$sess || (!$isAdmin && (int)($sess['user_id'] ?? 0) !== (int)$userId)) {
                    Response::error("Unauthorized session access", 403);
                    return;
                }
                $messages = ChatService::getSessionMessages($sessionId, $limit);
                Response::success([
                    'session'  => $sess,
                    'messages' => $messages,
                ]);
                return;
            }

            if ($isAdmin && !$includeEnded && (int)$userId > 0) {
                $conn = Database::ensureConnection();
                $sStmt = $conn->prepare("SELECT id FROM chat_sessions WHERE user_id = ? AND admin_ended = 0 ORDER BY COALESCE(last_message_at, created_at) DESC, id DESC LIMIT 1");
                if ($sStmt) {
                    $uidInt = (int)$userId;
                    $sStmt->bind_param("i", $uidInt);
                    $sStmt->execute();
                    if ($sRow = $sStmt->get_result()->fetch_assoc()) {
                        $sess = ChatService::getSessionById((int)$sRow['id']);
                        $messages = ChatService::getSessionMessages((int)$sRow['id'], $limit);
                        Response::success([
                            'session'  => $sess,
                            'messages' => $messages,
                        ]);
                        return;
                    }
                }
            }

            $messages = ChatService::getChatHistory((int)$userId, $personaId, $includeEnded, $limit, 0);
            Response::success($messages);
        } catch (Exception $e) {
            error_log("ChatController::getChatHistory - " . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getUnreadCount($userId) {
        try {
            $count = ChatService::getUserUnreadCount((int)$userId);
            Response::success(['unread_count' => $count]);
        } catch (Exception $e) {
            error_log("ChatController::getUnreadCount - " . $e->getMessage());
            Response::error("Failed to fetch unread count", 500);
        }
    }

    public static function getAdminConversations() {
        try {
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 60;
            $conversations = ChatService::getAdminConversations($limit);
            Response::success($conversations);
        } catch (Exception $e) {
            error_log("ChatController::getAdminConversations - " . $e->getMessage());
            Response::error("Failed to fetch conversations", 500);
        }
    }

    public static function getEscalations() {
        try {
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 30;
            $escalations = ChatService::getOpenEscalations($limit);
            Response::success($escalations);
        } catch (Exception $e) {
            error_log("ChatController::getEscalations - " . $e->getMessage());
            Response::error("Failed to fetch escalations", 500);
        }
    }

    public static function resolveEscalation(array $input) {
        try {
            $id = (int)($input['escalation_id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                Response::error("Invalid escalation ID", 400);
                return;
            }
            $ok = ChatService::resolveEscalation($id);
            Response::success(['resolved' => $ok, 'id' => $id]);
        } catch (Exception $e) {
            error_log("ChatController::resolveEscalation - " . $e->getMessage());
            Response::error("Failed to resolve escalation", 500);
        }
    }

    public static function getFeedback($userId) {
        try {
            $feedback = ChatService::getRecentFeedback((int)$userId, 5);
            Response::success($feedback);
        } catch (Exception $e) {
            error_log("ChatController::getFeedback - " . $e->getMessage());
            Response::error("Failed to fetch feedback", 500);
        }
    }

    /**
     * Unified REST message handler:
     * - User messages run Andy AI (when session handler_type = 'bot') + attachments + escalation + WS sync
     * - Admin messages claim session (handler_type = 'human', user_closed = 0) & trigger priority user takeover
     */
    public static function sendMessage($authUserId, $role, array $input) {
        try {
            $isAdmin = in_array($role, ['admin', 'superadmin'], true);

            if ($isAdmin) {
                $targetUserId = (int)($input['user_id'] ?? 0);
                $sessionId = (int)($input['session_id'] ?? 0);
                $personaId = (int)($input['persona_id'] ?? 0);
                $message = (string)($input['message'] ?? '');

                $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
                if (!empty($input['attachment_data'])) {
                    $att = ChatService::saveChatAttachment($input['attachment_data'], $input['attachment_name'] ?? null);
                    if ($att) {
                        $metadata['attachment'] = $att;
                    }
                }
                $metaToSave = !empty($metadata) ? $metadata : null;

                $join = ChatService::adminJoinSession($sessionId, $targetUserId, $personaId, (int)$authUserId);
                $sess = $join['session'];
                $resolvedUid = !empty($sess['user_id']) ? (int)$sess['user_id'] : $targetUserId;
                $resolvedPid = (int)$join['persona_id'];

                $saved = ChatService::sendMessage($resolvedUid, $resolvedPid, 'admin', $message, (int)$sess['id'], $metaToSave);
                $saved['priority_takeover'] = true;
                $saved['previous_handler'] = $join['previous_handler'];
                $saved['was_user_closed'] = $join['was_user_closed'];
                if (!empty($input['client_temp_id'])) {
                    $saved['clientTempId'] = substr((string)$input['client_temp_id'], 0, 64);
                }
                if ($resolvedUid > 0) {
                    $saved['history'] = ChatService::getSessionMessages((int)$sess['id'], 120);
                }

                WebSocketNotificationQueue::queueChatMessage($saved);
                Response::success($saved);
                return;
            }

            // Authenticated user message -> Andy AI / Human handler
            $message = (string)($input['message'] ?? '');
            $result = ChatService::processUserMessageWithAndy((int)$authUserId, $message, $input);

            if (!empty($result['user_message'])) {
                WebSocketNotificationQueue::queueChatMessage($result['user_message']);
            }
            if (!empty($result['bot_message'])) {
                WebSocketNotificationQueue::queueChatMessage($result['bot_message']);
            }

            Response::success($result);
        } catch (Exception $e) {
            error_log("ChatController::sendMessage - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function userCloseSession($userId, array $input) {
        try {
            $sessionId = (int)($input['session_id'] ?? 0);
            $ok = ChatService::userCloseSession((int)$userId, $sessionId);
            Response::success(['closed' => $ok, 'session_id' => $sessionId]);
        } catch (Exception $e) {
            error_log("ChatController::userCloseSession - " . $e->getMessage());
            Response::error("Failed to close user session", 500);
        }
    }

    public static function adminJoinSession($adminId, array $input) {
        try {
            $sessionId = (int)($input['session_id'] ?? 0);
            $targetUserId = (int)($input['user_id'] ?? 0);
            $personaId = (int)($input['persona_id'] ?? 0);
            $res = ChatService::adminJoinSession($sessionId, $targetUserId, $personaId, (int)$adminId, 'web');
            Response::success($res);
        } catch (Exception $e) {
            error_log("ChatController::adminJoinSession - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function adminHandbackToAndy($adminId, array $input) {
        try {
            $sessionId = (int)($input['session_id'] ?? 0);
            $targetUserId = (int)($input['user_id'] ?? 0);
            $res = ChatService::adminHandbackToAndy($sessionId, $targetUserId, (int)$adminId, 'web');
            Response::success($res);
        } catch (Exception $e) {
            error_log("ChatController::adminHandbackToAndy - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function adminEndSession(array $input) {
        try {
            $sessionId = (int)($input['session_id'] ?? 0);
            $targetUserId = (int)($input['user_id'] ?? 0);
            $personaId = (int)($input['persona_id'] ?? 0);
            $res = ChatService::adminEndSession($sessionId, $targetUserId, $personaId);
            WebSocketNotificationQueue::queueChatEnded($res);
            Response::success($res);
        } catch (Exception $e) {
            error_log("ChatController::adminEndSession - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function linkGuestSession($userId, array $input) {
        try {
            $guestToken = (string)($input['guest_token'] ?? '');
            if ($guestToken === '') {
                Response::success(['linked' => false]);
                return;
            }
            $sess = ChatService::linkGuestSessionToUser($guestToken, (int)$userId);
            Response::success(['linked' => (bool)$sess, 'session' => $sess]);
        } catch (Exception $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function markRead($authUserId, $role, array $input) {
        try {
            $isAdmin = in_array($role, ['admin', 'superadmin'], true);
            $targetUserId = $isAdmin ? (int)($input['user_id'] ?? 0) : (int)$authUserId;
            $personaId = (int)($input['persona_id'] ?? 0);
            $sessionId = (int)($input['session_id'] ?? 0);

            if ($targetUserId <= 0 && $sessionId <= 0) {
                Response::error("Invalid user or session ID", 400);
                return;
            }

            $updated = ChatService::markMessagesRead($targetUserId, $personaId, $isAdmin ? 'admin' : 'user', $sessionId);
            Response::success(['marked_read' => $updated]);
        } catch (Exception $e) {
            error_log("ChatController::markRead - " . $e->getMessage());
            Response::error("Failed to mark messages read", 500);
        }
    }

    public static function submitFeedback($userId, array $input) {
        try {
            $personaId = (int)($input['persona_id'] ?? 0);
            $rating = (string)($input['rating'] ?? '');
            $comment = isset($input['comment']) ? (string)$input['comment'] : null;

            $saved = ChatService::saveFeedback((int)$userId, $personaId, $rating, $comment);
            Response::success($saved);
        } catch (Exception $e) {
            error_log("ChatController::submitFeedback - " . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    // ─────────────────────────────────────────────────
    // Internal Admin Whisper Notes
    // ─────────────────────────────────────────────────

    public static function getNotes($userId) {
        try {
            Response::success(ChatService::getUserNotes((int)$userId, 30));
        } catch (Exception $e) {
            Response::error("Failed to load notes", 500);
        }
    }

    public static function addNote($adminId, $adminEmail, array $input) {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            $note = (string)($input['note'] ?? '');
            Response::success(ChatService::addUserNote($userId, (int)$adminId, $adminEmail, $note));
        } catch (Exception $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function deleteNote(array $input) {
        try {
            $id = (int)($input['id'] ?? $input['note_id'] ?? 0);
            Response::success(['deleted' => ChatService::deleteUserNote($id), 'id' => $id]);
        } catch (Exception $e) {
            Response::error("Failed to delete note", 400);
        }
    }

    // ─────────────────────────────────────────────────
    // Logged-Out Guest Auth-Page Chat Endpoints
    // ─────────────────────────────────────────────────

    public static function guestInit(array $input) {
        try {
            $guestToken = isset($input['guest_token']) ? (string)$input['guest_token'] : null;
            $page = isset($input['page_context']) ? (string)$input['page_context'] : 'Login';
            $session = ChatService::getOrCreateGuestSession($guestToken, $page);
            $messages = ChatService::getSessionMessages((int)$session['id'], 60);
            Response::success([
                'guest_token' => $session['guest_token'],
                'session'     => $session,
                'messages'    => $messages,
            ]);
        } catch (Exception $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function guestSaveDetails(array $input) {
        try {
            $guestToken = (string)($input['guest_token'] ?? '');
            $name = isset($input['name']) ? (string)$input['name'] : null;
            $email = (string)($input['email'] ?? '');
            $session = ChatService::saveGuestDetails($guestToken, $name, $email);
            Response::success([
                'guest_token' => $session['guest_token'],
                'session'     => $session,
            ]);
        } catch (Exception $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function guestSend(array $input) {
        try {
            $guestToken = isset($input['guest_token']) ? (string)$input['guest_token'] : null;
            $message = (string)($input['message'] ?? '');
            $result = ChatService::processGuestMessageWithAndy($guestToken, $message, $input);
            if (!empty($result['user_message'])) {
                WebSocketNotificationQueue::queueChatMessage($result['user_message']);
            }
            if (!empty($result['bot_message'])) {
                WebSocketNotificationQueue::queueChatMessage($result['bot_message']);
            }
            Response::success($result);
        } catch (Exception $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function guestClose(array $input) {
        try {
            $guestToken = (string)($input['guest_token'] ?? '');
            Response::success(['closed' => ChatService::closeGuestSession($guestToken)]);
        } catch (Exception $e) {
            Response::error("Failed to close guest chat", 400);
        }
    }

    // ─────────────────────────────────────────────────
    // Admin AI Co-Pilot
    // ─────────────────────────────────────────────────

    public static function getAiCopilotSuggestion($userId, $personaId) {
        try {
            if ($userId <= 0) {
                Response::error("Invalid user ID", 400);
                return;
            }

            require_once __DIR__ . '/../services/DeepSeekService.php';
            $dbConn = Database::ensureConnection();
            $resolvedPersonaId = ChatService::resolveActivePersonaId((int)$userId, (int)$personaId);
            $persona = ChatService::getPersonaById($resolvedPersonaId) ?? ['id' => $resolvedPersonaId, 'name' => 'Sarah', 'role' => 'Financial Advisor'];

            $stmt = $dbConn->prepare("SELECT sender, message FROM chat_messages WHERE user_id = ? AND is_ended = 0 ORDER BY created_at DESC, id DESC LIMIT 14");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $msgRes = $stmt->get_result();

            $chatHistory = [];
            while ($row = $msgRes->fetch_assoc()) {
                $chatHistory[] = [
                    'sender'  => $row['sender'],
                    'message' => $row['message'],
                ];
            }
            $chatHistory = array_reverse($chatHistory);

            $clientContext = ChatService::getFullUserContextForAndy((int)$userId);
            $latestPage = isset($_GET['latest_page']) ? trim((string)$_GET['latest_page']) : 'Dashboard Home';
            $latestAction = isset($_GET['latest_action']) ? trim((string)$_GET['latest_action']) : 'None';
            $latestDetails = [];
            if (!empty($_GET['latest_details'])) {
                $decoded = json_decode((string)$_GET['latest_details'], true);
                if (is_array($decoded)) {
                    $latestDetails = $decoded;
                }
            }

            $aiResult = DeepSeekService::generateChatCopilot(
                $chatHistory,
                $clientContext,
                $persona,
                $latestPage,
                $latestAction,
                $latestDetails
            );

            Response::success(array_merge($aiResult, [
                'client_summary' => $clientContext,
            ]));
        } catch (Exception $e) {
            error_log("ChatController::getAiCopilotSuggestion - " . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }
}
