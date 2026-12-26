<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/KycService.php';
require_once __DIR__ . '/PlatformService.php';
require_once __DIR__ . '/PlanService.php';
require_once __DIR__ . '/OptionsMarketService.php';
require_once __DIR__ . '/OptionsTradeService.php';
require_once __DIR__ . '/OptionsAutomationService.php';
require_once __DIR__ . '/CfdsMarketService.php';
require_once __DIR__ . '/CfdsTradeService.php';
require_once __DIR__ . '/CfdsAlterService.php';
require_once __DIR__ . '/UserService.php';
require_once __DIR__ . '/WalletService.php';
require_once __DIR__ . '/TradeAccountService.php';
require_once __DIR__ . '/CryptoPaymentService.php';
require_once __DIR__ . '/BankAccountsService.php';
require_once __DIR__ . '/UpiPaymentService.php';
require_once __DIR__ . '/PaymentService.php';
require_once __DIR__ . '/WithdrawService.php';
require_once __DIR__ . '/TradeService.php';
require_once __DIR__ . '/BotTradeService.php';
require_once __DIR__ . '/PairsService.php';
require_once __DIR__ . '/TradeAlterService.php';
require_once __DIR__ . '/PaymentWalletsService.php';
require_once __DIR__ . '/UsdPaymentMethodsService.php';
require_once __DIR__ . '/OfficeLocationService.php';
require_once __DIR__ . '/MailManagerService.php';
require_once __DIR__ . '/SupportMailService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/CrmProfileService.php';
require_once __DIR__ . '/CrmFeedService.php';
require_once __DIR__ . '/CrmAutomationService.php';
require_once __DIR__ . '/CrmSuggestionService.php';
require_once __DIR__ . '/CrmAiService.php';
require_once __DIR__ . '/ApiKeysService.php';
require_once __DIR__ . '/TelegramService.php';
require_once __DIR__ . '/PaymentoService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';
require_once __DIR__ . '/../controllers/ServerController.php';

class AdminCopilotActionTools
{
    private const ALLOWED_ENV_KEYS = [
        'FINNHUB_API_KEY', 'TWELVE_DATA_API_KEY', 'DEEPSEEK_API_KEY',
        'TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID', 'TELEGRAM_WEBHOOK_SECRET',
        'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET',
        'FACEBOOK_APP_ID', 'FACEBOOK_APP_SECRET',
        'APPLE_CLIENT_ID', 'APPLE_TEAM_ID', 'APPLE_KEY_ID', 'APPLE_PRIVATE_KEY',
        'PAYMENTO_API_KEY', 'PAYMENTO_SECRET_KEY',
    ];

    private const ALLOWED_KYC_KEYS = [
        'basic_kyc_requires_deposit',
        'basic_kyc_requires_trade',
        'basic_kyc_requires_withdrawal',
        'full_kyc_requires_deposit',
        'full_kyc_requires_trade',
        'full_kyc_requires_withdrawal',
    ];

    private const KYC_LABELS = [
        'basic_kyc_requires_deposit'    => 'Basic KYC Required for Deposit',
        'basic_kyc_requires_trade'      => 'Basic KYC Required for Trade',
        'basic_kyc_requires_withdrawal' => 'Basic KYC Required for Withdrawal',
        'full_kyc_requires_deposit'     => 'Full KYC Required for Deposit',
        'full_kyc_requires_trade'       => 'Full KYC Required for Trade',
        'full_kyc_requires_withdrawal'  => 'Full KYC Required for Withdrawal',
    ];

    /**
     * Invoke a legacy service method that may call Response::success()/Response::error().
     */
    public static function captureServiceCall(callable $fn): array
    {
        $prevThrow = Response::isThrowMode();
        Response::enableThrowMode();
        ob_start();
        try {
            $returnVal = $fn();
            $buf = ob_get_clean();
            return ['ok' => true, 'status' => 200, 'data' => $returnVal, 'output' => $buf];
        } catch (ResponseInterceptException $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            return [
                'ok'     => !$e->isError,
                'status' => $e->statusCode,
                'data'   => $e->isError ? null : $e->payload,
                'error'  => $e->isError ? self::formatErrorPayload($e->payload) : null,
            ];
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            return [
                'ok'     => false,
                'status' => 500,
                'data'   => null,
                'error'  => $e->getMessage(),
            ];
        } finally {
            if (!$prevThrow) {
                Response::disableThrowMode();
            }
        }
    }

    private static function formatErrorPayload($payload): string
    {
        if (is_string($payload)) {
            return $payload;
        }
        if (is_array($payload)) {
            if (isset($payload['validation_errors']) && is_array($payload['validation_errors'])) {
                $parts = [];
                foreach ($payload['validation_errors'] as $field => $errs) {
                    $msg = is_array($errs) ? implode(', ', $errs) : (string)$errs;
                    $parts[] = "{$field}: {$msg}";
                }
                return implode(' | ', $parts);
            }
            if (isset($payload['message'])) {
                return (string)$payload['message'];
            }
            return json_encode($payload, JSON_UNESCAPED_SLASHES) ?: 'Request failed';
        }
        return 'Request failed';
    }

    private static function hasPerm(array $permFlags, string $perm): bool
    {
        if ($perm === '') {
            return true;
        }
        return !empty($permFlags['is_superadmin']) || !empty($permFlags[$perm]);
    }

    private static function toBool($v): bool
    {
        if (is_bool($v)) return $v;
        if (is_int($v) || is_float($v)) return ((float)$v) != 0.0;
        $s = strtolower(trim((string)$v));
        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    private static function fmtVal($v): string
    {
        if ($v === null) return 'null';
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_array($v)) return json_encode($v, JSON_UNESCAPED_SLASHES);
        return (string)$v;
    }

    private static function maskSecretValue(string $key, $value): string
    {
        $s = trim((string)$value);
        if ($s === '') return '(empty)';
        if (preg_match('/(key|token|secret|password|private)/i', $key)) {
            $len = strlen($s);
            if ($len <= 6) return str_repeat('•', $len);
            return substr($s, 0, 3) . '••••' . substr($s, -3);
        }
        return $s;
    }

    public static function formatActionRow(array $row): array
    {
        return [
            'id'                  => (int)$row['id'],
            'conversation_id'     => (int)$row['conversation_id'],
            'message_id'          => $row['message_id'] !== null ? (int)$row['message_id'] : null,
            'tool_name'           => (string)$row['tool_name'],
            'category'            => (string)$row['category'],
            'risk_level'          => (string)$row['risk_level'],
            'title'               => (string)$row['title'],
            'summary'             => (string)$row['summary'],
            'required_permission' => (string)$row['required_permission'],
            'changes'             => json_decode((string)($row['changes_json'] ?? '[]'), true) ?: [],
            'editable_fields'     => json_decode((string)($row['editable_fields_json'] ?? '[]'), true) ?: [],
            'status'              => (string)$row['status'],
            'result'              => json_decode((string)($row['result_json'] ?? 'null'), true),
            'error_message'       => $row['error_message'] !== null ? (string)$row['error_message'] : null,
            'expires_at'          => (string)$row['expires_at'],
            'executed_at'         => $row['executed_at'] !== null ? (string)$row['executed_at'] : null,
            'created_at'          => (string)$row['created_at'],
        ];
    }

