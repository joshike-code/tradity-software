<?php
header("Content-Type: application/json");

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/TelegramService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

TelegramService::handleWebhook();
