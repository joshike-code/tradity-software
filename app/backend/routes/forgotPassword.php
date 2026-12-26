<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

use Core\SanitizationService;

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../controllers/UserController.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../services/RateLimitService.php';
require_once __DIR__ . '/../services/AntiBotService.php';

$raw_action = $_GET['action'] ?? '';
$action = SanitizationService::sanitizeParam($raw_action);
if(!$action) {
    Response::error('action is required', 400);
}
$ip = RateLimitService::getClientIp();

switch ($_SERVER['REQUEST_METHOD']) {
    case 'POST':
        $rawInput = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($rawInput)) {
            $rawInput = [];
        }
        $email = strtolower(trim((string)($rawInput['email'] ?? '')));

        if($action === 'check') {
            $rules = [['key' => 'ip:' . $ip, 'max' => 5, 'window' => 900, 'block' => 900]];
            if ($email !== '') {
                $rules[] = ['key' => 'email:' . $email, 'max' => 3, 'window' => 900, 'block' => 900];
            }
            RateLimitService::enforce('forgot_check', $rules, ['identifier' => $email]);
            AntiBotService::enforceOrFail($rawInput, 'forgot_password', [
                'require_turnstile' => true,
                'require_challenge' => true,
                'min_seconds'       => 2,
                'check_ua'          => true,
            ]);
            UserController::checkEmail();
        } elseif($action === 'confirm' || $action === 'update') {
            $rules = [['key' => 'ip:' . $ip, 'max' => 10, 'window' => 900, 'block' => 900]];
            if ($email !== '') {
                $rules[] = ['key' => 'email:' . $email, 'max' => 6, 'window' => 900, 'block' => 900];
            }
            RateLimitService::enforce('forgot_confirm', $rules, ['identifier' => $email]);
            AntiBotService::enforceOrFail($rawInput, 'forgot_password', [
                'require_turnstile' => false,
                'require_challenge' => false,
                'check_ua'          => true,
            ]);
            UserController::createNewPassword($action);
        }
        Response::error('method not allowed', 405);
        break;

    // case 'PUT':
    //     UserController::updateProfile($user_id);
    //     break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}