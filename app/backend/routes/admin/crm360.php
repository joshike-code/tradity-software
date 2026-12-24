<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/Crm360Controller.php';
require_once __DIR__ . '/../../services/AdminCopilotService.php';
require_once __DIR__ . '/../../core/response.php';

$authUser = AuthMiddleware::handle(['admin', 'superadmin']);
$adminId = (int)$authUser->user_id;
$role = (string)($authUser->role ?? 'admin');
$adminEmail = (string)($authUser->email ?? '');
$permFlags = AdminCopilotService::buildFullPermissionFlags($authUser);

$hasAnyAdminPerm = !empty($permFlags['is_superadmin']);
if (!$hasAnyAdminPerm) {
    foreach ($permFlags as $k => $v) {
        if ($k !== 'is_superadmin' && $v) {
            $hasAnyAdminPerm = true;
            break;
        }
    }
}

$canAccessCrm = !empty($permFlags['manage_crm'])
    || !empty($permFlags['manage_deposits'])
    || !empty($permFlags['manage_withdrawals'])
    || !empty($permFlags['manage_users'])
    || !empty($permFlags['mail_users'])
    || !empty($permFlags['view_users']);

if (!$hasAnyAdminPerm) {
    Response::error('Unauthorized access.', 403);
    return;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $action = trim((string)($_GET['action'] ?? 'feed'));
    if ($action === 'copilot-conversations') {
        Crm360Controller::listCopilotConversations($adminId);
        return;
    }
    if ($action === 'copilot-conversation') {
        Crm360Controller::getCopilotConversation($adminId, $permFlags);
        return;
    }

    if (!$canAccessCrm) {
        Response::error('Unauthorized access.', 403);
        return;
    }

    switch ($action) {
        case 'feed':
            Crm360Controller::getFeed($permFlags);
            break;
        case 'client-360':
            Crm360Controller::getClient360();
            break;
        case 'pipeline':
            Crm360Controller::getPipeline();
            break;
        case 'rules':
            if (empty($permFlags['manage_crm'])) {
                Response::error('Permission manage_crm required.', 403);
                return;
            }
            Crm360Controller::getRules();
            break;
        case 'kpis':
            Crm360Controller::getKpis();
            break;
        case 'briefing':
            Crm360Controller::getBriefing();
            break;
        default:
            Response::error('Unknown GET action.', 400);
    }
    return;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }
    $action = trim((string)($input['action'] ?? ($_GET['action'] ?? '')));

    if ($action === 'copilot-chat') {
        Crm360Controller::copilotChat($adminId, $adminEmail, $role, $permFlags, $input);
        return;
    }
    if ($action === 'copilot-execute') {
        Crm360Controller::copilotExecute($adminId, $permFlags, $input);
        return;
    }
    if ($action === 'copilot-cancel') {
        Crm360Controller::copilotCancel($adminId, $permFlags, $input);
        return;
    }

    if (!$canAccessCrm) {
        Response::error('Unauthorized access.', 403);
        return;
    }

    switch ($action) {
        case 'refresh-client-ai':
            Crm360Controller::refreshClientAi($input);
            break;
        case 'generate-plan-pitch':
            Crm360Controller::generatePlanPitch($input);
            break;
        case 'ask-ai':
            Crm360Controller::copilotChat($adminId, $adminEmail, $role, $permFlags, $input);
            break;
        case 'execute-item':
            Crm360Controller::executeItem($adminId, $input);
            break;
        case 'update-profile':
            Crm360Controller::updateProfile($input);
            break;
        case 'add-note':
            Crm360Controller::addNote($adminId, $adminEmail, $input);
            break;
        case 'create-task':
            Crm360Controller::createTask($adminId, $input);
            break;
        case 'send-andy-nudge':
            Crm360Controller::sendAndyNudge($input);
            break;
        case 'update-rule':
            if (empty($permFlags['manage_crm'])) {
                Response::error('Permission manage_crm required.', 403);
                return;
            }
            Crm360Controller::updateRule($input);
            break;
        case 'update-strategy':
            if (empty($permFlags['manage_crm'])) {
                Response::error('Permission manage_crm required.', 403);
                return;
            }
            Crm360Controller::updateStrategy($input);
            break;
        case 'run-automations':
            if (empty($permFlags['manage_crm'])) {
                Response::error('Permission manage_crm required.', 403);
                return;
            }
            Crm360Controller::runAutomations();
            break;
        case 'send-telegram-brief':
            if (empty($permFlags['manage_crm'])) {
                Response::error('Permission manage_crm required.', 403);
                return;
            }
            Crm360Controller::sendTelegramBrief();
            break;
        default:
            Response::error('Unknown POST action.', 400);
    }
    return;
}

Response::error('Method not allowed', 405);
