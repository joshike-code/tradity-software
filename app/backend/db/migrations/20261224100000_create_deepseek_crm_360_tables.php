<?php

use Phinx\Migration\AbstractMigration;

class CreateDeepseekCrm360Tables extends AbstractMigration
{
    public function up()
    {
        if (!$this->hasTable('crm_page_visits')) {
            $this->execute("
                CREATE TABLE crm_page_visits (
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
        }

        if (!$this->hasTable('crm_client_profiles')) {
            $this->execute("
                CREATE TABLE crm_client_profiles (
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
        }

        if (!$this->hasTable('crm_action_items')) {
            $this->execute("
                CREATE TABLE crm_action_items (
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
        }

        if (!$this->hasTable('crm_automation_rules')) {
            $this->execute("
                CREATE TABLE crm_automation_rules (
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
        }

        if (!$this->hasTable('crm_automation_logs')) {
            $this->execute("
                CREATE TABLE crm_automation_logs (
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
        }

        if (!$this->hasTable('crm_ai_briefings')) {
            $this->execute("
                CREATE TABLE crm_ai_briefings (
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
        }

        // Seed 9 default Copilot-First (suggest_only) automation rules
        $rules = [
            [
                'rule_key' => 'idle_funds_plan_ready',
                'name' => 'Idle Funds Ready for Paid Plan',
                'description' => 'User has enough Central USD Wallet balance to activate a paid Plan minimum right now, but has no active plan.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 72,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['require_no_active_plan' => true]),
                'ai_prompt_guidance' => 'Politely highlight that their existing wallet balance already qualifies for the recommended plan—no extra deposit required—and outline how activating it unlocks plan benefits.',
            ],
            [
                'rule_key' => 'near_plan_threshold',
                'name' => 'Close to Plan Funding Threshold',
                'description' => 'User wallet balance is within 40% of a paid Plan minimum; surfaces exact funding gap to nudge a small top-up.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 72,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['max_gap_ratio' => 0.40]),
                'ai_prompt_guidance' => 'Mention the exact dollar gap separating their current wallet balance from unlocking the recommended plan, keeping it encouraging and transparent.',
            ],
            [
                'rule_key' => 'plan_page_high_intent',
                'name' => 'High-Intent Plan Browser',
                'description' => 'Visited paid Plan pages 2+ times in the last 7 days without activating a paid plan.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 48,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['min_plan_visits_7d' => 2]),
                'ai_prompt_guidance' => 'Reference their interest in trading plans, offer to answer any questions about minimum funding, cycle duration, or automation, and invite them to reply.',
            ],
            [
                'rule_key' => 'options_trader_no_plan',
                'name' => 'Options Trader Without Paid Plan',
                'description' => 'User is actively trading Options or visiting /automate without an active paid plan.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 96,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['min_options_trades_or_visits' => 2]),
                'ai_prompt_guidance' => 'Acknowledge their Options activity and explain how pairing manual trading with a paid Plan unlocks Options Automation and structured risk limits.',
            ],
            [
                'rule_key' => 'plan_bot_idle',
                'name' => 'Paid Plan Bot Idle / Not Running',
                'description' => 'Active paid Plan holder whose Options Automation Bot is not currently running.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 96,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['require_active_plan' => true]),
                'ai_prompt_guidance' => 'Help them activate their Options Automation Bot on their Plan account (PLN...) so they get full value from their active plan cycle.',
            ],
            [
                'rule_key' => 'plan_expiring_or_expired',
                'name' => 'Plan Expiring Soon or Expired',
                'description' => 'Active paid plan expiring within 5 days or recently expired—ideal renewal/upgrade window.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 72,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['expiring_within_days' => 5]),
                'ai_prompt_guidance' => 'Remind them their plan cycle is ending or has ended, congratulate their progress, and offer smooth renewal or upgrade options.',
            ],
            [
                'rule_key' => 'deposit_abandonment',
                'name' => 'Deposit Hesitation / Abandonment',
                'description' => 'Visited deposit pages 2+ times in the last 7 days with no pending or completed deposit.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 48,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['min_deposit_visits_7d' => 2]),
                'ai_prompt_guidance' => 'Check in helpfully in case they ran into a bank, card, or crypto network question while funding their account.',
            ],
            [
                'rule_key' => 'unverified_kyc_blocker',
                'name' => 'Unverified KYC Blocker',
                'description' => 'Visited KYC/POI/POA pages without completing verification.',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 72,
                'min_ltv_manual_approval' => 1000.00,
                'conditions_json' => json_encode(['min_kyc_visits_7d' => 1]),
                'ai_prompt_guidance' => 'Provide clear, reassuring guidance to complete identity/address verification so deposits, plans, and withdrawals remain smooth.',
            ],
            [
                'rule_key' => 'vip_churn_or_dormant',
                'name' => 'VIP Churn Watch & 14-Day Dormant Trader',
                'description' => 'Funded trader inactive for 14+ days OR VIP showing friction/withdrawal/close-account intent (also sends instant Telegram alert for VIP risk).',
                'execution_mode' => 'suggest_only',
                'cooldown_hours' => 120,
                'min_ltv_manual_approval' => 500.00,
                'conditions_json' => json_encode(['dormant_days' => 14, 'vip_net_deposits' => 1000]),
                'ai_prompt_guidance' => 'Warm, personal retention check-in offering dedicated assistance with their account, open questions, or next plan step.',
            ],
        ];

        $conn = $this->getAdapter()->getConnection();
        foreach ($rules as $r) {
            $stmt = $conn->prepare(
                "INSERT IGNORE INTO crm_automation_rules
                    (rule_key, name, description, is_enabled, execution_mode, conditions_json, cooldown_hours, min_ltv_manual_approval, ai_prompt_guidance, updated_at)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
            );
            if ($stmt) {
                $stmt->execute([
                    $r['rule_key'],
                    $r['name'],
                    $r['description'],
                    $r['execution_mode'],
                    $r['conditions_json'],
                    $r['cooldown_hours'],
                    $r['min_ltv_manual_approval'],
                    $r['ai_prompt_guidance'],
                ]);
            }
        }
    }

    public function down()
    {
        foreach (['crm_ai_briefings', 'crm_automation_logs', 'crm_automation_rules', 'crm_action_items', 'crm_client_profiles', 'crm_page_visits'] as $t) {
            if ($this->hasTable($t)) {
                $this->table($t)->drop()->save();
            }
        }
    }
}
