<?php

use Core\SanitizationService;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../core/SanitizationService.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../controllers/OfficeLocationController.php';

AuthMiddleware::requirePermission('manage_platform_settings');

$raw_id = $_GET['id'] ?? '';
$id = SanitizationService::sanitizeParam($raw_id);
if (!$id) {
    Response::error('ID is required', 400);
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if ($id === 'all') {
            OfficeLocationController::getOfficeLocations();
        } else {
            OfficeLocationController::getSelectOfficeLocation($id);
        }
        break;

    case 'PUT':
        OfficeLocationController::updateOfficeLocation($id);
        break;

    case 'DELETE':
        OfficeLocationController::deleteOfficeLocation($id);
        break;

    case 'POST':
        OfficeLocationController::createOfficeLocation();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
