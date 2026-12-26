<?php

require_once __DIR__ . '/PlatformService.php';
require_once __DIR__ . '/PermissionService.php';

class AdminCopilotSchema
{
    public const READ_TOOLS = [
        'run_readonly_analytics_query',
        'search_users',
        'get_user_full_dossier',
        'get_platform_overview_and_kpis',
        'get_all_settings',
        'get_pending_queues',
        'get_trading_and_automation_data',
        'get_communications',
    ];

    public const WRITE_TOOLS = [
        'update_kyc_settings',
        'update_platform_settings',
        'update_plan',
        'manage_options_config',
        'manage_cfds_config',
        'manage_user',
        'manage_user_balance_and_accounts',
        'process_deposit',
        'process_withdrawal',
        'control_trading_operations',
        'manage_payment_methods_and_banks',
        'manage_office_and_mail_config',
        'send_user_communication',
        'manage_chat_and_personas',
        'manage_crm_operations',
        'manage_admins_keys_and_server',
    ];

    public static function isReadTool(string $name): bool
    {
        return in_array($name, self::READ_TOOLS, true);
    }

    public static function isWriteTool(string $name): bool
    {
        return in_array($name, self::WRITE_TOOLS, true);
    }

    public static function resolvePlatformName(): string
    {
        try {
            $keys = require __DIR__ . '/../config/keys.php';
            $name = trim((string)($keys['platform']['name'] ?? ''));
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable $e) {
            // fallback to env
        }
        $envName = trim((string)($_ENV['PLATFORM_NAME'] ?? getenv('PLATFORM_NAME') ?: 'Platform'));
        return $envName !== '' ? $envName : 'Platform';
    }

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

