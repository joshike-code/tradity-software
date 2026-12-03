<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, PUT, OPTIONS");

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/PlanController.php';
require_once __DIR__ . '/../../core/response.php';

AuthMiddleware::requirePermission('manage_platform_settings');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if ($id > 0) {
            PlanController::getAdminPlanById($id);
        } else {
            PlanController::getAdminPlans();
        }
        break;

    case 'PUT':
        if ($id <= 0) {
            Response::error('Plan ID is required.', 422);
        }
        PlanController::updatePlan($id);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
