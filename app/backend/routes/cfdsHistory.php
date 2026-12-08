<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, OPTIONS");

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/CfdsController.php';

$user = AuthMiddleware::handle(['user', 'admin', 'superadmin']);
$userId = (int)($user->user_id ?? 0);

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        CfdsController::getHistory($userId);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
