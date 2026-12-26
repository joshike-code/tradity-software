<?php
use Core\SanitizationService;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../controllers/WithdrawController.php';
require_once __DIR__ . '/../services/RateLimitService.php';

$user = AuthMiddleware::handle(['user']);
$user_id = $user->user_id;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'POST':
        $ip = RateLimitService::getClientIp();
        RateLimitService::enforce('withdraw_post', [
            ['key' => 'user:' . $user_id, 'max' => 10, 'window' => 60],
            ['key' => 'ip:' . $ip, 'max' => 20, 'window' => 60],
        ], ['identifier' => (string)$user_id]);
        $rawBody = json_decode(file_get_contents("php://input"), true);
        $rawMethod = $_GET['method'] ?? (is_array($rawBody) ? ($rawBody['method'] ?? '') : '');
        $method = strtolower(trim((string)SanitizationService::sanitizeParam($rawMethod)));

        if ($method === '') {
            Response::error('Withdrawal method is required', 400);
        } elseif ($method === 'crypto') {
            WithdrawController::createCryptoWithdrawal($user_id, $method);
        } elseif ($method === 'bank' || $method === 'bank-transfer') {
            WithdrawController::createBankWithdrawal($user_id, $method);
        } elseif ($method === 'upi') {
            WithdrawController::createUpiWithdrawal($user_id, $method);
        } elseif ($method === 'paypal') {
            WithdrawController::createPayPalWithdrawal($user_id, $method);
        } elseif (in_array($method, ['card', 'airtm', 'skrill', 'neteller', 'jeton', 'pol', 'icashone', 'voucherry', 'paystack'], true)) {
            WithdrawController::createGatewayWithdrawal($user_id, $method);
        } else {
            Response::error('Invalid withdrawal method', 400);
        }
        break; 

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}