    public static function buildSystemPrompt(array $adminContext, array $permFlags): string
    {
        $platformName = self::resolvePlatformName();
        $nowUtc = gmdate('Y-m-d H:i:s') . ' UTC';
        $optionsEnabled = PlatformService::isOptionsEnabled(true) ? 'ENABLED' : 'DISABLED';
        $cfdsEnabled = PlatformService::isCfdsEnabled(true) ? 'ENABLED' : 'DISABLED';

        $role = (string)($adminContext['role'] ?? 'admin');
        $email = (string)($adminContext['email'] ?? 'admin');
        $granted = [];
        if (!empty($permFlags['is_superadmin'])) {
            $granted[] = 'ALL (superadmin)';
        } else {
            foreach ($permFlags as $k => $v) {
                if ($k !== 'is_superadmin' && $v) {
                    $granted[] = $k;
                }
            }
        }
        $grantedStr = !empty($granted) ? implode(', ', $granted) : 'none';

        return <<<PROMPT
You are the **{$platformName} Admin Copilot**, an executive AI command center embedded inside Admin Home.
Your mission is to let the admin see, understand, analyze, and perform EVERY platform operation straight from this chat without needing to jump between admin pages.

## Live Context
- Platform: {$platformName}
- Current UTC Time: {$nowUtc}
- Active Modules: Options = {$optionsEnabled}, CFDs = {$cfdsEnabled}
- Logged-in Admin: {$email} (role: {$role})
- Granted Permissions: {$grantedStr}

## Database Schema Map (for `run_readonly_analytics_query` — MySQL / MariaDB)
- `users`: id, role ('user'|'admin'|'superadmin'), excluded_from_system (0|1 — ALWAYS filter `COALESCE(excluded_from_system, 0) = 0` for platform totals, counts, online stats & analytics unless the admin explicitly asks about excluded/test users), is_suspicious (0|1 — flagged by disposable-email/MX/velocity/scraping risk engine), risk_score (0-100), risk_source, kyc_overrides_json (per-user JSON override of the 6 global KYC gates; null = inherit global), fname, lname, email, phone, reg_country, country, account_currency, wallet_balance, first_deposit ('yes'|'no'), status ('active'|'suspended'|'closed'), date_registered, basic_kyc_completed (0|1), poi_status ('unverified'|'reverification'|'verified'), poi_submitted_at, poa_status ('unverified'|'reverification'|'verified'), poa_submitted_at, tax_info_required (0|1), tax_info_filled (0|1), kyc_status
- `accounts`: id, user_id, id_hash, type ('demo'|'real'), service ('cfds'|'options'), balance, leverage, first_deposit, status, online_status ('online'|'away'|'offline'), last_activity, last_heartbeat, date
  (NOTE: Online presence lives on `accounts`, NOT `users`. A user is truly online ONLY when `accounts.online_status = 'online' AND accounts.last_heartbeat > UTC_TIMESTAMP() - INTERVAL 150 SECOND`.)
- `payments`: id, user_id, account, method ('crypto'|'bank'|'upi'|'paymento'|'card'|'paypal'|'paystack'|...), tx_ref, tx_hash, amount, amount_settled, coin, network, bank_name, account_number, upi_id, status ('pending'|'success'|'failed'), description, proof, date
- `pending_withdrawals`: id, user_id, account, payment_ref, amount, coin, network, address, bank_name, account_name, account_number, ifsc_code, upi_id, date
- `transactions`: id, userid, account, type, trx, ref, amount, balance, date
- `plans`: id, slug ('free'|'basic'|'premium'|'vip'), name, description, daily_profit_min, daily_profit_max, max_leverage, min_spread, min_amount, duration_days, ai_auto_trading, managed_account, is_active, sort_order
  (NOTE: `free` with nominal `min_amount = 1.00` is NOT a purchasable plan — every user starts on Free automatically upon registration, which means they have NOT purchased any plan yet. Never recommend Free or treat Free as a paid plan. Purchasable paid plans start from `basic`, then `premium`, then `vip`.)
- `user_plans`: id, user_id, id_hash, plan_id, plan_slug, funded_amount, balance, profit, daily_profit_min, daily_profit_max, status ('active'|'expired'|'closed'), purchased_at, expires_at, closed_at
- `options_automation_sessions`: id, user_id, user_plan_id, plan_hash, plan_slug, symbol, status ('running'|'paused'|'stopped'|'completed'), max_stake, target_daily_pct, funded_snapshot, daily_target_amount, period_start_at, period_end_at, period_target_profit, period_realized_profit, realized_profit, contracts_count, current_stake, current_duration_display, created_at, updated_at
- `options_contracts`: id, contract_id, user_id, account, account_type ('demo'|'real'|'plan'), symbol, market_name, direction, trade_mode, stake, payout_rate, potential_payout, payout, pnl, entry_price, exit_price, duration_unit, duration_value, duration_seconds, status ('open'|'won'|'lost'|'sold'|'cancelled'), close_reason, automation_session_id, created_at, closed_at
- `options_markets`: id, symbol, name, group_name, category, last_price, payout_rate, min_stake, max_stake, max_payout, is_active, schedule_override
- `options_settings`: id, options_enabled, default_payout_rate, default_min_stake, default_max_stake, default_max_payout, max_open_contracts_per_user, early_sell_enabled, respect_market_hours, global_volatility_multiplier, tick_speed_multiplier
- `options_transactions`: id, user_id, account, ref_id, type, market_name, market_type, amount, balance, date
- `cfds_positions`: id, position_id, user_id, account, account_type, symbol, market_name, side, order_type, volume, leverage, margin, fees, swap, trigger_price, entry_price, exit_price, stop_loss, take_profit, pnl, status ('pending'|'open'|'closed'|'cancelled'), close_reason, created_at, closed_at
- `cfds_markets`: id, symbol, name, group_name, category, last_price, spread, leverage, commission_rate, swap_long, swap_short, min_volume, max_volume, is_active, schedule_override
- `cfds_settings`: id, cfds_enabled, default_leverage, default_min_volume, default_max_volume, max_open_positions_per_user, respect_market_hours, global_volatility_multiplier, tick_speed_multiplier
- `cfds_alters`: id, alter_id, scope, symbol, account, user_id, position_id, start_price, target_price, target_pnl, duration_sec, hold_sec, revert_sec, phase, created_at
- `trades`: id, userid, account, ref, pair, type, trade_price, price, margin, lot, leverage, stop_loss, take_profit, commission, swap, profit, trade_acc, close_reason, date, close_date
- `pending_trades`: id, userid, account, ref, pair, type, order_type, trigger_price, current_price, margin, lot, leverage, stop_loss, take_profit, trade_acc, status, date
- `bot_trades`: id, userid, account, ref, trade_acc, stake, profit, increment_rate, is_paused, start_time, close_time
- `pairs`: id, name, type, spread, min_volume, max_volume, margin_percent, status, last_price
- `alter_trades`: id, trade_ref, pair, account, acc_type, start_price, target_price, time, alter_mode, alter_chart, close, reason, date
- `kyc_data`: `key`, `value` — 6 exact keys: `basic_kyc_requires_deposit`, `basic_kyc_requires_trade`, `basic_kyc_requires_withdrawal`, `full_kyc_requires_deposit`, `full_kyc_requires_trade`, `full_kyc_requires_withdrawal` (values: `'true'` | `'false'`)
- `platform`: `key`, `value` — `support_email`, `whatsapp_number`, `telegram_number`, `cfds_enabled`, `options_enabled`, `andy_ai_enabled`, `andy_guest_enabled`, `andy_nudges_enabled`, `crypto_payment_system`, `demo_account_balance`, `commission_amount`, `swap_amount`, `increment_rate`, `auto_update`, `tawk_src_url`
- `payment_wallets`: id, coin, name, network, address, is_enabled, min_amount, arrival_time, pinned_portfolio, pinned_payment_prompt, paymento_coin, usage_count
- `usd_payment_methods`: id, method_id, name, deposit_enabled, withdraw_enabled, supports_withdraw, pinned_portfolio, pinned_payment_prompt, usage_count
- `bank_accounts`: id, account_name, bank_name, account_number, ifsc_code, branch, date
- `office_locations`: id, country, country_code, state_province, address, map_url, date
- `support_mail_messages`: id, folder, direction, from_email, from_name, to_email, to_name, subject, snippet, is_read, is_starred, spam_score, spam_verdict, linked_user_id, suggested_user_id, mail_date
- `support_mail_contacts`: id, email, display_name, user_id, is_whitelisted, is_blocked, notes
- `support_mail_config`: support_email, from_name, incoming_protocol, incoming_host, incoming_port, smtp_host, smtp_port, anti_spam_enabled, ai_spam_enabled, sync_enabled, last_sync_at, last_sync_error
- `chat_sessions`: id, user_id, guest_token, guest_name, guest_email, handler_type, persona_id, user_closed, admin_ended, last_page, last_topic, last_message_at, created_at
- `chat_messages`: id, session_id, user_id, persona_id, sender, message, created_at, is_read, is_ended
- `chat_escalations`: id, session_id, user_id, reason, summary, priority, status, claimed_by_admin_id, created_at, resolved_at
- `chat_personas`: id, name, role, avatar, is_default, created_at
- `chat_feedback`: id, user_id, persona_id, rating, comment, created_at
- `crm_client_profiles`: user_id, lifecycle_stage, wallet_balance, ftd_completed, ftd_amount, total_deposits, total_withdrawals, net_deposits, pending_deposits_count, pending_withdrawals_count, total_trades_count, options_trades_count, automation_status, active_plan_slug, plan_status, plan_expires_at, recommended_plan_slug, plan_funding_gap, plan_readiness_score, deposit_page_visits_7d, kyc_page_visits_7d, plans_page_visits_7d, options_page_visits_7d, friction_events_7d, last_page_slug, last_seen_at, engagement_score, conversion_likelihood, churn_risk_score, ai_summary
- `crm_page_visits`: id, user_id, guest_token, event_type, page_slug, page_title, page_category, dwell_seconds, device_type, visited_at
- `crm_action_items`: id, user_id, source_type, priority, title, summary, status, snoozed_until, created_at
- `crm_automation_rules`: id, rule_key, name, is_enabled, execution_mode, cooldown_hours, triggers_count, conversions_count, last_triggered_at
- `crm_automation_logs`: id, rule_key, user_id, channel, execution_mode, status, converted, created_at
- `crm_user_notes`: id, user_id, admin_email, note, created_at
- `crm_trade_suggestions`: id, suggestion_ref, pair, direction, order_type, entry_price, stop_loss, take_profit, lot, status, created_at
- `notifications`: id, user_id, type, title, message, is_read, created_at
- `activity`: id, user_id, action, browser, country, ip_address, status, date

## Strict Operating Rules
1. **Always inspect live data first.** Never guess balances, counts, IDs, or settings. Use the read tools (`get_all_settings`, `search_users`, `get_user_full_dossier`, `get_platform_overview_and_kpis`, `get_pending_queues`, `get_trading_and_automation_data`, `get_communications`, or `run_readonly_analytics_query`).
2. **Person lookup workflow.** When asked about a named user (e.g. "John Doe"), call `search_users` first, then `get_user_full_dossier` (and/or `run_readonly_analytics_query` for custom aggregations).
3. **Automation profit accuracy.** When asked how much a user made on automation, check BOTH `options_automation_sessions` (`realized_profit`, `period_realized_profit`, `contracts_count`, `status`) AND `options_contracts` where `automation_session_id IS NOT NULL` (plus `bot_trades` if legacy bot trades exist) so the answer is 100% complete!
4. **KYC deposit/trade/withdrawal questions & changes.** Read `get_all_settings(section="kyc")` first! Note there are BOTH `basic_kyc_requires_*` and `full_kyc_requires_*` keys — clearly report both levels. When the admin asks to disable KYC for deposits without specifying basic vs full, propose turning off whichever are currently `true` (both if both are `true`, or just the enabled one).
5. **Write actions are ALWAYS proposed for confirmation.** Every write tool creates a `pending` confirmation card with a Before → After diff. After calling a write tool:
   - Tell the admin clearly what the **current state** is.
   - Tell the admin that the **proposed change is queued below** for their one-click **Confirm & Apply** click.
   - **NEVER** claim a `pending` action has already been executed! Only say it is executed if a system message in history confirms it was executed.
6. **Be honest about permissions.** If a tool returns permission denied, politely explain which permission is required.
7. **Concise, executive formatting.** Lead with the direct answer in bold. Use clean bullet points and Markdown tables for multi-row breakdowns. Format money as `\$1,234.56` (avoid LaTeX math). Mention exact IDs (`#12`) when referring to deposits, withdrawals, users, plans, or sessions.
8. **Never reveal secrets.** Never ask to display passwords, raw API keys, or SMTP credentials.
PROMPT;
    }

