<?php

require_once __DIR__ . '/../services/SupportMailService.php';
require_once __DIR__ . '/../core/response.php';

class SupportMailController
{
    public static function getConfig(): void
    {
        try {
            Response::success(SupportMailService::getConfig(false));
        } catch (\Throwable $e) {
            error_log('SupportMailController::getConfig - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function saveConfig(array $input): void
    {
        try {
            $saved = SupportMailService::saveConfig($input);
            Response::success(array_merge($saved, ['message' => 'Support mail settings saved successfully.']));
        } catch (\Throwable $e) {
            error_log('SupportMailController::saveConfig - ' . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function testIncoming(array $input): void
    {
        $res = SupportMailService::testIncoming($input);
        if (!empty($res['ok'])) {
            Response::success($res);
            return;
        }
        Response::error($res['message'] ?? 'Incoming connection test failed.', 400);
    }

    public static function testSmtp(array $input): void
    {
        $res = SupportMailService::testSmtp($input);
        if (!empty($res['ok'])) {
            Response::success($res);
            return;
        }
        Response::error($res['message'] ?? 'SMTP connection test failed.', 400);
    }

    public static function sync(array $input = []): void
    {
        try {
            $maxFetch = isset($input['max_fetch']) ? (int)$input['max_fetch'] : 30;
            $res = SupportMailService::syncMailbox($maxFetch);
            if (!empty($res['ok'])) {
                Response::success(array_merge($res, ['summary' => SupportMailService::getSummary()]));
                return;
            }
            Response::error($res['error'] ?? 'Failed to sync mailbox.', 400);
        } catch (\Throwable $e) {
            error_log('SupportMailController::sync - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getSummary(): void
    {
        try {
            Response::success(SupportMailService::getSummary());
        } catch (\Throwable $e) {
            error_log('SupportMailController::getSummary - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function listMessages(): void
    {
        try {
            $filters = [
                'folder'      => $_GET['folder'] ?? 'inbox',
                'search'      => $_GET['search'] ?? '',
                'user_id'     => $_GET['user_id'] ?? 0,
                'unread_only' => !empty($_GET['unread_only']),
                'limit'       => $_GET['limit'] ?? 40,
                'offset'      => $_GET['offset'] ?? 0,
            ];
            Response::success([
                'messages' => SupportMailService::listMessages($filters),
                'summary'  => SupportMailService::getSummary(),
            ]);
        } catch (\Throwable $e) {
            error_log('SupportMailController::listMessages - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getThread(): void
    {
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($id <= 0) {
                Response::error('Message ID is required.', 400);
                return;
            }
            Response::success(SupportMailService::getThread($id));
        } catch (\Throwable $e) {
            error_log('SupportMailController::getThread - ' . $e->getMessage());
            Response::error($e->getMessage(), 404);
        }
    }

    public static function send(int $adminId, array $input): void
    {
        try {
            $sent = SupportMailService::sendSupportEmail($input, $adminId);
            Response::success([
                'message' => 'Email sent successfully.',
                'mail'    => $sent,
                'summary' => SupportMailService::getSummary(),
            ]);
        } catch (\Throwable $e) {
            error_log('SupportMailController::send - ' . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function performAction(int $adminId, array $input): void
    {
        try {
            $id = (int)($input['id'] ?? 0);
            $act = trim((string)($input['mail_action'] ?? $input['sub_action'] ?? ''));
            $res = SupportMailService::updateMessageAction($id, $act, $adminId);
            Response::success(array_merge($res, ['summary' => SupportMailService::getSummary()]));
        } catch (\Throwable $e) {
            error_log('SupportMailController::performAction - ' . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function linkContact(int $adminId, array $input): void
    {
        try {
            $email = trim((string)($input['email'] ?? ''));
            $userId = (int)($input['user_id'] ?? 0);
            $displayName = isset($input['display_name']) ? (string)$input['display_name'] : null;
            $res = SupportMailService::linkContactToUser($email, $userId, $adminId, $displayName);
            Response::success($res);
        } catch (\Throwable $e) {
            error_log('SupportMailController::linkContact - ' . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function dismissSuggestion(array $input): void
    {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Message ID is required.', 400);
            return;
        }
        Response::success(['ok' => SupportMailService::dismissUserSuggestion($id)]);
    }

    public static function listContacts(): void
    {
        try {
            $search = trim((string)($_GET['search'] ?? ''));
            Response::success(['contacts' => SupportMailService::listContacts($search)]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function unlinkContact(array $input): void
    {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Contact ID is required.', 400);
            return;
        }
        Response::success(['ok' => SupportMailService::unlinkContact($id)]);
    }

    public static function aiSuggest(): void
    {
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($id <= 0) {
                Response::error('Message ID is required.', 400);
                return;
            }
            Response::success(SupportMailService::getAiReplySuggestions($id));
        } catch (\Throwable $e) {
            error_log('SupportMailController::aiSuggest - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function aiRewrite(array $input): void
    {
        try {
            Response::success(SupportMailService::aiRewriteDraft($input));
        } catch (\Throwable $e) {
            error_log('SupportMailController::aiRewrite - ' . $e->getMessage());
            Response::error($e->getMessage(), 400);
        }
    }

    public static function userOverview(): void
    {
        try {
            $userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            Response::success(SupportMailService::getUserDetailsOverview($userId));
        } catch (\Throwable $e) {
            error_log('SupportMailController::userOverview - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }
}
