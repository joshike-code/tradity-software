<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../controllers/UserController.php';

switch ($_SERVER['REQUEST_METHOD']) {

    case 'POST':
        if(isset($_GET['action'])) {
            $action = $_GET['action'];
            if($action === 'email') {
                UserController::preLoginUser();
            } elseif($action === 'otp') {
                UserController::loginWithOtp();
            } elseif($action === 'password') {
                UserController::loginWithPassword();
            } elseif($action === 'demo') {
                UserController::loginAsDemoAdmin();
            } elseif($action === 'passkey_options') {
                UserController::passkeyLoginOptions();
            } elseif($action === 'passkey_verify') {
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