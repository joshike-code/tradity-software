<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/CrmSuggestionService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class CrmController
{
    // GET /api/crm?resource=suggestions — user's targeted suggestions
    public static function getUserSuggestions(int $userId)
    {
        $suggestions = CrmSuggestionService::getUserSuggestions($userId);
        Response::success($suggestions);
    }

    // POST /api/crm?action=activate — Activate a suggestion (open trade)
    public static function activateSuggestion(int $userId)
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

        $result = CrmSuggestionService::activateSuggestion((int)$input['suggestion_id'], $userId);

        if ($result['success']) {
            unset($result['success']);
            Response::success($result);
        } else {
            Response::error($result['message'] ?? 'Failed to activate suggestion', $result['code'] ?? 400);
        }
    }

    // POST /api/crm?action=dismiss — Dismiss a suggestion
    public static function dismissSuggestion(int $userId)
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

        $success = CrmSuggestionService::dismissSuggestion((int)$input['suggestion_id'], $userId);
        if ($success) {
            Response::success(['dismissed' => true]);
        } else {
            Response::error('Failed to dismiss suggestion', 500);
        }
    }
}
?>
