<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/CrmSuggestionService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class AdminCrmController
{
    // GET /api/admin/crm?resource=suggestions — all suggestions
    public static function getAllSuggestions()
    {
        $status      = $_GET['status'] ?? 'all';
        $suggestions = CrmSuggestionService::getAllSuggestions($status);
        Response::success($suggestions);
    }

    // POST /api/admin/crm?action=create — create new suggestion
    public static function createSuggestion(int $adminId)
    {
        $rawInput = json_decode(file_get_contents('php://input'), true);
        $input    = SanitizationService::sanitize($rawInput);

        $rules = [
            'pair'        => 'required|string',
            'direction'   => 'required|string',
            'target_type' => 'required|string',
        ];
        $errors = Validator::validate($input, $rules);
        if (!empty($errors)) {
            Response::error(['validation_errors' => $errors], 422);
        }

        $result = CrmSuggestionService::createSuggestion($input, $adminId);

        if ($result['success']) {
            Response::success($result['data'], 201);
        } else {
            Response::error($result['error'] ?? 'Failed to create suggestion', 500);
        }
    }

    // POST /api/admin/crm?action=cancel — cancel a suggestion
    public static function cancelSuggestion(int $adminId)
    {
        $rawInput = json_decode(file_get_contents('php://input'), true);
        $input    = SanitizationService::sanitize($rawInput);

        $rules = [
            'suggestion_id' => 'required|integer',
        ];
        $errors = Validator::validate($input, $rules);
        if (!empty($errors)) {
            Response::error(['validation_errors' => $errors], 422);
        }

        $success = CrmSuggestionService::cancelSuggestion((int)$input['suggestion_id'], $adminId);
        if ($success) {
            Response::success(['cancelled' => true]);
        } else {
            Response::error('Failed to cancel suggestion', 500);
        }
    }

    // POST /api/admin/crm?action=enrich — AI enrich without saving
    public static function enrichSuggestion()
    {
        $rawInput = json_decode(file_get_contents('php://input'), true);
        $input    = SanitizationService::sanitize($rawInput);

        $rules = [
            'pair'      => 'required|string',
            'direction' => 'required|string',
        ];
        $errors = Validator::validate($input, $rules);
        if (!empty($errors)) {
            Response::error(['validation_errors' => $errors], 422);
        }

        $result = CrmSuggestionService::enrichWithAI($input);
        Response::success($result);
    }

    // GET /api/admin/crm?resource=settings
    public static function getSettings()
    {
        $settings = CrmSuggestionService::getAISettings();
        Response::success($settings);
    }

    // POST /api/admin/crm?action=update_settings
    public static function updateSettings()
    {
        $rawInput = json_decode(file_get_contents('php://input'), true);
        $input    = SanitizationService::sanitize($rawInput);

        $success = CrmSuggestionService::updateAISettings($input);
        if ($success) {
            $settings = CrmSuggestionService::getAISettings();
            Response::success($settings);
        } else {
            Response::error('Failed to update settings', 500);
        }
    }
}
?>
