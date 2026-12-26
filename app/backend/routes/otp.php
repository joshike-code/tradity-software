<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../controllers/OtpController.php';
require_once __DIR__ . '/../services/RateLimitService.php';
require_once __DIR__ . '/../services/AntiBotService.php';

switch ($_SERVER['REQUEST_METHOD']) {

    case 'POST':
        $rawInput = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($rawInput)) {
            $rawInput = [];
        }
        $ip = RateLimitService::getClientIp();
        $email = strtolower(trim((string)($rawInput['email'] ?? '')));
        $rules = [['key' => 'ip:' . $ip, 'max' => 12, 'window' => 900, 'block' => 900]];
        if ($email !== '') {
            $rules[] = ['key' => 'email:' . $email, 'max' => 6, 'window' => 900, 'block' => 900];
        }
        RateLimitService::enforce('otp_validate', $rules, ['identifier' => $email]);
        AntiBotService::enforceOrFail($rawInput, 'otp', [
            'require_turnstile' => false,
            'require_challenge' => false,
            'check_ua'          => true,
        ]);
        OtpController::validate();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}