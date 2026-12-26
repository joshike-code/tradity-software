<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../../core/response.php';
require_once __DIR__ . '/../../core/SanitizationService.php';
require_once __DIR__ . '/../../services/RateLimitService.php';
require_once __DIR__ . '/../../services/AntiBotService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method not allowed', 405);
}

$ip = RateLimitService::getClientIp();
RateLimitService::enforce('security_challenge', [
    ['key' => 'ip:' . $ip, 'max' => 60, 'window' => 60],
]);

$rawScope = $_GET['scope'] ?? 'auth';
$scope = (string)Core\SanitizationService::sanitizeParam($rawScope);
Response::success(AntiBotService::issueChallenge($scope ?: 'auth'));
