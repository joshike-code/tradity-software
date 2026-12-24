<?php

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;
use Ratchet\Server\IoServer;
use Ratchet\Http\HttpServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\Factory as LoopFactory;
use React\Socket\Connector;
use Ratchet\Client\Connector as WsConnector;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/jwt_utils.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../utility/Logger.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';
require_once __DIR__ . '/../services/ChatService.php';
require_once __DIR__ . '/../services/SupportMailService.php';
require_once __DIR__ . '/../services/CrmTrackingService.php';
require_once __DIR__ . '/../services/OnlineActivityService.php';
require_once __DIR__ . '/FinnhubWebSocketClient.php';
require_once __DIR__ . '/options/OptionsWsHandler.php';
require_once __DIR__ . '/cfds/CfdsWsHandler.php';

Response::disableExit();

class TradingWebSocketServer implements MessageComponentInterface
{
    protected $clients;
    protected $authenticatedClients = []; // userId => [ConnectionInterface, ...]
    protected $optionsHandler;
    protected $cfdsHandler;
    protected $crmSubscribers = [];
    protected $lastDbActivityUpdates = [];
    protected $chatRateLimits = [];
    protected $excludedUserCache = []; // userId => ['excluded' => bool, 'ts' => int]

    private function isUserExcluded(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $now = time();
        if (isset($this->excludedUserCache[$userId]) && ($now - $this->excludedUserCache[$userId]['ts']) < 10) {
            return (bool)$this->excludedUserCache[$userId]['excluded'];
        }
        $excluded = false;
        try {
            $conn = Database::ensureConnection();
            $st = $conn->prepare("SELECT COALESCE(excluded_from_system, 0) AS ex FROM users WHERE id = ? LIMIT 1");
            if ($st) {
                $st->bind_param('i', $userId);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
                $excluded = !empty($row['ex']);
            }
        } catch (\Throwable $e) {
            $excluded = false;
        }
        $this->excludedUserCache[$userId] = ['excluded' => $excluded, 'ts' => $now];
        return $excluded;
    }

    public function __construct()
    {
        $this->clients = new \SplObjectStorage;
        Logger::init('websocket-server.log');
        Logger::info("WebSocket Server v2 initialized");

        $getAuthClientsFn = function () {
            return $this->authenticatedClients;
        };

        $this->optionsHandler = new OptionsWsHandler($this->clients, $getAuthClientsFn);
        Logger::info("Options Trade v2 handler initialized");

        $this->cfdsHandler = new CfdsWsHandler($this->clients, $getAuthClientsFn);
        Logger::info("CFDs Trade v2 handler initialized");

        // Clear any ghost 'online' rows left behind by a prior crash/restart
        try {
            $cleared = OnlineActivityService::resetAllOnlineStatusesOnServerBoot();
            if ($cleared > 0) {
                Logger::info("Reset {$cleared} stale online account status(es) on boot");
            }
        } catch (\Throwable $e) {
            Logger::error("Online status boot reset error: " . $e->getMessage());
        }
    }

    public function getOptionsHandler(): OptionsWsHandler
    {
        return $this->optionsHandler;
    }

    public function getCfdsHandler(): CfdsWsHandler
    {
        return $this->cfdsHandler;
    }

    public function attachEngineTimers($loop): void
    {
        if ($this->optionsHandler) {
            $this->optionsHandler->attachTimers($loop);
        }
        if ($this->cfdsHandler) {
            $this->cfdsHandler->attachTimers($loop);
        }
    }

    public function onOpen(ConnectionInterface $conn)
    {
        $this->clients->attach($conn);
        $conn->userId = null;
        if ($this->optionsHandler) {
            $this->optionsHandler->onOpen($conn);
        }
        if ($this->cfdsHandler) {
            $this->cfdsHandler->onOpen($conn);
        }
        Logger::info("New connection: {$conn->resourceId}");
    }

    public function onMessage(ConnectionInterface $from, $msg)
    {
        try {
            $data = json_decode($msg, true);
            if (!$data || !isset($data['type'])) {
                $from->send(json_encode(['error' => 'Invalid message format']));
                return;
            }

            $type = (string)$data['type'];

            if ($this->optionsHandler && $this->optionsHandler->handlesMessageType($type)) {
                $this->optionsHandler->handleMessage($from, $data);
                return;
            }

            if ($this->cfdsHandler && $this->cfdsHandler->handlesMessageType($type)) {
                $this->cfdsHandler->handleMessage($from, $data);
                return;
            }

            switch ($type) {
                case 'auth':
                    $this->handleAuth($from, $data);
                    break;

                case 'crm_subscribe':
                    $this->handleCrmSubscribe($from, $data);
                    break;

                case 'crm_unsubscribe':
                    $this->handleCrmUnsubscribe($from);
                    break;

                case 'user_activity':
                    $this->handleUserActivity($from, $data);
                    break;

                case 'user_status':
                    $this->handleUserStatus($from, $data);
                    break;

                case 'user_chat_message':
                    $this->handleUserChatMessage($from, $data);
                    break;

                case 'admin_chat_message':
                    $this->handleAdminChatMessage($from, $data);
                    break;

                case 'end_chat_session':
                    $this->handleEndChatSession($from, $data);
                    break;

                case 'chat_typing':
                    $this->handleChatTyping($from, $data);
                    break;

                case 'chat_mark_read':
                    $this->handleChatMarkRead($from, $data);
                    break;

                case 'call_initiate':
                case 'call_accept':
                case 'call_reject':
                case 'call_offer':
                case 'call_answer':
                case 'call_ice_candidate':
                case 'call_end':
                    $this->handleCallSignal($from, $data);
                    break;

                case 'ping':
                    if (!empty($from->userId) && !$this->isAdminConnection($from)) {
                        $this->updateDbUserActivityThrottled((int)$from->userId, $from->presenceStatus ?? 'online');
                    }
                    $from->send(json_encode(['type' => 'pong']));
                    break;

                default:
                    $from->send(json_encode(['error' => 'Unknown message type']));
                    break;
            }
        } catch (\Throwable $e) {
            error_log("WebSocket message error: " . $e->getMessage());
            $from->send(json_encode(['error' => 'Server error']));
        }
    }

