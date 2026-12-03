<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, PUT, OPTIONS");

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/AdminOptionsController.php';

AuthMiddleware::requirePermission('manage_platform_settings');

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        AdminOptionsController::getSettings();
        break;

    case 'PUT':
        AdminOptionsController::updateSettings();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