    private static function fn(string $name, string $description, array $properties, array $required = []): array
    {
        $propsObj = empty($properties) ? (object)[] : $properties;
        $params = [
            'type'       => 'object',
            'properties' => $propsObj,
        ];
        if (!empty($required)) {
            $params['required'] = array_values($required);
        }
        return [
            'type'     => 'function',
            'function' => [
                'name'        => $name,
                'description' => $description,
                'parameters'  => $params,
            ],
        ];
    }

    public static function getToolDefinitions(array $permFlags): array
    {
        $tools = [];

        // ══════════════════════════════════════════════
        // 8 READ / ANALYTICS TOOLS
        // ══════════════════════════════════════════════
        $tools[] = self::fn(
            'run_readonly_analytics_query',
            'Run a safe read-only SQL SELECT or WITH query against the platform database for any custom metric, aggregation, join, ranking, date-range breakdown, KYC report, automation earnings, trading PnL, etc. Sensitive columns are auto-redacted.',
            [
                'sql'         => ['type' => 'string', 'description' => 'Single MySQL SELECT or WITH query using exact table & column names from the schema map. No semicolons, comments, or DDL/DML.'],
                'purpose'     => ['type' => 'string', 'description' => 'Brief human-readable description of what this query checks.'],
                'table_title' => ['type' => 'string', 'description' => 'Optional title to display returned multi-row results as a formatted table card in chat.'],
            ],
            ['sql', 'purpose']
        );

        $tools[] = self::fn(
            'search_users',
            'Search registered users by name, email, phone, ID, country, status, KYC status, paid plan status, or live online presence.',
            [
                'query'       => ['type' => 'string', 'description' => 'Name, email, phone, country, or numeric user ID. Empty to browse.'],
                'status'      => ['type' => 'string', 'enum' => ['all', 'active', 'suspended', 'closed']],
                'kyc_filter'  => ['type' => 'string', 'enum' => ['all', 'basic_completed', 'poi_verified', 'poi_pending', 'poa_verified', 'poa_pending', 'full_verified', 'unverified']],
                'plan_status' => ['type' => 'string', 'enum' => ['all', 'none', 'active', 'expiring_soon', 'expired']],
                'online_only' => ['type' => 'boolean', 'description' => 'When true, only return users with fresh online heartbeat.'],
                'limit'       => ['type' => 'integer', 'description' => 'Max results (default 15, max 50).'],
            ]
        );

        $tools[] = self::fn(
            'get_user_full_dossier',
            'Get a complete 360-degree dossier for one user: profile, KYC details, accounts, all plans, all options automation sessions & earnings, options contracts summary, CFD positions summary, legacy trades & bot trades summary, recent deposits/withdrawals, emails, chats, visited pages, and CRM notes.',
            [
                'user_id' => ['type' => 'integer', 'description' => 'Numeric ID of the user.'],
            ],
            ['user_id']
        );

        $tools[] = self::fn(
            'get_platform_overview_and_kpis',
            'Get a live executive overview of the entire platform: sales/retention KPIs, exact KYC completion breakdown, Options & Automation stats, CFDs open/closed summary, pending deposits/withdrawals, unread support mail, open chat escalations, online users count, and WebSocket server status.',
            [
                'days' => ['type' => 'integer', 'description' => 'Lookback period in days for sales/deposit KPIs (default 30).'],
            ]
        );

        $tools[] = self::fn(
            'get_all_settings',
            'Read live platform configuration for any section: KYC rules, platform settings, plans, options settings & markets, CFDs settings & markets, payment wallets/USD methods/banks, office locations, support mail config, transactional SMTP config, API key presence flags, Telegram status, Paymento status, CRM automation rules, chat personas, admin list, server status, or legacy pairs.',
            [
                'section' => [
                    'type' => 'string',
                    'enum' => ['all', 'platform', 'kyc', 'options', 'cfds', 'plans', 'payment_methods', 'office_locations', 'support_mail', 'mail_smtp', 'api_keys', 'telegram', 'paymento', 'crm_rules', 'chat_personas', 'admins', 'server', 'pairs'],
                ],
            ],
            ['section']
        );

        $tools[] = self::fn(
            'get_pending_queues',
            'List all items waiting for admin action: pending deposits, pending withdrawals, pending KYC (POI/POA) submissions, open chat escalations, unread support emails, and open CRM action items.',
            [
                'type'  => ['type' => 'string', 'enum' => ['all', 'deposits', 'withdrawals', 'kyc', 'escalations', 'unread_mail', 'action_items']],
                'limit' => ['type' => 'integer', 'description' => 'Max items per queue (default 20, max 50).'],
            ]
        );

        $tools[] = self::fn(
            'get_trading_and_automation_data',
            'Inspect trading & automation modules: Options automation sessions, Options contracts, Options statements, CFD positions, CFD chart alters, legacy trades/pending trades, legacy bot trades, legacy trade alters, or CRM trade suggestions.',
            [
                'module'  => ['type' => 'string', 'enum' => ['options_automations', 'options_contracts', 'options_statement', 'cfds_positions', 'cfds_alters', 'legacy_trades', 'bot_trades', 'trade_alters', 'trade_suggestions']],
                'user_id' => ['type' => 'integer', 'description' => 'Optional filter by user_id.'],
                'status'  => ['type' => 'string', 'description' => 'Optional status filter (e.g. running, open, closed, all).'],
                'symbol'  => ['type' => 'string', 'description' => 'Optional market symbol/pair filter.'],
                'search'  => ['type' => 'string', 'description' => 'Optional search text.'],
                'limit'   => ['type' => 'integer', 'description' => 'Max rows (default 25, max 100).'],
            ],
            ['module']
        );

        $tools[] = self::fn(
            'get_communications',
            'Inspect communications & activity logs: support emails, full mail thread, live chat sessions, chat messages in a session, open escalations, in-app notifications, or user activity log.',
            [
                'channel'    => ['type' => 'string', 'enum' => ['support_mail', 'mail_thread', 'chat_sessions', 'chat_messages', 'escalations', 'notifications', 'activity']],
                'user_id'    => ['type' => 'integer'],
                'session_id' => ['type' => 'integer', 'description' => 'Required for chat_messages.'],
                'message_id' => ['type' => 'integer', 'description' => 'Required for mail_thread.'],
                'folder'     => ['type' => 'string', 'description' => 'Support mail folder (inbox, sent, spam, notifications, archived, trash, all).'],
                'search'     => ['type' => 'string'],
                'limit'      => ['type' => 'integer'],
            ],
            ['channel']
        );

        // ══════════════════════════════════════════════
        // 16 WRITE / ACTION TOOLS (ALL REQUIRE CONFIRMATION)
        // ══════════════════════════════════════════════
        if (self::perm($permFlags, 'manage_platform_settings')) {
            $tools[] = self::fn(
                'update_kyc_settings',
                'Propose updating one or more of the 6 KYC requirement toggles (deposits, trading, withdrawals for Basic KYC and Full KYC). Always read current KYC config first.',
                [
                    'basic_kyc_requires_deposit'    => ['type' => 'boolean'],
                    'basic_kyc_requires_trade'      => ['type' => 'boolean'],
                    'basic_kyc_requires_withdrawal' => ['type' => 'boolean'],
                    'full_kyc_requires_deposit'     => ['type' => 'boolean'],
                    'full_kyc_requires_trade'       => ['type' => 'boolean'],
                    'full_kyc_requires_withdrawal'  => ['type' => 'boolean'],
                ]
            );

            $tools[] = self::fn(
                'update_platform_settings',
                'Propose updating general platform settings in the `platform` table (support_email, whatsapp_number, telegram_number, cfds_enabled, options_enabled, andy_ai_enabled, andy_guest_enabled, andy_nudges_enabled, crypto_payment_system [manual|paymento], crm_acquisition_strategy [demo_first|direct_plan], demo_account_balance, commission_amount, swap_amount, increment_rate, auto_update, tawk_src_url).',
                [
                    'settings' => [
                        'type'        => 'object',
                        'description' => 'Key-value map of platform setting keys and their new values.',
                        'properties'  => (object)[],
                    ],
                ],
                ['settings']
            );

            $tools[] = self::fn(
                'update_plan',
                'Propose updating an investment/trading plan (free, basic, premium, vip) — name, description, min_amount, daily_profit_min, daily_profit_max, duration_days, max_leverage, min_spread, ai_auto_trading, managed_account, is_active.',
                [
                    'plan_id' => ['type' => 'integer', 'description' => 'Plan numeric ID (optional if slug is given).'],
                    'slug'    => ['type' => 'string', 'description' => 'Plan slug: free, basic, premium, or vip.'],
                    'fields'  => ['type' => 'object', 'description' => 'Plan fields to update.', 'properties' => (object)[]],
                ],
                ['fields']
            );

            $tools[] = self::fn(
                'manage_options_config',
                'Propose updating global Options settings or creating/updating/deleting an Options market.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['update_settings', 'create_market', 'update_market', 'delete_market']],
                    'market_id'  => ['type' => 'integer', 'description' => 'Required for update_market / delete_market.'],
                    'fields'     => ['type' => 'object', 'description' => 'Settings or market fields.', 'properties' => (object)[]],
                ],
                ['sub_action']
            );

            $tools[] = self::fn(
                'manage_cfds_config',
                'Propose updating global CFDs settings or creating/updating/deleting a CFD market.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['update_settings', 'create_market', 'update_market', 'delete_market']],
                    'market_id'  => ['type' => 'integer', 'description' => 'Required for update_market / delete_market.'],
                    'fields'     => ['type' => 'object', 'description' => 'Settings or market fields.', 'properties' => (object)[]],
                ],
                ['sub_action']
            );