    public function onClose(ConnectionInterface $conn)
    {
        $this->clients->detach($conn);

        if ($this->optionsHandler) {
            $this->optionsHandler->onClose($conn);
        }
        if ($this->cfdsHandler) {
            $this->cfdsHandler->onClose($conn);
        }

        unset($this->crmSubscribers[$conn->resourceId], $this->chatRateLimits[$conn->resourceId]);

        if (!empty($conn->userId)) {
            $uid = $conn->userId;
            if (isset($this->authenticatedClients[$uid])) {
                $key = array_search($conn, $this->authenticatedClients[$uid], true);
                if ($key !== false) {
                    unset($this->authenticatedClients[$uid][$key]);
                }
                if (empty($this->authenticatedClients[$uid])) {
                    unset($this->authenticatedClients[$uid]);
                    if (!isset($conn->userRole) || $conn->userRole === 'user') {
                        $this->broadcastUserStatus($uid, 'offline');
                    }
                }
            }
        }

        Logger::info("Connection {$conn->resourceId} disconnected");
    }

    public function onError(ConnectionInterface $conn, \Exception $e)
    {
        error_log("WebSocket error: " . $e->getMessage());
        $conn->close();
    }

    private function handleAuth(ConnectionInterface $conn, $data): void
    {
        if (!isset($data['token'])) {
            $conn->send(json_encode(['type' => 'auth_error', 'message' => 'Token required']));
            return;
        }

        try {
            $decoded = verify_jwt($data['token'], 'base');
            if ($decoded && isset($decoded->user_id)) {
                $userId = (int)$decoded->user_id;
                $conn->userId = $userId;

                $dbConn = Database::ensureConnection();
                $stmt = $dbConn->prepare("SELECT role, email FROM users WHERE id = ?");
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows > 0) {
                    $user = $result->fetch_assoc();
                    $conn->userRole = $user['role'];
                    $conn->userEmail = $user['email'];
                } else {
                    $conn->userRole = 'user';
                    $conn->userEmail = 'Unknown';
                }
                $stmt->close();

                if (!isset($this->authenticatedClients[$userId])) {
                    $this->authenticatedClients[$userId] = [];
                }
                $this->authenticatedClients[$userId][] = $conn;

                $conn->send(json_encode([
                    'type'   => 'auth_success',
                    'userId' => $userId,
                    'role'   => $conn->userRole,
                ]));

                Logger::info("User {$userId} authenticated (Role: {$conn->userRole})");

                if ($conn->userRole === 'user') {
                    $conn->presenceStatus = 'online';
                    $this->broadcastUserStatus($userId, 'online');
                    if ($this->optionsHandler) {
                        $this->optionsHandler->onAuthenticated($conn);
                    }
                    if ($this->cfdsHandler) {
                        $this->cfdsHandler->onAuthenticated($conn);
                    }
                }
            } else {
                $conn->send(json_encode(['type' => 'auth_error', 'message' => 'Invalid token']));
            }
        } catch (\Throwable $e) {
            $conn->send(json_encode(['type' => 'auth_error', 'message' => 'Authentication failed']));
        }
    }

    private function handleCrmSubscribe(ConnectionInterface $conn, $data): void
    {
        if (!$this->isAdminConnection($conn)) {
            $conn->send(json_encode(['type' => 'error', 'message' => 'Admin authorization required for CRM stream']));
            return;
        }

        $filter = $data['userId'] ?? 'all';
        $this->crmSubscribers[$conn->resourceId] = $filter;

        $onlineUsersSnapshot = [];
        foreach ($this->authenticatedClients as $userId => $userConns) {
            if (!empty($userConns)) {
                if ($this->isUserExcluded((int)$userId)) {
                    continue;
                }
                $bestStatus = null;
                foreach ($userConns as $uConn) {
                    if (isset($uConn->userRole) && $uConn->userRole === 'user') {
                        $st = in_array($uConn->presenceStatus ?? 'online', ['online', 'away'], true)
                            ? ($uConn->presenceStatus ?? 'online')
                            : 'online';
                        if ($st === 'online') {
                            $bestStatus = 'online';
                            break;
                        }
                        $bestStatus = $st;
                    }
                }
                if ($bestStatus !== null) {
                    $onlineUsersSnapshot[] = [
                        'user_id'       => $userId,
                        'online_status' => $bestStatus,
                    ];
                }
            }
        }

        $conn->send(json_encode([
            'type'         => 'crm_subscribed',
            'filter'       => $filter,
            'online_users' => $onlineUsersSnapshot,
        ]));
    }

    private function handleCrmUnsubscribe(ConnectionInterface $conn): void
    {
        unset($this->crmSubscribers[$conn->resourceId]);
        $conn->send(json_encode(['type' => 'crm_unsubscribed']));
    }

    private function updateDbUserActivityThrottled($userId, $status = 'online'): void
    {
        if (!$userId) return;
        $now = time();
        $lastUpdate = $this->lastDbActivityUpdates[$userId] ?? 0;

        if (($now - $lastUpdate) >= 50 || $status === 'offline') {
            $this->lastDbActivityUpdates[$userId] = $now;
            try {
                OnlineActivityService::touchUserPresence((int)$userId, (string)$status);
            } catch (\Throwable $e) {
                Logger::error("Online activity DB sync error for user {$userId}: " . $e->getMessage());
            }
        }
    }

    public function syncPresenceHeartbeats(): void
    {
        try {
            foreach ($this->authenticatedClients as $userId => $userConns) {
                if (empty($userConns)) continue;
                if ($this->isUserExcluded((int)$userId)) continue;
                $bestStatus = null;
                foreach ($userConns as $uConn) {
                    if (($uConn->userRole ?? '') === 'user') {
                        $st = ($uConn->presenceStatus ?? 'online') === 'away' ? 'away' : 'online';
                        if ($st === 'online') {
                            $bestStatus = 'online';
                            break;
                        }
                        $bestStatus = $st;
                    }
                }
                if ($bestStatus !== null) {
                    OnlineActivityService::touchUserPresence((int)$userId, $bestStatus);
                    $this->lastDbActivityUpdates[$userId] = time();
                }
            }
            OnlineActivityService::cleanupStaleStatusesQuiet(180);
        } catch (\Throwable $e) {
            Logger::error("Presence heartbeat sync error: " . $e->getMessage());
        }
    }

    private function broadcastUserStatus($userId, $status): void
    {
        if (!$userId) return;
        if ($status !== 'offline' && $this->isUserExcluded((int)$userId)) {
            return;
        }
        $this->updateDbUserActivityThrottled($userId, $status);

        $statusMsg = json_encode([
            'type'          => 'crm_user_status',
            'user_id'       => $userId,
            'online_status' => $status,
            'timestamp'     => time(),
        ]);

        foreach ($this->crmSubscribers as $resourceId => $filter) {
            if ($filter === 'all' || (string)$filter === (string)$userId) {
                foreach ($this->clients as $adminConn) {
                    if ($adminConn->resourceId === $resourceId) {
                        $adminConn->send($statusMsg);
                        break;
                    }
                }
            }
        }
    }

    private function handleUserStatus(ConnectionInterface $conn, $data): void
    {
        if (!$conn->userId || $this->isAdminConnection($conn)) {
            return;
        }
        $status = isset($data['status']) && in_array($data['status'], ['online', 'away', 'offline'], true) ? $data['status'] : 'online';
        $uid = (int)$conn->userId;

        if ($status === 'offline') {
            // Multi-tab safe: do not mark offline while another tab is still connected
            $activeConns = $this->authenticatedClients[$uid] ?? [];
            if (count($activeConns) > 1) {
                return;
            }
        } else {
            $conn->presenceStatus = $status;
            // If any other tab of this user is actively 'online', keep overall status 'online'
            if ($status === 'away') {
                foreach ($this->authenticatedClients[$uid] ?? [] as $other) {
                    if ($other !== $conn && ($other->presenceStatus ?? '') === 'online') {
                        return;
                    }
                }
            }
        }

        $this->broadcastUserStatus($uid, $status);
    }

    private function handleUserActivity(ConnectionInterface $conn, $data): void
    {
        if (!$conn->userId || $this->isAdminConnection($conn)) {
            return;
        }
        if ($this->isUserExcluded((int)$conn->userId)) {
            return;
        }

        $conn->latestPage = $data['page'] ?? 'Unknown Page';
        $conn->latestAction = $data['action'] ?? 'Unknown Action';
        $conn->latestDetails = $data['details'] ?? [];

        $activityMsg = json_encode([
            'type'      => 'crm_activity_update',
            'user_id'   => $conn->userId,
            'email'     => $conn->userEmail ?? 'Unknown User',
            'page'      => $conn->latestPage,
            'action'    => $conn->latestAction,
            'details'   => $conn->latestDetails,
            'timestamp' => time(),
        ]);

        $this->broadcastUserStatus($conn->userId, 'online');
        $this->sendToSubscribedAdmins((int)$conn->userId, $activityMsg);

        // Persist page views & friction signals into crm_page_visits
        if (in_array($conn->latestAction, ['page_view', 'friction_signal'], true)) {
            try {
                $details = is_array($conn->latestDetails) ? $conn->latestDetails : [];
                CrmTrackingService::recordEvents([[
                    'event_type'    => $conn->latestAction === 'friction_signal' ? 'friction' : 'page_view',
                    'page_slug'     => (string)($details['slug'] ?? ''),
                    'page_title'    => (string)$conn->latestPage,
                    'page_category' => (string)($details['category'] ?? ''),
                    'url_path'      => (string)($details['url'] ?? ''),
                    'metadata'      => $details,
                    'timestamp'     => time(),
                ]], (int)$conn->userId, null);
            } catch (\Throwable $te) {
                error_log("WebSocket CrmTrackingService error: " . $te->getMessage());
            }
        }
    }

    private function isAdminConnection(ConnectionInterface $conn): bool
    {
        return !empty($conn->userId) && in_array($conn->userRole ?? '', ['admin', 'superadmin'], true);
    }

    private function checkChatRateLimit(ConnectionInterface $conn, int $maxPerWindow = 10, int $windowSec = 5): bool
    {
        $rid = $conn->resourceId;
        $now = microtime(true);
        if (!isset($this->chatRateLimits[$rid])) {
            $this->chatRateLimits[$rid] = [];
        }
        $this->chatRateLimits[$rid] = array_values(array_filter(
            $this->chatRateLimits[$rid],
            function ($ts) use ($now, $windowSec) {
                return ($now - $ts) < $windowSec;
            }
        ));
        if (count($this->chatRateLimits[$rid]) >= $maxPerWindow) {
            return false;
        }
        $this->chatRateLimits[$rid][] = $now;
        return true;
    }

    private function sendToAllAdmins(string $jsonPayload): void
    {
        foreach ($this->clients as $client) {
            if ($this->isAdminConnection($client)) {
                $client->send($jsonPayload);
            }
        }
    }

    private function sendToSubscribedAdmins(int $userId, string $jsonPayload): void
    {
        foreach ($this->crmSubscribers as $resourceId => $filter) {
            if ($filter === 'all' || (int)$filter === $userId) {
                foreach ($this->clients as $client) {
                    if ($client->resourceId === $resourceId) {
                        $client->send($jsonPayload);
                        break;
                    }
                }
            }
        }
    }

    private function sendToUserConnections(int $userId, string $jsonPayload): void
    {
        if (isset($this->authenticatedClients[$userId])) {
            foreach ($this->authenticatedClients[$userId] as $userConn) {
                $userConn->send($jsonPayload);
            }
        }
    }

    private function handleUserChatMessage(ConnectionInterface $conn, $data): void
    {
        if (!$conn->userId) {
            $conn->send(json_encode(['error' => 'Not authenticated']));
            return;
        }
        if (!$this->checkChatRateLimit($conn)) {
            $conn->send(json_encode(['type' => 'error', 'message' => 'You are sending messages too quickly. Please wait a moment.']));
            return;
        }

        $personaId = isset($data['personaId']) ? (int)$data['personaId'] : 0;
        $sessionId = isset($data['sessionId']) ? (int)$data['sessionId'] : 0;
        $message = isset($data['message']) ? trim((string)$data['message']) : '';
        $clientTempId = isset($data['clientTempId']) ? substr((string)$data['clientTempId'], 0, 64) : null;

        if ($message === '' || mb_strlen($message) > 4000) {
            $conn->send(json_encode(['error' => 'Message must be between 1 and 4000 characters']));
            return;
        }

        try {
            Database::ensureConnection();
            $session = $sessionId > 0 ? ChatService::getSessionById($sessionId) : null;
            if (!$session || (int)$session['user_id'] !== (int)$conn->userId || !empty($session['admin_ended']) || !empty($session['user_closed'])) {
                $session = ChatService::getOrCreateUserSession((int)$conn->userId);
            }
            $sessionId = (int)$session['id'];
            $handlerType = (string)($session['handler_type'] ?? 'bot');

            if ($handlerType === 'bot') {
                $result = ChatService::processUserMessageWithAndy((int)$conn->userId, $message, [
                    'session_id'     => $sessionId,
                    'client_temp_id' => $clientTempId,
                ]);
                $userMsg = $result['user_message'] ?? null;
                if ($userMsg) {
                    $this->sendToUserConnections((int)$conn->userId, json_encode(array_merge($userMsg, [
                        'type'      => 'user_chat_ack',
                        'personaId' => (int)($userMsg['persona_id'] ?? 0),
                    ])));
                    $this->sendToAllAdmins(json_encode(array_merge($userMsg, [
                        'type' => 'crm_chat_update',
                    ])));
                }
                $botMsg = $result['bot_message'] ?? null;
                if ($botMsg) {
                    $this->sendToUserConnections((int)$conn->userId, json_encode(array_merge($botMsg, [
                        'type' => 'user_chat_update',
                    ])));
                    $this->sendToAllAdmins(json_encode(array_merge($botMsg, [
                        'type' => 'crm_chat_update',
                    ])));
                }
                return;
            }

            $personaId = (int)$session['persona_id'] > 0
                ? (int)$session['persona_id']
                : ($personaId > 0 ? ChatService::resolveActivePersonaId((int)$conn->userId, $personaId) : 0);

            $persona = $personaId > 0
                ? (ChatService::getPersonaById($personaId) ?? ['id' => $personaId, 'name' => 'Support Agent', 'role' => 'Customer Representative', 'avatar' => null])
                : ['id' => 0, 'name' => 'Andy', 'role' => 'AI Support Assistant', 'avatar' => 'static/images/suzi-avatar-nc.svg'];

            $saved = ChatService::sendMessage((int)$conn->userId, $personaId, 'user', $message, $sessionId, null);
            $msgId = (int)$saved['id'];
            $timestamp = $saved['created_at'];
            $isoTimestamp = $saved['created_at_iso'];

            $marked = ChatService::markMessagesRead((int)$conn->userId, $personaId, 'user', $sessionId);
            if ($marked > 0) {
                $this->sendToSubscribedAdmins((int)$conn->userId, json_encode([
                    'type'       => 'crm_chat_read',
                    'session_id' => $sessionId,
                    'user_id'    => (int)$conn->userId,
                    'persona_id' => $personaId,
                    'reader'     => 'user',
                    'read_at'    => $isoTimestamp,
                ]));
            }

            $this->sendToUserConnections((int)$conn->userId, json_encode([
                'type'           => 'user_chat_ack',
                'id'             => $msgId,
                'session_id'     => $sessionId,
                'personaId'      => $personaId,
                'persona_id'     => $personaId,
                'clientTempId'   => $clientTempId,
                'message'        => $message,
                'created_at'     => $timestamp,
                'created_at_iso' => $isoTimestamp,
                'persona_name'   => $persona['name'],
                'persona_role'   => $persona['role'],
                'persona_avatar' => $persona['avatar'] ?? null,
            ]));

            $this->sendToAllAdmins(json_encode([
                'type'           => 'crm_chat_update',
                'id'             => $msgId,
                'session_id'     => $sessionId,
                'user_id'        => (int)$conn->userId,
                'user_email'     => $conn->userEmail ?? null,
                'persona_id'     => $personaId,
                'persona_name'   => $persona['name'],
                'persona_role'   => $persona['role'],
                'persona_avatar' => $persona['avatar'] ?? null,
                'sender'         => 'user',
                'message'        => $message,
                'created_at'     => $timestamp,
                'created_at_iso' => $isoTimestamp,
            ]));
        } catch (\Throwable $e) {
            Logger::error("Failed to process user chat message: " . $e->getMessage());
        }
    }

    private function handleAdminChatMessage(ConnectionInterface $conn, $data): void
    {
        if (!$this->isAdminConnection($conn)) {
            $conn->send(json_encode(['type' => 'error', 'message' => 'Admin authorization required']));
            return;
        }
        if (!$this->checkChatRateLimit($conn, 20, 5)) {
            $conn->send(json_encode(['type' => 'error', 'message' => 'Sending messages too quickly']));
            return;
        }

        $userId = isset($data['userId']) ? (int)$data['userId'] : 0;
        $sessionId = isset($data['sessionId']) ? (int)$data['sessionId'] : 0;
        $personaId = isset($data['personaId']) ? (int)$data['personaId'] : 0;
        $message = isset($data['message']) ? trim((string)$data['message']) : '';
        $metadata = isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : null;
        $clientTempId = isset($data['clientTempId']) ? substr((string)$data['clientTempId'], 0, 64) : null;

        if (($userId <= 0 && $sessionId <= 0) || $personaId <= 0 || ($message === '' && empty($metadata['attachment'])) || mb_strlen($message) > 4000) {
            $conn->send(json_encode(['error' => 'Invalid parameters for admin chat message']));
            return;
        }

        try {
            Database::ensureConnection();
            $join = ChatService::adminJoinSession($sessionId, $userId, $personaId, (int)$conn->userId, 'web', false);
            $session = $join['session'];
            $resolvedSessionId = (int)$session['id'];
            $resolvedUserId = !empty($session['user_id']) ? (int)$session['user_id'] : $userId;
            $personaId = (int)$join['persona_id'];
            $persona = ChatService::getPersonaById($personaId) ?? [
                'id'     => $personaId,
                'name'   => 'Support Agent',
                'role'   => 'Customer Representative',
                'avatar' => null,
            ];

            if (!empty($join['join_message'])) {
                $this->sendToSubscribedAdmins($resolvedUserId, json_encode(array_merge($join['join_message'], [
                    'type'         => 'crm_chat_update',
                    'handler_type' => 'human',
                    'user_closed'  => 0,
                ])));
            }

            $saved = ChatService::sendMessage($resolvedUserId, $personaId, 'admin', $message, $resolvedSessionId, $metadata);
            $msgId = (int)$saved['id'];
            $timestamp = $saved['created_at'];
            $isoTimestamp = $saved['created_at_iso'];

            if ($resolvedUserId > 0) {
                $fullHistory = ChatService::getSessionMessages($resolvedSessionId, 120);
                $this->sendToUserConnections($resolvedUserId, json_encode([
                    'type'              => 'user_chat_update',
                    'id'                => $msgId,
                    'session_id'        => $resolvedSessionId,
                    'priority_takeover' => true,
                    'previous_handler'  => $join['previous_handler'],
                    'was_user_closed'   => $join['was_user_closed'],
                    'persona_id'        => $personaId,
                    'sender'            => 'admin',
                    'message'           => $saved['message'],
                    'metadata'          => $saved['metadata'],
                    'created_at'        => $timestamp,
                    'created_at_iso'    => $isoTimestamp,
                    'persona_name'      => $persona['name'],
                    'persona_role'      => $persona['role'],
                    'persona_avatar'    => $persona['avatar'] ?? null,
                    'history'           => $fullHistory,
                ]));
            }

            $this->sendToSubscribedAdmins($resolvedUserId, json_encode([
                'type'           => 'crm_chat_update',
                'id'             => $msgId,
                'session_id'     => $resolvedSessionId,
                'user_id'        => $resolvedUserId,
                'persona_id'     => $personaId,
                'sender'         => 'admin',
                'message'        => $saved['message'],
                'metadata'       => $saved['metadata'],
                'handler_type'   => 'human',
                'user_closed'    => 0,
                'clientTempId'   => $clientTempId,
                'created_at'     => $timestamp,
                'created_at_iso' => $isoTimestamp,
                'persona_name'   => $persona['name'],
                'persona_role'   => $persona['role'],
                'persona_avatar' => $persona['avatar'] ?? null,
            ]));
        } catch (\Throwable $e) {
            Logger::error("Failed to process admin chat message: " . $e->getMessage());
        }
    }

    private function handleEndChatSession(ConnectionInterface $conn, $data): void
    {
        if (!$this->isAdminConnection($conn)) {
            $conn->send(json_encode(['type' => 'error', 'message' => 'Admin authorization required']));
            return;
        }

        $userId = isset($data['userId']) ? (int)$data['userId'] : 0;
        $sessionId = isset($data['sessionId']) ? (int)$data['sessionId'] : 0;
        $personaId = isset($data['personaId']) ? (int)$data['personaId'] : 0;
        if ($userId <= 0 && $sessionId <= 0) return;

        try {
            Database::ensureConnection();
            $ended = ChatService::adminEndSession($sessionId, $userId, $personaId);
            $resolvedSessionId = (int)$ended['session_id'];
            $resolvedUserId = (int)$ended['user_id'];
            $resolvedPersonaId = (int)$ended['persona_id'];
            $personaName = $ended['persona_name'];
            $endIso = date('c');

            if ($resolvedUserId > 0) {
                $this->sendToUserConnections($resolvedUserId, json_encode([
                    'type'             => 'user_chat_ended',
                    'session_id'       => $resolvedSessionId,
                    'persona_id'       => $resolvedPersonaId,
                    'persona_name'     => $personaName,
                    'reset_to_initial' => true,
                    'timestamp'        => date('Y-m-d H:i:s'),
                    'timestamp_iso'    => $endIso,
                ]));
            }

            $this->sendToSubscribedAdmins($resolvedUserId, json_encode([
                'type'          => 'crm_chat_ended',
                'session_id'    => $resolvedSessionId,
                'user_id'       => $resolvedUserId,
                'persona_id'    => $resolvedPersonaId,
                'timestamp'     => date('Y-m-d H:i:s'),
                'timestamp_iso' => $endIso,
            ]));
        } catch (\Throwable $e) {
            Logger::error("Failed to end chat session: " . $e->getMessage());
        }
    }

    private function handleChatTyping(ConnectionInterface $conn, $data): void
    {
        if (!$conn->userId) return;
        $personaId = isset($data['personaId']) ? (int)$data['personaId'] : 0;
        $isTyping = !empty($data['isTyping']);

        if ($this->isAdminConnection($conn)) {
            $userId = isset($data['userId']) ? (int)$data['userId'] : 0;
            if ($userId <= 0 || $personaId <= 0) return;
            $persona = ChatService::getPersonaById($personaId);
            $this->sendToUserConnections($userId, json_encode([
                'type'           => 'user_chat_typing',
                'persona_id'     => $personaId,
                'persona_name'   => $persona['name'] ?? 'Support Agent',
                'persona_role'   => $persona['role'] ?? 'Customer Representative',
                'persona_avatar' => $persona['avatar'] ?? null,
                'is_typing'      => $isTyping,
            ]));
        } else {
            $this->sendToSubscribedAdmins((int)$conn->userId, json_encode([
                'type'       => 'crm_chat_typing',
                'user_id'    => (int)$conn->userId,
                'persona_id' => $personaId,
                'is_typing'  => $isTyping,
            ]));
        }
    }

    private function handleChatMarkRead(ConnectionInterface $conn, $data): void
    {
        if (!$conn->userId) return;
        $personaId = isset($data['personaId']) ? (int)$data['personaId'] : 0;
        $nowIso = date('c');

        try {
            if ($this->isAdminConnection($conn)) {
                $userId = isset($data['userId']) ? (int)$data['userId'] : 0;
                if ($userId <= 0) return;
                if (ChatService::markMessagesRead($userId, $personaId, 'admin') > 0) {
                    $this->sendToUserConnections($userId, json_encode(['type' => 'user_chat_read', 'persona_id' => $personaId, 'reader' => 'admin', 'read_at' => $nowIso]));
                    $this->sendToSubscribedAdmins($userId, json_encode(['type' => 'crm_chat_read', 'user_id' => $userId, 'persona_id' => $personaId, 'reader' => 'admin', 'read_at' => $nowIso]));
                }
            } else {
                $userId = (int)$conn->userId;
                if (ChatService::markMessagesRead($userId, $personaId, 'user') > 0) {
                    $this->sendToUserConnections($userId, json_encode(['type' => 'user_chat_read', 'persona_id' => $personaId, 'reader' => 'user', 'read_at' => $nowIso]));
                    $this->sendToSubscribedAdmins($userId, json_encode(['type' => 'crm_chat_read', 'user_id' => $userId, 'persona_id' => $personaId, 'reader' => 'user', 'read_at' => $nowIso]));
                }
            }
        } catch (\Throwable $e) {
            Logger::error("handleChatMarkRead error: " . $e->getMessage());
        }
    }

    private function handleCallSignal(ConnectionInterface $conn, $data): void
    {
        if (!$conn->userId || empty($data['type'])) return;

        if ($this->isAdminConnection($conn)) {
            $userId = isset($data['userId']) ? (int)$data['userId'] : 0;
            if ($userId <= 0) return;
            $this->sendToUserConnections($userId, json_encode($data));
        } else {
            $userId = (int)$conn->userId;
            $data['userId'] = $userId;
            $this->sendToSubscribedAdmins($userId, json_encode($data));
        }
    }

    public function checkQueuedNotifications(): void
    {
        try {
            $queuedNotifications = WebSocketNotificationQueue::getAndClearQueue();
            if (empty($queuedNotifications)) return;

            foreach ($queuedNotifications as $notification) {
                $nType = (string)($notification['type'] ?? '');
                if ($nType === 'trade_suggestion') {
                    $this->notifyTradeSuggestion($notification);
                } elseif ($nType === 'crm_ai_commentary') {
                    $this->notifyCrmAiCommentary($notification);
                } elseif ($nType === 'crm_chat_message') {
                    $this->notifyQueuedChatMessage($notification);
                } elseif ($nType === 'crm_escalation_alert') {
                    $this->notifyCrmEscalationAlert($notification);
                } elseif ($nType === 'crm_support_mail_alert') {
                    $this->notifyCrmSupportMailAlert($notification);
                } elseif ($nType === 'crm_chat_ended') {
                    $this->notifyQueuedChatEnded($notification);
                } elseif ($nType === 'in_app_notification') {
                    $this->notifyInAppNotification($notification);
                } elseif ($this->optionsHandler && strpos($nType, 'options_') === 0) {
                    $this->optionsHandler->handleQueuedNotification($notification);
                } elseif ($this->cfdsHandler && strpos($nType, 'cfds_') === 0) {
                    $this->cfdsHandler->handleQueuedNotification($notification);
                }
            }
        } catch (\Throwable $e) {
            error_log("WebSocket::checkQueuedNotifications error: " . $e->getMessage());
        }
    }

    private function notifyTradeSuggestion($suggestionNotification): void
    {
        $suggestion = $suggestionNotification['suggestion'] ?? null;
        $targetType = $suggestionNotification['target_type'] ?? '';
        $targetValue = $suggestionNotification['target_value'] ?? '';
        $jsonData = json_encode(['type' => 'trade_suggestion', 'suggestion' => $suggestion, 'timestamp' => time()]);

        if ($targetType === 'all') {
            foreach ($this->authenticatedClients as $connections) {
                foreach ($connections as $conn) {
                    if (($conn->userRole ?? '') === 'user') $conn->send($jsonData);
                }
            }
        } elseif ($targetType === 'user' && !empty($targetValue)) {
            $userId = (int)$targetValue;
            foreach ($this->authenticatedClients[$userId] ?? [] as $conn) {
                if (($conn->userRole ?? '') === 'user') $conn->send($jsonData);
            }
        }
    }

    private function notifyCrmAiCommentary($notification): void
    {
        $userId = (int)$notification['user_id'];
        $this->sendToSubscribedAdmins($userId, json_encode([
            'type'          => 'crm_ai_commentary',
            'user_id'       => $userId,
            'persona_id'    => $notification['persona_id'],
            'commentary'    => $notification['commentary'],
            'smart_replies' => $notification['smart_replies'] ?? [],
        ]));
    }

    private function notifyQueuedChatMessage($notification): void
    {
        $payload = $notification['payload'] ?? null;
        if (!is_array($payload)) return;
        $userId = (int)($payload['user_id'] ?? 0);
        $sender = $payload['sender'] ?? 'user';

        if ($userId > 0) {
            if ($sender === 'admin' || $sender === 'bot' || $sender === 'system') {
                $this->sendToUserConnections($userId, json_encode(array_merge($payload, ['type' => 'user_chat_update'])));
            } else {
                $this->sendToUserConnections($userId, json_encode(array_merge($payload, [
                    'type'      => 'user_chat_ack',
                    'personaId' => (int)($payload['persona_id'] ?? 0),
                ])));
            }
        }
        $this->sendToAllAdmins(json_encode(array_merge($payload, ['type' => 'crm_chat_update'])));
    }

    private function notifyCrmEscalationAlert($notification): void
    {
        $esc = $notification['escalation'] ?? null;
        if (!is_array($esc)) return;
        $this->sendToAllAdmins(json_encode(['type' => 'crm_escalation_alert', 'escalation' => $esc]));
    }

    private function notifyCrmSupportMailAlert($notification): void
    {
        $mail = $notification['mail'] ?? null;
        if (!is_array($mail)) return;
        $this->sendToAllAdmins(json_encode(['type' => 'crm_support_mail_alert', 'mail' => $mail]));
    }

    private function notifyQueuedChatEnded($notification): void
    {
        $ended = $notification['ended'] ?? null;
        if (!is_array($ended)) return;
        $resolvedSessionId = (int)($ended['session_id'] ?? 0);
        $resolvedUserId = (int)($ended['user_id'] ?? 0);
        $resolvedPersonaId = (int)($ended['persona_id'] ?? 0);
        $personaName = (string)($ended['persona_name'] ?? 'Support Agent');
        $endIso = date('c');

        if ($resolvedUserId > 0) {
            $this->sendToUserConnections($resolvedUserId, json_encode([
                'type'             => 'user_chat_ended',
                'session_id'       => $resolvedSessionId,
                'persona_id'       => $resolvedPersonaId,
                'persona_name'     => $personaName,
                'reset_to_initial' => true,
                'timestamp'        => date('Y-m-d H:i:s'),
                'timestamp_iso'    => $endIso,
            ]));
        }

        $this->sendToAllAdmins(json_encode([
            'type'          => 'crm_chat_ended',
            'session_id'    => $resolvedSessionId,
            'user_id'       => $resolvedUserId,
            'persona_id'    => $resolvedPersonaId,
            'timestamp'     => date('Y-m-d H:i:s'),
            'timestamp_iso' => $endIso,
        ]));
    }

    private function notifyInAppNotification($queued): void
    {
        $userId = (int)($queued['user_id'] ?? 0);
        if ($userId <= 0 || empty($this->authenticatedClients[$userId])) return;

        $payload = json_encode([
            'type'         => 'in_app_notification',
            'notification' => $queued['notification'] ?? null,
            'unread_count' => $queued['unread_count'] ?? null,
            'timestamp'    => $queued['timestamp'] ?? time(),
        ]);
        $this->sendToUserConnections($userId, $payload);
    }
}

