<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/OptionsController.php';

$user = AuthMiddleware::handle(['user']);
$userId = (int)$user->user_id;

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if (preg_match('#/api/options/automation/status$#', $path) && $method === 'GET') {
    OptionsController::automationStatus($userId);
    exit;
}

if (preg_match('#/api/options/automation/start$#', $path) && $method === 'POST') {
    OptionsController::automationStart($userId);
    exit;
}

if (preg_match('#/api/options/automation/pause$#', $path) && $method === 'POST') {
    OptionsController::automationPause($userId);
    exit;
}

if (preg_match('#/api/options/automation/resume$#', $path) && $method === 'POST') {
    OptionsController::automationResume($userId);
    exit;
}

if (preg_match('#/api/options/automation/stop$#', $path) && $method === 'POST') {
    OptionsController::automationStop($userId);
    exit;
}

http_response_code(404);
echo json_encode(['status' => 'error', 'message' => 'Automation route not found.']);
