<?php

use Core\SanitizationService;

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../services/CfdsMarketService.php';
require_once __DIR__ . '/../services/CfdsMarketScheduleService.php';
require_once __DIR__ . '/../services/CfdsTradeService.php';
require_once __DIR__ . '/../services/CfdsAlterService.php';

class AdminCfdsController
{
    public static function getSettings(): void
    {
        Response::success([
            'settings' => CfdsMarketService::getGlobalSettings(),
        ]);
    }

    public static function updateSettings(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON payload.', 422);
        }
        $input = SanitizationService::sanitize($raw);
        $settings = CfdsMarketService::updateGlobalSettings($input);
        Response::success([
            'message'  => 'CFDs settings updated.',
            'settings' => $settings,
        ]);
    }

    public static function getMarkets(): void
    {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id > 0) {
            $market = CfdsMarketService::getMarketById($id);
            if (!$market) {
                Response::error('Market not found.', 404);
            }
            $global = CfdsMarketService::getGlobalSettings();
            $schedule = CfdsMarketScheduleService::evaluateMarketStatus($market, $global);
            Response::success([
                'market'   => array_merge($market, $schedule),
                'settings' => $global,
            ]);
            return;
        }

        $grouped = CfdsMarketService::getMarketsGrouped(true);
        Response::success($grouped);
    }

    public static function createMarket(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON payload.', 422);
        }
        $customHours = $raw['custom_hours_json'] ?? null;
        $input = SanitizationService::sanitize($raw);
        if ($customHours !== null) $input['custom_hours_json'] = $customHours;

        try {
            $created = CfdsMarketService::createMarket($input);
            Response::success([
                'message' => 'CFD market created.',
                'market'  => $created,
            ]);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public static function updateMarket(int $id): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON payload.', 422);
        }
        $hasCustomHours = array_key_exists('custom_hours_json', $raw);
        $customHours = $raw['custom_hours_json'] ?? null;

        $input = SanitizationService::sanitize($raw);
        if ($hasCustomHours) $input['custom_hours_json'] = $customHours;

        try {
            $updated = CfdsMarketService::updateMarket($id, $input);
            Response::success([
                'message' => 'CFD market updated.',
                'market'  => $updated,
            ]);
        } catch (\Throwable $e) {
            $code = (int)$e->getCode();
            Response::error($e->getMessage(), ($code >= 400 && $code < 500) ? $code : 422);
        }
    }

    public static function deleteMarket(int $id): void
    {
        $ok = CfdsMarketService::deleteMarket($id);
        if (!$ok) {
            Response::error('Market not found.', 404);
        }
        Response::success(['message' => 'CFD market deleted.']);
    }

    public static function getPositions(): void
    {
        $positionId = isset($_GET['position_id']) ? trim((string)$_GET['position_id']) : '';
        if ($positionId !== '') {
            $detail = CfdsTradeService::getAdminPositionDetail($positionId);
            if (!$detail) {
                Response::error('Position not found.', 404);
            }
            Response::success($detail);
            return;
        }

        $filters = [
            'status'       => $_GET['status'] ?? 'all',
            'account_type' => $_GET['account_type'] ?? 'all',
            'symbol'       => $_GET['symbol'] ?? '',
            'q'            => $_GET['q'] ?? '',
            'limit'        => isset($_GET['limit']) ? (int)$_GET['limit'] : 100,
            'offset'       => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
        ];
        Response::success(CfdsTradeService::getAdminPositions($filters));
    }

    public static function handlePositionAction(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $action = strtolower(trim((string)($_GET['action'] ?? ($input['action'] ?? ''))));
        $positionId = trim((string)($input['position_id'] ?? ($input['positionId'] ?? '')));

        if ($positionId === '') {
            Response::error('position_id is required.', 422);
        }

        if ($action === 'force_close') {
            $customExit = isset($input['exit_price']) && $input['exit_price'] !== '' ? (float)$input['exit_price'] : null;
            $res = CfdsTradeService::adminForceClose($positionId, $customExit);
            if (empty($res['ok'])) {
                Response::error($res['message'] ?? 'Force close failed.', (int)($res['code'] ?? 400));
            }
            Response::success($res);
            return;
        }

        if ($action === 'modify_sl_tp') {
            $res = CfdsTradeService::modifyPosition(0, $positionId, $input, true);
            if (empty($res['ok'])) {
                Response::error($res['message'] ?? 'Modify TP/SL failed.', (int)($res['code'] ?? 400));
            }
            WebSocketNotificationQueue::queueCfdsPositionEvent((int)$res['userId'], 'modified', $res);
            Response::success($res);
            return;
        }

        if ($action === 'cancel_pending') {
            $res = CfdsTradeService::cancelPendingOrder(0, $positionId, true);
            if (empty($res['ok'])) {
                Response::error($res['message'] ?? 'Cancel pending failed.', (int)($res['code'] ?? 400));
            }
            WebSocketNotificationQueue::queueCfdsBalanceUpdate(
                (int)$res['userId'],
                (string)$res['account'],
                (string)$res['accountType'],
                (float)$res['balance']
            );
            WebSocketNotificationQueue::queueCfdsPositionEvent((int)$res['userId'], 'cancelled', $res);
            Response::success($res);
            return;
        }

        Response::error('Unsupported position action.', 422);
    }

    public static function getAlters(): void
    {
        $filters = [
            'phase'  => $_GET['phase'] ?? 'all',
            'scope'  => $_GET['scope'] ?? 'all',
            'symbol' => $_GET['symbol'] ?? '',
            'q'      => $_GET['q'] ?? '',
            'limit'  => isset($_GET['limit']) ? (int)$_GET['limit'] : 100,
            'offset' => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
        ];
        Response::success(CfdsAlterService::getAlters($filters));
    }

    public static function createAlter(?int $adminId = null): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON payload.', 422);
        }
        $input = SanitizationService::sanitize($raw);
        $res = CfdsAlterService::createAlter($input, $adminId);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Failed to create chart alter.', (int)($res['code'] ?? 422));
        }
        Response::success($res);
    }

    public static function handleAlterAction(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $alterId = trim((string)($input['alter_id'] ?? ($input['alterId'] ?? '')));
        $action = trim((string)($input['action'] ?? ''));

        if ($alterId === '' || $action === '') {
            Response::error('alter_id and action are required.', 422);
        }

        $res = CfdsAlterService::controlAlter($alterId, $action);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Alter action failed.', (int)($res['code'] ?? 400));
        }
        Response::success($res);
    }
}
