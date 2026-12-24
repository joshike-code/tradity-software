<?php

require_once __DIR__ . '/../services/CrmTrackingService.php';
require_once __DIR__ . '/../services/CrmProfileService.php';
require_once __DIR__ . '/../services/CrmAiService.php';
require_once __DIR__ . '/../services/CrmFeedService.php';
require_once __DIR__ . '/../services/CrmAutomationService.php';
require_once __DIR__ . '/../services/AdminCopilotService.php';
require_once __DIR__ . '/../services/ChatService.php';
require_once __DIR__ . '/../core/response.php';

class Crm360Controller
{
    public static function getFeed(array $perms): void
    {
        try {
            $filters = [
                'tab' => $_GET['tab'] ?? 'all',
            ];
            Response::success(CrmFeedService::getCommandCenterFeed($filters, $perms));
        } catch (\Throwable $e) {
            error_log('Crm360Controller::getFeed - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getClient360(): void
    {
        try {
            $userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            Response::success(CrmProfileService::getClient360($userId));
        } catch (\Throwable $e) {
            error_log('Crm360Controller::getClient360 - ' . $e->getMessage());
            Response::error($e->getMessage(), 404);
        }
    }

    public static function getPipeline(): void
    {
        try {
            $filters = [
                'stage'              => $_GET['stage'] ?? '',
                'plan_status'        => $_GET['plan_status'] ?? '',
                'visited_category'   => $_GET['visited_category'] ?? '',
                'search'             => $_GET['search'] ?? '',
                'min_plan_readiness' => $_GET['min_plan_readiness'] ?? 0,
                'sort'               => $_GET['sort'] ?? 'plan_readiness',
                'limit'              => $_GET['limit'] ?? 80,
            ];
            Response::success(CrmProfileService::getPipeline($filters));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getRules(): void
    {
        try {
            Response::success([
                'rules'                => CrmAutomationService::getRules(),
                'logs'                 => CrmAutomationService::getLogs(50),
                'acquisition_strategy' => CrmProfileService::getAcquisitionStrategy(),
                'options_enabled'      => PlatformService::isOptionsEnabled(true),
                'cfds_enabled'         => PlatformService::isCfdsEnabled(true),
            ]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function updateStrategy(array $input): void
    {
        try {
            $strategy = (string)($input['strategy'] ?? '');
            $saved = CrmProfileService::setAcquisitionStrategy($strategy);
            Response::success(['acquisition_strategy' => $saved]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function getKpis(): void
    {
        try {
            $days = isset($_GET['days']) ? (int)$_GET['days'] : 30;
            Response::success(CrmProfileService::getSalesRetentionKpis($days));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getBriefing(): void
    {
        try {
            $force = !empty($_GET['refresh']);
            Response::success(CrmAiService::getOrGenerateExecutiveBriefing($force, 'live'));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function refreshClientAi(array $input): void
    {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            $force = !isset($input['force']) || !empty($input['force']);
            Response::success(CrmAiService::analyzeUser360($userId, $force));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function generatePlanPitch(array $input): void
    {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            $channel = (string)($input['channel'] ?? 'support_mail');
            $targetSlug = !empty($input['target_plan_slug']) ? (string)$input['target_plan_slug'] : null;
            $pitchGoal = (string)($input['pitch_goal'] ?? 'auto');
            Response::success(CrmAiService::generateCustomPlanPitch($userId, $channel, $targetSlug, $pitchGoal));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function askAi(array $input): void
    {
        try {
            $query = trim((string)($input['query'] ?? ''));
            Response::success(CrmAiService::askDeepSeekCrm($query));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function executeItem(int $adminId, array $input): void
    {
        try {
            $itemId = (int)($input['id'] ?? 0);
            if ($itemId <= 0) {
                Response::error('Action item ID is required.', 400);
                return;
            }
            Response::success(CrmFeedService::executeActionItem($itemId, $input, $adminId));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function updateProfile(array $input): void
    {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            Response::success(CrmProfileService::updateProfileMeta($userId, $input));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function addNote(int $adminId, string $adminEmail, array $input): void
    {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            $note = (string)($input['note'] ?? '');
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            Response::success(CrmProfileService::addAdminNote($userId, $note, $adminId, $adminEmail));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function createTask(int $adminId, array $input): void
    {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            if ($userId <= 0) {
                Response::error('user_id is required.', 400);
                return;
            }
            Response::success(CrmFeedService::createCallbackTask($userId, $input, $adminId));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function sendAndyNudge(array $input): void
    {
        try {
            $userId = (int)($input['user_id'] ?? 0);
            $message = (string)($input['message'] ?? '');
            $res = ChatService::sendProactiveAiNudge($userId, $message, ['manual_crm_nudge' => true]);
            if (!empty($res['ok'])) {
                $conn = Database::ensureConnection();
                $conn->query("UPDATE crm_client_profiles SET last_ai_outreach_at = UTC_TIMESTAMP() WHERE user_id = {$userId}");
                Response::success($res);
                return;
            }
            Response::error($res['error'] ?? 'Failed to send Andy AI nudge.', 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function updateRule(array $input): void
    {
        try {
            $ruleId = (int)($input['id'] ?? 0);
            Response::success(CrmAutomationService::updateRule($ruleId, $input));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public static function runAutomations(): void
    {
        try {
            CrmProfileService::refreshAllActiveMetrics(40);
            $res = CrmAutomationService::runScheduledPass(10);
            Response::success($res);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function sendTelegramBrief(): void
    {
        try {
            $res = CrmAiService::sendDailyTelegramBriefingIfDue(true);
            if (!empty($res['ok'])) {
                Response::success($res);
                return;
            }
            Response::error('Could not send briefing to Telegram. Verify Telegram Bot settings in Platform APIs.', 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    // ─────────────────────────────────────────────────
    // Full-Platform Admin AI Copilot Endpoints
    // ─────────────────────────────────────────────────
    public static function listCopilotConversations(int $adminId): void
    {
        try {
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 15;
            Response::success(['conversations' => AdminCopilotService::listConversations($adminId, $limit)]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function getCopilotConversation(int $adminId, array $permFlags): void
    {
        try {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            if ($id <= 0) {
                Response::error('Conversation id is required.', 400);
                return;
            }
            $res = AdminCopilotService::getConversation($id, $adminId, !empty($permFlags['is_superadmin']));
            if (empty($res['ok'])) {
                Response::error($res['error'] ?? 'Conversation not found.', 404);
                return;
            }
            Response::success($res);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public static function copilotChat(int $adminId, string $adminEmail, string $role, array $permFlags, array $input): void
    {
        try {
            $message = trim((string)($input['message'] ?? ($input['query'] ?? '')));
            if ($message === '') {
                Response::error('Message is required.', 400);
                return;
            }
            $convId = isset($input['conversation_id']) && (int)$input['conversation_id'] > 0
                ? (int)$input['conversation_id']
                : null;
            $res = AdminCopilotService::chat($adminId, $adminEmail, $role, $permFlags, $message, $convId);
            if (empty($res['ok'])) {
                Response::error($res['error'] ?? 'Copilot request failed.', 400);
                return;
            }
            Response::success($res);
        } catch (\Throwable $e) {
            error_log('Crm360Controller::copilotChat - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function copilotExecute(int $adminId, array $permFlags, array $input): void
    {
        try {
            $actionId = (int)($input['action_id'] ?? ($input['id'] ?? 0));
            if ($actionId <= 0) {
                Response::error('action_id is required.', 400);
                return;
            }
            $overrides = is_array($input['overrides'] ?? null) ? $input['overrides'] : [];
            $res = AdminCopilotActionTools::executeAction($actionId, $adminId, $permFlags, $overrides);
            if (empty($res['ok'])) {
                Response::error($res['error'] ?? 'Action execution failed.', 400);
                return;
            }
            Response::success($res);
        } catch (\Throwable $e) {
            error_log('Crm360Controller::copilotExecute - ' . $e->getMessage());
            Response::error($e->getMessage(), 500);
        }
    }

    public static function copilotCancel(int $adminId, array $permFlags, array $input): void
    {
        try {
            $actionId = (int)($input['action_id'] ?? ($input['id'] ?? 0));
            if ($actionId <= 0) {
                Response::error('action_id is required.', 400);
                return;
            }
            $res = AdminCopilotActionTools::cancelAction($actionId, $adminId, $permFlags);
            if (empty($res['ok'])) {
                Response::error($res['error'] ?? 'Failed to cancel action.', 400);
                return;
            }
            Response::success($res);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }
}
