<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

use Core\SanitizationService;

require_once __DIR__ . '/../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/SanitizationService.php';
require_once __DIR__ . '/../../core/WebhookHelper.php';
require_once __DIR__ . '/../../services/PaymentoService.php';

$user = AuthMiddleware::requirePermission('manage_platform_settings');
$action = strtolower(trim((string)SanitizationService::sanitizeParam($_GET['action'] ?? 'info')));

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if ($action === 'info') {
            Response::success([
                'configured' => PaymentoService::isConfigured(),
                'ipn_url'    => WebhookHelper::getBackendBaseUrl() . 'api/webhook/paymento',
            ]);
        }
        Response::error('Invalid GET action', 400);
        break;

    case 'POST':
        if ($action === 'test') {
            PaymentoService::testConnection();
        } elseif ($action === 'sync-webhook') {
            PaymentoService::syncWebhookUrl();
        }
        Response::error('Invalid POST action', 400);
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
