<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../controllers/ChatController.php';

// Requires CRM management authority
$admin = AuthMiddleware::requirePermission('manage_crm');

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        ChatController::getPersonas();
        break;

    case 'POST':
        ChatController::savePersona();
        break;

    case 'PUT':
        ChatController::updatePersona();
        break;

    case 'DELETE':
        ChatController::deletePersona();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
?>
