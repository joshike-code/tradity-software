<?php
/**
 * trigger_ai.php
 * Background execution script for AI chat commentary.
 * Executed via background shell command to avoid blocking the main event loop.
 */

if (php_sapi_name() !== 'cli') {
    die("CLI access only");
}

if ($argc < 3) {
    die("Usage: php trigger_ai.php <userId> <personaId> [latestPage] [latestAction] [latestDetailsJson]");
}

$userId = (int)$argv[1];
$personaId = (int)$argv[2];

if ($userId <= 0 || $personaId <= 0) {
    die("Invalid arguments");
}

$latestPage = isset($argv[3]) ? $argv[3] : 'Dashboard Home';
$latestAction = isset($argv[4]) ? $argv[4] : 'None';
$latestDetailsJson = isset($argv[5]) ? $argv[5] : '{}';
$latestDetails = json_decode($latestDetailsJson, true) ?? [];

// Set up execution environment
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';
require_once __DIR__ . '/../services/DeepSeekService.php';

try {
    $dbConn = Database::getConnection();

    // 1. Fetch the last 10 chat messages for context
    $stmt = $dbConn->prepare("SELECT sender, message FROM chat_messages WHERE user_id = ? AND persona_id = ? AND is_ended = 0 ORDER BY created_at DESC LIMIT 10");
    $stmt->bind_param("ii", $userId, $personaId);
    $stmt->execute();
    $msgRes = $stmt->get_result();
    
    $chatHistory = [];
    while ($row = $msgRes->fetch_assoc()) {
        $chatHistory[] = [
            'sender' => $row['sender'],
            'message' => $row['message']
        ];
    }
    $chatHistory = array_reverse($chatHistory);

    // 2. Call DeepSeek service to generate co-pilot advice and smart replies
    $systemPrompt = "You are a professional CRM co-pilot for a trading brokerage. You analyze the active support chat history and the client's current platform activity (current page, actions) to output advice and smart replies for the admin (advisor). Always reply with valid JSON only — no markdown formatting, no text outside the JSON object.";
    
    $chatContextText = "";
    foreach ($chatHistory as $msg) {
        $chatContextText .= ($msg['sender'] === 'user' ? "Client: " : "Advisor: ") . $msg['message'] . "\n";
    }

    $detailsJson = json_encode($latestDetails);
    $userMessage = "Chat History:\n{$chatContextText}\nClient Current Page: {$latestPage}\nClient Latest Action: {$latestAction}\nAction Details: {$detailsJson}\n\nReturn a JSON object with keys 'commentary' (2-3 sentences max) and 'smart_replies' (array of 3 smart short replies for the advisor).";

    $result = DeepSeekService::chat($systemPrompt, $userMessage);

    if ($result['success']) {
        $content = trim($result['content']);
        $content = preg_replace('/^```json\s*/i', '', $content);
        $content = preg_replace('/\s*```$/', '', $content);
        $aiResponse = json_decode($content, true);

        if ($aiResponse && isset($aiResponse['commentary'])) {
            $commentary = $aiResponse['commentary'];
            $smartReplies = $aiResponse['smart_replies'] ?? [];

            // Add commentary update to the WebSocket Notification Queue
            WebSocketNotificationQueue::queueAiCommentary($userId, $personaId, $commentary, $smartReplies);
        }
    }
} catch (Exception $e) {
    error_log("Background AI Commentary Trigger Error: " . $e->getMessage());
}
?>
