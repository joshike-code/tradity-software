<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS");

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/AdminCfdsController.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET') {
    $admin = AuthMiddleware::requirePermission('view_trades');
} else {
    $admin = AuthMiddleware::requirePermission('manage_trades');
}
$adminId = isset($admin->user_id) ? (int)$admin->user_id : null;

switch ($method) {
    case 'GET':
        AdminCfdsController::getAlters();
        break;

    case 'POST':
        AdminCfdsController::createAlter($adminId);
        break;

    case 'PUT':
        AdminCfdsController::handleAlterAction();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
