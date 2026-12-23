<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/PermissionService.php';
require_once __DIR__ . '/DeepSeekService.php';
require_once __DIR__ . '/AdminCopilotSchema.php';
require_once __DIR__ . '/AdminCopilotReadTools.php';
require_once __DIR__ . '/AdminCopilotActionTools.php';

class AdminCopilotService
{
    private static bool $tablesEnsured = false;

    public static function ensureTables($conn = null): void
    {
        if (self::$tablesEnsured) {
            return;
        }
        $conn = $conn ?: Database::ensureConnection();

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_copilot_conversations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                admin_id INT UNSIGNED NOT NULL,
                title VARCHAR(220) NOT NULL DEFAULT 'New Conversation',
                last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cc_conv_admin_updated (admin_id, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_copilot_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                conversation_id BIGINT UNSIGNED NOT NULL,
                role ENUM('user','assistant','system') NOT NULL,
                content LONGTEXT NOT NULL,
                tool_traces_json LONGTEXT NULL DEFAULT NULL,
                mentioned_users_json LONGTEXT NULL DEFAULT NULL,
                data_tables_json LONGTEXT NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cc_msg_conv_id (conversation_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_copilot_actions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                conversation_id BIGINT UNSIGNED NOT NULL,
                message_id BIGINT UNSIGNED NULL DEFAULT NULL,
                admin_id INT UNSIGNED NOT NULL,
                tool_name VARCHAR(100) NOT NULL,
                category VARCHAR(50) NOT NULL DEFAULT 'general',
                risk_level ENUM('low','medium','high','destructive') NOT NULL DEFAULT 'medium',
                title VARCHAR(255) NOT NULL,
                summary TEXT NOT NULL,
                required_permission VARCHAR(80) NOT NULL DEFAULT '',
                arguments_json LONGTEXT NOT NULL,
                before_json LONGTEXT NULL DEFAULT NULL,
                changes_json LONGTEXT NULL DEFAULT NULL,
                editable_fields_json LONGTEXT NULL DEFAULT NULL,
                status ENUM('pending','executed','failed','cancelled','expired') NOT NULL DEFAULT 'pending',
                result_json LONGTEXT NULL DEFAULT NULL,
                error_message TEXT NULL DEFAULT NULL,
                expires_at DATETIME NOT NULL,
                executed_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cc_act_conv_id (conversation_id, id),
                KEY idx_cc_act_admin_status (admin_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        self::$tablesEnsured = true;
    }

    /**
     * Build full RBAC permission map safely whether JWT permissions are a JSON string or array.
     */
    public static function buildFullPermissionFlags($authUser): array
    {
        $role = (string)($authUser->role ?? 'admin');
        $isSuper = ($role === 'superadmin');

        $rawPerms = $authUser->permissions ?? null;
        if (is_string($rawPerms)) {
            $decoded = json_decode($rawPerms, true);
            $permsArr = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawPerms)) {
            $permsArr = $rawPerms;
        } else {
            $permsArr = [];
        }

        $all = PermissionService::getAllPermissions();
        if (!in_array('create_users', $all, true)) {
            $all[] = 'create_users';
        }

        $flags = ['is_superadmin' => $isSuper];
        foreach ($all as $perm) {
            $flags[$perm] = $isSuper || in_array($perm, $permsArr, true);
        }
        return $flags;
    }

    public static function listConversations(int $adminId, int $limit = 15): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $limit = max(1, min(40, $limit));

        $stmt = $conn->prepare(
            "SELECT c.id, c.title, c.last_message_at, c.created_at,
                    (SELECT COUNT(*) FROM crm_copilot_messages m WHERE m.conversation_id = c.id AND m.role IN ('user','assistant')) AS message_count,
                    (SELECT COUNT(*) FROM crm_copilot_actions a WHERE a.conversation_id = c.id AND a.status = 'pending' AND a.expires_at > UTC_TIMESTAMP()) AS pending_actions_count
             FROM crm_copilot_conversations c
             WHERE c.admin_id = ?
             ORDER BY c.last_message_at DESC, c.id DESC
             LIMIT {$limit}"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $adminId);
        $stmt->execute();
        $res = $stmt->get_result();
        $list = [];
        while ($row = $res->fetch_assoc()) {
            $list[] = [
                'id'                    => (int)$row['id'],
                'title'                 => (string)$row['title'],
                'last_message_at'       => (string)$row['last_message_at'],
                'created_at'            => (string)$row['created_at'],
                'message_count'         => (int)($row['message_count'] ?? 0),
                'pending_actions_count' => (int)($row['pending_actions_count'] ?? 0),
            ];
        }
        $stmt->close();
        return $list;
    }

    public static function getConversation(int $conversationId, int $adminId, bool $isSuper): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $stmt = $conn->prepare("SELECT * FROM crm_copilot_conversations WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'error' => 'Database error.'];
        }
        $stmt->bind_param('i', $conversationId);
        $stmt->execute();
        $conv = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$conv) {
            return ['ok' => false, 'error' => 'Conversation not found.'];
        }
        if ((int)$conv['admin_id'] !== $adminId && !$isSuper) {
            return ['ok' => false, 'error' => 'Access denied.'];
        }

        // Auto-expire stale pending actions
        $conn->query("UPDATE crm_copilot_actions SET status = 'expired' WHERE conversation_id = {$conversationId} AND status = 'pending' AND expires_at <= UTC_TIMESTAMP()");

        $actionsByMsg = [];
        $unassigned = [];
        $aRes = $conn->query("SELECT * FROM crm_copilot_actions WHERE conversation_id = {$conversationId} ORDER BY id ASC");
        if ($aRes) {
            while ($ar = $aRes->fetch_assoc()) {
                $fmt = AdminCopilotActionTools::formatActionRow($ar);
                if ($fmt['message_id']) {
                    $actionsByMsg[$fmt['message_id']][] = $fmt;
                } else {
                    $unassigned[] = $fmt;
                }
            }
        }

        $messages = [];
        $mRes = $conn->query("SELECT * FROM crm_copilot_messages WHERE conversation_id = {$conversationId} ORDER BY id ASC");
        if ($mRes) {
            while ($mr = $mRes->fetch_assoc()) {
                $mid = (int)$mr['id'];
                if ($mr['role'] === 'system') {
                    continue;
                }
                $messages[] = [
                    'id'              => $mid,
                    'role'            => (string)$mr['role'],
                    'content'         => (string)$mr['content'],
                    'tool_traces'     => json_decode((string)($mr['tool_traces_json'] ?? '[]'), true) ?: [],
                    'mentioned_users' => json_decode((string)($mr['mentioned_users_json'] ?? '[]'), true) ?: [],
                    'data_tables'     => json_decode((string)($mr['data_tables_json'] ?? '[]'), true) ?: [],
                    'actions'         => $actionsByMsg[$mid] ?? [],
                    'created_at'      => (string)$mr['created_at'],
                ];
            }
        }

        return [
            'ok'           => true,
            'conversation' => [
                'id'              => (int)$conv['id'],
                'title'           => (string)$conv['title'],
                'last_message_at' => (string)$conv['last_message_at'],
            ],
            'messages'     => $messages,
            'unassigned'   => $unassigned,
        ];
    }

