<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/ProfileController.php';

$user = AuthMiddleware::handle(['user']);
$user_id = $user->user_id;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        ProfileController::getUserProfile($user_id);
        break;

    case 'PUT':
        $type = $_GET['type'] ?? '';
        switch ($type) {
            case 'personal_details':
                ProfileController::updatePersonalDetails($user_id);
                break;
            case 'home_address':
                ProfileController::updateHomeAddress($user_id);
                break;
            case 'additional_info':
                ProfileController::updateAdditionalInfo($user_id);
                break;
            case 'tax_info':
                ProfileController::updateTaxInfo($user_id);
                break;
            case 'financial_assessment':
                ProfileController::updateFinancialAssessment($user_id);
                break;
            case 'phone':
                ProfileController::updatePhone($user_id);
                break;
            case 'basic_kyc':
                ProfileController::completeBasicKyc($user_id);
                break;
            default:
                Response::error('Invalid type', 400);
                break;
        }
        break;

    case 'POST':
        $type = $_GET['type'] ?? '';
        switch ($type) {
            case 'submit_poi':
                ProfileController::submitPoi($user_id);
                break;
            case 'submit_poa':
                ProfileController::submitPoa($user_id);
                break;
            default:
                Response::error('Invalid type', 400);
                break;
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        break;
}
