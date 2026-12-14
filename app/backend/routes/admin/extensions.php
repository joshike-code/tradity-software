<?php

use Core\SanitizationService;

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Expose-Headers: Content-Disposition");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../../controllers/ExtensionController.php';
require_once __DIR__ . '/../../core/SanitizationService.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

$user = AuthMiddleware::handle(['superadmin']);

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        $action = SanitizationService::sanitizeParam((string)($_GET['action'] ?? 'list'));
        if ($action === 'list') {
            ExtensionController::listExtensions();
        } elseif ($action === 'get') {
            ExtensionController::getExtension();
        } elseif ($action === 'export') {
            ExtensionController::export();
        } else {
            Response::error('Invalid action', 400);
        }
        break;

    case 'POST':
        $action = SanitizationService::sanitizeParam((string)($_GET['action'] ?? ''));
        if ($action === 'generate') {
            ExtensionController::generate();
        } elseif ($action === 'save') {
            ExtensionController::save($user);
        } elseif ($action === 'toggle') {
            ExtensionController::toggle();
        } elseif ($action === 'rollback') {
            ExtensionController::rollback();
        } elseif ($action === 'import') {
            ExtensionController::import($user);
        } else {
            Response::error('Invalid action', 400);
        }
        break;

    case 'DELETE':
        ExtensionController::delete();
        break;

    default:
        Response::error('Method not allowed', 405);
        break;
}
