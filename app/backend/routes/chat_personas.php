<?php
/**
 * chat_personas.php
 * Handles general persona retrieval requests for authenticated clients.
 */

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/ChatController.php';

// Allow users, admins, and superadmins
AuthMiddleware::handle(['user', 'admin', 'superadmin']);

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        ChatController::getPersonas();
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
?>
