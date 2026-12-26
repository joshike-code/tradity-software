<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/PaymentWalletsController.php';
require_once __DIR__ . '/../services/KycService.php';

$user = AuthMiddleware::handle(['user']);
$user_id = $user->user_id;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        $kycPerm = KycService::checkUserKycPermission('deposit', (int)$user_id);
        $redactAddresses = empty($kycPerm['has_access']);
        $kycError = $redactAddresses ? ($kycPerm['error_message'] ?? 'KYC_REQUIRED') : null;
        PaymentWalletsController::getWallets(true, $redactAddresses, $kycError);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}