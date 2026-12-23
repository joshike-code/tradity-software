<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/SupportMailController.php';
require_once __DIR__ . '/../../core/response.php';

$authUser = AuthMiddleware::handle(['admin', 'superadmin']);
$adminId = (int)$authUser->user_id;
$role = (string)($authUser->role ?? 'admin');

function smHasPermission(object $authUser, string $role, array $allowed): bool
{
    if ($role === 'superadmin') {
        return true;
    }
    $perms = is_array($authUser->permissions ?? null) ? $authUser->permissions : [];
    foreach ($allowed as $p) {
        if (in_array($p, $perms, true)) {
            return true;
        }
    }
    return false;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $action = trim((string)($_GET['action'] ?? 'summary'));
    if ($action === 'config') {
        if (!smHasPermission($authUser, $role, ['manage_platform_settings', 'mail_users', 'manage_crm'])) {
            Response::error('Unauthorized access.', 403);
            return;
        }
        SupportMailController::getConfig();
    } elseif ($action === 'user-overview') {
        if (!smHasPermission($authUser, $role, ['view_users', 'mail_users', 'manage_crm', 'manage_platform_settings'])) {
            Response::error('Unauthorized access.', 403);
            return;
        }
        SupportMailController::userOverview();
    } else {
        if (!smHasPermission($authUser, $role, ['mail_users', 'manage_crm', 'manage_platform_settings'])) {
            Response::error('Unauthorized access.', 403);
            return;
        }
        switch ($action) {
            case 'summary':
                SupportMailController::getSummary();
                break;
            case 'messages':
                SupportMailController::listMessages();
                break;
            case 'thread':
                SupportMailController::getThread();
                break;
            case 'contacts':
                SupportMailController::listContacts();
                break;
            case 'ai-suggest':
                SupportMailController::aiSuggest();
                break;
            default:
                Response::error('Unknown GET action.', 400);
        }
    }
    return;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }
    $action = trim((string)($input['action'] ?? ($_GET['action'] ?? '')));

    if (in_array($action, ['save-config', 'test-incoming', 'test-smtp'], true)) {
        if (!smHasPermission($authUser, $role, ['manage_platform_settings'])) {
            Response::error('Permission manage_platform_settings required.', 403);
            return;
        }
        if ($action === 'save-config') {
            SupportMailController::saveConfig($input);
        } elseif ($action === 'test-incoming') {
            SupportMailController::testIncoming($input);
        } else {
            SupportMailController::testSmtp($input);
        }
        return;
    }

    if (!smHasPermission($authUser, $role, ['mail_users', 'manage_crm', 'manage_platform_settings'])) {
        Response::error('Unauthorized access.', 403);
        return;
    }

    switch ($action) {
        case 'sync':
            SupportMailController::sync($input);
            break;
        case 'send':
            SupportMailController::send($adminId, $input);
            break;
        case 'action':
            SupportMailController::performAction($adminId, $input);
            break;
        case 'link-contact':
            SupportMailController::linkContact($adminId, $input);
            break;
        case 'dismiss-suggestion':
            SupportMailController::dismissSuggestion($input);
            break;
        case 'unlink-contact':
            SupportMailController::unlinkContact($input);
            break;
        case 'ai-rewrite':
            SupportMailController::aiRewrite($input);
            break;
        default:
            Response::error('Unknown POST action.', 400);
    }
    return;
}

Response::error('Method not allowed', 405);
