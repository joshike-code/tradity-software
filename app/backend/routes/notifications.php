<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../controllers/NotificationController.php';

$user = AuthMiddleware::handle(['user']);
$user_id = $user->user_id;

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        if(isset($_GET['action'])) {
            $action = $_GET['action'];
            if($action === 'list') {
                NotificationController::getNotifications($user_id);
            } elseif($action === 'count') {
                NotificationController::getUnreadCount($user_id);
            } else {
                Response::error('Invalid action', 400);
            }
        } else {
            Response::error('Action parameter required', 400);
        }
        break;

    case 'POST':
        if(isset($_GET['action'])) {
            $action = $_GET['action'];
            if($action === 'mark_one_read') {
                NotificationController::markAsRead($user_id);
            } elseif($action === 'mark_one_unread') {
                NotificationController::markAsUnread($user_id);
            } elseif($action === 'mark_all_read') {
                NotificationController::markAllAsRead($user_id);
            } elseif($action === 'archive') {
                NotificationController::archiveOne($user_id);
            } elseif($action === 'unarchive') {
                NotificationController::unarchiveOne($user_id);
            } elseif($action === 'archive_all') {
                NotificationController::archiveAll($user_id);
            } elseif($action === 'archive_read') {
                NotificationController::archiveRead($user_id);
            } elseif($action === 'snooze') {
                NotificationController::snoozeOne($user_id);
            } elseif($action === 'unsnooze') {
                NotificationController::unsnoozeOne($user_id);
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