    private static function summarizeToolTrace(string $toolName, array $args, array $result): string
    {
        $status = !empty($result['ok']) ? 'ok' : 'error';
        $sub = isset($args['sub_action']) ? ':' . $args['sub_action'] : '';
        $sec = isset($args['section']) ? ':' . $args['section'] : '';
        $mod = isset($args['module']) ? ':' . $args['module'] : '';
        $ch  = isset($args['channel']) ? ':' . $args['channel'] : '';
        $label = $toolName . $sub . $sec . $mod . $ch;

        if ($toolName === 'run_readonly_analytics_query') {
            $purpose = trim((string)($args['purpose'] ?? 'SQL query'));
            $cnt = (int)($result['row_count'] ?? 0);
            return !empty($result['ok']) ? "Queried: {$purpose} ({$cnt} row" . ($cnt === 1 ? '' : 's') . ")" : "Query blocked: {$purpose}";
        }
        if (AdminCopilotSchema::isWriteTool($toolName)) {
            return !empty($result['ok']) ? "Proposed: " . ($result['title'] ?? $label) : "Denied/Error: {$label}";
        }
        return $status === 'ok' ? "Checked {$label}" : "Error in {$label}";
    }

    private static function truncateToolOutput(array $result): string
    {
        $clean = $result;
        unset($clean['_action_card']);
        $encoded = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return json_encode(['ok' => false, 'error' => 'Failed to encode tool output.']);
        }
        if (strlen($encoded) <= 18000) {
            return $encoded;
        }
        return substr($encoded, 0, 17900) . '…[truncated due to size; use narrower SQL LIMIT or filters]"}';
    }

    public static function chat(int $adminId, string $adminEmail, string $role, array $permFlags, string $message, ?int $conversationId = null): array
    {
        $message = trim($message);
        if ($message === '') {
            return ['ok' => false, 'error' => 'Please enter a question or command.'];
        }

        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $now = gmdate('Y-m-d H:i:s');

        // Create or validate conversation
        $convTitle = '';
        if ($conversationId !== null && $conversationId > 0) {
            $cStmt = $conn->prepare("SELECT id, admin_id, title FROM crm_copilot_conversations WHERE id = ? LIMIT 1");
            if ($cStmt) {
                $cStmt->bind_param('i', $conversationId);
                $cStmt->execute();
                $cRow = $cStmt->get_result()->fetch_assoc();
                $cStmt->close();
                if ($cRow && ((int)$cRow['admin_id'] === $adminId || !empty($permFlags['is_superadmin']))) {
                    $convTitle = (string)$cRow['title'];
                } else {
                    $conversationId = null;
                }
            } else {
                $conversationId = null;
            }
        }

        if ($conversationId === null || $conversationId <= 0) {
            $convTitle = mb_substr(preg_replace('/\s+/', ' ', $message), 0, 90);
            $iStmt = $conn->prepare("INSERT INTO crm_copilot_conversations (admin_id, title, last_message_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?)");
            if (!$iStmt) {
                return ['ok' => false, 'error' => 'Failed to create conversation.'];
            }
            $iStmt->bind_param('issss', $adminId, $convTitle, $now, $now, $now);
            $iStmt->execute();
            $conversationId = (int)$conn->insert_id;
            $iStmt->close();
        }

        // Save user message
        $uStmt = $conn->prepare("INSERT INTO crm_copilot_messages (conversation_id, role, content, created_at) VALUES (?, 'user', ?, ?)");
        if ($uStmt) {
            $uStmt->bind_param('iss', $conversationId, $message, $now);
            $uStmt->execute();
            $uStmt->close();
        }

        // Load recent conversation history (last 14 messages before current)
        $history = [];
        $hRes = $conn->query("SELECT role, content FROM crm_copilot_messages WHERE conversation_id = {$conversationId} ORDER BY id DESC LIMIT 15");
        if ($hRes) {
            $rows = [];
            while ($hr = $hRes->fetch_assoc()) {
                $rows[] = $hr;
            }
            $rows = array_reverse($rows);
            // Exclude last row (the user message we just inserted)
            if (!empty($rows)) {
                array_pop($rows);
            }
            foreach ($rows as $hr) {
                $history[] = ['role' => (string)$hr['role'], 'content' => (string)$hr['content']];
            }
        }

        $systemPrompt = AdminCopilotSchema::buildSystemPrompt(['email' => $adminEmail, 'role' => $role], $permFlags);
        $tools = AdminCopilotSchema::getToolDefinitions($permFlags);

        $aiMessages = array_merge(
            [['role' => 'system', 'content' => $systemPrompt]],
            $history,
            [['role' => 'user', 'content' => $message]]
        );

        $toolTraces = [];
        $pendingActions = [];
        $mentionedUsers = [];
        $dataTables = [];
        $finalReply = '';
        $maxRounds = 6;

        for ($round = 0; $round < $maxRounds; $round++) {
            $ai = DeepSeekService::chatWithTools($aiMessages, $tools, [
                'temperature' => 0.15,
                'max_tokens'  => 2500,
                'timeout'     => 45,
            ]);

            if (empty($ai['success'])) {
                return [
                    'ok'                 => false,
                    'error'              => $ai['error'] ?? 'DeepSeek AI request failed.',
                    'conversation_id'    => $conversationId,
                    'conversation_title' => $convTitle,
                ];
            }

            $toolCalls = $ai['tool_calls'] ?? [];
            if (empty($toolCalls)) {
                $finalReply = trim((string)($ai['content'] ?? ''));
                break;
            }

            // Append assistant message with tool_calls verbatim
            $aiMessages[] = [
                'role'       => 'assistant',
                'content'    => $ai['content'] ?? '',
                'tool_calls' => $toolCalls,
            ];

            foreach ($toolCalls as $tc) {
                $tcId = (string)($tc['id'] ?? ('call_' . uniqid()));
                $fnName = (string)($tc['function']['name'] ?? '');
                $rawArgs = $tc['function']['arguments'] ?? '{}';
                $decodedArgs = is_string($rawArgs) ? json_decode($rawArgs, true) : (is_array($rawArgs) ? $rawArgs : []);
                if (!is_array($decodedArgs)) {
                    $decodedArgs = [];
                }

                if (AdminCopilotSchema::isReadTool($fnName)) {
                    $toolResult = AdminCopilotReadTools::executeReadTool($fnName, $decodedArgs, $permFlags, $mentionedUsers, $dataTables);
                } elseif (AdminCopilotSchema::isWriteTool($fnName)) {
                    $toolResult = AdminCopilotActionTools::proposeWriteAction($fnName, $decodedArgs, $adminId, $permFlags, $conversationId);
                    if (!empty($toolResult['_action_card'])) {
                        $pendingActions[] = $toolResult['_action_card'];
                    }
                } else {
                    $toolResult = ['ok' => false, 'error' => "Unknown tool: {$fnName}"];
                }

                $toolTraces[] = self::summarizeToolTrace($fnName, $decodedArgs, $toolResult);

                $aiMessages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $tcId,
                    'content'      => self::truncateToolOutput($toolResult),
                ];
            }
        }

        // If loop hit max rounds without final assistant prose, synthesize one final summary
        if ($finalReply === '') {
            $aiMessages[] = [
                'role'    => 'user',
                'content' => 'Please provide a concise, clear summary of everything you found or queued for confirmation above.',
            ];
            $wrap = DeepSeekService::chatWithTools($aiMessages, [], [
                'temperature' => 0.2,
                'max_tokens'  => 1400,
                'timeout'     => 30,
            ]);
            if (!empty($wrap['success']) && trim((string)$wrap['content']) !== '') {
                $finalReply = trim((string)$wrap['content']);
            } elseif (!empty($pendingActions)) {
                $finalReply = "I have prepared **" . count($pendingActions) . " action(s)** below for your review. Please click **Confirm & Apply** to execute.";
            } else {
                $finalReply = "I checked the requested platform data. Please try narrowing your question if you'd like more details.";
            }
        }

        // Save assistant message
        $tracesJson = json_encode($toolTraces, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $usersJson = json_encode($mentionedUsers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tablesJson = json_encode($dataTables, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $doneAt = gmdate('Y-m-d H:i:s');
        $assistantMsgId = 0;

        $aStmt = $conn->prepare(
            "INSERT INTO crm_copilot_messages (conversation_id, role, content, tool_traces_json, mentioned_users_json, data_tables_json, created_at)
             VALUES (?, 'assistant', ?, ?, ?, ?, ?)"
        );
        if ($aStmt) {
            $aStmt->bind_param('isssss', $conversationId, $finalReply, $tracesJson, $usersJson, $tablesJson, $doneAt);
            $aStmt->execute();
            $assistantMsgId = (int)$conn->insert_id;
            $aStmt->close();
        }

        // Attach newly proposed pending actions to this assistant message
        if ($assistantMsgId > 0 && !empty($pendingActions)) {
            $ids = array_values(array_filter(array_map(fn($a) => (int)($a['id'] ?? 0), $pendingActions)));
            if (!empty($ids)) {
                $idList = implode(',', $ids);
                $conn->query("UPDATE crm_copilot_actions SET message_id = {$assistantMsgId} WHERE id IN ({$idList})");
                foreach ($pendingActions as &$pa) {
                    $pa['message_id'] = $assistantMsgId;
                }
                unset($pa);
            }
        }

        $conn->query("UPDATE crm_copilot_conversations SET last_message_at = '{$doneAt}', updated_at = '{$doneAt}' WHERE id = {$conversationId}");

        return [
            'ok'                 => true,
            'conversation_id'    => $conversationId,
            'conversation_title' => $convTitle,
            'message_id'         => $assistantMsgId,
            'reply'              => $finalReply,
            'tool_traces'        => $toolTraces,
            'pending_actions'    => $pendingActions,
            'mentioned_users'    => $mentionedUsers,
            'data_tables'        => $dataTables,
            'created_at'         => $doneAt,
        ];
    }
}
