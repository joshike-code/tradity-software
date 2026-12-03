<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/DeepSeekService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class AIController
{
    // POST /api/ai?action=enrich_suggestion — Admin only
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

        $result = DeepSeekService::enrichTradeSuggestion($input);

        if ($result['success']) {
            Response::success($result);
        } else {
            Response::error($result['error'] ?? 'AI enrichment failed', 500);
        }
    }

    // POST /api/ai?action=market_sentiment — Auth required
    public static function marketSentiment()
    {
        $rawInput = json_decode(file_get_contents('php://input'), true);
        $input    = SanitizationService::sanitize($rawInput);

        $rules = [
            'pair' => 'required|string',
        ];
        $errors = Validator::validate($input, $rules);
        if (!empty($errors)) {
            Response::error(['validation_errors' => $errors], 422);
        }

        $result = DeepSeekService::analyzeMarketSentiment($input['pair']);
        Response::success($result);
    }
}
?>
