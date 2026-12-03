<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, OPTIONS");

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/OptionsStatementController.php';

$user = AuthMiddleware::handle(['user']);
$user_id = (int)$user->user_id;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        OptionsStatementController::getStatement($user_id);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
