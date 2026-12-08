<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/AdminCfdsController.php';
require_once __DIR__ . '/../../core/response.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET') {
    AuthMiddleware::handle(['admin', 'superadmin']);
} else {
    AuthMiddleware::requirePermission('manage_platform_settings');
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

switch ($method) {
    case 'GET':
        AdminCfdsController::getMarkets();
        break;

    case 'POST':
        AdminCfdsController::createMarket();
        break;

    case 'PUT':
        if ($id <= 0) {
            Response::error('Market ID is required.', 422);
        }
        AdminCfdsController::updateMarket($id);
        break;

    case 'DELETE':
        if ($id <= 0) {
            Response::error('Market ID is required.', 422);
        }
        AdminCfdsController::deleteMarket($id);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