    /**
     * Validate a write tool call, capture live Before state + diff, persist a pending action card.
     */
    public static function proposeWriteAction(string $toolName, array $args, int $adminId, array $permFlags, int $conversationId): array
    {
        try {
            $proposal = self::buildProposal($toolName, $args, $permFlags);
            if (empty($proposal['ok'])) {
                return $proposal;
            }

            $reqPerm = (string)($proposal['required_permission'] ?? '');
            if (!self::hasPerm($permFlags, $reqPerm)) {
                return ['ok' => false, 'error' => "Permission denied: '{$reqPerm}' is required for this operation."];
            }

            $conn = Database::ensureConnection();
            $now = gmdate('Y-m-d H:i:s');
            $expiresAt = gmdate('Y-m-d H:i:s', time() + 1800); // 30 minutes
            $storedArgs = $proposal['stored_args'] ?? $args;
            $argsJson = json_encode($storedArgs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $beforeJson = json_encode($proposal['before'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $changesJson = json_encode($proposal['changes'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $editableJson = json_encode($proposal['editable_fields'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $category = (string)($proposal['category'] ?? 'general');
            $risk = (string)($proposal['risk_level'] ?? 'medium');
            if (!in_array($risk, ['low', 'medium', 'high', 'destructive'], true)) {
                $risk = 'medium';
            }
            $title = mb_substr((string)$proposal['title'], 0, 250);
            $summary = (string)($proposal['summary'] ?? '');

            $stmt = $conn->prepare(
                "INSERT INTO crm_copilot_actions
                 (conversation_id, admin_id, tool_name, category, risk_level, title, summary, required_permission,
                  arguments_json, before_json, changes_json, editable_fields_json, status, expires_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
            );
            if (!$stmt) {
                return ['ok' => false, 'error' => 'Failed to persist pending action: ' . $conn->error];
            }
            $stmt->bind_param(
                'iissssssssssss',
                $conversationId,
                $adminId,
                $toolName,
                $category,
                $risk,
                $title,
                $summary,
                $reqPerm,
                $argsJson,
                $beforeJson,
                $changesJson,
                $editableJson,
                $expiresAt,
                $now
            );
            $stmt->execute();
            $actionId = (int)$conn->insert_id;
            $stmt->close();

            return [
                'ok'           => true,
                'status'       => 'pending_confirmation',
                'action_id'    => $actionId,
                'title'        => $title,
                'summary'      => $summary,
                'risk_level'   => $risk,
                'changes'      => $proposal['changes'] ?? [],
                'message'      => "Action #{$actionId} ({$title}) has been queued for admin confirmation. DO NOT claim it is already applied; tell the admin it awaits their Confirm & Apply click below.",
                '_action_card' => [
                    'id'                  => $actionId,
                    'conversation_id'     => $conversationId,
                    'message_id'          => null,
                    'tool_name'           => $toolName,
                    'category'            => $category,
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => $summary,
                    'required_permission' => $reqPerm,
                    'changes'             => $proposal['changes'] ?? [],
                    'editable_fields'     => $proposal['editable_fields'] ?? [],
                    'status'              => 'pending',
                    'result'              => null,
                    'error_message'       => null,
                    'expires_at'          => $expiresAt,
                    'executed_at'         => null,
                    'created_at'          => $now,
                ],
            ];
        } catch (\Throwable $e) {
            error_log("AdminCopilotActionTools::proposeWriteAction error: " . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private static function buildProposal(string $toolName, array $args, array $permFlags): array
    {
        $conn = Database::ensureConnection();

        switch ($toolName) {
            case 'update_kyc_settings': {
                $current = KycService::fetchAllKycConfig();
                $updates = [];
                $changes = [];
                foreach (self::ALLOWED_KYC_KEYS as $k) {
                    if (array_key_exists($k, $args)) {
                        $newVal = self::toBool($args[$k]) ? 'true' : 'false';
                        $oldVal = (string)($current[$k] ?? 'false');
                        $updates[$k] = $newVal;
                        $changes[] = ['label' => self::KYC_LABELS[$k], 'before' => $oldVal, 'after' => $newVal];
                    }
                }
                if (empty($updates)) {
                    return ['ok' => false, 'error' => 'Specify at least one valid KYC toggle to update.'];
                }
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_platform_settings',
                    'category'            => 'kyc',
                    'risk_level'          => 'medium',
                    'title'               => 'Update KYC Requirement Rules',
                    'summary'             => 'Modifies ' . count($updates) . ' KYC requirement setting(s) platform-wide.',
                    'stored_args'         => $updates,
                    'before'              => $current,
                    'changes'             => $changes,
                ];
            }

            case 'update_platform_settings': {
                $settings = is_array($args['settings'] ?? null) ? $args['settings'] : [];
                if (empty($settings)) {
                    return ['ok' => false, 'error' => 'No platform settings provided.'];
                }
                $current = PlatformService::fetchAllSettings(true);
                $changes = [];
                foreach ($settings as $k => $v) {
                    $changes[] = [
                        'label'  => (string)$k,
                        'before' => self::fmtVal($current[$k] ?? '(unset)'),
                        'after'  => self::fmtVal($v),
                    ];
                }
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_platform_settings',
                    'category'            => 'platform',
                    'risk_level'          => 'medium',
                    'title'               => 'Update Platform Settings',
                    'summary'             => 'Updates ' . count($settings) . ' setting key(s) in platform configuration.',
                    'stored_args'         => ['settings' => $settings],
                    'before'              => array_intersect_key($current, $settings),
                    'changes'             => $changes,
                ];
            }

            case 'update_plan': {
                $planId = isset($args['plan_id']) ? (int)$args['plan_id'] : 0;
                $slug = trim((string)($args['slug'] ?? ''));
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                if (empty($fields)) {
                    return ['ok' => false, 'error' => 'No plan fields provided to update.'];
                }
                $plan = $planId > 0 ? PlanService::getPlanById($planId) : ($slug !== '' ? PlanService::getPlanBySlug($slug) : null);
                if (!$plan) {
                    return ['ok' => false, 'error' => 'Plan not found. Provide a valid plan_id or slug (free, basic, premium, vip).'];
                }
                $changes = [];
                foreach ($fields as $k => $v) {
                    $changes[] = ['label' => (string)$k, 'before' => self::fmtVal($plan[$k] ?? ''), 'after' => self::fmtVal($v)];
                }
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_platform_settings',
                    'category'            => 'plans',
                    'risk_level'          => 'medium',
                    'title'               => "Update Plan: {$plan['name']} ({$plan['slug']})",
                    'summary'             => 'Updates plan parameters visible to all users.',
                    'stored_args'         => ['plan_id' => (int)$plan['id'], 'fields' => $fields],
                    'before'              => $plan,
                    'changes'             => $changes,
                ];
            }

            case 'manage_options_config': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $mid = (int)($args['market_id'] ?? 0);
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                $risk = $sub === 'delete_market' ? 'destructive' : 'medium';
                $before = null;
                $changes = [];
                $title = 'Options Config: ' . str_replace('_', ' ', $sub);

                if ($sub === 'update_settings') {
                    $before = OptionsMarketService::getGlobalSettings();
                    foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => self::fmtVal($before[$k] ?? ''), 'after' => self::fmtVal($v)];
                    $title = 'Update Global Options Settings';
                } elseif ($sub === 'update_market' || $sub === 'delete_market') {
                    $before = OptionsMarketService::getMarketById($mid);
                    if (!$before) return ['ok' => false, 'error' => "Options market #{$mid} not found."];
                    $title = ($sub === 'delete_market' ? 'Delete' : 'Update') . " Options Market: {$before['symbol']}";
                    if ($sub === 'delete_market') {
                        $changes[] = ['label' => 'Market', 'before' => "{$before['symbol']} ({$before['name']})", 'after' => 'DELETED'];
                    } else {
                        foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => self::fmtVal($before[$k] ?? ''), 'after' => self::fmtVal($v)];
                    }
                } elseif ($sub === 'create_market') {
                    $title = 'Create Options Market: ' . ($fields['symbol'] ?? 'New');
                    foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::fmtVal($v)];
                } else {
                    return ['ok' => false, 'error' => 'Invalid manage_options_config sub_action.'];
                }

                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_platform_settings',
                    'category'            => 'options',
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => "Applies {$sub} to Options configuration.",
                    'stored_args'         => ['sub_action' => $sub, 'market_id' => $mid, 'fields' => $fields],
                    'before'              => $before,
                    'changes'             => $changes,
                ];
            }

            case 'manage_cfds_config': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $mid = (int)($args['market_id'] ?? 0);
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                $risk = $sub === 'delete_market' ? 'destructive' : 'medium';
                $before = null;
                $changes = [];
                $title = 'CFDs Config: ' . str_replace('_', ' ', $sub);

                if ($sub === 'update_settings') {
                    $before = CfdsMarketService::getGlobalSettings();
                    foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => self::fmtVal($before[$k] ?? ''), 'after' => self::fmtVal($v)];
                    $title = 'Update Global CFDs Settings';
                } elseif ($sub === 'update_market' || $sub === 'delete_market') {
                    $before = CfdsMarketService::getMarketById($mid);
                    if (!$before) return ['ok' => false, 'error' => "CFD market #{$mid} not found."];
                    $title = ($sub === 'delete_market' ? 'Delete' : 'Update') . " CFD Market: {$before['symbol']}";
                    if ($sub === 'delete_market') {
                        $changes[] = ['label' => 'Market', 'before' => "{$before['symbol']} ({$before['name']})", 'after' => 'DELETED'];
                    } else {
                        foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => self::fmtVal($before[$k] ?? ''), 'after' => self::fmtVal($v)];
                    }
                } elseif ($sub === 'create_market') {
                    $title = 'Create CFD Market: ' . ($fields['symbol'] ?? 'New');
                    foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::fmtVal($v)];
                } else {
                    return ['ok' => false, 'error' => 'Invalid manage_cfds_config sub_action.'];
                }

                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_platform_settings',
                    'category'            => 'cfds',
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => "Applies {$sub} to CFDs configuration.",
                    'stored_args'         => ['sub_action' => $sub, 'market_id' => $mid, 'fields' => $fields],
                    'before'              => $before,
                    'changes'             => $changes,
                ];
            }

