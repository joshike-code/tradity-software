<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/PlatformService.php';

class CrmTrackingService
{
    private static bool $tablesEnsured = false;

    private static array $highSignalCategories = [
        'deposit', 'withdraw', 'kyc', 'plans', 'options', 'automation', 'transfer',
    ];

    public static function ensureTables($conn = null): void
    {
        if (self::$tablesEnsured) {
            return;
        }
        $conn = $conn ?: Database::ensureConnection();

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_page_visits (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id INT NULL DEFAULT NULL,
                guest_token VARCHAR(64) NULL DEFAULT NULL,
                session_key VARCHAR(64) NOT NULL,
                event_type ENUM('page_view','friction','key_action') NOT NULL DEFAULT 'page_view',
                page_slug VARCHAR(100) NOT NULL,
                page_title VARCHAR(160) NOT NULL,
                page_category VARCHAR(40) NOT NULL DEFAULT 'general',
                url_path VARCHAR(255) NOT NULL DEFAULT '/',
                referrer_slug VARCHAR(100) NULL DEFAULT NULL,
                dwell_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                metadata_json TEXT NULL DEFAULT NULL,
                device_type ENUM('mobile','tablet','desktop') NOT NULL DEFAULT 'desktop',
                visited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cpv_user_date (user_id, visited_at),
                KEY idx_cpv_guest_date (guest_token, visited_at),
                KEY idx_cpv_category_date (page_category, visited_at),
                KEY idx_cpv_event_date (event_type, visited_at),
                KEY idx_cpv_visited_at (visited_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_client_profiles (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id INT NOT NULL,
                lifecycle_stage ENUM('new_lead','hot_prospect','kyc_pending','ftd_ready','active_trader','vip','at_risk','dormant','churned','compliance_hold') NOT NULL DEFAULT 'new_lead',
                stage_locked_by_admin TINYINT(1) NOT NULL DEFAULT 0,
                assigned_admin_id INT NULL DEFAULT NULL,
                desk_name VARCHAR(60) NULL DEFAULT NULL,
                referrer_id INT NULL DEFAULT NULL,
                wallet_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                ftd_completed TINYINT(1) NOT NULL DEFAULT 0,
                ftd_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                ftd_at DATETIME NULL DEFAULT NULL,
                total_deposits DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                total_withdrawals DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                net_deposits DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                pending_deposits_count INT UNSIGNED NOT NULL DEFAULT 0,
                pending_deposits_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                pending_withdrawals_count INT UNSIGNED NOT NULL DEFAULT 0,
                pending_withdrawals_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                total_trades_count INT UNSIGNED NOT NULL DEFAULT 0,
                open_positions_count INT UNSIGNED NOT NULL DEFAULT 0,
                options_trades_count INT UNSIGNED NOT NULL DEFAULT 0,
                automation_status VARCHAR(32) NOT NULL DEFAULT 'none',
                active_plan_slug VARCHAR(60) NULL DEFAULT NULL,
                plan_status ENUM('none','active','expiring_soon','expired') NOT NULL DEFAULT 'none',
                plan_expires_at DATETIME NULL DEFAULT NULL,
                recommended_plan_slug VARCHAR(60) NULL DEFAULT NULL,
                plan_funding_gap DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                plan_readiness_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
                total_page_views_30d INT UNSIGNED NOT NULL DEFAULT 0,
                lifetime_page_views INT UNSIGNED NOT NULL DEFAULT 0,
                lifetime_category_counts_json TEXT NULL DEFAULT NULL,
                top_interest_category VARCHAR(40) NULL DEFAULT NULL,
                deposit_page_visits_7d INT UNSIGNED NOT NULL DEFAULT 0,
                kyc_page_visits_7d INT UNSIGNED NOT NULL DEFAULT 0,
                plans_page_visits_7d INT UNSIGNED NOT NULL DEFAULT 0,
                options_page_visits_7d INT UNSIGNED NOT NULL DEFAULT 0,
                friction_events_7d INT UNSIGNED NOT NULL DEFAULT 0,
                last_page_slug VARCHAR(100) NULL DEFAULT NULL,
                last_seen_at DATETIME NULL DEFAULT NULL,
                total_emails_count INT UNSIGNED NOT NULL DEFAULT 0,
                unread_emails_count INT UNSIGNED NOT NULL DEFAULT 0,
                total_chat_sessions INT UNSIGNED NOT NULL DEFAULT 0,
                open_escalations_count INT UNSIGNED NOT NULL DEFAULT 0,
                engagement_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
                conversion_likelihood TINYINT UNSIGNED NOT NULL DEFAULT 0,
                churn_risk_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
                sentiment ENUM('positive','neutral','hesitant','frustrated','urgent') NOT NULL DEFAULT 'neutral',
                ai_summary TEXT NULL DEFAULT NULL,
                ai_plan_pitch_angle TEXT NULL DEFAULT NULL,
                ai_behavioral_insights_json TEXT NULL DEFAULT NULL,
                ai_next_best_action VARCHAR(255) NULL DEFAULT NULL,
                ai_recommended_channel ENUM('support_mail','andy_chat','in_app','none') NOT NULL DEFAULT 'none',
                ai_tags_json TEXT NULL DEFAULT NULL,
                profile_dirty TINYINT(1) NOT NULL DEFAULT 1,
                last_ai_analyzed_at DATETIME NULL DEFAULT NULL,
                last_ai_outreach_at DATETIME NULL DEFAULT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_ccp_user (user_id),
                KEY idx_ccp_stage_readiness (lifecycle_stage, plan_readiness_score),
                KEY idx_ccp_dirty_seen (profile_dirty, last_seen_at),
                KEY idx_ccp_net_deposits (net_deposits),
                KEY idx_ccp_churn_risk (churn_risk_score),
                KEY idx_ccp_plan_status (plan_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_action_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                dedupe_key VARCHAR(140) NULL DEFAULT NULL,
                user_id INT NULL DEFAULT NULL,
                source_type ENUM('plan_opportunity','pending_deposit','pending_withdrawal','pending_kyc','support_mail','andy_escalation','persona_chat','ai_opportunity','ai_risk_alert','callback_task','system_insight') NOT NULL,
                source_ref_id BIGINT UNSIGNED NULL DEFAULT NULL,
                priority ENUM('critical','high','medium','low') NOT NULL DEFAULT 'medium',
                priority_score SMALLINT UNSIGNED NOT NULL DEFAULT 500,
                title VARCHAR(200) NOT NULL,
                summary TEXT NOT NULL,
                ai_recommendation TEXT NULL DEFAULT NULL,
                suggested_channel ENUM('support_mail','andy_chat','in_app','review_drawer','none') NOT NULL DEFAULT 'none',
                draft_subject VARCHAR(240) NULL DEFAULT NULL,
                draft_message TEXT NULL DEFAULT NULL,
                meta_json TEXT NULL DEFAULT NULL,
                status ENUM('open','snoozed','approved_executed','dismissed','auto_executed','resolved') NOT NULL DEFAULT 'open',
                snoozed_until DATETIME NULL DEFAULT NULL,
                due_at DATETIME NULL DEFAULT NULL,
                assigned_admin_id INT NULL DEFAULT NULL,
                resolved_by_admin_id INT NULL DEFAULT NULL,
                resolved_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_cai_dedupe (dedupe_key),
                KEY idx_cai_status_priority (status, priority_score, created_at),
                KEY idx_cai_user_status (user_id, status),
                KEY idx_cai_source_status (source_type, status),
                KEY idx_cai_due_at (due_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_automation_rules (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                rule_key VARCHAR(80) NOT NULL,
                name VARCHAR(150) NOT NULL,
                description TEXT NULL DEFAULT NULL,
                is_enabled TINYINT(1) NOT NULL DEFAULT 1,
                execution_mode ENUM('suggest_only','auto_andy_nudge','auto_email','auto_in_app') NOT NULL DEFAULT 'suggest_only',
                conditions_json TEXT NULL DEFAULT NULL,
                cooldown_hours INT UNSIGNED NOT NULL DEFAULT 48,
                min_ltv_manual_approval DECIMAL(14,2) NOT NULL DEFAULT 1000.00,
                ai_prompt_guidance TEXT NULL DEFAULT NULL,
                triggers_count INT UNSIGNED NOT NULL DEFAULT 0,
                conversions_count INT UNSIGNED NOT NULL DEFAULT 0,
                last_triggered_at DATETIME NULL DEFAULT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_car_key (rule_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_automation_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                rule_id INT UNSIGNED NULL DEFAULT NULL,
                rule_key VARCHAR(80) NOT NULL,
                user_id INT NOT NULL,
                action_item_id BIGINT UNSIGNED NULL DEFAULT NULL,
                channel VARCHAR(40) NOT NULL,
                execution_mode VARCHAR(32) NOT NULL,
                subject VARCHAR(240) NULL DEFAULT NULL,
                message TEXT NULL DEFAULT NULL,
                status ENUM('suggested','sent','failed','skipped') NOT NULL DEFAULT 'suggested',
                converted TINYINT(1) NOT NULL DEFAULT 0,
                converted_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cal_user_date (user_id, created_at),
                KEY idx_cal_rule_date (rule_key, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS crm_ai_briefings (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                briefing_type ENUM('live','daily_telegram') NOT NULL DEFAULT 'live',
                headline VARCHAR(240) NOT NULL,
                summary TEXT NOT NULL,
                priorities_json TEXT NULL DEFAULT NULL,
                plan_focus_callout TEXT NULL DEFAULT NULL,
                kpi_snapshot_json TEXT NULL DEFAULT NULL,
                telegram_sent_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_cab_type_date (briefing_type, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        self::ensureFunnelColumns($conn);
        self::seedDefaultRulesIfEmpty($conn);
        self::$tablesEnsured = true;
    }

    private static function ensureFunnelColumns($conn): void
    {
        try {
            $uChk = $conn->query("SHOW COLUMNS FROM users LIKE 'excluded_from_system'");
            if ($uChk && $uChk->num_rows === 0) {
                @$conn->query("ALTER TABLE users ADD COLUMN excluded_from_system TINYINT(1) NOT NULL DEFAULT 0");
            }
            $cols = [
                'demo_trades_count'         => "INT UNSIGNED NOT NULL DEFAULT 0",
                'demo_wins_count'           => "INT UNSIGNED NOT NULL DEFAULT 0",
                'demo_net_pnl'              => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
                'last_demo_trade_at'        => "DATETIME NULL DEFAULT NULL",
                'deposit_readiness_score'   => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
                'expansion_readiness_score' => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
                'active_plan_funded'        => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
                'active_plan_profit'        => "DECIMAL(14,2) NOT NULL DEFAULT 0.00",
                'active_plan_days_left'     => "INT NULL DEFAULT NULL",
                'conversion_track'          => "VARCHAR(32) NOT NULL DEFAULT 'ftd_demo_nudge'",
            ];
            $existing = [];
            $cRes = $conn->query("SHOW COLUMNS FROM crm_client_profiles");
            if ($cRes) {
                while ($cr = $cRes->fetch_assoc()) {
                    $existing[$cr['Field']] = true;
                }
            }
            foreach ($cols as $name => $def) {
                if (!isset($existing[$name])) {
                    @$conn->query("ALTER TABLE crm_client_profiles ADD COLUMN `{$name}` {$def}");
                }
            }
            @$conn->query("INSERT IGNORE INTO platform (`key`, `value`) VALUES ('crm_acquisition_strategy', 'demo_first')");
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }

    private static function seedDefaultRulesIfEmpty($conn): void
    {
        $defaults = [
            // Tier 1: Unfunded FTD Deposit Conversion (Priority #1)
            ['new_user_try_demo', 'New Unfunded User: Try Risk-Free Demo', 'Unfunded signup (no deposit, 0 demo trades) invited warmly to explore the free Demo account first (adapts to enabled Options / CFDs modules).', 'suggest_only', 48, 1000.00, '{"strategy":"demo_first","min_hours_since_reg":6,"max_hours_since_reg":168,"require_zero_demo":true}', 'Be warm and zero-pressure. Invite them to try the free $10,000 Demo first (mention Options Demo or CFDs Demo ONLY if enabled). Do not push for a deposit yet.'],
            ['demo_trader_bridge_to_plan', 'Demo Trader (Non-Pro / Mixed Results) → Paid Plan Bridge', 'Unfunded user practicing on Demo with mixed or negative results — gently introduces paid Plan benefits so they do not have to guess trades manually.', 'suggest_only', 72, 1000.00, '{"strategy":"demo_first","min_demo_trades":2,"max_win_rate":55}', 'Empathize that manual trading takes time to master. Softly bridge them to starting with an entry deposit + Basic Plan (highlight Options AI Automation for structured daily cycles and/or CFDs tighter spreads & leverage — ONLY if enabled). Never guarantee profits.'],
            ['demo_winner_ready_to_deposit', 'Winning Demo Trader Ready to Deposit', 'Unfunded user with profitable Demo momentum (3+ trades, positive PnL) — congratulates them and invites transitioning to a real deposit & entry Plan.', 'suggest_only', 72, 1000.00, '{"strategy":"demo_first","min_demo_trades":3,"require_positive_pnl":true}', 'Congratulate them warmly on their exact simulated Demo profit and trade count. Suggest starting modestly with a real deposit + entry Plan to turn momentum into withdrawable returns. Never guarantee future profits.'],
            ['direct_unfunded_to_plan', 'Direct Unfunded Signup → Deposit & Entry Plan', 'Used when admin selects Direct-to-Plan strategy: guides new unfunded signups directly to their first deposit and entry paid Plan.', 'suggest_only', 72, 1000.00, '{"strategy":"direct_plan","min_hours_since_reg":12}', 'Friendly, non-pushy onboarding showing the easiest deposit rail and the benefits of activating an entry paid Plan (referencing ONLY enabled Options/CFDs features). Never guarantee profits.'],
            ['kyc_done_no_deposit', 'KYC Verified / Basic Done — Still Unfunded', 'User completed Basic KYC or POI verification but has not deposited yet — congratulates them and offers friction-free help with their first deposit.', 'suggest_only', 72, 1000.00, '{"require_unfunded":true}', 'Congratulate them on completing verification. Offer gentle, helpful guidance to fund their account or bridge from Demo to a starter Plan without sounding pushy.'],
            ['deposit_abandonment', 'Deposit Hesitation / Abandonment', 'Unfunded user visited deposit pages 2+ times in 7 days with no pending deposit — gentle, helpful offer to pick the easiest funding method.', 'suggest_only', 48, 1000.00, '{"min_deposit_visits_7d":2}', 'Do NOT sound pushy or salesy. Simply ask if they ran into any question about crypto networks, bank transfer, or payment options, and offer to walk them through their first deposit smoothly.'],
            // Tier 2: Existing Plan Owner Expansion (Priority #2)
            ['active_plan_midcycle_topup', 'Active Plan Holder: Mid-Cycle Top-Up Opportunity', 'Active Basic/Premium plan holder earning cycle profits — highlights that top-ups are allowed anytime and immediately scale daily targets.', 'suggest_only', 96, 1000.00, '{"min_days_active":4,"min_days_left":5}', 'Celebrate their realized cycle profit so far (funded amount vs current balance). Explain calmly that topping up anytime scales daily targets immediately without resetting their cycle.'],
            ['plan_expiring_or_expired', 'Plan Expiring Soon or Expired', 'Plan expiring within 5 days or recently expired — celebrate cycle profit and pitch rolling over + upgrading to the next higher plan tier.', 'suggest_only', 72, 1000.00, '{"expiring_within_days":5}', 'Cite their exact cycle performance (funded_amount -> balance and realized profit) and offer a smooth rollover + upgrade to the next higher plan tier (Basic -> Premium -> VIP), stating the exact funding gap and unlocked features.'],
            // Tier 3: Wallet-Funded Without Plan & Retention (Priority #3)
            ['idle_funds_plan_ready', 'Idle Funds Ready for Paid Plan', 'User wallet balance already covers a paid Plan minimum with no active plan.', 'suggest_only', 72, 1000.00, '{"require_no_active_plan":true}', 'Politely highlight that their existing wallet balance already qualifies for the recommended plan.'],
            ['near_plan_threshold', 'Close to Plan Funding Threshold', 'User wallet balance is within 40% of a paid Plan minimum.', 'suggest_only', 72, 1000.00, '{"max_gap_ratio":0.40}', 'Mention the exact dollar gap separating their balance from unlocking the recommended plan.'],
            ['plan_page_high_intent', 'High-Intent Plan Browser', 'Visited paid Plan pages 2+ times in 7 days without activating a plan.', 'suggest_only', 48, 1000.00, '{"min_plan_visits_7d":2}', 'Reference their interest in plans and offer to answer questions on funding, cycle, or automation.'],
            ['options_trader_no_plan', 'Options Trader Without Paid Plan', 'Actively trading Options or visiting /automate without a paid plan.', 'suggest_only', 96, 1000.00, '{"min_options_trades_or_visits":2}', 'Connect their Options activity to the benefits of pairing it with a paid Plan and Automation.'],
            ['plan_bot_idle', 'Paid Plan Bot Idle / Not Running', 'Active paid Plan holder whose Options Automation Bot is not currently running.', 'suggest_only', 96, 1000.00, '{"require_active_plan":true}', 'Help them activate their Options Automation Bot on their Plan account (PLN...).'],
            ['unverified_kyc_blocker', 'Unverified KYC Blocker', 'Visited KYC/POI/POA pages without completing verification.', 'suggest_only', 72, 1000.00, '{"min_kyc_visits_7d":1}', 'Provide clear steps to finish verification smoothly.'],
            ['vip_churn_or_dormant', 'VIP Churn Watch & 14-Day Dormant Trader', 'Funded trader inactive 14+ days or VIP showing friction/withdrawal/close-account intent.', 'suggest_only', 120, 500.00, '{"dormant_days":14,"vip_net_deposits":1000}', 'Personal retention check-in offering dedicated assistance.'],
        ];
        $stmt = $conn->prepare(
            "INSERT IGNORE INTO crm_automation_rules
                (rule_key, name, description, is_enabled, execution_mode, cooldown_hours, min_ltv_manual_approval, conditions_json, ai_prompt_guidance, updated_at)
             VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
        );
        if (!$stmt) {
            return;
        }
        foreach ($defaults as $d) {
            $stmt->bind_param('ssssidss', $d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6], $d[7]);
            $stmt->execute();
        }
        $stmt->close();
    }

    public static function sanitizeUrlPath(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '/';
        }
        $parts = parse_url($url);
        $path = (string)($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $safeQuery = '';
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $q);
            $blocked = ['token', 'jwt', 'otp', 'code', 'password', 'pass', 'secret', 'key', 'auth', 'reset', 'signature'];
            foreach (array_keys($q) as $k) {
                $kl = strtolower((string)$k);
                foreach ($blocked as $b) {
                    if (strpos($kl, $b) !== false) {
                        unset($q[$k]);
                        break;
                    }
                }
            }
            if (!empty($q)) {
                $safeQuery = '?' . http_build_query(array_slice($q, 0, 5, true));
            }
        }
        return mb_substr($path . $safeQuery, 0, 250);
    }

    public static function sanitizeMetadata($meta): ?string
    {
        if (!is_array($meta) || empty($meta)) {
            return null;
        }
        $blocked = ['password', 'pass', 'otp', 'token', 'jwt', 'secret', 'ssn', 'document', 'card', 'cvv', 'pin', 'proof'];
        $clean = [];
        foreach ($meta as $k => $v) {
            $kl = strtolower((string)$k);
            $skip = false;
            foreach ($blocked as $b) {
                if (strpos($kl, $b) !== false) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            if (is_scalar($v) || $v === null) {
                $clean[mb_substr((string)$k, 0, 48)] = is_string($v) ? mb_substr($v, 0, 200) : $v;
            }
        }
        return !empty($clean) ? json_encode($clean, JSON_UNESCAPED_SLASHES) : null;
    }

    public static function inferCategory(string $slug, string $rawCategory = ''): string
    {
        $cat = strtolower(trim($rawCategory));
        $allowed = ['deposit', 'withdraw', 'kyc', 'plans', 'options', 'cfds', 'automation', 'transfer', 'security', 'portfolio', 'auth', 'account', 'general'];
        if (in_array($cat, $allowed, true)) {
            return $cat;
        }
        $s = strtolower($slug);
        if (strpos($s, 'deposit') !== false || strpos($s, 'crypto-address') !== false || strpos($s, 'payment') !== false) return 'deposit';
        if (strpos($s, 'withdraw') !== false) return 'withdraw';
        if (strpos($s, 'kyc') !== false || strpos($s, 'proof-') !== false || strpos($s, 'tax-') !== false || strpos($s, 'financial-') !== false) return 'kyc';
        if (strpos($s, 'plan') !== false) return 'plans';
        if (strpos($s, 'automate') !== false || strpos($s, 'bot') !== false) return 'automation';
        if (strpos($s, 'option') !== false || strpos($s, 'position') !== false || strpos($s, 'report') !== false) return 'options';
        if (strpos($s, 'cfd') !== false || strpos($s, 'trade') !== false) return 'cfds';
        if (strpos($s, 'transfer') !== false) return 'transfer';
        if (strpos($s, 'passkey') !== false || strpos($s, 'password') !== false || strpos($s, 'two-factor') !== false) return 'security';
        if (strpos($s, 'login') !== false || strpos($s, 'register') !== false || strpos($s, 'verify') !== false) return 'auth';
        if (strpos($s, 'home') !== false || strpos($s, 'portfolio') !== false || strpos($s, 'hub') !== false) return 'portfolio';
        return 'general';
    }

    public static function recordEvents(array $events, ?int $userId = null, ?string $guestToken = null): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $uid = ($userId !== null && $userId > 0) ? (int)$userId : null;
        $gTok = ($guestToken !== null && trim($guestToken) !== '') ? mb_substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($guestToken)), 0, 64) : null;
        if ($uid === null && $gTok === null) {
            return ['ok' => false, 'saved' => 0, 'error' => 'Missing user_id or guest_token'];
        }

        $saved = 0;
        $updatedDwell = 0;
        $shouldDirtyProfile = false;
        $lastSlug = null;
        $catIncrements = [];
        $now = gmdate('Y-m-d H:i:s');
        $vipRiskEvent = null;
        $sawDepositView = false;

        $slice = array_slice($events, 0, 25);
        foreach ($slice as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $eventType = strtolower(trim((string)($ev['event_type'] ?? 'page_view')));
            if (!in_array($eventType, ['page_view', 'friction', 'key_action'], true)) {
                $eventType = 'page_view';
            }

            $slug = mb_substr(strtolower(trim((string)($ev['page_slug'] ?? $ev['slug'] ?? 'home'))), 0, 100);
            if ($slug === '') {
                $slug = 'home';
            }
            // Never track admin dashboard screens as client visits
            if (strpos($slug, 'admin') === 0 || in_array($slug, ['crm-dashboard', 'support-mail-settings', 'platform-apis'], true)) {
                continue;
            }

            $title = mb_substr(trim((string)($ev['page_title'] ?? $ev['page'] ?? ucwords(str_replace('-', ' ', $slug)))), 0, 160);
            $category = self::inferCategory($slug, (string)($ev['page_category'] ?? $ev['category'] ?? ''));
            $urlPath = self::sanitizeUrlPath((string)($ev['url_path'] ?? $ev['url'] ?? ('/' . $slug)));
            $refSlug = !empty($ev['referrer_slug']) ? mb_substr(strtolower(trim((string)$ev['referrer_slug'])), 0, 100) : null;
            $sessionKey = mb_substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($ev['session_key'] ?? 'default')), 0, 64) ?: 'default';
            $dwell = max(0, min(86400, (int)($ev['dwell_seconds'] ?? 0)));
            $device = strtolower(trim((string)($ev['device_type'] ?? 'desktop')));
            if (!in_array($device, ['mobile', 'tablet', 'desktop'], true)) {
                $device = 'desktop';
            }
            $metaJson = self::sanitizeMetadata($ev['metadata'] ?? ($ev['details'] ?? null));
            $visitedTs = isset($ev['timestamp']) ? (int)$ev['timestamp'] : 0;
            if ($visitedTs > 9999999999) {
                $visitedTs = (int)floor($visitedTs / 1000);
            }
            $visitedAt = ($visitedTs > 1700000000 && $visitedTs <= time() + 60) ? gmdate('Y-m-d H:i:s', $visitedTs) : $now;

            // Dwell-only update or 3-second dedup against identical recent event
            $isDwellUpdate = !empty($ev['is_dwell_update']);
            if ($isDwellUpdate && $dwell > 0) {
                if ($uid !== null) {
                    $uSt = $conn->prepare(
                        "UPDATE crm_page_visits
                         SET dwell_seconds = GREATEST(dwell_seconds, ?)
                         WHERE user_id = ? AND session_key = ? AND page_slug = ? AND event_type = 'page_view'
                         ORDER BY id DESC LIMIT 1"
                    );
                    if ($uSt) {
                        $uSt->bind_param('iiss', $dwell, $uid, $sessionKey, $slug);
                        $uSt->execute();
                        if ($uSt->affected_rows > 0) {
                            $updatedDwell++;
                        }
                        $uSt->close();
                    }
                } else {
                    $uSt = $conn->prepare(
                        "UPDATE crm_page_visits
                         SET dwell_seconds = GREATEST(dwell_seconds, ?)
                         WHERE guest_token = ? AND session_key = ? AND page_slug = ? AND event_type = 'page_view'
                         ORDER BY id DESC LIMIT 1"
                    );
                    if ($uSt) {
                        $uSt->bind_param('isss', $dwell, $gTok, $sessionKey, $slug);
                        $uSt->execute();
                        if ($uSt->affected_rows > 0) {
                            $updatedDwell++;
                        }
                        $uSt->close();
                    }
                }
                continue;
            }

            // Dedup identical rapid event within 3 seconds
            $dedupCutoff = gmdate('Y-m-d H:i:s', max(0, strtotime($visitedAt . ' UTC') - 3));
            $dupFound = false;
            if ($uid !== null) {
                $dSt = $conn->prepare("SELECT id FROM crm_page_visits WHERE user_id = ? AND page_slug = ? AND event_type = ? AND visited_at >= ? ORDER BY id DESC LIMIT 1");
                if ($dSt) {
                    $dSt->bind_param('isss', $uid, $slug, $eventType, $dedupCutoff);
                    $dSt->execute();
                    $dupRow = $dSt->get_result()->fetch_assoc();
                    $dSt->close();
                    if ($dupRow) {
                        $dupFound = true;
                        if ($dwell > 0) {
                            $did = (int)$dupRow['id'];
                            $conn->query("UPDATE crm_page_visits SET dwell_seconds = GREATEST(dwell_seconds, {$dwell}) WHERE id = {$did}");
                        }
                    }
                }
            } elseif ($gTok !== null) {
                $dSt = $conn->prepare("SELECT id FROM crm_page_visits WHERE guest_token = ? AND page_slug = ? AND event_type = ? AND visited_at >= ? ORDER BY id DESC LIMIT 1");
                if ($dSt) {
                    $dSt->bind_param('ssss', $gTok, $slug, $eventType, $dedupCutoff);
                    $dSt->execute();
                    $dupRow = $dSt->get_result()->fetch_assoc();
                    $dSt->close();
                    if ($dupRow) {
                        $dupFound = true;
                    }
                }
            }
            if ($dupFound) {
                continue;
            }

            $ins = $conn->prepare(
                "INSERT INTO crm_page_visits
                    (user_id, guest_token, session_key, event_type, page_slug, page_title, page_category, url_path, referrer_slug, dwell_seconds, metadata_json, device_type, visited_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            if ($ins) {
                $ins->bind_param('issssssssisss', $uid, $gTok, $sessionKey, $eventType, $slug, $title, $category, $urlPath, $refSlug, $dwell, $metaJson, $device, $visitedAt);
                if ($ins->execute()) {
                    $saved++;
                    $lastSlug = $slug;
                    if ($eventType === 'page_view') {
                        $catIncrements[$category] = ($catIncrements[$category] ?? 0) + 1;
                        if ($category === 'deposit' && $uid !== null) {
                            $sawDepositView = true;
                        }
                    }
                    if ($eventType !== 'page_view' || in_array($category, self::$highSignalCategories, true) || $slug === 'close-account') {
                        $shouldDirtyProfile = true;
                    }
                    if ($uid !== null && ($slug === 'close-account' || $eventType === 'friction')) {
                        $vipRiskEvent = [
                            'slug'   => $slug,
                            'title'  => $title,
                            'type'   => $eventType,
                            'reason' => $slug === 'close-account' ? 'Opened Close Account page' : (string)($ev['metadata']['reason'] ?? $ev['details']['reason'] ?? 'Friction / drop-off detected'),
                        ];
                    }
                }
                $ins->close();
            }
        }

        // Update user client profile rollup
        if ($uid !== null && ($saved > 0 || $updatedDwell > 0)) {
            self::touchClientProfileAfterVisit($conn, $uid, $saved, $catIncrements, $lastSlug, $shouldDirtyProfile, $now);
        }

        // Instant VIP churn / friction alert (deduped 6h)
        if ($uid !== null && $vipRiskEvent !== null) {
            self::maybeTriggerVipRiskAlert($conn, $uid, $vipRiskEvent);
        }

        // Behavioral deposit-rail scraping detector (unverified new users hitting >=5 deposit pages in 5m)
        if ($uid !== null && $sawDepositView) {
            try {
                require_once __DIR__ . '/EmailRiskService.php';
                EmailRiskService::checkDepositScrapingBehavior($conn, $uid);
            } catch (\Throwable $e) {
                // Non-fatal
            }
        }

        return ['ok' => true, 'saved' => $saved, 'dwell_updated' => $updatedDwell];
    }

    private static function touchClientProfileAfterVisit($conn, int $userId, int $newViews, array $catIncrements, ?string $lastSlug, bool $dirty, string $now): void
    {
        $res = $conn->query("SELECT lifetime_page_views, lifetime_category_counts_json FROM crm_client_profiles WHERE user_id = {$userId} LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;

        if (!$row) {
            $countsJson = !empty($catIncrements) ? json_encode($catIncrements) : null;
            $topCat = !empty($catIncrements) ? array_keys($catIncrements, max($catIncrements))[0] : null;
            $st = $conn->prepare(
                "INSERT IGNORE INTO crm_client_profiles
                    (user_id, lifetime_page_views, lifetime_category_counts_json, top_interest_category, last_page_slug, last_seen_at, profile_dirty, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?)"
            );
            if ($st) {
                $st->bind_param('iisssss', $userId, $newViews, $countsJson, $topCat, $lastSlug, $now, $now);
                $st->execute();
                $st->close();
            }
            return;
        }

        $counts = [];
        if (!empty($row['lifetime_category_counts_json'])) {
            $dec = json_decode((string)$row['lifetime_category_counts_json'], true);
            if (is_array($dec)) {
                $counts = $dec;
            }
        }
        foreach ($catIncrements as $cat => $inc) {
            $counts[$cat] = (int)($counts[$cat] ?? 0) + (int)$inc;
        }
        $topCat = null;
        if (!empty($counts)) {
            arsort($counts);
            $topCat = (string)array_key_first($counts);
        }
        $countsJson = !empty($counts) ? json_encode($counts) : null;
        $lifetimeTotal = (int)$row['lifetime_page_views'] + $newViews;
        $dirtyFlag = $dirty ? 1 : 0;

        $up = $conn->prepare(
            "UPDATE crm_client_profiles
             SET lifetime_page_views = ?,
                 lifetime_category_counts_json = ?,
                 top_interest_category = COALESCE(?, top_interest_category),
                 last_page_slug = COALESCE(?, last_page_slug),
                 last_seen_at = ?,
                 profile_dirty = CASE WHEN ? = 1 THEN 1 ELSE profile_dirty END,
                 updated_at = ?
             WHERE user_id = ?"
        );
        if ($up) {
            $up->bind_param('issssisi', $lifetimeTotal, $countsJson, $topCat, $lastSlug, $now, $dirtyFlag, $now, $userId);
            $up->execute();
            $up->close();
        }
    }

    private static function maybeTriggerVipRiskAlert($conn, int $userId, array $event): void
    {
        try {
            $pRes = $conn->query(
                "SELECT p.net_deposits, p.active_plan_slug, p.lifecycle_stage, p.wallet_balance,
                        u.fname, u.lname, u.email
                 FROM crm_client_profiles p
                 JOIN users u ON u.id = p.user_id
                 WHERE p.user_id = {$userId} LIMIT 1"
            );
            $p = $pRes ? $pRes->fetch_assoc() : null;
            if (!$p) {
                return;
            }
            $isVip = ((float)$p['net_deposits'] >= 1000.0)
                || in_array(strtolower((string)($p['active_plan_slug'] ?? '')), ['premium', 'vip'], true)
                || (string)$p['lifecycle_stage'] === 'vip';
            if (!$isVip) {
                return;
            }

            $bucket = gmdate('Ymd') . '_' . (int)floor((int)gmdate('H') / 6);
            $dedupeKey = "vip_risk:{$userId}:{$event['slug']}:{$bucket}";
            $check = $conn->prepare("SELECT id FROM crm_action_items WHERE dedupe_key = ? LIMIT 1");
            if ($check) {
                $check->bind_param('s', $dedupeKey);
                $check->execute();
                $exists = (bool)$check->get_result()->fetch_assoc();
                $check->close();
                if ($exists) {
                    return;
                }
            }

            $name = trim(((string)($p['fname'] ?? '')) . ' ' . ((string)($p['lname'] ?? ''))) ?: (string)$p['email'];
            $title = $event['slug'] === 'close-account'
                ? "VIP Churn Risk: {$name} opened Close Account"
                : "VIP Friction Alert: {$name} on {$event['title']}";
            $summary = "VIP client (Net Deposits $" . number_format((float)$p['net_deposits'], 2) . ") triggered: {$event['reason']}.";
            $rec = 'Review Client 360° profile immediately and reach out personally before churn occurs.';

            $ins = $conn->prepare(
                "INSERT IGNORE INTO crm_action_items
                    (dedupe_key, user_id, source_type, priority, priority_score, title, summary, ai_recommendation, suggested_channel, status, created_at, updated_at)
                 VALUES (?, ?, 'ai_risk_alert', 'critical', 960, ?, ?, ?, 'support_mail', 'open', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            if ($ins) {
                $ins->bind_param('sisss', $dedupeKey, $userId, $title, $summary, $rec);
                $ins->execute();
                $ins->close();
            }

            require_once __DIR__ . '/TelegramService.php';
            TelegramService::notifyCrmVipAlert(
                [
                    'user_id'          => $userId,
                    'name'             => $name,
                    'email'            => (string)$p['email'],
                    'net_deposits'     => (float)$p['net_deposits'],
                    'active_plan_slug' => (string)($p['active_plan_slug'] ?? 'none'),
                ],
                $title,
                $summary,
                $rec
            );
        } catch (\Throwable $e) {
            error_log('CrmTrackingService::maybeTriggerVipRiskAlert error: ' . $e->getMessage());
        }
    }

    public static function linkGuestVisitsToUser(string $guestToken, int $userId): int
    {
        $gTok = mb_substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($guestToken)), 0, 64);
        if ($gTok === '' || $userId <= 0) {
            return 0;
        }
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $sel = $conn->prepare("SELECT page_category, COUNT(*) AS cnt FROM crm_page_visits WHERE guest_token = ? AND user_id IS NULL GROUP BY page_category");
        $catIncrements = [];
        $totalLinked = 0;
        if ($sel) {
            $sel->bind_param('s', $gTok);
            $sel->execute();
            $res = $sel->get_result();
            while ($r = $res->fetch_assoc()) {
                $catIncrements[(string)$r['page_category']] = (int)$r['cnt'];
                $totalLinked += (int)$r['cnt'];
            }
            $sel->close();
        }
        if ($totalLinked <= 0) {
            return 0;
        }

        $up = $conn->prepare("UPDATE crm_page_visits SET user_id = ? WHERE guest_token = ? AND user_id IS NULL");
        if ($up) {
            $up->bind_param('is', $userId, $gTok);
            $up->execute();
            $up->close();
        }

        self::touchClientProfileAfterVisit($conn, $userId, $totalLinked, $catIncrements, null, true, gmdate('Y-m-d H:i:s'));
        return $totalLinked;
    }

    public static function getUserPageVisits(int $userId, int $limit = 60): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $limit = max(1, min(200, $limit));

        $visits = [];
        $stmt = $conn->prepare(
            "SELECT id, session_key, event_type, page_slug, page_title, page_category, url_path, referrer_slug, dwell_seconds, metadata_json, device_type, visited_at
             FROM crm_page_visits
             WHERE user_id = ?
             ORDER BY visited_at DESC, id DESC
             LIMIT ?"
        );
        if ($stmt) {
            $stmt->bind_param('ii', $userId, $limit);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $visits[] = [
                    'id'            => (int)$r['id'],
                    'session_key'   => (string)$r['session_key'],
                    'event_type'    => (string)$r['event_type'],
                    'page_slug'     => (string)$r['page_slug'],
                    'page_title'    => (string)$r['page_title'],
                    'page_category' => (string)$r['page_category'],
                    'url_path'      => (string)$r['url_path'],
                    'referrer_slug' => $r['referrer_slug'],
                    'dwell_seconds' => (int)$r['dwell_seconds'],
                    'metadata'      => !empty($r['metadata_json']) ? (json_decode((string)$r['metadata_json'], true) ?: null) : null,
                    'device_type'   => (string)$r['device_type'],
                    'visited_at'    => (string)$r['visited_at'],
                    'visited_at_iso'=> gmdate('c', strtotime((string)$r['visited_at'] . ' UTC') ?: time()),
                ];
            }
            $stmt->close();
        }

        $categories = [];
        $cRes = $conn->query(
            "SELECT page_category, COUNT(*) AS visits, COALESCE(SUM(dwell_seconds), 0) AS total_dwell
             FROM crm_page_visits
             WHERE user_id = {$userId} AND event_type = 'page_view'
             GROUP BY page_category
             ORDER BY visits DESC"
        );
        if ($cRes) {
            while ($cr = $cRes->fetch_assoc()) {
                $categories[] = [
                    'category'    => (string)$cr['page_category'],
                    'visits'      => (int)$cr['visits'],
                    'total_dwell' => (int)$cr['total_dwell'],
                ];
            }
        }

        $topPages = [];
        $tRes = $conn->query(
            "SELECT page_slug, MAX(page_title) AS page_title, MAX(page_category) AS page_category,
                    COUNT(*) AS visits, COALESCE(SUM(dwell_seconds), 0) AS total_dwell, MAX(visited_at) AS last_visit
             FROM crm_page_visits
             WHERE user_id = {$userId} AND event_type = 'page_view'
             GROUP BY page_slug
             ORDER BY visits DESC, last_visit DESC
             LIMIT 10"
        );
        if ($tRes) {
            while ($tr = $tRes->fetch_assoc()) {
                $topPages[] = [
                    'page_slug'     => (string)$tr['page_slug'],
                    'page_title'    => (string)$tr['page_title'],
                    'page_category' => (string)$tr['page_category'],
                    'visits'        => (int)$tr['visits'],
                    'total_dwell'   => (int)$tr['total_dwell'],
                    'last_visit'    => (string)$tr['last_visit'],
                ];
            }
        }

        $friction = array_values(array_filter($visits, fn($v) => $v['event_type'] === 'friction'));

        return [
            'visits'             => $visits,
            'category_breakdown' => $categories,
            'top_pages'          => $topPages,
            'friction_events'    => $friction,
        ];
    }

    public static function pruneOldVisits(int $retentionDays = 90, bool $force = false): int
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $today = gmdate('Y-m-d');
        if (!$force) {
            $lastRun = (string)PlatformService::getSetting('crm_last_visit_prune_date', '');
            if ($lastRun === $today) {
                return 0;
            }
        }

        $days = max(7, min(365, $retentionDays));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $deleted = 0;

        $stmt = $conn->prepare("DELETE FROM crm_page_visits WHERE visited_at < ? LIMIT 5000");
        if ($stmt) {
            $stmt->bind_param('s', $cutoff);
            $stmt->execute();
            $deleted = (int)$stmt->affected_rows;
            $stmt->close();
        }

        try {
            PlatformService::upsertSettings(['crm_last_visit_prune_date' => $today]);
        } catch (\Throwable $e) {
            // Non-fatal
        }

        return $deleted;
    }
}
