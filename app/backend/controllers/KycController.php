<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/KycService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class KycController {

    public static function getKycConfig() {
        KycService::getPlatformKycConfig();
    }

    public static function updateKycConfig()
    {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);

        if (!is_array($input) || empty($input)) {
            Response::error('No platform settings provided', 422);
        }

        $allowedKeys = array_keys(KycService::fetchAllKycConfig());

        $rules = [];
        $filteredInput = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $input)) {
                $rules[$key] = 'required|boolean';
                $filteredInput[$key] = $input[$key];
            }
        }

        if (empty($rules)) {
            Response::error('No valid config keys found to update', 422);
        }

        $input_errors = Validator::validate($filteredInput, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        KycService::updateKycConfig($filteredInput);
    }
}
?>
