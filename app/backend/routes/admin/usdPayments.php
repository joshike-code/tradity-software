<?php

use Core\SanitizationService;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, PUT, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../core/SanitizationService.php';
require_once __DIR__ . '/../../controllers/UsdPaymentMethodsController.php';

AuthMiddleware::requirePermission('manage_payment_wallets');

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        UsdPaymentMethodsController::getAll();
        break;

    case 'PUT':
        $rawId = $_GET['id'] ?? '';
        $methodId = SanitizationService::sanitizeParam($rawId);
        if (!$methodId) {
            Response::error('Method ID is required', 400);
        }
        UsdPaymentMethodsController::update($methodId);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
