<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/OnlineActivityService.php';
require_once __DIR__ . '/CrmProfileService.php';
require_once __DIR__ . '/CrmAutomationService.php';
require_once __DIR__ . '/CrmSuggestionService.php';
require_once __DIR__ . '/KycService.php';
require_once __DIR__ . '/PlatformService.php';
require_once __DIR__ . '/PlanService.php';
require_once __DIR__ . '/OptionsMarketService.php';
require_once __DIR__ . '/OptionsTradeService.php';
require_once __DIR__ . '/OptionsAutomationService.php';
require_once __DIR__ . '/CfdsMarketService.php';
require_once __DIR__ . '/CfdsTradeService.php';
require_once __DIR__ . '/CfdsAlterService.php';
require_once __DIR__ . '/PaymentWalletsService.php';
require_once __DIR__ . '/UsdPaymentMethodsService.php';
require_once __DIR__ . '/BankAccountsService.php';
require_once __DIR__ . '/OfficeLocationService.php';
require_once __DIR__ . '/SupportMailService.php';
require_once __DIR__ . '/MailManagerService.php';
require_once __DIR__ . '/ApiKeysService.php';
require_once __DIR__ . '/TelegramService.php';
require_once __DIR__ . '/PaymentoService.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/PairsService.php';
require_once __DIR__ . '/TradeAlterService.php';
require_once __DIR__ . '/PermissionService.php';
require_once __DIR__ . '/AdminCopilotActionTools.php';
require_once __DIR__ . '/../controllers/ServerController.php';

class AdminCopilotReadTools
{
    private const ALLOWED_TABLES = [
        'accounts', 'activity', 'alter_trades', 'bank_accounts', 'bot_trades',
        'cfds_alters', 'cfds_markets', 'cfds_positions', 'cfds_settings',
        'chat_escalations', 'chat_feedback', 'chat_messages', 'chat_personas', 'chat_sessions',
        'crm_action_items', 'crm_ai_briefings', 'crm_automation_logs', 'crm_automation_rules',
        'crm_client_profiles', 'crm_page_visits', 'crm_suggestion_activations',
        'crm_trade_suggestions', 'crm_user_notes',
        'crm_copilot_conversations', 'crm_copilot_messages', 'crm_copilot_actions',
        'kyc_data', 'notifications', 'office_locations',
        'options_automation_sessions', 'options_contracts', 'options_markets',
        'options_settings', 'options_transactions',
        'pairs', 'payment_wallets', 'payments', 'pending_trades', 'pending_withdrawals',
        'plans', 'platform',
        'support_mail_config', 'support_mail_contacts', 'support_mail_messages',
        'trades', 'transactions', 'usd_payment_methods', 'user_plans', 'users',
    ];

    private const FORBIDDEN_TABLES = [
        'user_otp', 'user_passkeys', 'passkey_challenges', 'telegram_message_map', 'telegram_topics',
        'extensions', 'extension_versions', 'ext_storage', 'phinxlog',
    ];

    private const TABLE_PERMS = [
        'payments'                    => ['view_payments', 'manage_deposits', 'manage_crm'],
        'pending_withdrawals'         => ['view_payments', 'manage_withdrawals', 'manage_crm'],
        'transactions'                => ['view_payments', 'manage_deposits', 'manage_withdrawals', 'view_users', 'manage_crm'],
        'payment_wallets'             => ['manage_payment_wallets', 'manage_platform_settings', 'view_payments'],
        'usd_payment_methods'         => ['manage_payment_wallets', 'manage_platform_settings', 'view_payments'],
        'bank_accounts'               => ['manage_bank_accounts', 'manage_payment_wallets', 'manage_platform_settings'],
        'support_mail_messages'       => ['mail_users', 'manage_crm', 'manage_platform_settings'],
        'support_mail_contacts'       => ['mail_users', 'manage_crm', 'manage_platform_settings'],
        'support_mail_config'         => ['manage_platform_settings', 'mail_users'],
        'options_automation_sessions' => ['view_bot_trades', 'manage_bot_trades', 'view_trades', 'manage_crm'],
        'options_contracts'           => ['view_trades', 'manage_trades', 'view_trade_stats', 'manage_crm'],
        'options_transactions'        => ['view_trades', 'manage_trades', 'view_payments', 'manage_crm'],
        'cfds_positions'              => ['view_trades', 'manage_trades', 'view_trade_stats', 'manage_crm'],
        'cfds_alters'                 => ['view_trades', 'manage_trades', 'view_alters', 'manage_alters'],
        'trades'                      => ['view_trades', 'manage_trades', 'view_trade_stats', 'manage_crm'],
        'pending_trades'              => ['view_trades', 'manage_trades', 'manage_crm'],
        'bot_trades'                  => ['view_bot_trades', 'manage_bot_trades', 'view_trade_stats', 'manage_crm'],
        'alter_trades'                => ['view_alters', 'manage_alters'],
        'crm_copilot_conversations'   => ['manage_crm', 'manage_admins'],
        'crm_copilot_messages'        => ['manage_crm', 'manage_admins'],
        'crm_copilot_actions'         => ['manage_crm', 'manage_admins'],
    ];

    private static function perm(array $permFlags, string $key): bool
    {
        return !empty($permFlags['is_superadmin']) || !empty($permFlags[$key]);
    }

    private static function anyPerm(array $permFlags, array $keys): bool
    {
        if (!empty($permFlags['is_superadmin'])) {
            return true;
        }
        foreach ($keys as $k) {
            if (!empty($permFlags[$k])) {
                return true;
            }
        }
        return false;
    }

    private static function isSensitiveCol(string $col): bool
    {
        return (bool)preg_match('/(password|secret|token|private_key|otp_2fa|passkey|_enc)$/i', $col);
    }

