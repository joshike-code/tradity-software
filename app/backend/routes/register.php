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

$action = $_GET['action'] ?? '';
$ip = RateLimitService::getClientIp();

switch ($_SERVER['REQUEST_METHOD']) {

    case 'GET':
        if ($action === 'visitor-country') {
            RateLimitService::enforce('visitor_country', [
                ['key' => 'ip:' . $ip, 'max' => 30, 'window' => 60],
            ]);
            UserController::getVisitorCountry();
        } else {
            Response::error('Invalid action', 400);
        }
        break;

    case 'POST':
        $rawInput = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($rawInput)) {
            $rawInput = [];
        }
        $email = strtolower(trim((string)($rawInput['email'] ?? '')));

        if(isset($_GET['action'])) {
            $action = $_GET['action'];
            if($action === 'pre-register') {
                $rules = [['key' => 'ip:' . $ip, 'max' => 5, 'window' => 900, 'block' => 900]];
                if ($email !== '') {
                    $rules[] = ['key' => 'email:' . $email, 'max' => 3, 'window' => 900, 'block' => 900];
                }
                RateLimitService::enforce('register_pre', $rules, ['identifier' => $email]);
                $isResend = !empty($rawInput['_resend']);
                AntiBotService::enforceOrFail($rawInput, 'register', [
                    'require_turnstile' => !$isResend,
                    'require_challenge' => !$isResend,
                    'min_seconds'       => 1,
                    'check_ua'          => true,
                ]);
                UserController::preRegister();
            } elseif($action === 'verify') {
                $rules = [['key' => 'ip:' . $ip, 'max' => 12, 'window' => 900, 'block' => 900]];
                if ($email !== '') {
                    $rules[] = ['key' => 'email:' . $email, 'max' => 6, 'window' => 900, 'block' => 900];
                }
                RateLimitService::enforce('register_verify', $rules, ['identifier' => $email]);
                AntiBotService::enforceOrFail($rawInput, 'register', [
                    'require_turnstile' => false,
                    'require_challenge' => false,
                    'check_ua'          => true,
                ]);
                UserController::verifyRegisterUser();
            } elseif($action === 'post-register') {
                $rules = [['key' => 'ip:' . $ip, 'max' => 6, 'window' => 900, 'block' => 900]];
                if ($email !== '') {
                    $rules[] = ['key' => 'email:' . $email, 'max' => 4, 'window' => 900, 'block' => 900];
                }
                RateLimitService::enforce('register_complete', $rules, ['identifier' => $email]);
                AntiBotService::enforceOrFail($rawInput, 'register', [
                    'require_turnstile' => false,
                    'require_challenge' => false,
                    'check_ua'          => true,
                ]);
                UserController::register();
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