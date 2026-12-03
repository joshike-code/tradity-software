<?php
/**
 * routes/chat_guest.php
 * Public unauthenticated AI support chat endpoints for Login / Register / Auth pages.
 * Strictly isolated from private user DB records and protected by per-IP rate limiting.
 */
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../controllers/ChatController.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

// Lightweight file-based per-IP rate limit (25 requests / 60s)
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$ipHash = sha1($ip);
$rateDir = __DIR__ . '/../cache/guest_chat_rate';
if (!is_dir($rateDir)) {
    @mkdir($rateDir, 0775, true);
}
$rateFile = $rateDir . '/' . $ipHash . '.json';
$now = time();
$timestamps = [];
if (is_file($rateFile)) {
    $rawRate = json_decode(@file_get_contents($rateFile), true);
    if (is_array($rawRate)) {
        $timestamps = array_values(array_filter($rawRate, function ($t) use ($now) {
            return ($now - (int)$t) < 60;
        }));
    }
}
if (count($timestamps) >= 25) {
    http_response_code(429);
    echo json_encode(['status' => 'error', 'message' => 'Too many messages sent. Please wait a minute before trying again.']);
    exit;
}
$timestamps[] = $now;
@file_put_contents($rateFile, json_encode($timestamps));

$rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $rawInput['action'] ?? ($_GET['action'] ?? 'send');

switch ($action) {
    case 'init':
        ChatController::guestInit($rawInput);
        break;
    case 'details':
        ChatController::guestSaveDetails($rawInput);
        break;
    case 'send':
        ChatController::guestSend($rawInput);
        break;
    case 'close':
        ChatController::guestClose($rawInput);
        break;
    default:
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Unsupported guest chat action']);
        break;
}
?>