    public static function redactRow(array $row): array
    {
        $clean = [];
        foreach ($row as $k => $v) {
            if (is_string($k) && self::isSensitiveCol($k)) {
                $clean[$k] = ($v !== null && $v !== '') ? '[REDACTED]' : '';
            } elseif (is_string($v) && strlen($v) > 800) {
                $clean[$k] = substr($v, 0, 800) . '…[truncated]';
            } else {
                $clean[$k] = $v;
            }
        }
        return $clean;
    }

    private static function registerMentionedUser(array &$mentionedUsers, int $userId, string $name, string $email = '', float $wallet = 0.0, string $plan = ''): void
    {
        if ($userId <= 0) {
            return;
        }
        foreach ($mentionedUsers as $existing) {
            if ((int)$existing['user_id'] === $userId) {
                return;
            }
        }
        if (count($mentionedUsers) >= 12) {
            return;
        }
        $mentionedUsers[] = [
            'user_id'        => $userId,
            'name'           => trim($name) !== '' ? trim($name) : ($email !== '' ? $email : "User #{$userId}"),
            'email'          => $email,
            'wallet_balance' => round($wallet, 2),
            'active_plan'    => $plan,
        ];
    }

    public static function executeReadTool(string $toolName, array $args, array $permFlags, array &$mentionedUsers, array &$dataTables): array
    {
        try {
            switch ($toolName) {
                case 'run_readonly_analytics_query':
                    return self::runReadonlyAnalyticsQuery($args, $permFlags, $mentionedUsers, $dataTables);
                case 'search_users':
                    return self::searchUsers($args, $permFlags, $mentionedUsers);
                case 'get_user_full_dossier':
                    return self::getUserFullDossier($args, $permFlags, $mentionedUsers);
                case 'get_platform_overview_and_kpis':
                    return self::getPlatformOverviewAndKpis($args, $permFlags);
                case 'get_all_settings':
                    return self::getAllSettings($args, $permFlags);
                case 'get_pending_queues':
                    return self::getPendingQueues($args, $permFlags, $mentionedUsers);
                case 'get_trading_and_automation_data':
                    return self::getTradingAndAutomationData($args, $permFlags, $mentionedUsers, $dataTables);
                case 'get_communications':
                    return self::getCommunications($args, $permFlags, $mentionedUsers);
                default:
                    return ['ok' => false, 'error' => "Unknown read tool: {$toolName}"];
            }
        } catch (\Throwable $e) {
            error_log("AdminCopilotReadTools::{$toolName} error: " . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Strict read-only SQL Firewall for ad-hoc admin analytics.
     */
    public static function validateReadOnlySql(string $sql, array $permFlags): array
    {
        $trimmed = trim($sql);
        // Allow at most one trailing semicolon
        if (substr($trimmed, -1) === ';') {
            $trimmed = rtrim(substr($trimmed, 0, -1));
        }

        if ($trimmed === '') {
            return ['ok' => false, 'error' => 'SQL query cannot be empty.'];
        }
        if (strpos($trimmed, ';') !== false) {
            return ['ok' => false, 'error' => 'Multiple SQL statements are blocked.'];
        }
        if (preg_match('/(--|\/\*|\*\/|#)/', $trimmed)) {
            return ['ok' => false, 'error' => 'SQL comments are not allowed.'];
        }
        if (!preg_match('/^\s*(SELECT|WITH)\b/i', $trimmed)) {
            return ['ok' => false, 'error' => 'Only read-only SELECT or WITH queries are permitted.'];
        }

        // Strip single-quoted string literals before keyword/table checks
        $stripped = (string)preg_replace("/'(?:\\\\'|''|[^'])*'/", "''", $trimmed);

        $forbiddenPattern = '/\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE|RENAME|GRANT|REVOKE|LOCK|UNLOCK|CALL|EXECUTE|PREPARE|DEALLOCATE|BENCHMARK|SLEEP|HANDLER|DO|LOAD_FILE|OUTFILE|DUMPFILE|INFORMATION_SCHEMA|PERFORMANCE_SCHEMA)\b/i';
        if (preg_match($forbiddenPattern, $stripped, $m)) {
            return ['ok' => false, 'error' => "Forbidden SQL keyword detected: {$m[1]}."];
        }
        if (preg_match('/\b(LOAD\s+DATA|SHOW\s+GRANTS|SET\s+@|INTO\s+@)\b/i', $stripped, $m)) {
            return ['ok' => false, 'error' => "Forbidden SQL syntax detected: {$m[1]}."];
        }
        if (preg_match('/\b(mysql|sys)\s*\./i', $stripped, $m)) {
            return ['ok' => false, 'error' => 'System schema access is blocked.'];
        }

        // Collect CTE names declared in WITH clause so we don't reject them as tables
        $cteNames = [];
        if (preg_match_all('/\b(?:WITH|,)\s*`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s+AS\s*\(/i', $stripped, $cteMatches)) {
            foreach ($cteMatches[1] as $cte) {
                $cteNames[] = strtolower($cte);
            }
        }

        // Extract table names referenced in FROM / JOIN clauses
        $tables = [];
        if (preg_match_all('/\b(?:FROM|JOIN)\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?(?!\s*\()/i', $stripped, $matches)) {
            foreach ($matches[1] as $tbl) {
                $t = strtolower($tbl);
                if (in_array($t, $cteNames, true)) {
                    continue;
                }
                $tables[] = $t;
            }
        }

        foreach (array_unique($tables) as $t) {
            if (in_array($t, self::FORBIDDEN_TABLES, true)) {
                return ['ok' => false, 'error' => "Access to table '{$t}' is restricted for security."];
            }
            if (!in_array($t, self::ALLOWED_TABLES, true)) {
                return ['ok' => false, 'error' => "Table '{$t}' is not in the analytics allowlist."];
            }
            if (isset(self::TABLE_PERMS[$t]) && !self::anyPerm($permFlags, self::TABLE_PERMS[$t])) {
                return ['ok' => false, 'error' => "Permission denied for table '{$t}'."];
            }
        }

        // Auto-cap rows at 100 when no LIMIT exists and not purely aggregate query
        $finalSql = $trimmed;
        if (!preg_match('/\bLIMIT\s+\d+/i', $stripped)) {
            $isPureAggregate = preg_match('/\b(COUNT|SUM|AVG|MIN|MAX)\s*\(/i', $stripped) && !preg_match('/\bGROUP\s+BY\b/i', $stripped);
            if (!$isPureAggregate) {
                $finalSql .= ' LIMIT 100';
            }
        }

        return ['ok' => true, 'sql' => $finalSql, 'tables' => array_values(array_unique($tables))];
    }

    private static function runReadonlyAnalyticsQuery(array $args, array $permFlags, array &$mentionedUsers, array &$dataTables): array
    {
        $sql = (string)($args['sql'] ?? '');
        $purpose = trim((string)($args['purpose'] ?? 'Analytics query'));
        $tableTitle = trim((string)($args['table_title'] ?? ''));

        $check = self::validateReadOnlySql($sql, $permFlags);
        if (empty($check['ok'])) {
            return $check;
        }

        $conn = Database::ensureConnection();
        $res = $conn->query($check['sql']);
        if (!$res) {
            return ['ok' => false, 'error' => 'SQL error: ' . $conn->error];
        }

        $rows = [];
        $count = 0;
        while ($row = $res->fetch_assoc()) {
            $clean = self::redactRow($row);
            $rows[] = $clean;
            $count++;

            // Auto-register users found in query results
            $uid = isset($clean['user_id']) ? (int)$clean['user_id'] : ((isset($clean['id']) && (isset($clean['email']) || isset($clean['fname']))) ? (int)$clean['id'] : 0);
            if ($uid > 0 && (isset($clean['email']) || isset($clean['fname']) || isset($clean['name']))) {
                $name = (string)($clean['name'] ?? trim(($clean['fname'] ?? '') . ' ' . ($clean['lname'] ?? '')));
                self::registerMentionedUser(
                    $mentionedUsers,
                    $uid,
                    $name,
                    (string)($clean['email'] ?? ''),
                    (float)($clean['wallet_balance'] ?? 0),
                    (string)($clean['active_plan_slug'] ?? ($clean['plan_slug'] ?? ''))
                );
            }

            if ($count >= 100) {
                break;
            }
        }
        $res->free();

        if ($tableTitle !== '' && count($rows) >= 2 && count($rows) <= 25 && count($dataTables) < 3) {
            $dataTables[] = [
                'title'   => $tableTitle,
                'columns' => array_keys($rows[0]),
                'rows'    => $rows,
            ];
        }

        return [
            'ok'        => true,
            'purpose'   => $purpose,
            'row_count' => count($rows),
            'rows'      => $rows,
        ];
    }

    private static function searchUsers(array $args, array $permFlags, array &$mentionedUsers): array
    {
        if (!self::anyPerm($permFlags, ['view_users', 'manage_users', 'manage_crm'])) {
            return ['ok' => false, 'error' => 'Permission denied: view_users or manage_crm required.'];
        }
        $conn = Database::ensureConnection();
        $q = trim((string)($args['query'] ?? ''));
        $status = strtolower(trim((string)($args['status'] ?? 'all')));
        $kycFilter = strtolower(trim((string)($args['kyc_filter'] ?? 'all')));
        $planStatus = strtolower(trim((string)($args['plan_status'] ?? 'all')));
        $onlineOnly = !empty($args['online_only']);
        $limit = max(1, min(50, (int)($args['limit'] ?? 15)));
        $cutoff = OnlineActivityService::getCutoffUtc();

        $where = ["u.role = 'user'"];
        $types = '';
        $params = [];

        if ($q !== '') {
            if (ctype_digit($q)) {
                $where[] = "(u.id = ? OR u.phone LIKE ? OR u.email LIKE ?)";
                $types .= 'iss';
                $like = '%' . $q . '%';
                $params[] = (int)$q;
                $params[] = $like;
                $params[] = $like;
            } else {
                $where[] = "(CONCAT(COALESCE(u.fname,''), ' ', COALESCE(u.lname,'')) LIKE ? OR u.fname LIKE ? OR u.lname LIKE ? OR u.email LIKE ? OR u.phone LIKE ? OR u.reg_country LIKE ?)";
                $like = '%' . $q . '%';
                $types .= 'ssssss';
                array_push($params, $like, $like, $like, $like, $like, $like);
            }
        }
        if (empty($args['include_excluded'])) {
            $where[] = "COALESCE(u.excluded_from_system, 0) = 0";
        }
        if (in_array($status, ['active', 'suspended', 'closed'], true)) {
            $where[] = "u.status = ?";
            $types .= 's';
            $params[] = $status;
        }
        switch ($kycFilter) {
            case 'basic_completed':
                $where[] = "u.basic_kyc_completed = 1";
                break;
            case 'poi_verified':
                $where[] = "u.poi_status = 'verified'";
                break;
            case 'poi_pending':
                $where[] = "u.poi_status = 'unverified' AND u.poi_submitted_at IS NOT NULL";
                break;
            case 'poa_verified':
                $where[] = "u.poa_status = 'verified'";
                break;
            case 'poa_pending':
                $where[] = "u.poa_status = 'unverified' AND u.poa_submitted_at IS NOT NULL";
                break;
            case 'full_verified':
                $where[] = "u.basic_kyc_completed = 1 AND u.poi_status = 'verified' AND u.poa_status = 'verified'";
                break;
            case 'unverified':
                $where[] = "(u.basic_kyc_completed = 0 OR u.poi_status != 'verified' OR u.poa_status != 'verified')";
                break;
        }
        if (in_array($planStatus, ['none', 'active', 'expiring_soon', 'expired'], true)) {
            $where[] = "COALESCE(p.plan_status, 'none') = ?";
            $types .= 's';
            $params[] = $planStatus;
        }
        if ($onlineOnly) {
            $where[] = "EXISTS (SELECT 1 FROM accounts a WHERE a.user_id = u.id AND a.online_status = 'online' AND a.last_heartbeat > '{$cutoff}')";
        }

        $sql = "SELECT
                    u.id AS user_id,
                    u.fname, u.lname, u.email, u.phone, u.reg_country, u.status,
                    COALESCE(u.excluded_from_system, 0) AS excluded_from_system,
                    u.wallet_balance, u.first_deposit, u.date_registered,
                    u.basic_kyc_completed, u.poi_status, u.poa_status, u.tax_info_required, u.tax_info_filled,
                    COALESCE(p.lifecycle_stage, 'new_lead') AS lifecycle_stage,
                    p.active_plan_slug,
                    COALESCE(p.plan_status, 'none') AS plan_status,
                    p.plan_readiness_score,
                    p.net_deposits,
                    (SELECT MAX(CASE WHEN a.online_status = 'online' AND a.last_heartbeat > '{$cutoff}' THEN 1 ELSE 0 END)
                     FROM accounts a WHERE a.user_id = u.id) AS is_online
                FROM users u
                LEFT JOIN crm_client_profiles p ON p.user_id = u.id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY is_online DESC, u.id DESC
                LIMIT {$limit}";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return ['ok' => false, 'error' => 'Query preparation failed: ' . $conn->error];
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $users = [];
        while ($row = $res->fetch_assoc()) {
            $row['user_id'] = (int)$row['user_id'];
            $row['wallet_balance'] = round((float)$row['wallet_balance'], 2);
            $row['net_deposits'] = round((float)($row['net_deposits'] ?? 0), 2);
            $row['is_online'] = !empty($row['is_online']);
            $users[] = $row;
            self::registerMentionedUser(
                $mentionedUsers,
                $row['user_id'],
                trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? '')),
                (string)($row['email'] ?? ''),
                $row['wallet_balance'],
                (string)($row['active_plan_slug'] ?? '')
            );
        }
        $stmt->close();

        return ['ok' => true, 'count' => count($users), 'users' => $users];
    }

    private static function getUserFullDossier(array $args, array $permFlags, array &$mentionedUsers): array
    {
        if (!self::anyPerm($permFlags, ['view_users', 'manage_users', 'manage_crm'])) {
            return ['ok' => false, 'error' => 'Permission denied: view_users or manage_crm required.'];
        }
        $userId = (int)($args['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'Valid user_id is required.'];
        }

        $conn = Database::ensureConnection();
        $c360 = CrmProfileService::getClient360($userId);
        $kycSummary = KycService::getUserKycSummary($userId);

        $user = $c360['user'] ?? [];
        $profile = $c360['profile'] ?? [];
        self::registerMentionedUser(
            $mentionedUsers,
            $userId,
            trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? '')),
            (string)($user['email'] ?? ''),
            (float)($profile['wallet_balance'] ?? 0),
            (string)($profile['active_plan_slug'] ?? '')
        );

        // Trade accounts
        $accounts = [];
        $aRes = $conn->query("SELECT id, id_hash, type, service, balance, leverage, status, online_status, last_activity, last_heartbeat FROM accounts WHERE user_id = {$userId}");
        if ($aRes) {
            while ($r = $aRes->fetch_assoc()) $accounts[] = $r;
        }

        // All user plans
        $userPlans = [];
        $upRes = $conn->query("SELECT id, id_hash, plan_slug, funded_amount, balance, profit, daily_profit_min, daily_profit_max, status, purchased_at, expires_at, closed_at FROM user_plans WHERE user_id = {$userId} ORDER BY id DESC LIMIT 20");
        if ($upRes) {
            while ($r = $upRes->fetch_assoc()) $userPlans[] = $r;
        }

        // Options automation sessions
        $automationSessions = [];
        $totalAutomationProfit = 0.0;
        $totalAutomationContracts = 0;
        $auRes = $conn->query("SELECT id, user_plan_id, plan_hash, plan_slug, symbol, status, max_stake, target_daily_pct, funded_snapshot, daily_target_amount, period_target_profit, period_realized_profit, realized_profit, contracts_count, created_at, updated_at FROM options_automation_sessions WHERE user_id = {$userId} ORDER BY id DESC");
        if ($auRes) {
            while ($r = $auRes->fetch_assoc()) {
                $totalAutomationProfit += (float)($r['realized_profit'] ?? 0);
                $totalAutomationContracts += (int)($r['contracts_count'] ?? 0);
                $automationSessions[] = $r;
            }
        }

        // Options contracts aggregate
        $optRes = $conn->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count,
            SUM(CASE WHEN status = 'won' THEN 1 ELSE 0 END) AS won_count,
            SUM(CASE WHEN status = 'lost' THEN 1 ELSE 0 END) AS lost_count,
            COALESCE(SUM(stake), 0) AS total_stake,
            COALESCE(SUM(pnl), 0) AS total_pnl,
            COALESCE(SUM(CASE WHEN automation_session_id IS NOT NULL THEN pnl ELSE 0 END), 0) AS automation_contracts_pnl,
            COALESCE(SUM(CASE WHEN account_type = 'real' THEN pnl ELSE 0 END), 0) AS real_pnl,
            COALESCE(SUM(CASE WHEN account_type = 'plan' THEN pnl ELSE 0 END), 0) AS plan_pnl
            FROM options_contracts WHERE user_id = {$userId}");
        $optionsStats = $optRes ? $optRes->fetch_assoc() : [];

        // CFDs positions aggregate
        $cfdRes = $conn->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count,
            SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_count,
            COALESCE(SUM(pnl), 0) AS net_pnl
            FROM cfds_positions WHERE user_id = {$userId}");
        $cfdsStats = $cfdRes ? $cfdRes->fetch_assoc() : [];

        // Legacy trades & bot_trades aggregates
        $trRes = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(profit), 0) AS total_profit FROM trades WHERE userid = {$userId}");
        $legacyTradesStats = $trRes ? $trRes->fetch_assoc() : [];
        $btRes = $conn->query("SELECT COUNT(*) AS total, COALESCE(SUM(stake), 0) AS total_stake, COALESCE(SUM(profit), 0) AS total_profit FROM bot_trades WHERE userid = {$userId}");
        $legacyBotStats = $btRes ? $btRes->fetch_assoc() : [];

