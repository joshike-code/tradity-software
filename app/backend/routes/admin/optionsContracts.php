<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/AdminOptionsController.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET') {
    AuthMiddleware::requirePermission('view_trades');
} else {
    AuthMiddleware::requirePermission('manage_trades');
}

switch ($method) {
    case 'GET':
        AdminOptionsController::getContracts();
        break;

    case 'POST':
        AdminOptionsController::handleContractAction();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
