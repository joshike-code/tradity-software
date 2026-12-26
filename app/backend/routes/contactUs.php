<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../controllers/MailerController.php';
require_once __DIR__ . '/../services/RateLimitService.php';
require_once __DIR__ . '/../services/AntiBotService.php';

switch ($_SERVER['REQUEST_METHOD']) {
    case 'POST':
        $rawInput = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($rawInput)) {
            $rawInput = [];
        }
        $ip = RateLimitService::getClientIp();
        RateLimitService::enforce('contact_us', [
            ['key' => 'ip:' . $ip, 'max' => 3, 'window' => 900, 'block' => 900],
        ], ['identifier' => strtolower(trim((string)($rawInput['email'] ?? '')))]);
        AntiBotService::enforceOrFail($rawInput, 'contact', [
            'require_turnstile' => true,
            'require_challenge' => true,
            'min_seconds'       => 2,
            'check_ua'          => true,
        ]);
        MailerController::mailAdmin();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}