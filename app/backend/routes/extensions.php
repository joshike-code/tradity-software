<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Tradity-Safe-Mode");
header("Access-Control-Allow-Methods: GET, OPTIONS");

require_once __DIR__ . '/../controllers/ExtensionController.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method not allowed', 405);
}

ExtensionController::manifest();
