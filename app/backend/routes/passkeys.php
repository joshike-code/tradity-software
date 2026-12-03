<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/PasskeyController.php';
require_once __DIR__ . '/../core/response.php';

$user = AuthMiddleware::handle(['user', 'admin', 'superadmin']);
$user_id = (int)$user->user_id;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        PasskeyController::listPasskeys($user_id);
        break;

    case 'POST':
        $action = $_GET['action'] ?? '';
        if ($action === 'send_otp') {
            PasskeyController::sendOtp($user_id);
        } elseif ($action === 'verify_otp') {
            PasskeyController::verifyOtp($user_id);
        } elseif ($action === 'register_options') {
            PasskeyController::registerOptions($user_id);
        } elseif ($action === 'register_verify') {
            PasskeyController::registerVerify($user_id);
        } else {
            Response::error('Invalid action', 400);
        }
        break;

    case 'DELETE':
        PasskeyController::deletePasskey($user_id);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
