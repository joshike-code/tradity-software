<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/ChatController.php';

$user = AuthMiddleware::handle(['user', 'admin', 'superadmin']);
$user_id = (int)$user->user_id;
$role = $user->role;
$adminEmail = $user->email ?? 'Admin';
$isAdmin = in_array($role, ['admin', 'superadmin'], true);

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        $action = $_GET['action'] ?? '';
        if ($action === 'copilot') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            $targetUserId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            $personaId = isset($_GET['persona_id']) ? (int)$_GET['persona_id'] : 0;
            ChatController::getAiCopilotSuggestion($targetUserId, $personaId);
            break;
        }

        if ($action === 'conversations') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::getAdminConversations();
            break;
        }

        if ($action === 'escalations') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::getEscalations();
            break;
        }

        if ($action === 'notes') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            $targetUserId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            ChatController::getNotes($targetUserId);
            break;
        }

        if ($action === 'feedback') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            $targetUserId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            ChatController::getFeedback($targetUserId);
            break;
        }

        if ($action === 'unread') {
            ChatController::getUnreadCount($user_id);
            break;
        }

        if ($action === 'active_session') {
            ChatController::getActiveSession($user_id);
            break;
        }

        $targetUserId = ($isAdmin && isset($_GET['user_id']) && !empty($_GET['user_id']))
            ? (int)$_GET['user_id']
            : $user_id;

        ChatController::getChatHistory($targetUserId, $isAdmin);
        break;

    case 'POST':
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $action = $rawInput['action'] ?? ($_GET['action'] ?? '');

        if ($action === 'send') {
            ChatController::sendMessage($user_id, $role, $rawInput);
        } elseif ($action === 'mark_read') {
            ChatController::markRead($user_id, $role, $rawInput);
        } elseif ($action === 'user_close') {
            ChatController::userCloseSession($user_id, $rawInput);
        } elseif ($action === 'admin_join') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::adminJoinSession($user_id, $rawInput);
        } elseif ($action === 'admin_handback') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::adminHandbackToAndy($user_id, $rawInput);
        } elseif ($action === 'admin_end') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::adminEndSession($rawInput);
        } elseif ($action === 'resolve_escalation') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::resolveEscalation($rawInput);
        } elseif ($action === 'add_note') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::addNote($user_id, $adminEmail, $rawInput);
        } elseif ($action === 'delete_note') {
            if (!$isAdmin) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
                return;
            }
            ChatController::deleteNote($rawInput);
        } elseif ($action === 'link_guest') {
            ChatController::linkGuestSession($user_id, $rawInput);
        } elseif ($action === 'feedback') {
            ChatController::submitFeedback($user_id, $rawInput);
        } else {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Unsupported chat POST action']);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
?>