        // Recent payments & pending withdrawals
        $recentPayments = [];
        $pRes = $conn->query("SELECT id, method, tx_ref, amount, amount_settled, coin, network, status, date FROM payments WHERE user_id = {$userId} ORDER BY id DESC LIMIT 10");
        if ($pRes) {
            while ($r = $pRes->fetch_assoc()) $recentPayments[] = $r;
        }
        $pendingWds = [];
        $wRes = $conn->query("SELECT id, payment_ref, amount, coin, network, address, bank_name, account_number, date FROM pending_withdrawals WHERE user_id = {$userId} ORDER BY id DESC LIMIT 10");
        if ($wRes) {
            while ($r = $wRes->fetch_assoc()) $pendingWds[] = $r;
        }

        return [
            'ok'                         => true,
            'user'                       => self::redactRow($user),
            'crm_profile'                => $profile,
            'kyc_summary'                => $kycSummary,
            'accounts'                   => $accounts,
            'user_plans'                 => $userPlans,
            'automation_summary'         => [
                'sessions_count'        => count($automationSessions),
                'total_realized_profit' => round($totalAutomationProfit, 2),
                'total_contracts'       => $totalAutomationContracts,
                'sessions'              => $automationSessions,
            ],
            'options_contracts_summary'  => $optionsStats,
            'cfds_positions_summary'     => $cfdsStats,
            'legacy_trades_summary'      => $legacyTradesStats,
            'legacy_bot_trades_summary'  => $legacyBotStats,
            'recent_payments'            => $recentPayments,
            'pending_withdrawals'        => $pendingWds,
            'pending_reviews'            => $c360['pending_reviews'] ?? [],
            'recent_emails'              => array_slice($c360['comms']['emails'] ?? [], 0, 5),
            'recent_chats'               => array_slice($c360['comms']['chats'] ?? [], 0, 4),
            'recent_pages'               => array_slice($c360['pages']['visits'] ?? [], 0, 10),
            'admin_notes'                => array_slice($c360['notes'] ?? [], 0, 8),
        ];
    }

    private static function getPlatformOverviewAndKpis(array $args, array $permFlags): array
    {
        $conn = Database::ensureConnection();
        $days = max(1, min(365, (int)($args['days'] ?? 30)));
        $kpis = CrmProfileService::getSalesRetentionKpis($days);

        // Detailed KYC completion breakdown
        $kycRes = $conn->query("SELECT
            COUNT(*) AS total_users,
            SUM(CASE WHEN basic_kyc_completed = 1 THEN 1 ELSE 0 END) AS basic_kyc_completed,
            SUM(CASE WHEN poi_status = 'verified' THEN 1 ELSE 0 END) AS poi_verified,
            SUM(CASE WHEN poi_status = 'unverified' AND poi_submitted_at IS NOT NULL THEN 1 ELSE 0 END) AS poi_pending,
            SUM(CASE WHEN poi_status = 'reverification' THEN 1 ELSE 0 END) AS poi_reverification,
            SUM(CASE WHEN poa_status = 'verified' THEN 1 ELSE 0 END) AS poa_verified,
            SUM(CASE WHEN poa_status = 'unverified' AND poa_submitted_at IS NOT NULL THEN 1 ELSE 0 END) AS poa_pending,
            SUM(CASE WHEN poa_status = 'reverification' THEN 1 ELSE 0 END) AS poa_reverification,
            SUM(CASE WHEN basic_kyc_completed = 1 AND poi_status = 'verified' AND poa_status = 'verified' THEN 1 ELSE 0 END) AS full_kyc_verified,
            SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) AS suspended_users,
            SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) AS closed_users
            FROM users WHERE role = 'user' AND COALESCE(excluded_from_system, 0) = 0");
        $kycBreakdown = $kycRes ? $kycRes->fetch_assoc() : [];

        // Options & Automation
        $autoStats = OptionsAutomationService::getAdminAutomations(['limit' => 1])['stats'] ?? [];
        $optRes = $conn->query("SELECT
            COUNT(*) AS total_contracts,
            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_contracts,
            COALESCE(SUM(pnl), 0) AS total_pnl,
            COALESCE(SUM(CASE WHEN account_type = 'real' THEN pnl ELSE 0 END), 0) AS real_pnl,
            COALESCE(SUM(CASE WHEN account_type = 'plan' THEN pnl ELSE 0 END), 0) AS plan_pnl
            FROM options_contracts");
        $optStats = $optRes ? $optRes->fetch_assoc() : [];

        // CFDs
        $cfdRes = $conn->query("SELECT
            COUNT(*) AS total_positions,
            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_positions,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_positions,
            COALESCE(SUM(CASE WHEN status = 'closed' THEN pnl ELSE 0 END), 0) AS closed_pnl
            FROM cfds_positions");
        $cfdStats = $cfdRes ? $cfdRes->fetch_assoc() : [];

        // Online count (authoritative TTL)
        $cutoff = OnlineActivityService::getCutoffUtc();
        $onRes = $conn->query("SELECT COUNT(DISTINCT user_id) AS c FROM accounts WHERE online_status = 'online' AND last_heartbeat > '{$cutoff}'");
        $onlineCount = $onRes ? (int)($onRes->fetch_assoc()['c'] ?? 0) : 0;

        // Escalations & support mail
        $escRes = $conn->query("SELECT COUNT(*) AS c FROM chat_escalations WHERE status IN ('open','pending','claimed')");
        $openEscalations = $escRes ? (int)($escRes->fetch_assoc()['c'] ?? 0) : 0;

        $mailSummary = [];
        try {
            $mailSummary = SupportMailService::getSummary();
        } catch (\Throwable $e) {
            $mailSummary = ['error' => $e->getMessage()];
        }

        $serverStatus = AdminCopilotActionTools::captureServiceCall(fn() => ServerController::getServerStatus());

        return [
            'ok'                    => true,
            'period_days'           => $days,
            'sales_retention_kpis'  => $kpis,
            'kyc_breakdown'         => $kycBreakdown,
            'online_users_now'      => $onlineCount,
            'options_enabled'       => PlatformService::isOptionsEnabled(true),
            'cfds_enabled'          => PlatformService::isCfdsEnabled(true),
            'options_automations'   => $autoStats,
            'options_contracts'     => $optStats,
            'cfds_positions'        => $cfdStats,
            'open_chat_escalations' => $openEscalations,
            'support_mail_summary'  => $mailSummary,
            'websocket_server'      => $serverStatus['data'] ?? ['running' => false],
        ];
    }

    private static function getAllSettings(array $args, array $permFlags): array
    {
        $section = strtolower(trim((string)($args['section'] ?? 'all')));
        $conn = Database::ensureConnection();
        $out = ['ok' => true, 'section' => $section];

        $want = fn(string $s) => ($section === 'all' || $section === $s);

        if ($want('platform')) {
            $out['platform'] = PlatformService::fetchAllSettings(true);
        }
        if ($want('kyc')) {
            $out['kyc'] = KycService::fetchAllKycConfig();
        }
        if ($want('plans')) {
            $out['plans'] = PlanService::getAllPlans(false);
        }
        if ($want('options')) {
            $out['options_settings'] = OptionsMarketService::getGlobalSettings();
            $out['options_markets'] = OptionsMarketService::getAllMarkets(true);
        }
        if ($want('cfds')) {
            $out['cfds_settings'] = CfdsMarketService::getGlobalSettings();
            $out['cfds_markets'] = CfdsMarketService::getAllMarkets(true);
        }
        if ($want('payment_methods')) {
            $out['crypto_wallets'] = PaymentWalletsService::getAllWallets(true, false);
            $out['usd_payment_methods'] = UsdPaymentMethodsService::getAll(true);
            $out['bank_accounts'] = BankAccountsService::getAllBankAccounts(true);
        }
        if ($want('office_locations')) {
            $out['office_locations'] = OfficeLocationService::getAllLocations(true);
        }
        if ($want('support_mail')) {
            $out['support_mail_config'] = SupportMailService::getConfig(false);
        }
        if ($want('mail_smtp')) {
            if (self::perm($permFlags, 'manage_platform_settings')) {
                $smtp = MailManagerService::getMailSettings();
                if (isset($smtp['password'])) {
                    $smtp['password'] = $smtp['password'] !== '' ? '[CONFIGURED]' : '';
                }
                $out['transactional_mail_smtp'] = $smtp;
            } else {
                $out['transactional_mail_smtp'] = ['restricted' => 'Requires manage_platform_settings'];
            }
        }
        if ($want('api_keys')) {
            if (self::perm($permFlags, 'manage_keys')) {
                $out['api_keys_configured'] = ApiKeysService::getApiKeys();
            } else {
                $out['api_keys_configured'] = ['restricted' => 'Requires manage_keys'];
            }
        }
        if ($want('telegram')) {
            if (self::perm($permFlags, 'manage_keys')) {
                $out['telegram'] = TelegramService::getAdminInfo();
            } else {
                $out['telegram'] = ['restricted' => 'Requires manage_keys'];
            }
        }
        if ($want('paymento')) {
            $out['paymento'] = ['configured' => PaymentoService::isConfigured()];
        }
        if ($want('crm_rules')) {
            $out['crm_automation_rules'] = CrmAutomationService::getRules();
        }
        if ($want('chat_personas')) {
            $out['chat_personas'] = ChatService::getPersonas();
        }
        if ($want('admins')) {
            if (self::perm($permFlags, 'manage_admins')) {
                $admins = [];
                $r = $conn->query("SELECT id, role, fname, lname, email, permissions, status, date_registered FROM users WHERE role IN ('admin','superadmin') ORDER BY id ASC");
                if ($r) {
                    while ($row = $r->fetch_assoc()) {
                        $row['permissions'] = is_string($row['permissions']) ? (json_decode($row['permissions'], true) ?: []) : $row['permissions'];
                        $admins[] = $row;
                    }
                }
                $out['admins'] = $admins;
                $out['available_permissions'] = PermissionService::getAllPermissions();
            } else {
                $out['admins'] = ['restricted' => 'Requires manage_admins'];
            }
        }
        if ($want('server')) {
            $srv = AdminCopilotActionTools::captureServiceCall(fn() => ServerController::getServerStatus());
            $out['websocket_server'] = $srv['data'] ?? ['running' => false];
        }
        if ($want('pairs')) {
            $pairs = AdminCopilotActionTools::captureServiceCall(fn() => PairsService::getAllPairs());
            $out['legacy_pairs'] = $pairs['data'] ?? [];
        }

        return $out;
    }

    private static function getPendingQueues(array $args, array $permFlags, array &$mentionedUsers): array
    {
        $conn = Database::ensureConnection();
        $type = strtolower(trim((string)($args['type'] ?? 'all')));
        $limit = max(1, min(50, (int)($args['limit'] ?? 20)));
        $want = fn(string $t) => ($type === 'all' || $type === $t);
        $out = ['ok' => true];

        if ($want('deposits') && self::anyPerm($permFlags, ['manage_deposits', 'view_payments', 'manage_crm'])) {
            $deps = [];
            $r = $conn->query("SELECT p.id, p.user_id, u.fname, u.lname, u.email, p.method, p.tx_ref, p.amount, p.coin, p.network, p.proof, p.date
                FROM payments p LEFT JOIN users u ON u.id = p.user_id
                WHERE p.status = 'pending' ORDER BY p.id DESC LIMIT {$limit}");
            if ($r) {
                while ($row = $r->fetch_assoc()) {
                    $deps[] = $row;
                    self::registerMentionedUser($mentionedUsers, (int)$row['user_id'], trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? '')), (string)($row['email'] ?? ''));
                }
            }
            $out['pending_deposits'] = $deps;
        }

        if ($want('withdrawals') && self::anyPerm($permFlags, ['manage_withdrawals', 'view_payments', 'manage_crm'])) {
            $wds = [];
            $r = $conn->query("SELECT w.id, w.user_id, u.fname, u.lname, u.email, w.payment_ref, w.amount, w.coin, w.network, w.address, w.bank_name, w.account_name, w.account_number, w.upi_id, w.date
                FROM pending_withdrawals w LEFT JOIN users u ON u.id = w.user_id
                ORDER BY w.id DESC LIMIT {$limit}");
            if ($r) {
                while ($row = $r->fetch_assoc()) {
                    $wds[] = $row;
                    self::registerMentionedUser($mentionedUsers, (int)$row['user_id'], trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? '')), (string)($row['email'] ?? ''));
                }
            }
            $out['pending_withdrawals'] = $wds;
        }

        if ($want('kyc') && self::anyPerm($permFlags, ['manage_users', 'view_users', 'manage_crm'])) {
            $kycs = [];
            $r = $conn->query("SELECT id AS user_id, fname, lname, email, poi_type, poi_country, poi_status, poi_submitted_at, poa_method, poa_address, poa_status, poa_submitted_at
                FROM users
                WHERE role = 'user' AND ((poi_status = 'unverified' AND poi_submitted_at IS NOT NULL) OR (poa_status = 'unverified' AND poa_submitted_at IS NOT NULL))
                ORDER BY COALESCE(poi_submitted_at, poa_submitted_at) DESC LIMIT {$limit}");
            if ($r) {
                while ($row = $r->fetch_assoc()) {
                    $kycs[] = $row;
                    self::registerMentionedUser($mentionedUsers, (int)$row['user_id'], trim(($row['fname'] ?? '') . ' ' . ($row['lname'] ?? '')), (string)($row['email'] ?? ''));
                }
            }
            $out['pending_kyc'] = $kycs;
        }

        if ($want('escalations') && self::perm($permFlags, 'manage_crm')) {
            $out['open_escalations'] = ChatService::getOpenEscalations($limit);
        }

        if ($want('unread_mail') && self::anyPerm($permFlags, ['mail_users', 'manage_crm', 'manage_platform_settings'])) {
            $out['unread_support_mail'] = SupportMailService::listMessages([
                'folder' => 'inbox',
                'unread_only' => true,
                'limit' => $limit,
            ]);
        }

        if ($want('action_items') && self::perm($permFlags, 'manage_crm')) {
            $items = [];
            $r = $conn->query("SELECT ai.id, ai.user_id, u.fname, u.lname, u.email, ai.source_type, ai.priority, ai.title, ai.summary, ai.status, ai.created_at
                FROM crm_action_items ai LEFT JOIN users u ON u.id = ai.user_id
                WHERE ai.status = 'open' ORDER BY ai.priority_score DESC, ai.id DESC LIMIT {$limit}");
            if ($r) {
                while ($row = $r->fetch_assoc()) $items[] = $row;
            }
            $out['open_crm_action_items'] = $items;
        }

        return $out;
    }

    private static function getTradingAndAutomationData(array $args, array $permFlags, array &$mentionedUsers, array &$dataTables): array
    {
        $conn = Database::ensureConnection();
        $module = strtolower(trim((string)($args['module'] ?? 'options_automations')));
        $userId = isset($args['user_id']) ? (int)$args['user_id'] : 0;
        $status = (string)($args['status'] ?? 'all');
        $symbol = (string)($args['symbol'] ?? '');
        $search = (string)($args['search'] ?? '');
        $limit = max(1, min(100, (int)($args['limit'] ?? 25)));

        switch ($module) {
            case 'options_automations':
                $res = OptionsAutomationService::getAdminAutomations([
                    'status' => $status,
                    'q'      => $search ?: $symbol,
                    'limit'  => $limit,
                ]);
                if ($userId > 0 && !empty($res['automations'])) {
                    $res['automations'] = array_values(array_filter($res['automations'], fn($a) => (int)$a['user_id'] === $userId));
                }
                foreach (($res['automations'] ?? []) as $a) {
                    self::registerMentionedUser($mentionedUsers, (int)($a['user_id'] ?? 0), trim(($a['fname'] ?? '') . ' ' . ($a['lname'] ?? '')), (string)($a['user_email'] ?? ''), 0, (string)($a['plan_slug'] ?? ''));
                }
                return ['ok' => true, 'module' => $module, 'data' => $res];

            case 'options_contracts':
                $res = OptionsTradeService::getAdminContracts([
                    'status' => $status,
                    'symbol' => $symbol,
                    'q'      => $search,
                    'limit'  => $limit,
                ]);
                if ($userId > 0 && !empty($res['contracts'])) {
                    $res['contracts'] = array_values(array_filter($res['contracts'], fn($c) => (int)$c['user_id'] === $userId));
                }
                return ['ok' => true, 'module' => $module, 'data' => $res];

            case 'options_statement':
                return ['ok' => true, 'module' => $module, 'data' => OptionsTradeService::getAdminStatement(['q' => $search, 'limit' => $limit])];

            case 'cfds_positions':
                $res = CfdsTradeService::getAdminPositions([
                    'status' => $status,
                    'symbol' => $symbol,
                    'q'      => $search,
                    'limit'  => $limit,
                ]);
                if ($userId > 0 && !empty($res['positions'])) {
                    $res['positions'] = array_values(array_filter($res['positions'], fn($p) => (int)$p['user_id'] === $userId));
                }
                return ['ok' => true, 'module' => $module, 'data' => $res];

            case 'cfds_alters':
                return ['ok' => true, 'module' => $module, 'data' => CfdsAlterService::getAlters(['symbol' => $symbol, 'q' => $search, 'limit' => $limit])];

            case 'legacy_trades':
                $where = $userId > 0 ? "WHERE t.userid = {$userId}" : '';
                $rows = [];
                $r = $conn->query("SELECT t.id, t.userid AS user_id, u.fname, u.lname, u.email, t.ref, t.pair, t.type, t.margin, t.lot, t.leverage, t.profit, t.trade_acc, t.close_reason, t.date, t.close_date FROM trades t LEFT JOIN users u ON u.id = t.userid {$where} ORDER BY t.id DESC LIMIT {$limit}");
                if ($r) while ($row = $r->fetch_assoc()) $rows[] = $row;
                return ['ok' => true, 'module' => $module, 'rows' => $rows];

            case 'bot_trades':
                $where = $userId > 0 ? "WHERE b.userid = {$userId}" : '';
                $rows = [];
                $r = $conn->query("SELECT b.id, b.userid AS user_id, u.fname, u.lname, u.email, b.ref, b.trade_acc, b.stake, b.profit, b.increment_rate, b.is_paused, b.start_time, b.close_time FROM bot_trades b LEFT JOIN users u ON u.id = b.userid {$where} ORDER BY b.id DESC LIMIT {$limit}");
                if ($r) while ($row = $r->fetch_assoc()) $rows[] = $row;
                return ['ok' => true, 'module' => $module, 'rows' => $rows];

            case 'trade_alters':
                $cap = AdminCopilotActionTools::captureServiceCall(fn() => TradeAlterService::getAllAlters());
                return ['ok' => true, 'module' => $module, 'data' => $cap['data'] ?? []];

            case 'trade_suggestions':
                return ['ok' => true, 'module' => $module, 'suggestions' => CrmSuggestionService::getAllSuggestions($status ?: 'all')];

            default:
                return ['ok' => false, 'error' => "Unknown trading module: {$module}"];
        }
    }

    private static function getCommunications(array $args, array $permFlags, array &$mentionedUsers): array
    {
        $conn = Database::ensureConnection();
        $channel = strtolower(trim((string)($args['channel'] ?? 'support_mail')));
        $userId = isset($args['user_id']) ? (int)$args['user_id'] : 0;
        $sessionId = isset($args['session_id']) ? (int)$args['session_id'] : 0;
        $messageId = isset($args['message_id']) ? (int)$args['message_id'] : 0;
        $folder = (string)($args['folder'] ?? 'inbox');
        $search = (string)($args['search'] ?? '');
        $limit = max(1, min(50, (int)($args['limit'] ?? 20)));

        switch ($channel) {
            case 'support_mail':
                if (!self::anyPerm($permFlags, ['mail_users', 'manage_crm', 'manage_platform_settings'])) {
                    return ['ok' => false, 'error' => 'Permission denied for support mail.'];
                }
                return ['ok' => true, 'data' => SupportMailService::listMessages([
                    'folder'  => $folder,
                    'search'  => $search,
                    'user_id' => $userId ?: null,
                    'limit'   => $limit,
                ])];

            case 'mail_thread':
                if (!self::anyPerm($permFlags, ['mail_users', 'manage_crm', 'manage_platform_settings'])) {
                    return ['ok' => false, 'error' => 'Permission denied for support mail.'];
                }
                return ['ok' => true, 'thread' => SupportMailService::getThread($messageId)];

            case 'chat_sessions':
                if (!self::perm($permFlags, 'manage_crm')) {
                    return ['ok' => false, 'error' => 'Permission denied: manage_crm required.'];
                }
                $convs = ChatService::getAdminConversations($limit);
                if ($userId > 0) {
                    $convs = array_values(array_filter($convs, fn($c) => (int)($c['user_id'] ?? 0) === $userId));
                }
                return ['ok' => true, 'sessions' => $convs];

            case 'chat_messages':
                if (!self::perm($permFlags, 'manage_crm')) {
                    return ['ok' => false, 'error' => 'Permission denied: manage_crm required.'];
                }
                return ['ok' => true, 'messages' => ChatService::getSessionMessages($sessionId, $limit)];

            case 'escalations':
                if (!self::perm($permFlags, 'manage_crm')) {
                    return ['ok' => false, 'error' => 'Permission denied: manage_crm required.'];
                }
                return ['ok' => true, 'escalations' => ChatService::getOpenEscalations($limit)];

            case 'notifications':
                $where = $userId > 0 ? "WHERE n.user_id = {$userId}" : '';
                $rows = [];
                $r = $conn->query("SELECT n.id, n.user_id, u.email, n.type, n.title, n.message, n.is_read, n.created_at FROM notifications n LEFT JOIN users u ON u.id = n.user_id {$where} ORDER BY n.id DESC LIMIT {$limit}");
                if ($r) while ($row = $r->fetch_assoc()) $rows[] = $row;
                return ['ok' => true, 'notifications' => $rows];

            case 'activity':
                $where = $userId > 0 ? "WHERE a.user_id = {$userId}" : '';
                $rows = [];
                $r = $conn->query("SELECT a.id, a.user_id, u.email, a.action, a.browser, a.country, a.ip_address, a.status, a.date FROM activity a LEFT JOIN users u ON u.id = a.user_id {$where} ORDER BY a.id DESC LIMIT {$limit}");
                if ($r) while ($row = $r->fetch_assoc()) $rows[] = $row;
                return ['ok' => true, 'activity' => $rows];

            default:
                return ['ok' => false, 'error' => "Unknown channel: {$channel}"];
        }
    }
}
