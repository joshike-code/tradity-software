<?php

use Core\SanitizationService;

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../services/OptionsMarketService.php';
require_once __DIR__ . '/../services/OptionsTradeService.php';
require_once __DIR__ . '/../services/OptionsAutomationService.php';

class AdminOptionsController
{
    public static function getSettings(): void
    {
        Response::success([
            'settings' => OptionsMarketService::getGlobalSettings(),
        ]);
    }

    public static function updateSettings(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON payload.', 422);
        }
        $input = SanitizationService::sanitize($raw);
        $settings = OptionsMarketService::updateGlobalSettings($input);
        Response::success([
            'message'  => 'Options settings updated.',
            'settings' => $settings,
        ]);
    }

    public static function getMarkets(): void
    {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id > 0) {
            $market = OptionsMarketService::getMarketById($id);
            if (!$market) {
                Response::error('Market not found.', 404);
            }
            $global = OptionsMarketService::getGlobalSettings();
            $schedule = OptionsMarketScheduleService::evaluateMarketStatus($market, $global);
            Response::success([
                'market'   => array_merge($market, $schedule),
                'settings' => $global,
            ]);
            return;
        }

        $grouped = OptionsMarketService::getMarketsGrouped(true);
        Response::success($grouped);
    }

    public static function createMarket(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        if (!is_array($raw)) {
            Response::error('Invalid JSON payload.', 422);
        }
        // Keep durations_json / custom_hours_json structural arrays intact alongside sanitized scalars
        $durations = $raw['durations'] ?? ($raw['durations_json'] ?? null);
        $customHours = $raw['custom_hours_json'] ?? null;
        $input = SanitizationService::sanitize($raw);
        if ($durations !== null) $input['durations'] = $durations;
        if ($customHours !== null) $input['custom_hours_json'] = $customHours;

        try {
            $created = OptionsMarketService::createMarket($input);
            Response::success([
                'message' => 'Options market created.',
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
        $durations = array_key_exists('durations', $raw) ? $raw['durations'] : (array_key_exists('durations_json', $raw) ? $raw['durations_json'] : null);
        $hasDurations = array_key_exists('durations', $raw) || array_key_exists('durations_json', $raw);
        $hasCustomHours = array_key_exists('custom_hours_json', $raw);
        $customHours = $raw['custom_hours_json'] ?? null;

        $input = SanitizationService::sanitize($raw);
        if ($hasDurations) $input['durations'] = $durations;
        if ($hasCustomHours) $input['custom_hours_json'] = $customHours;

        try {
            $updated = OptionsMarketService::updateMarket($id, $input);
            Response::success([
                'message' => 'Options market updated.',
                'market'  => $updated,
            ]);
        } catch (\Throwable $e) {
            $code = (int)$e->getCode();
            Response::error($e->getMessage(), ($code >= 400 && $code < 500) ? $code : 422);
        }
    }

    public static function deleteMarket(int $id): void
    {
        $ok = OptionsMarketService::deleteMarket($id);
        if (!$ok) {
            Response::error('Market not found.', 404);
        }
        Response::success(['message' => 'Options market deleted.']);
    }

    public static function getContracts(): void
    {
        $contractId = isset($_GET['contract_id']) ? trim((string)$_GET['contract_id']) : '';
        if ($contractId !== '') {
            $detail = OptionsTradeService::getAdminContractDetail($contractId);
            if (!$detail) {
                Response::error('Contract not found.', 404);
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
        Response::success(OptionsTradeService::getAdminContracts($filters));
    }

    public static function handleContractAction(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $action = strtolower(trim((string)($_GET['action'] ?? ($input['action'] ?? ''))));

        if ($action === 'force_settle') {
            $contractId = trim((string)($input['contract_id'] ?? ($input['contractId'] ?? '')));
            $outcome = trim((string)($input['outcome'] ?? ''));
            $customExit = isset($input['exit_price']) && $input['exit_price'] !== '' ? (float)$input['exit_price'] : null;
            if ($contractId === '' || $outcome === '') {
                Response::error('contract_id and outcome are required.', 422);
            }
            $res = OptionsTradeService::adminSettleContract($contractId, $outcome, $customExit);
            if (empty($res['ok'])) {
                Response::error($res['message'] ?? 'Force settlement failed.', (int)($res['code'] ?? 400));
            }
            Response::success($res);
            return;
        }

        Response::error('Unsupported contract action.', 422);
    }

    public static function getStatement(): void
    {
        $filters = [
            'type'         => $_GET['type'] ?? 'all',
            'account_type' => $_GET['account_type'] ?? 'all',
            'q'            => $_GET['q'] ?? '',
            'limit'        => isset($_GET['limit']) ? (int)$_GET['limit'] : 150,
            'offset'       => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
        ];
        Response::success(OptionsTradeService::getAdminStatement($filters));
    }

    public static function getAutomations(): void
    {
        $filters = [
            'status'    => $_GET['status'] ?? 'all',
            'plan_slug' => $_GET['plan_slug'] ?? 'all',
            'q'         => $_GET['q'] ?? '',
            'limit'     => isset($_GET['limit']) ? (int)$_GET['limit'] : 100,
            'offset'    => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
        ];
        Response::success(OptionsAutomationService::getAdminAutomations($filters));
    }

    public static function handleAutomationAction(): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $sessionId = (int)($input['session_id'] ?? ($input['id'] ?? 0));
        $action = strtolower(trim((string)($input['action'] ?? '')));

        if ($sessionId <= 0 || $action === '') {
            Response::error('session_id and action are required.', 422);
        }

        $res = OptionsAutomationService::adminControlSession($sessionId, $action);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Automation action failed.', (int)($res['code'] ?? 400));
        }

        Response::success($res);
    }
}
