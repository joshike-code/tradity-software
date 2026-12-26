<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../controllers/UserController.php';
require_once __DIR__ . '/../services/RateLimitService.php';
require_once __DIR__ . '/../services/AntiBotService.php';

$ip = RateLimitService::getClientIp();

switch ($_SERVER['REQUEST_METHOD']) {

    case 'POST':
        $rawInput = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($rawInput)) {
            $rawInput = [];
        }
        $email = strtolower(trim((string)($rawInput['email'] ?? '')));

        if(isset($_GET['action'])) {
            $action = $_GET['action'];
            if($action === 'email') {
                $rules = [['key' => 'ip:' . $ip, 'max' => 6, 'window' => 900, 'block' => 900]];
                if ($email !== '') {
                    $rules[] = ['key' => 'email:' . $email, 'max' => 3, 'window' => 900, 'block' => 900];
                }
                RateLimitService::enforce('login_otp_send', $rules, ['identifier' => $email]);
                AntiBotService::enforceOrFail($rawInput, 'login', [
                    'require_turnstile' => false,
                    'require_challenge' => false,
                    'check_ua'          => true,
                ]);
                UserController::preLoginUser();
            } elseif($action === 'otp') {
                $rules = [['key' => 'ip:' . $ip, 'max' => 12, 'window' => 900, 'block' => 900]];
                if ($email !== '') {
                    $rules[] = ['key' => 'email:' . $email, 'max' => 6, 'window' => 900, 'block' => 900];
                }
                RateLimitService::enforce('login_otp_verify', $rules, ['identifier' => $email]);
                AntiBotService::enforceOrFail($rawInput, 'login', [
                    'require_turnstile' => false,
                    'require_challenge' => false,
                    'check_ua'          => true,
                ]);
                UserController::loginWithOtp();
            } elseif($action === 'password') {
                $rules = [['key' => 'ip:' . $ip, 'max' => 10, 'window' => 900, 'block' => 900]];
                if ($email !== '') {
                    $rules[] = ['key' => 'email:' . $email, 'max' => 6, 'window' => 900, 'block' => 900];
                }
                RateLimitService::enforce('login_password', $rules, ['identifier' => $email]);
                AntiBotService::enforceOrFail($rawInput, 'login', [
                    'require_turnstile' => true,
                    'require_challenge' => true,
                    'min_seconds'       => 0,
                    'check_ua'          => true,
                ]);
                UserController::loginWithPassword();
            } elseif($action === 'demo') {
                RateLimitService::enforce('login_demo', [
                    ['key' => 'ip:' . $ip, 'max' => 20, 'window' => 900],
                ]);
                UserController::loginAsDemoAdmin();
            } elseif($action === 'passkey_options') {
                RateLimitService::enforce('login_passkey', [
                    ['key' => 'ip:' . $ip, 'max' => 20, 'window' => 900],
                ]);
                UserController::passkeyLoginOptions();
            } elseif($action === 'passkey_verify') {
                RateLimitService::enforce('login_passkey', [
                    ['key' => 'ip:' . $ip, 'max' => 20, 'window' => 900],
                ]);
                UserController::loginWithPasskey();
            } else {
                Response::error('Invalid action', 400);
            }
        } else {
            Response::error('Action parameter required', 400);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}