<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../core/jwt_utils.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/CrmTrackingService.php';
require_once __DIR__ . '/../services/RateLimitService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method not allowed', 405);
    return;
}

$ip = RateLimitService::getClientIp();
RateLimitService::enforce('crm_track', [
    ['key' => 'ip:' . $ip, 'max' => 120, 'window' => 60],
]);

$raw = file_get_contents('php://input');
$input = json_decode((string)$raw, true);
if (!is_array($input)) {
    Response::error('Invalid JSON payload', 400);
    return;
}

// Resolve optional authenticated user from Authorization Bearer header (or token field for sendBeacon)
$userId = null;
$role = null;
$token = null;
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $m)) {
    $token = $m[1];
} elseif (!empty($input['auth_token']) && is_string($input['auth_token'])) {
    $token = trim($input['auth_token']);
}

if ($token) {
    try {
        $decoded = verify_jwt($token, 'base');
        if ($decoded && !empty($decoded->user_id)) {
            $role = (string)($decoded->role ?? 'user');
            // Track client/user accounts only (never pollute client profiles with admin browsing)
            if ($role === 'user') {
                $userId = (int)$decoded->user_id;
            } else {
                Response::success(['ok' => true, 'saved' => 0, 'skipped' => 'admin_role']);
                return;
            }
        }
    } catch (\Throwable $e) {
        $userId = null;
    }
}

$action = strtolower(trim((string)($input['action'] ?? 'track')));
$guestToken = isset($input['guest_token']) ? (string)$input['guest_token'] : null;

if ($action === 'heartbeat') {
    if (!$userId) {
        Response::success(['ok' => true, 'skipped' => 'guest']);
        return;
    }
    try {
        require_once __DIR__ . '/../services/OnlineActivityService.php';
        $status = strtolower(trim((string)($input['status'] ?? 'online')));
        if (!in_array($status, ['online', 'away'], true)) {
            $status = 'online';
        }
        OnlineActivityService::touchUserPresence($userId, $status);
        Response::success(['ok' => true, 'status' => $status]);
    } catch (\Throwable $e) {
        error_log('crmTrack heartbeat error: ' . $e->getMessage());
        Response::error('Failed to record heartbeat', 500);
    }
    return;
}

if ($action === 'link-guest') {
    if (!$userId || !$guestToken) {
        Response::success(['ok' => true, 'linked' => 0]);
        return;
    }
    try {
        $linked = CrmTrackingService::linkGuestVisitsToUser($guestToken, $userId);
        Response::success(['ok' => true, 'linked' => $linked]);
    } catch (\Throwable $e) {
        error_log('crmTrack link-guest error: ' . $e->getMessage());
        Response::error('Failed to link guest visits', 500);
    }
    return;
}

$events = [];
if (!empty($input['events']) && is_array($input['events'])) {
    $events = $input['events'];
} elseif (!empty($input['page_slug']) || !empty($input['slug']) || !empty($input['page'])) {
    $events = [$input];
}

if (empty($events)) {
    Response::success(['ok' => true, 'saved' => 0]);
    return;
}

try {
    $res = CrmTrackingService::recordEvents($events, $userId, $guestToken);
    Response::success($res);
} catch (\Throwable $e) {
    error_log('crmTrack error: ' . $e->getMessage());
    Response::error('Failed to record tracking events', 500);
}