class BinanceWebSocketClient
{
    private $cfdsHandler;
    private $symbols;
    private $loop;
    private $wsConnection;
    private $retryCount = 0;
    private $maxRetries = 15;
    private $reconnectTimer = null;

    public function __construct(CfdsWsHandler $cfdsHandler, array $symbols, $loop)
    {
        $this->cfdsHandler = $cfdsHandler;
        $this->symbols = array_values(array_unique(array_filter(array_map('strtolower', $symbols))));
        $this->loop = $loop;
    }

    public function connect(): void
    {
        if (empty($this->symbols)) return;

        Logger::info("Connecting to Binance Ticker WebSocket...");
        $streams = array_map(static function ($sym) {
            return $sym . '@ticker';
        }, $this->symbols);
        $wsUrl = "wss://stream.binance.com:443/stream?streams=" . implode('/', $streams);

        $dnsResolverFactory = new \React\Dns\Resolver\Factory();
        $dns = $dnsResolverFactory->createCached('8.8.8.8', $this->loop);
        $connector = new WsConnector($this->loop, new Connector($this->loop, ['dns' => $dns]));

        $connector($wsUrl)->then(
            function ($conn) {
                Logger::info("Connected to Binance Ticker WebSocket!");
                $this->wsConnection = $conn;
                $this->retryCount = 0;

                $conn->on('message', function ($msg) {
                    $this->handleBinanceMessage($msg);
                });

                $conn->on('close', function ($code = null, $reason = null) {
                    Logger::info("Binance WebSocket closed (Code: {$code}, Reason: {$reason})");
                    $this->wsConnection = null;
                    $this->scheduleReconnect();
                });

                $conn->on('error', function ($e) {
                    Logger::info("Binance WebSocket error: {$e->getMessage()}");
                });
            },
            function ($e) {
                Logger::info("Could not connect to Binance: {$e->getMessage()}");
                $this->scheduleReconnect();
            }
        );
    }

