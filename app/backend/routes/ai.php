<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/AIController.php';

$user = AuthMiddleware::handle(['user', 'admin', 'superadmin']);

switch ($_SERVER['REQUEST_METHOD']) {
    case 'POST':
        if (isset($_GET['action'])) {
            $action = $_GET['action'];
            if ($action === 'enrich_suggestion') {
                // Admin only for enrichment
                AuthMiddleware::requirePermission('manage_crm');
                AIController::enrichSuggestion();
            } elseif ($action === 'market_sentiment') {
                AIController::marketSentiment();
            } else {
                Response::error('Invalid action', 400);
            }
        } else {
            Response::error('Action parameter required', 400);
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
