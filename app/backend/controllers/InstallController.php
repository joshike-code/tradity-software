<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);


require_once __DIR__ . '/../services/InstallService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class InstallController {

    public static function createProfile() {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);
        
        // Validate Input
        $rules = [
            'platform_name' => 'required|string',
            'platform_url' => 'required|string',
            'address' => 'required|string',
            'country' => 'null|string',
            'country_code' => 'null|string',
            'state_province' => 'null|string',
            'licensed_by' => 'required|string',
            'support_mail' => 'required|email',
            'db_host' => 'required|string',
            'db_name' => 'required|string',
            'db_user' => 'required|string',
            'theme' => 'required|string',
            'theme_color' => 'required|string',
            'main_logo' => 'required|string',
            'main_icon' => 'required|string',
            'install_id' => 'null|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if(!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        InstallService::uploadLogo($input);
    }

    public static function getProgress() {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $installId = isset($_GET['install_id']) ? (string)$_GET['install_id'] : '';
        $progress = InstallService::getProgress($installId);
        Response::success($progress);
    }
    
    public static function updatePasskey() {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);
        
        // Validate Input
        $rules = [
            'passkey' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if(!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        InstallService::updatePasskey($input);
    }
}