            case 'manage_user': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $uid = (int)($args['user_id'] ?? 0);
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                $reqPerm = $sub === 'create_user' ? 'create_users' : 'manage_users';
                $risk = $sub === 'delete_user' ? 'destructive' : ($sub === 'update_status' && ($args['status'] ?? '') !== 'active' ? 'high' : 'medium');

                $userRow = null;
                if ($sub !== 'create_user') {
                    if ($uid <= 0) return ['ok' => false, 'error' => 'user_id is required.'];
                    $r = $conn->query("SELECT id, fname, lname, email, phone, status, COALESCE(excluded_from_system, 0) AS excluded_from_system, COALESCE(is_suspicious, 0) AS is_suspicious, COALESCE(risk_score, 0) AS risk_score, poi_status, poa_status, tax_info_required, kyc_overrides_json FROM users WHERE id = {$uid} LIMIT 1");
                    $userRow = $r ? $r->fetch_assoc() : null;
                    if (!$userRow) return ['ok' => false, 'error' => "User #{$uid} not found."];
                }
                $uLabel = $userRow ? trim(($userRow['fname'] ?? '') . ' ' . ($userRow['lname'] ?? '')) . " ({$userRow['email']})" : ($fields['email'] ?? 'New User');
                $changes = [];
                $title = "User Action: {$sub}";
                if ($sub === 'update_status') {
                    $title = "Set Status → {$args['status']} for {$uLabel}";
                    $changes[] = ['label' => 'Status', 'before' => (string)$userRow['status'], 'after' => (string)($args['status'] ?? '')];
                } elseif ($sub === 'verify_kyc') {
                    $dt = strtolower((string)($args['doc_type'] ?? 'poi'));
                    $col = $dt === 'poa' ? 'poa_status' : 'poi_status';
                    $title = strtoupper($dt) . " KYC → {$args['status']} for {$uLabel}";
                    $changes[] = ['label' => strtoupper($dt) . ' Status', 'before' => (string)$userRow[$col], 'after' => (string)($args['status'] ?? '')];
                    if (!empty($args['reason'])) $changes[] = ['label' => 'Reason', 'before' => '—', 'after' => (string)$args['reason']];
                } elseif ($sub === 'toggle_tax_info') {
                    $newReq = self::toBool($args['required'] ?? false);
                    $title = ($newReq ? 'Require' : 'Remove') . " Tax Info for {$uLabel}";
                    $changes[] = ['label' => 'Tax Info Required', 'before' => !empty($userRow['tax_info_required']) ? 'true' : 'false', 'after' => $newReq ? 'true' : 'false'];
                } elseif ($sub === 'toggle_exclude_from_system') {
                    $newEx = self::toBool($args['excluded'] ?? true);
                    $title = ($newEx ? 'Exclude' : 'Restore') . " {$uLabel} " . ($newEx ? 'from' : 'to') . " System Analytics";
                    $changes[] = ['label' => 'Excluded from System', 'before' => !empty($userRow['excluded_from_system']) ? 'true' : 'false', 'after' => $newEx ? 'true' : 'false'];
                } elseif ($sub === 'set_user_kyc_overrides') {
                    $preset = strtolower(trim((string)($args['preset'] ?? '')));
                    $title = $preset === 'require_all'
                        ? "Lock All 6 KYC Gates ON for {$uLabel}"
                        : ($preset === 'reset_global' ? "Reset KYC Overrides to Global for {$uLabel}" : "Update Per-User KYC Overrides for {$uLabel}");
                    $changes[] = ['label' => 'KYC Overrides', 'before' => (string)($userRow['kyc_overrides_json'] ?? 'Global (inherit)'), 'after' => $preset !== '' ? $preset : json_encode($args['overrides'] ?? [])];
                } elseif ($sub === 'update_suspicious_status') {
                    $flag = self::toBool($args['is_suspicious'] ?? false);
                    $risk = $flag ? 'high' : 'medium';
                    $title = ($flag ? "Flag {$uLabel} as Suspicious (Lock All KYC)" : "Mark {$uLabel} Safe");
                    $changes[] = ['label' => 'Suspicious Flag', 'before' => !empty($userRow['is_suspicious']) ? 'true' : 'false', 'after' => $flag ? 'true' : 'false'];
                    if (!$flag) {
                        $resetKyc = array_key_exists('reset_kyc_overrides', $args) ? self::toBool($args['reset_kyc_overrides']) : true;
                        $changes[] = ['label' => 'Reset KYC Overrides', 'before' => '—', 'after' => $resetKyc ? 'true' : 'false'];
                    }
                } elseif ($sub === 'update_profile') {
                    $title = "Update Profile: {$uLabel}";
                    foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => self::fmtVal($userRow[$k] ?? ''), 'after' => self::fmtVal($v)];
                } elseif ($sub === 'create_user') {
                    $title = "Create New User: {$uLabel}";
                    foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::maskSecretValue((string)$k, $v)];
                } elseif ($sub === 'delete_user') {
                    $title = "DELETE User #{$uid}: {$uLabel}";
                    $changes[] = ['label' => 'Account', 'before' => $uLabel, 'after' => 'PERMANENTLY DELETED'];
                } else {
                    return ['ok' => false, 'error' => 'Invalid manage_user sub_action.'];
                }

                return [
                    'ok'                  => true,
                    'required_permission' => $reqPerm,
                    'category'            => 'users',
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => "Executes {$sub} on user {$uLabel}.",
                    'stored_args'         => $args,
                    'before'              => $userRow,
                    'changes'             => $changes,
                ];
            }

            case 'manage_user_balance_and_accounts': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $uid = (int)($args['user_id'] ?? 0);
                $accId = (int)($args['account_id'] ?? 0);
                $amount = round((float)($args['amount'] ?? 0), 2);
                $risk = $sub === 'delete_account' ? 'destructive' : 'high';
                $changes = [];
                $before = null;
                $title = "Balance/Account: {$sub}";

                if (in_array($sub, ['credit_wallet', 'debit_wallet'], true)) {
                    if ($uid <= 0 || $amount <= 0) return ['ok' => false, 'error' => 'Valid user_id and positive amount are required.'];
                    $bal = WalletService::getBalance($uid);
                    $after = $sub === 'credit_wallet' ? round($bal + $amount, 2) : round($bal - $amount, 2);
                    $title = ($sub === 'credit_wallet' ? 'Credit' : 'Debit') . " \${$amount} Wallet (User #{$uid})";
                    $changes[] = ['label' => 'Wallet Balance', 'before' => '$' . number_format($bal, 2), 'after' => '$' . number_format($after, 2)];
                    $before = ['user_id' => $uid, 'wallet_balance' => $bal];
                } elseif (in_array($sub, ['topup_trade_account', 'deduct_trade_account'], true)) {
                    if ($accId <= 0 || $amount <= 0) return ['ok' => false, 'error' => 'Valid account_id and positive amount are required.'];
                    $r = $conn->query("SELECT id, user_id, id_hash, type, service, balance FROM accounts WHERE id = {$accId} LIMIT 1");
                    $before = $r ? $r->fetch_assoc() : null;
                    if (!$before) return ['ok' => false, 'error' => "Account #{$accId} not found."];
                    $bal = (float)$before['balance'];
                    $after = $sub === 'topup_trade_account' ? round($bal + $amount, 2) : round($bal - $amount, 2);
                    $title = ($sub === 'topup_trade_account' ? 'Top Up' : 'Deduct') . " \${$amount} on Account #{$accId}";
                    $changes[] = ['label' => "Account {$before['id_hash']} Balance", 'before' => '$' . number_format($bal, 2), 'after' => '$' . number_format($after, 2)];
                } elseif ($sub === 'create_real_account') {
                    if ($uid <= 0) return ['ok' => false, 'error' => 'user_id is required.'];
                    $svc = ($args['service'] ?? 'cfds') === 'options' ? 'options' : 'cfds';
                    $title = "Create Real {$svc} Account (User #{$uid})";
                    $changes[] = ['label' => 'Initial Balance', 'before' => '—', 'after' => '$' . number_format($amount, 2)];
                } elseif ($sub === 'update_account_status' || $sub === 'delete_account') {
                    if ($accId <= 0) return ['ok' => false, 'error' => 'account_id is required.'];
                    $r = $conn->query("SELECT id, id_hash, user_id, status, balance FROM accounts WHERE id = {$accId} LIMIT 1");
                    $before = $r ? $r->fetch_assoc() : null;
                    if (!$before) return ['ok' => false, 'error' => "Account #{$accId} not found."];
                    $title = $sub === 'delete_account' ? "DELETE Account #{$accId}" : "Account #{$accId} Status → {$args['status']}";
                    $changes[] = ['label' => 'Status', 'before' => (string)$before['status'], 'after' => $sub === 'delete_account' ? 'DELETED' : (string)($args['status'] ?? '')];
                } else {
                    return ['ok' => false, 'error' => 'Invalid manage_user_balance_and_accounts sub_action.'];
                }

                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_accounts',
                    'category'            => 'accounts',
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => !empty($args['note']) ? "Note: {$args['note']}" : "Performs {$sub}.",
                    'stored_args'         => $args,
                    'before'              => $before,
                    'changes'             => $changes,
                ];
            }

            case 'process_deposit': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $pid = (int)($args['payment_id'] ?? 0);
                if ($pid <= 0) return ['ok' => false, 'error' => 'payment_id is required.'];
                $r = $conn->query("SELECT p.id, p.user_id, u.fname, u.lname, u.email, p.method, p.tx_ref, p.amount, p.status, p.date FROM payments p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = {$pid} LIMIT 1");
                $pay = $r ? $r->fetch_assoc() : null;
                if (!$pay) return ['ok' => false, 'error' => "Payment #{$pid} not found."];

                $amount = isset($args['amount']) && (float)$args['amount'] > 0 ? round((float)$args['amount'], 2) : round((float)$pay['amount'], 2);
                $uName = trim(($pay['fname'] ?? '') . ' ' . ($pay['lname'] ?? '')) ?: ($pay['email'] ?? "User #{$pay['user_id']}");
                $editable = [];
                $risk = $sub === 'delete' ? 'destructive' : ($sub === 'approve' ? 'high' : 'medium');
                $changes = [];

                if ($sub === 'approve') {
                    $title = "Approve Deposit #{$pid} ({$uName})";
                    $changes[] = ['label' => 'Status', 'before' => (string)$pay['status'], 'after' => 'success'];
                    $changes[] = ['label' => 'Credit Amount (USD)', 'before' => '$' . number_format((float)$pay['amount'], 2), 'after' => '$' . number_format($amount, 2)];
                    $editable[] = ['name' => 'amount', 'label' => 'Amount Paid (USD)', 'type' => 'number', 'value' => $amount, 'step' => '0.01', 'min' => '0.01'];
                } elseif ($sub === 'decline') {
                    $title = "Decline Deposit #{$pid} ({$uName})";
                    $changes[] = ['label' => 'Status', 'before' => (string)$pay['status'], 'after' => 'failed'];
                } elseif ($sub === 'edit_record') {
                    $title = "Edit Deposit Record #{$pid}";
                    $changes[] = ['label' => 'Amount', 'before' => '$' . number_format((float)$pay['amount'], 2), 'after' => '$' . number_format($amount, 2)];
                    if (!empty($args['date'])) $changes[] = ['label' => 'Date', 'before' => (string)$pay['date'], 'after' => (string)$args['date']];
                } elseif ($sub === 'delete') {
                    $title = "DELETE Deposit Record #{$pid}";
                    $changes[] = ['label' => 'Payment', 'before' => "{$pay['tx_ref']} ($" . number_format((float)$pay['amount'], 2) . ")", 'after' => 'DELETED'];
                } else {
                    return ['ok' => false, 'error' => 'Invalid process_deposit sub_action.'];
                }

                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_deposits',
                    'category'            => 'deposits',
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => "Method: " . strtoupper((string)$pay['method']) . " · Ref: {$pay['tx_ref']} · Client: {$uName}",
                    'stored_args'         => ['sub_action' => $sub, 'payment_id' => $pid, 'amount' => $amount, 'date' => $args['date'] ?? $pay['date'], 'method' => $pay['method']],
                    'before'              => $pay,
                    'changes'             => $changes,
                    'editable_fields'     => $editable,
                ];
            }

            case 'process_withdrawal': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $wid = (int)($args['withdrawal_id'] ?? 0);
                if ($wid <= 0 || !in_array($sub, ['approve', 'decline'], true)) {
                    return ['ok' => false, 'error' => 'Valid withdrawal_id and sub_action (approve|decline) are required.'];
                }
                $r = $conn->query("SELECT w.id, w.user_id, u.fname, u.lname, u.email, w.payment_ref, w.amount, w.coin, w.network, w.address, w.bank_name, w.account_number FROM pending_withdrawals w LEFT JOIN users u ON u.id = w.user_id WHERE w.id = {$wid} LIMIT 1");
                $wd = $r ? $r->fetch_assoc() : null;
                if (!$wd) return ['ok' => false, 'error' => "Pending withdrawal #{$wid} not found."];
                $uName = trim(($wd['fname'] ?? '') . ' ' . ($wd['lname'] ?? '')) ?: ($wd['email'] ?? "User #{$wd['user_id']}");
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_withdrawals',
                    'category'            => 'withdrawals',
                    'risk_level'          => $sub === 'approve' ? 'high' : 'medium',
                    'title'               => ($sub === 'approve' ? 'Approve' : 'Decline & Refund') . " Withdrawal #{$wid} ($" . number_format((float)$wd['amount'], 2) . ")",
                    'summary'             => "Client: {$uName} · Ref: {$wd['payment_ref']}",
                    'stored_args'         => ['sub_action' => $sub, 'withdrawal_id' => $wid],
                    'before'              => $wd,
                    'changes'             => [
                        ['label' => 'Amount', 'before' => '$' . number_format((float)$wd['amount'], 2), 'after' => $sub === 'approve' ? 'PAID OUT' : 'REFUNDED TO WALLET'],
                        ['label' => 'Status', 'before' => 'pending', 'after' => $sub === 'approve' ? 'approved' : 'declined/cancelled'],
                    ],
                ];
            }

            case 'control_trading_operations': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $permMap = [
                    'pause_automation'              => 'manage_bot_trades',
                    'resume_automation'             => 'manage_bot_trades',
                    'stop_automation'               => 'manage_bot_trades',
                    'delete_legacy_bot_trade'       => 'manage_bot_trades',
                    'update_legacy_pair_status'     => 'manage_pairs',
                    'create_legacy_alter'           => 'manage_alters',
                    'delete_legacy_alter'           => 'manage_alters',
                ];
                $reqPerm = $permMap[$sub] ?? 'manage_trades';
                $risk = (strpos($sub, 'delete_') === 0 || $sub === 'stop_automation') ? 'destructive' : 'high';
                $targetDesc = $args['contract_id'] ?? $args['position_id'] ?? $args['alter_id'] ?? $args['session_id'] ?? $args['trade_id'] ?? $args['pair_id'] ?? '';
                return [
                    'ok'                  => true,
                    'required_permission' => $reqPerm,
                    'category'            => 'trading',
                    'risk_level'          => $risk,
                    'title'               => 'Trading Action: ' . ucwords(str_replace('_', ' ', $sub)) . ($targetDesc !== '' ? " (#{$targetDesc})" : ''),
                    'summary'             => 'Executes live trading/automation control command.',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => [['label' => 'Operation', 'before' => '—', 'after' => $sub . ($targetDesc !== '' ? " → {$targetDesc}" : '')]],
                ];
            }

            case 'manage_payment_methods_and_banks': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $id = (string)($args['id'] ?? '');
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                $reqPerm = strpos($sub, 'bank_account') !== false ? 'manage_bank_accounts' : 'manage_payment_wallets';
                if ($reqPerm === 'manage_bank_accounts' && !self::hasPerm($permFlags, 'manage_bank_accounts') && self::hasPerm($permFlags, 'manage_payment_wallets')) {
                    $reqPerm = 'manage_payment_wallets';
                }
                $risk = $sub === 'delete_bank_account' ? 'destructive' : 'medium';
                $changes = [];
                foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::fmtVal($v)];
                return [
                    'ok'                  => true,
                    'required_permission' => $reqPerm,
                    'category'            => 'payments_config',
                    'risk_level'          => $risk,
                    'title'               => ucwords(str_replace('_', ' ', $sub)) . ($id !== '' ? " ({$id})" : ''),
                    'summary'             => 'Updates platform payment wallet, USD method, or bank account configuration.',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => $changes ?: [['label' => 'Action', 'before' => '—', 'after' => $sub]],
                ];
            }

            case 'manage_office_and_mail_config': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                $risk = $sub === 'delete_office_location' ? 'destructive' : ($sub === 'sync_support_mailbox' ? 'low' : 'medium');
                $changes = [];
                foreach ($fields as $k => $v) $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::maskSecretValue((string)$k, $v)];
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_platform_settings',
                    'category'            => 'config',
                    'risk_level'          => $risk,
                    'title'               => ucwords(str_replace('_', ' ', $sub)),
                    'summary'             => 'Updates office location or email server settings.',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => $changes ?: [['label' => 'Action', 'before' => '—', 'after' => $sub]],
                ];
            }

            case 'send_user_communication': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $reqPerm = in_array($sub, ['send_support_mail', 'send_in_app_notification'], true) ? 'mail_users' : 'manage_crm';
                if (!self::hasPerm($permFlags, $reqPerm) && self::hasPerm($permFlags, 'manage_crm')) {
                    $reqPerm = 'manage_crm';
                }
                $risk = ($sub === 'support_mail_action' && ($args['mail_act'] ?? '') === 'delete') ? 'destructive' : 'low';
                $title = ucwords(str_replace('_', ' ', $sub));
                $changes = [];
                if (!empty($args['to_email'])) $changes[] = ['label' => 'To', 'before' => '—', 'after' => (string)$args['to_email']];
                if (!empty($args['user_id'])) $changes[] = ['label' => 'User ID', 'before' => '—', 'after' => '#' . (int)$args['user_id']];
                if (!empty($args['subject'])) $changes[] = ['label' => 'Subject', 'before' => '—', 'after' => (string)$args['subject']];
                if (!empty($args['message'])) $changes[] = ['label' => 'Message', 'before' => '—', 'after' => mb_substr((string)$args['message'], 0, 220)];
                if (!empty($args['mail_act'])) $changes[] = ['label' => 'Mail Action', 'before' => '—', 'after' => (string)$args['mail_act']];
                return [
                    'ok'                  => true,
                    'required_permission' => $reqPerm,
                    'category'            => 'comms',
                    'risk_level'          => $risk,
                    'title'               => $title,
                    'summary'             => 'Sends communication or updates a support mail item.',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => $changes,
                ];
            }

            case 'manage_chat_and_personas': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $risk = $sub === 'delete_persona' ? 'destructive' : 'low';
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_crm',
                    'category'            => 'chat',
                    'risk_level'          => $risk,
                    'title'               => 'Chat/Persona: ' . ucwords(str_replace('_', ' ', $sub)),
                    'summary'             => !empty($args['name']) ? "Persona: {$args['name']}" : 'Manages live chat session or persona.',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => [['label' => 'Action', 'before' => '—', 'after' => $sub]],
                ];
            }

            case 'manage_crm_operations': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $changes = [];
                if (!empty($args['user_id'])) $changes[] = ['label' => 'User ID', 'before' => '—', 'after' => '#' . (int)$args['user_id']];
                if (!empty($args['stage'])) $changes[] = ['label' => 'New Stage', 'before' => '—', 'after' => (string)$args['stage']];
                if (!empty($args['title'])) $changes[] = ['label' => 'Title', 'before' => '—', 'after' => (string)$args['title']];
                if (!empty($args['note'])) $changes[] = ['label' => 'Note', 'before' => '—', 'after' => mb_substr((string)$args['note'], 0, 180)];
                if (!empty($args['fields']) && is_array($args['fields'])) {
                    foreach ($args['fields'] as $k => $v) $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::fmtVal($v)];
                }
                return [
                    'ok'                  => true,
                    'required_permission' => 'manage_crm',
                    'category'            => 'crm',
                    'risk_level'          => 'low',
                    'title'               => 'CRM: ' . ucwords(str_replace('_', ' ', $sub)),
                    'summary'             => 'Performs CRM operation.',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => $changes ?: [['label' => 'Action', 'before' => '—', 'after' => $sub]],
                ];
            }

            case 'manage_admins_keys_and_server': {
                $sub = strtolower(trim((string)($args['sub_action'] ?? '')));
                $fields = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                $permMap = [
                    'create_admin'          => 'manage_admins',
                    'update_admin'          => 'manage_admins',
                    'delete_admin'          => 'manage_admins',
                    'update_api_keys'       => 'manage_keys',
                    'telegram_test'         => 'manage_keys',
                    'telegram_sync_webhook' => 'manage_keys',
                    'telegram_detect_chats' => 'manage_keys',
                    'paymento_test'         => 'manage_platform_settings',
                    'paymento_sync_webhook' => 'manage_platform_settings',
                    'server_start'          => 'manage_server',
                    'server_stop'           => 'manage_server',
                    'server_restart'        => 'manage_server',
                ];
                if (!isset($permMap[$sub])) {
                    return ['ok' => false, 'error' => 'Invalid manage_admins_keys_and_server sub_action.'];
                }
                $risk = in_array($sub, ['delete_admin', 'server_stop'], true) ? 'destructive' : (in_array($sub, ['update_api_keys', 'create_admin', 'update_admin', 'server_restart'], true) ? 'high' : 'low');
                $changes = [];
                foreach ($fields as $k => $v) {
                    $changes[] = ['label' => (string)$k, 'before' => '—', 'after' => self::maskSecretValue((string)$k, $v)];
                }
                return [
                    'ok'                  => true,
                    'required_permission' => $permMap[$sub],
                    'category'            => 'system',
                    'risk_level'          => $risk,
                    'title'               => 'System: ' . ucwords(str_replace('_', ' ', $sub)),
                    'summary'             => 'High-privilege system operation (secrets masked in audit log).',
                    'stored_args'         => $args,
                    'before'              => null,
                    'changes'             => $changes ?: [['label' => 'Action', 'before' => '—', 'after' => $sub]],
                ];
            }

            default:
                return ['ok' => false, 'error' => "Unknown write tool: {$toolName}"];
        }
    }

    /**
     * Execute a previously proposed pending action after admin clicks Confirm & Apply.
     */
    public static function executeAction(int $actionId, int $adminId, array $permFlags, array $overrides = []): array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM crm_copilot_actions WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return ['ok' => false, 'error' => 'Database error loading action.'];
        }
        $stmt->bind_param('i', $actionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return ['ok' => false, 'error' => "Action #{$actionId} not found."];
        }
        if ((int)$row['admin_id'] !== $adminId && empty($permFlags['is_superadmin'])) {
            return ['ok' => false, 'error' => 'You can only execute actions proposed in your own session.'];
        }
        if ($row['status'] !== 'pending') {
            return ['ok' => false, 'error' => "Action #{$actionId} is already {$row['status']}."];
        }
        if (strtotime((string)$row['expires_at'] . ' UTC') < time()) {
            $conn->query("UPDATE crm_copilot_actions SET status = 'expired' WHERE id = {$actionId}");
            return ['ok' => false, 'error' => "Action #{$actionId} has expired. Ask DeepSeek to propose it again."];
        }

        $reqPerm = (string)$row['required_permission'];
        if (!self::hasPerm($permFlags, $reqPerm)) {
            return ['ok' => false, 'error' => "Permission denied: '{$reqPerm}' is required."];
        }

        $args = json_decode((string)$row['arguments_json'], true) ?: [];
        foreach ($overrides as $ok => $ov) {
            if ($ok === 'amount' && is_numeric($ov) && (float)$ov > 0) {
                $args['amount'] = round((float)$ov, 2);
            }
        }

        $toolName = (string)$row['tool_name'];
        $res = self::dispatchWriteExecution($toolName, $args, $adminId);
        $now = gmdate('Y-m-d H:i:s');
        $newStatus = !empty($res['ok']) ? 'executed' : 'failed';
        $resultJson = json_encode($res['data'] ?? ($res['message'] ?? null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $errMsg = !empty($res['ok']) ? null : (string)($res['error'] ?? 'Execution failed');

        $upd = $conn->prepare("UPDATE crm_copilot_actions SET status = ?, result_json = ?, error_message = ?, executed_at = ? WHERE id = ?");
        if ($upd) {
            $upd->bind_param('ssssi', $newStatus, $resultJson, $errMsg, $now, $actionId);
            $upd->execute();
            $upd->close();
        }

        // Append compact system record into conversation history so AI knows what happened
        $convId = (int)$row['conversation_id'];
        $sysText = !empty($res['ok'])
            ? "Admin confirmed and EXECUTED action #{$actionId}: {$row['title']} — succeeded."
            : "Admin attempted action #{$actionId}: {$row['title']} — FAILED: {$errMsg}";
        $sysStmt = $conn->prepare("INSERT INTO crm_copilot_messages (conversation_id, role, content, created_at) VALUES (?, 'system', ?, ?)");
        if ($sysStmt) {
            $sysStmt->bind_param('iss', $convId, $sysText, $now);
            $sysStmt->execute();
            $sysStmt->close();
        }

        $freshStmt = $conn->prepare("SELECT * FROM crm_copilot_actions WHERE id = ? LIMIT 1");
        $freshRow = $row;
        if ($freshStmt) {
            $freshStmt->bind_param('i', $actionId);
            $freshStmt->execute();
            $freshRow = $freshStmt->get_result()->fetch_assoc() ?: $row;
            $freshStmt->close();
        }

        return [
            'ok'     => !empty($res['ok']),
            'error'  => $errMsg,
            'action' => self::formatActionRow($freshRow),
        ];
    }

    public static function cancelAction(int $actionId, int $adminId, array $permFlags): array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM crm_copilot_actions WHERE id = ? LIMIT 1");
        if (!$stmt) return ['ok' => false, 'error' => 'Database error.'];
        $stmt->bind_param('i', $actionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) return ['ok' => false, 'error' => "Action #{$actionId} not found."];
        if ((int)$row['admin_id'] !== $adminId && empty($permFlags['is_superadmin'])) {
            return ['ok' => false, 'error' => 'Permission denied.'];
        }
        if ($row['status'] !== 'pending') {
            return ['ok' => false, 'error' => "Action #{$actionId} is already {$row['status']}."];
        }

        $conn->query("UPDATE crm_copilot_actions SET status = 'cancelled' WHERE id = {$actionId}");
        $convId = (int)$row['conversation_id'];
        $now = gmdate('Y-m-d H:i:s');
        $sysText = "Admin CANCELLED pending action #{$actionId}: {$row['title']}.";
        $sysStmt = $conn->prepare("INSERT INTO crm_copilot_messages (conversation_id, role, content, created_at) VALUES (?, 'system', ?, ?)");
        if ($sysStmt) {
            $sysStmt->bind_param('iss', $convId, $sysText, $now);
            $sysStmt->execute();
            $sysStmt->close();
        }

        $row['status'] = 'cancelled';
        return ['ok' => true, 'action' => self::formatActionRow($row)];
    }

    private static function dispatchWriteExecution(string $toolName, array $args, int $adminId): array
    {
        switch ($toolName) {
            case 'update_kyc_settings':
                return self::captureServiceCall(fn() => KycService::updateKycConfig($args));

            case 'update_platform_settings':
                return self::captureServiceCall(fn() => PlatformService::upsertSettings($args['settings'] ?? []));

            case 'update_plan':
                return self::captureServiceCall(fn() => PlanService::updatePlan((int)$args['plan_id'], $args['fields'] ?? []));

            case 'manage_options_config': {
                $sub = (string)$args['sub_action'];
                $mid = (int)($args['market_id'] ?? 0);
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $mid, $f) {
                    if ($sub === 'update_settings') return OptionsMarketService::updateGlobalSettings($f);
                    if ($sub === 'create_market') return OptionsMarketService::createMarket($f);
                    if ($sub === 'update_market') return OptionsMarketService::updateMarket($mid, $f);
                    if ($sub === 'delete_market') return ['deleted' => OptionsMarketService::deleteMarket($mid)];
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_cfds_config': {
                $sub = (string)$args['sub_action'];
                $mid = (int)($args['market_id'] ?? 0);
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $mid, $f) {
                    if ($sub === 'update_settings') return CfdsMarketService::updateGlobalSettings($f);
                    if ($sub === 'create_market') return CfdsMarketService::createMarket($f);
                    if ($sub === 'update_market') return CfdsMarketService::updateMarket($mid, $f);
                    if ($sub === 'delete_market') return ['deleted' => CfdsMarketService::deleteMarket($mid)];
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_user': {
                $sub = (string)$args['sub_action'];
                $uid = (int)($args['user_id'] ?? 0);
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $uid, $args, $f) {
                    if ($sub === 'update_status') return UserService::updateUserStatus($uid, ['status' => $args['status'] ?? 'active', 'reasons' => $args['reason'] ?? '']);
                    if ($sub === 'update_profile') return UserService::updateUserProfile($uid, $f);
                    if ($sub === 'verify_kyc') return UserService::updateVerificationStatus($uid, ['doc_type' => $args['doc_type'] ?? 'poi', 'status' => $args['status'] ?? 'verified', 'reason' => $args['reason'] ?? '']);
                    if ($sub === 'toggle_tax_info') return UserService::updateTaxInfoRequirement($uid, ['required' => self::toBool($args['required'] ?? false)]);
                    if ($sub === 'toggle_exclude_from_system') return UserService::updateExcludeFromSystem($uid, ['excluded' => self::toBool($args['excluded'] ?? true)]);
                    if ($sub === 'set_user_kyc_overrides') {
                        $preset = strtolower(trim((string)($args['preset'] ?? '')));
                        if ($preset === 'require_all') return KycService::setAllStrictOverridesForUser($uid);
                        if ($preset === 'reset_global') return KycService::updateUserKycOverrides($uid, []);
                        return KycService::updateUserKycOverrides($uid, is_array($args['overrides'] ?? null) ? $args['overrides'] : []);
                    }
                    if ($sub === 'update_suspicious_status') {
                        require_once __DIR__ . '/EmailRiskService.php';
                        $flag = self::toBool($args['is_suspicious'] ?? false);
                        if (!$flag) {
                            $resetKyc = array_key_exists('reset_kyc_overrides', $args) ? self::toBool($args['reset_kyc_overrides']) : true;
                            return EmailRiskService::clearSuspiciousFlag($uid, $adminId, $resetKyc);
                        }
                        return EmailRiskService::flagUserAsSuspicious($uid, [
                            'is_suspicious' => true,
                            'risk_score'    => 90,
                            'reasons'       => [trim((string)($args['reason'] ?? '')) ?: 'Flagged as suspicious via Admin Copilot'],
                            'source'        => 'admin_copilot',
                        ], 'admin_copilot');
                    }
                    if ($sub === 'create_user') return UserService::createNewUser($f);
                    if ($sub === 'delete_user') return UserService::deleteUser($uid, 'user');
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_user_balance_and_accounts': {
                $sub = (string)$args['sub_action'];
                $uid = (int)($args['user_id'] ?? 0);
                $accId = (int)($args['account_id'] ?? 0);
                $amount = round((float)($args['amount'] ?? 0), 2);
                $ref = 'COPILOT_' . strtoupper(bin2hex(random_bytes(4)));
                return self::captureServiceCall(function () use ($sub, $uid, $accId, $amount, $args, $ref) {
                    if ($sub === 'credit_wallet') return ['new_balance' => WalletService::credit($uid, $amount, $ref, 'deposit', false, true)];
                    if ($sub === 'debit_wallet') return ['new_balance' => WalletService::debit($uid, $amount, $ref, 'withdraw', false, true)];
                    if ($sub === 'topup_trade_account') return TradeAccountService::topUpBalance(['account_id' => $accId, 'amount' => $amount]);
                    if ($sub === 'deduct_trade_account') return TradeAccountService::deductBalance(['account_id' => $accId, 'amount' => $amount]);
                    if ($sub === 'create_real_account') return TradeAccountService::createAccount($uid, 'real', $amount, ($args['service'] ?? 'cfds') === 'options' ? 'options' : 'cfds');
                    if ($sub === 'update_account_status') return TradeAccountService::updateAccountStatus($accId, ['status' => $args['status'] ?? 'active']);
                    if ($sub === 'delete_account') return TradeAccountService::deleteAccount($accId);
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'process_deposit': {
                $sub = (string)$args['sub_action'];
                $pid = (int)$args['payment_id'];
                $amount = round((float)($args['amount'] ?? 0), 2);
                $method = strtolower((string)($args['method'] ?? 'crypto'));
                return self::captureServiceCall(function () use ($sub, $pid, $amount, $method, $args) {
                    if ($sub === 'approve' || $sub === 'decline') {
                        $payload = ['status' => $sub === 'approve' ? 'success' : 'failed', 'amount' => $amount];
                        if ($method === 'bank') return BankAccountsService::updateBankPaymentStatus($pid, $payload);
                        if ($method === 'upi') return UpiPaymentService::updateUpiPaymentStatus($pid, $payload);
                        return CryptoPaymentService::updateCryptoPaymentStatus($pid, $payload);
                    }
                    if ($sub === 'edit_record') return PaymentService::editPaymentRecord($pid, ['amount' => $amount, 'date' => $args['date'] ?? gmdate('Y-m-d H:i:s')]);
                    if ($sub === 'delete') return PaymentService::deletePayment($pid);
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'process_withdrawal': {
                $sub = (string)$args['sub_action'];
                $wid = (int)$args['withdrawal_id'];
                return self::captureServiceCall(function () use ($sub, $wid) {
                    return $sub === 'approve' ? WithdrawService::approveWithdrawal($wid) : WithdrawService::declineWithdrawal($wid);
                });
            }

            case 'control_trading_operations': {
                $sub = (string)$args['sub_action'];
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $args, $f, $adminId) {
                    if (in_array($sub, ['pause_automation', 'resume_automation', 'stop_automation'], true)) {
                        $act = $sub === 'pause_automation' ? 'pause' : ($sub === 'resume_automation' ? 'resume' : 'stop');
                        $r = OptionsAutomationService::adminControlSession((int)$args['session_id'], $act);
                        if (empty($r['ok'])) throw new \RuntimeException($r['message'] ?? 'Automation action failed.');
                        return $r;
                    }
                    if ($sub === 'force_settle_options_contract') {
                        $exit = isset($args['exit_price']) ? (float)$args['exit_price'] : null;
                        $r = OptionsTradeService::adminSettleContract((string)$args['contract_id'], (string)$args['outcome'], $exit);
                        if (empty($r['ok'])) throw new \RuntimeException($r['message'] ?? 'Force settle failed.');
                        return $r;
                    }
                    if ($sub === 'force_close_cfd_position') {
                        $exit = isset($args['exit_price']) ? (float)$args['exit_price'] : null;
                        $r = CfdsTradeService::adminForceClose((string)$args['position_id'], $exit);
                        if (empty($r['ok'])) throw new \RuntimeException($r['message'] ?? 'Force close failed.');
                        return $r;
                    }
                    if ($sub === 'modify_cfd_sl_tp') {
                        $r = CfdsTradeService::modifyPosition(0, (string)$args['position_id'], $f, true);
                        if (empty($r['ok'])) throw new \RuntimeException($r['message'] ?? 'Modify SL/TP failed.');
                        WebSocketNotificationQueue::queueCfdsPositionEvent((int)$r['userId'], 'modified', $r);
                        return $r;
                    }
                    if ($sub === 'cancel_pending_cfd') {
                        $r = CfdsTradeService::cancelPendingOrder(0, (string)$args['position_id'], true);
                        if (empty($r['ok'])) throw new \RuntimeException($r['message'] ?? 'Cancel pending failed.');
                        WebSocketNotificationQueue::queueCfdsBalanceUpdate((int)$r['userId'], (string)$r['account'], (string)$r['accountType'], (float)$r['balance']);
                        WebSocketNotificationQueue::queueCfdsPositionEvent((int)$r['userId'], 'cancelled', $r);
                        return $r;
                    }
                    if ($sub === 'create_cfd_alter') return CfdsAlterService::createAlter($f, $adminId);
                    if ($sub === 'control_cfd_alter') return CfdsAlterService::controlAlter((string)$args['alter_id'], (string)($args['action'] ?? 'revert'));
                    if ($sub === 'close_legacy_trade') return TradeService::closeTrade('expire', ['ref' => (string)$args['trade_id']]);
                    if ($sub === 'delete_legacy_trade') return TradeService::deleteTrade($args['trade_id']);
                    if ($sub === 'delete_legacy_bot_trade') return BotTradeService::deleteTrade($args['trade_id']);
                    if ($sub === 'update_legacy_pair_status') return PairsService::updatePairStatus((int)$args['pair_id'], ['status' => $args['action'] ?? 'active']);
                    if ($sub === 'create_legacy_alter') {
                        $mode = (string)($args['mode'] ?? 'trade');
                        if ($mode === 'pair') return TradeAlterService::createAlterPair($f, $f['reason'] ?? 'copilot');
                        if ($mode === 'account_pair') return TradeAlterService::createAlterAccountPair($f, $f['reason'] ?? 'copilot');
                        return TradeAlterService::createAlterTrade($f, $f['reason'] ?? 'copilot');
                    }
                    if ($sub === 'delete_legacy_alter') return TradeAlterService::deleteAlterTrade($args['alter_id'], (string)($args['mode'] ?? 'trade'));
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_payment_methods_and_banks': {
                $sub = (string)$args['sub_action'];
                $id = (string)($args['id'] ?? '');
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $id, $f) {
                    if ($sub === 'update_crypto_wallet') return PaymentWalletsService::updateWallet($id, $f);
                    if ($sub === 'update_usd_method') return UsdPaymentMethodsService::updateMethod($id, $f);
                    if ($sub === 'create_bank_account') return BankAccountsService::createBankAccount($f);
                    if ($sub === 'update_bank_account') return BankAccountsService::updateBankAccount($id, $f);
                    if ($sub === 'delete_bank_account') return BankAccountsService::deleteBankAccount($id);
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_office_and_mail_config': {
                $sub = (string)$args['sub_action'];
                $id = (int)($args['id'] ?? 0);
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $id, $f) {
                    if ($sub === 'create_office_location') return OfficeLocationService::createLocation($f);
                    if ($sub === 'update_office_location') return OfficeLocationService::updateLocation($id, $f);
                    if ($sub === 'delete_office_location') return OfficeLocationService::deleteLocation($id);
                    if ($sub === 'update_transactional_mail') return MailManagerService::updateMailSettings($f);
                    if ($sub === 'update_support_mail_config') return SupportMailService::saveConfig($f);
                    if ($sub === 'sync_support_mailbox') return SupportMailService::syncMailbox();
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'send_user_communication': {
                $sub = (string)$args['sub_action'];
                return self::captureServiceCall(function () use ($sub, $args, $adminId) {
                    if ($sub === 'send_support_mail') {
                        return SupportMailService::sendSupportEmail([
                            'to_email'       => (string)($args['to_email'] ?? ''),
                            'to_name'        => (string)($args['to_name'] ?? ''),
                            'subject'        => (string)($args['subject'] ?? ''),
                            'body'           => (string)($args['message'] ?? ''),
                            'linked_user_id' => !empty($args['user_id']) ? (int)$args['user_id'] : null,
                        ], $adminId);
                    }
                    if ($sub === 'send_andy_nudge') {
                        $r = ChatService::sendProactiveAiNudge((int)$args['user_id'], (string)$args['message'], ['copilot' => true]);
                        if (empty($r['ok'])) throw new \RuntimeException($r['error'] ?? 'Nudge failed');
                        return $r;
                    }
                    if ($sub === 'send_in_app_notification') {
                        return NotificationService::sendNotification(
                            (int)$args['user_id'],
                            (string)($args['type'] ?? 'info'),
                            (string)($args['title'] ?? 'Notification'),
                            (string)($args['message'] ?? ''),
                            !empty($args['send_email'])
                        );
                    }
                    if ($sub === 'support_mail_action') {
                        return SupportMailService::updateMessageAction((int)$args['message_id'], (string)$args['mail_act'], $adminId);
                    }
                    if ($sub === 'link_mail_contact') {
                        return SupportMailService::linkContactToUser((string)$args['to_email'], (int)$args['user_id'], $adminId, $args['to_name'] ?? null);
                    }
                    if ($sub === 'unlink_mail_contact') {
                        return ['unlinked' => SupportMailService::unlinkContact((int)$args['contact_id'])];
                    }
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_chat_and_personas': {
                $sub = (string)$args['sub_action'];
                return self::captureServiceCall(function () use ($sub, $args, $adminId) {
                    if ($sub === 'create_persona') return ChatService::savePersona((string)$args['name'], (string)($args['role'] ?? 'Support'), !empty($args['is_default']) ? 1 : 0);
                    if ($sub === 'update_persona') return ChatService::updatePersona((int)$args['persona_id'], (string)$args['name'], (string)($args['role'] ?? 'Support'), !empty($args['is_default']) ? 1 : 0);
                    if ($sub === 'delete_persona') return ['deleted' => ChatService::deletePersona((int)$args['persona_id'])];
                    if ($sub === 'join_chat_session') return ChatService::adminJoinSession((int)$args['session_id'], (int)($args['user_id'] ?? 0), (int)($args['persona_id'] ?? 0), $adminId);
                    if ($sub === 'handback_to_andy') return ChatService::adminHandbackToAndy((int)$args['session_id'], (int)($args['user_id'] ?? 0), $adminId);
                    if ($sub === 'end_chat_session') return ChatService::adminEndSession((int)$args['session_id'], (int)($args['user_id'] ?? 0), (int)($args['persona_id'] ?? 0));
                    if ($sub === 'resolve_escalation') return ['resolved' => ChatService::resolveEscalation((int)$args['escalation_id'])];
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_crm_operations': {
                $sub = (string)$args['sub_action'];
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $args, $f, $adminId) {
                    if ($sub === 'update_lifecycle_stage') return CrmProfileService::updateProfileMeta((int)$args['user_id'], ['lifecycle_stage' => (string)$args['stage'], 'stage_locked_by_admin' => 1]);
                    if ($sub === 'add_user_note') return CrmProfileService::addAdminNote((int)$args['user_id'], (string)$args['note'], $adminId, 'copilot');
                    if ($sub === 'create_callback_task') return CrmFeedService::createCallbackTask((int)$args['user_id'], ['title' => (string)$args['title'], 'priority' => (string)($args['priority'] ?? 'medium')], $adminId);
                    if ($sub === 'update_crm_rule') return CrmAutomationService::updateRule((int)$args['rule_id'], $f);
                    if ($sub === 'run_crm_automations') return CrmAutomationService::runScheduledPass(10);
                    if ($sub === 'create_trade_suggestion') return CrmSuggestionService::createSuggestion($f, $adminId);
                    if ($sub === 'cancel_trade_suggestion') return ['cancelled' => CrmSuggestionService::cancelSuggestion((int)$args['suggestion_id'], $adminId)];
                    if ($sub === 'send_telegram_briefing') return CrmAiService::sendDailyTelegramBriefingIfDue(true);
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            case 'manage_admins_keys_and_server': {
                $sub = (string)$args['sub_action'];
                $f = is_array($args['fields'] ?? null) ? $args['fields'] : [];
                return self::captureServiceCall(function () use ($sub, $args, $f) {
                    if ($sub === 'create_admin') return UserService::createAdmin($f);
                    if ($sub === 'update_admin') return UserService::updateUserProfile((int)$args['admin_id'], $f);
                    if ($sub === 'delete_admin') return UserService::deleteUser((int)$args['admin_id'], 'admin');
                    if ($sub === 'update_api_keys') {
                        $updated = [];
                        foreach ($f as $envKey => $val) {
                            $ek = strtoupper(trim((string)$envKey));
                            if (!in_array($ek, self::ALLOWED_ENV_KEYS, true)) {
                                continue;
                            }
                            if (ApiKeysService::setEnvValue($ek, (string)$val)) {
                                $updated[] = $ek;
                            }
                        }
                        if (empty($updated)) throw new \InvalidArgumentException('No allowed API keys provided.');
                        return ['updated_keys' => $updated];
                    }
                    if ($sub === 'telegram_test') return TelegramService::testConnection();
                    if ($sub === 'telegram_sync_webhook') return TelegramService::syncWebhook();
                    if ($sub === 'telegram_detect_chats') return TelegramService::detectChats();
                    if ($sub === 'paymento_test') return PaymentoService::testConnection();
                    if ($sub === 'paymento_sync_webhook') return PaymentoService::syncWebhookUrl();
                    if ($sub === 'server_start') return ServerController::startServer();
                    if ($sub === 'server_stop') return ServerController::stopServer();
                    if ($sub === 'server_restart') return ServerController::restartServer();
                    throw new \InvalidArgumentException('Invalid sub_action');
                });
            }

            default:
                return ['ok' => false, 'error' => "Unknown write tool: {$toolName}"];
        }
    }
}