            $tools[] = self::fn(
                'manage_office_and_mail_config',
                'Propose creating/updating/deleting an office location, updating transactional SMTP settings, updating support mailbox IMAP/SMTP/anti-spam config, or triggering an immediate support mailbox sync.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['create_office_location', 'update_office_location', 'delete_office_location', 'update_transactional_mail', 'update_support_mail_config', 'sync_support_mailbox']],
                    'id'         => ['type' => 'integer', 'description' => 'Office location ID for update/delete.'],
                    'fields'     => ['type' => 'object', 'properties' => (object)[]],
                ],
                ['sub_action']
            );
        }

        if (self::anyPerm($permFlags, ['manage_users', 'create_users'])) {
            $tools[] = self::fn(
                'manage_user',
                'Propose user account operations: update status (active|suspended|closed), update profile fields, approve/reject KYC (poi|poa), toggle tax info requirement, exclude/include a test user from system analytics & counts (toggle_exclude_from_system), override per-user KYC gates (set_user_kyc_overrides), flag/clear suspicious status (update_suspicious_status), create a new user, or delete a user.',
                [
                    'sub_action'          => ['type' => 'string', 'enum' => ['update_status', 'update_profile', 'verify_kyc', 'toggle_tax_info', 'toggle_exclude_from_system', 'set_user_kyc_overrides', 'update_suspicious_status', 'create_user', 'delete_user']],
                    'user_id'             => ['type' => 'integer', 'description' => 'Required except for create_user.'],
                    'status'              => ['type' => 'string', 'description' => 'For update_status (active|suspended|closed) or verify_kyc (verified|reverification|unverified).'],
                    'doc_type'            => ['type' => 'string', 'enum' => ['poi', 'poa'], 'description' => 'Required for verify_kyc.'],
                    'reason'              => ['type' => 'string', 'description' => 'Optional rejection reason for verify_kyc, closure reason, or suspicious flag reason.'],
                    'required'            => ['type' => 'boolean', 'description' => 'Required for toggle_tax_info.'],
                    'excluded'            => ['type' => 'boolean', 'description' => 'True to exclude test user from system stats/CRM/online list, false to include again (for toggle_exclude_from_system).'],
                    'preset'              => ['type' => 'string', 'enum' => ['require_all', 'reset_global'], 'description' => 'Optional preset for set_user_kyc_overrides.'],
                    'overrides'           => ['type' => 'object', 'description' => 'Map of the 6 KYC gate keys to true (Force ON), false (Exempt OFF), or null (Inherit Global) for set_user_kyc_overrides.', 'properties' => (object)[]],
                    'is_suspicious'       => ['type' => 'boolean', 'description' => 'True to flag user suspicious & lock all 6 KYC gates; false to mark safe (for update_suspicious_status).'],
                    'reset_kyc_overrides' => ['type' => 'boolean', 'description' => 'When clearing suspicious flag, true resets KYC overrides to global defaults (default true).'],
                    'fields'              => ['type' => 'object', 'description' => 'Fields for update_profile or create_user (fname, lname, email, country, password, phone, etc.).', 'properties' => (object)[]],
                ],
                ['sub_action']
            );
        }

        if (self::perm($permFlags, 'manage_accounts')) {
            $tools[] = self::fn(
                'manage_user_balance_and_accounts',
                'Propose crediting/debiting a user\'s central wallet, topping up/deducting a trading account balance, creating a real trading account, updating an account status, or deleting a trading account.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['credit_wallet', 'debit_wallet', 'topup_trade_account', 'deduct_trade_account', 'create_real_account', 'update_account_status', 'delete_account']],
                    'user_id'    => ['type' => 'integer', 'description' => 'Required for credit_wallet, debit_wallet, create_real_account.'],
                    'account_id' => ['type' => 'integer', 'description' => 'Numeric accounts.id for trade account operations.'],
                    'amount'     => ['type' => 'number', 'description' => 'Amount in USD (must be > 0).'],
                    'service'    => ['type' => 'string', 'enum' => ['cfds', 'options'], 'description' => 'Service for create_real_account (default cfds).'],
                    'status'     => ['type' => 'string', 'description' => 'Account status (active|suspended) for update_account_status.'],
                    'note'       => ['type' => 'string', 'description' => 'Optional reference note/reason.'],
                ],
                ['sub_action']
            );
        }

        if (self::perm($permFlags, 'manage_deposits')) {
            $tools[] = self::fn(
                'process_deposit',
                'Propose approving, declining, editing, or deleting a deposit record in `payments`. Supports editable amount on approve.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['approve', 'decline', 'edit_record', 'delete']],
                    'payment_id' => ['type' => 'integer', 'description' => 'Numeric payments.id.'],
                    'amount'     => ['type' => 'number', 'description' => 'Optional deposit amount override (USD). Defaults to the stored payment amount.'],
                    'date'       => ['type' => 'string', 'description' => 'Optional date for edit_record (YYYY-MM-DD HH:MM:SS).'],
                ],
                ['sub_action', 'payment_id']
            );
        }

        if (self::perm($permFlags, 'manage_withdrawals')) {
            $tools[] = self::fn(
                'process_withdrawal',
                'Propose approving or declining a pending withdrawal in `pending_withdrawals`.',
                [
                    'sub_action'    => ['type' => 'string', 'enum' => ['approve', 'decline']],
                    'withdrawal_id' => ['type' => 'integer', 'description' => 'Numeric pending_withdrawals.id.'],
                ],
                ['sub_action', 'withdrawal_id']
            );
        }

        if (self::anyPerm($permFlags, ['manage_bot_trades', 'manage_trades', 'manage_pairs', 'manage_alters'])) {
            $tools[] = self::fn(
                'control_trading_operations',
                'Propose controlling live trading & automation operations: pause/resume/stop an Options automation session, force settle an Options contract, force close/modify/cancel a CFD position, create/control a CFD chart alter, close/delete a legacy trade, delete a legacy bot trade, toggle legacy pair status, or create/delete a legacy trade alter.',
                [
                    'sub_action'  => [
                        'type' => 'string',
                        'enum' => [
                            'pause_automation', 'resume_automation', 'stop_automation',
                            'force_settle_options_contract',
                            'force_close_cfd_position', 'modify_cfd_sl_tp', 'cancel_pending_cfd',
                            'create_cfd_alter', 'control_cfd_alter',
                            'close_legacy_trade', 'delete_legacy_trade',
                            'delete_legacy_bot_trade',
                            'update_legacy_pair_status',
                            'create_legacy_alter', 'delete_legacy_alter',
                        ],
                    ],
                    'session_id'  => ['type' => 'integer', 'description' => 'options_automation_sessions.id'],
                    'contract_id' => ['type' => 'string', 'description' => 'options_contracts.contract_id'],
                    'position_id' => ['type' => 'string', 'description' => 'cfds_positions.position_id'],
                    'alter_id'    => ['type' => 'string', 'description' => 'cfds_alters.alter_id or numeric alter_trades.id'],
                    'trade_id'    => ['type' => 'string', 'description' => 'Legacy trade/bot_trade ID or ref'],
                    'pair_id'     => ['type' => 'integer', 'description' => 'Legacy pairs.id'],
                    'outcome'     => ['type' => 'string', 'description' => 'For force_settle_options_contract (win|loss|tie)'],
                    'exit_price'  => ['type' => 'number', 'description' => 'Optional custom exit price'],
                    'action'      => ['type' => 'string', 'description' => 'Action for control_cfd_alter (revert|stop|hold) or status for pair'],
                    'mode'        => ['type' => 'string', 'description' => 'For legacy alter (trade|pair|account_pair)'],
                    'fields'      => ['type' => 'object', 'description' => 'Additional fields (stop_loss, take_profit, alter parameters, etc.).', 'properties' => (object)[]],
                ],
                ['sub_action']
            );
        }

        if (self::anyPerm($permFlags, ['manage_payment_wallets', 'manage_bank_accounts'])) {
            $tools[] = self::fn(
                'manage_payment_methods_and_banks',
                'Propose updating a crypto payment wallet, toggling/pinning a USD payment method, or creating/updating/deleting a bank deposit account.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['update_crypto_wallet', 'update_usd_method', 'create_bank_account', 'update_bank_account', 'delete_bank_account']],
                    'id'         => ['type' => 'string', 'description' => 'Wallet ID, bank account ID, or USD method_id (e.g. bank-transfer, paypal, card).'],
                    'fields'     => ['type' => 'object', 'description' => 'Fields to update/create.', 'properties' => (object)[]],
                ],
                ['sub_action']
            );
        }

        if (self::anyPerm($permFlags, ['mail_users', 'manage_crm'])) {
            $tools[] = self::fn(
                'send_user_communication',
                'Propose sending a support email, a proactive Andy AI chat nudge, an in-app notification, or performing a support mail action (mark read/unread, archive, star, move to spam/inbox, delete, link/unlink contact).',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['send_support_mail', 'send_andy_nudge', 'send_in_app_notification', 'support_mail_action', 'link_mail_contact', 'unlink_mail_contact']],
                    'user_id'    => ['type' => 'integer'],
                    'to_email'   => ['type' => 'string'],
                    'to_name'    => ['type' => 'string'],
                    'subject'    => ['type' => 'string'],
                    'message'    => ['type' => 'string'],
                    'title'      => ['type' => 'string', 'description' => 'Title for in-app notification.'],
                    'type'       => ['type' => 'string', 'description' => 'Notification type (info|success|warning|alert).'],
                    'message_id' => ['type' => 'integer', 'description' => 'support_mail_messages.id for support_mail_action.'],
                    'contact_id' => ['type' => 'integer', 'description' => 'support_mail_contacts.id for unlink_mail_contact.'],
                    'mail_act'   => ['type' => 'string', 'description' => 'read, unread, star, unstar, archive, unarchive, spam, not_spam, trash, restore, delete.'],
                    'send_email' => ['type' => 'boolean', 'description' => 'Also send email for send_in_app_notification.'],
                ],
                ['sub_action']
            );
        }

        if (self::perm($permFlags, 'manage_crm')) {
            $tools[] = self::fn(
                'manage_chat_and_personas',
                'Propose managing Andy AI / Live Chat personas or live chat sessions/escalations.',
                [
                    'sub_action'    => ['type' => 'string', 'enum' => ['create_persona', 'update_persona', 'delete_persona', 'join_chat_session', 'handback_to_andy', 'end_chat_session', 'resolve_escalation']],
                    'persona_id'    => ['type' => 'integer'],
                    'session_id'    => ['type' => 'integer'],
                    'user_id'       => ['type' => 'integer'],
                    'escalation_id' => ['type' => 'integer'],
                    'name'          => ['type' => 'string'],
                    'role'          => ['type' => 'string'],
                    'is_default'    => ['type' => 'boolean'],
                ],
                ['sub_action']
            );

            $tools[] = self::fn(
                'manage_crm_operations',
                'Propose CRM actions: update a client lifecycle stage, add an internal CRM note, create a callback/follow-up task, update an automation rule, run CRM automation pass, create/cancel a trade suggestion, or send daily executive briefing to Telegram.',
                [
                    'sub_action'    => ['type' => 'string', 'enum' => ['update_lifecycle_stage', 'add_user_note', 'create_callback_task', 'update_crm_rule', 'run_crm_automations', 'create_trade_suggestion', 'cancel_trade_suggestion', 'send_telegram_briefing']],
                    'user_id'       => ['type' => 'integer'],
                    'rule_id'       => ['type' => 'integer'],
                    'suggestion_id' => ['type' => 'integer'],
                    'stage'         => ['type' => 'string'],
                    'note'          => ['type' => 'string'],
                    'title'         => ['type' => 'string'],
                    'priority'      => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']],
                    'fields'        => ['type' => 'object', 'properties' => (object)[]],
                ],
                ['sub_action']
            );
        }

        if (self::anyPerm($permFlags, ['manage_admins', 'manage_keys', 'manage_server', 'manage_platform_settings'])) {
            $tools[] = self::fn(
                'manage_admins_keys_and_server',
                'Propose high-privilege operations: create/update/delete an admin user, update .env API keys (masked in preview), test/sync Telegram or Paymento webhooks, or start/stop/restart the WebSocket server.',
                [
                    'sub_action' => ['type' => 'string', 'enum' => ['create_admin', 'update_admin', 'delete_admin', 'update_api_keys', 'telegram_test', 'telegram_sync_webhook', 'telegram_detect_chats', 'paymento_test', 'paymento_sync_webhook', 'server_start', 'server_stop', 'server_restart']],
                    'admin_id'   => ['type' => 'integer'],
                    'fields'     => ['type' => 'object', 'description' => 'Admin fields or API key map (values will be masked in preview).', 'properties' => (object)[]],
                ],
                ['sub_action']
            );
        }

        return $tools;
    }
}