    private function scheduleReconnect(): void
    {
        if ($this->retryCount >= $this->maxRetries) {
            Logger::info("[ERROR] Max retry attempts ({$this->maxRetries}) reached for Binance.");
            return;
        }
        $this->retryCount++;
        $delay = min(5 * pow(2, $this->retryCount - 1), 60);
        if ($this->reconnectTimer) {
            $this->loop->cancelTimer($this->reconnectTimer);
        }
        $this->reconnectTimer = $this->loop->addTimer($delay, function () {
            $this->connect();
        });
    }

    private function handleBinanceMessage($msg): void
    {
        try {
            $data = json_decode($msg, true);
            if (!empty($data['data']['s']) && isset($data['data']['c'])) {
                $symbol = strtolower((string)$data['data']['s']);
                $price = (float)$data['data']['c'];
                $tsMs = isset($data['data']['E']) ? (int)$data['data']['E'] : (int)round(microtime(true) * 1000);
                if ($price > 0) {
                    $this->cfdsHandler->handleBinanceTick($symbol, $price, $tsMs);
                }
            }
        } catch (\Throwable $e) {
            error_log("Error processing Binance message: " . $e->getMessage());
        }
    }
}

if (php_sapi_name() === 'cli') {
    $port = 8080;
    Logger::info("Starting Trading WebSocket Server v2 on port {$port}...");

    $pidFile = __DIR__ . '/server.pid';
    file_put_contents($pidFile, json_encode(['pid' => getmypid(), 'started_at' => time()]));

    $loop = LoopFactory::create();
    $tradingServer = new TradingWebSocketServer();
    $tradingServer->attachEngineTimers($loop);

    $webSock = new React\Socket\Server("0.0.0.0:{$port}", $loop);
    $webServer = new IoServer(
        new HttpServer(new WsServer($tradingServer)),
        $webSock,
        $loop
    );

    // Binance WebSocket for CFD Cryptocurrencies (24/7)
    $binanceSymbols = $tradingServer->getCfdsHandler()->getBinanceProviderSymbols();
    if (!empty($binanceSymbols)) {
        $binanceClient = new BinanceWebSocketClient($tradingServer->getCfdsHandler(), $binanceSymbols, $loop);
        $binanceClient->connect();
    }

    // Finnhub WebSocket shared across Options & CFDs (Forex, Metals, Indices)
    $optionsFinnhub = $tradingServer->getOptionsHandler()->getFinnhubProviderSymbols();
    $cfdsFinnhub = $tradingServer->getCfdsHandler()->getFinnhubProviderSymbols();
    $allFinnhubSymbols = array_values(array_unique(array_merge($optionsFinnhub, $cfdsFinnhub)));
    if (!empty($allFinnhubSymbols)) {
        $keys = require __DIR__ . '/../config/keys.php';
        $finnhubApiKey = $keys['finnhub']['api_key'] ?? '';

        $finnhubClient = new FinnhubWebSocketClient($tradingServer, [], $loop, $finnhubApiKey);
        $finnhubClient->setExtraProviderSymbols($allFinnhubSymbols);
        $finnhubClient->setOptionsTickCallback(function (string $finnhubSymbol, float $price, int $tsMs) use ($tradingServer) {
            $tradingServer->getOptionsHandler()->handleFinnhubTick($finnhubSymbol, $price, $tsMs);
        });
        $finnhubClient->setCfdsTickCallback(function (string $finnhubSymbol, float $price, int $tsMs) use ($tradingServer) {
            $tradingServer->getCfdsHandler()->handleFinnhubTick($finnhubSymbol, $price, $tsMs);
        });
        $finnhubClient->connect();
    }

    $stopFile = __DIR__ . '/server.stop';
    if (file_exists($stopFile)) {
        @unlink($stopFile);
    }

    $loop->addPeriodicTimer(0.5, function () use ($tradingServer, $stopFile, $loop, $pidFile) {
        if (file_exists($stopFile)) {
            Logger::info("Stop signal received. Shutting down gracefully...");
            @unlink($stopFile);
            if (file_exists($pidFile)) {
                @unlink($pidFile);
            }
            $loop->stop();
            exit(0);
        }
        $tradingServer->checkQueuedNotifications();
    });

    // Clean old 1m Options and CFDs candles once per day
    $loop->addPeriodicTimer(86400, function () use ($tradingServer) {
        $tradingServer->getOptionsHandler()->cleanOldCandles(14);
        $tradingServer->getCfdsHandler()->cleanOldCandles(14);
    });

    // Background support mail sync + presence heartbeat sweep every 60s
    $loop->addPeriodicTimer(60, function () use ($tradingServer) {
        try {
            $tradingServer->syncPresenceHeartbeats();
        } catch (\Throwable $e) {
            error_log("WebSocket presence sync error: " . $e->getMessage());
        }
        try {
            SupportMailService::syncMailboxIfDue(55);
        } catch (\Throwable $e) {
            error_log("WebSocket support mail sync error: " . $e->getMessage());
        }
    });

    register_shutdown_function(function () use ($pidFile) {
        if (file_exists($pidFile)) {
            @unlink($pidFile);
        }
    });

    Logger::info("Server v2 running on port {$port}");
    $loop->run();
}
