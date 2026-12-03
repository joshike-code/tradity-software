<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/UserController.php';

$user = AuthMiddleware::handle(['user','admin','superadmin']);
$user_id = $user->user_id;
$role = $user->role;


switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        $action = $_GET['action'] ?? '';
        if ($action === 'close-account-status') {
            if ($role !== 'user') {
                Response::error('Access denied', 403);
            }
            UserController::getCloseAccountStatus($user_id);
        } else {
            UserController::getUser($user_id, $role);
        }
        break;

    case 'PUT':
        UserController::updateProfile($user_id);
        break;

    case 'POST':
        if ($role !== 'user') {
            Response::error('Access denied', 403);
        }
        $action = $_GET['action'] ?? '';
        if ($action === 'close-account-otp') {
            UserController::sendCloseAccountOtp($user_id);
        } elseif ($action === 'close-account-verify-otp') {
            UserController::verifyCloseAccountOtp($user_id);
        } elseif ($action === 'close-account') {
            UserController::closeUserAccount($user_id);
        } else {
            Response::error('Invalid action', 400);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}