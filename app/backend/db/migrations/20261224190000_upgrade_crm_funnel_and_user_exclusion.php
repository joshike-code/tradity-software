<?php

use Phinx\Migration\AbstractMigration;

class UpgradeCrmFunnelAndUserExclusion extends AbstractMigration
{
    public function up()
    {
        // 1. Add excluded_from_system column + index on users
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            if (!$users->hasColumn('excluded_from_system')) {
                $this->execute("ALTER TABLE users ADD COLUMN excluded_from_system TINYINT(1) NOT NULL DEFAULT 0");
            }
            $idx = $this->fetchAll("SHOW INDEX FROM users WHERE Key_name = 'idx_users_role_excluded'");
            if (empty($idx)) {
                $this->execute("ALTER TABLE users ADD INDEX idx_users_role_excluded (role, excluded_from_system)");
            }
        }

        // 2. Add demo trading & expansion readiness columns on crm_client_profiles
        if ($this->hasTable('crm_client_profiles')) {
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
            $existingCols = [];
            foreach ($this->fetchAll("SHOW COLUMNS FROM crm_client_profiles") as $r) {
                $existingCols[$r['Field']] = true;
            }
            foreach ($cols as $name => $def) {
                if (!isset($existingCols[$name])) {
                    $this->execute("ALTER TABLE crm_client_profiles ADD COLUMN `{$name}` {$def}");
                }
            }

            $indexes = [
                'idx_ccp_deposit_score'   => 'deposit_readiness_score',
                'idx_ccp_expansion_score' => 'expansion_readiness_score',
                'idx_ccp_track'           => 'conversion_track',
            ];
            foreach ($indexes as $idxName => $colName) {
                $chk = $this->fetchAll("SHOW INDEX FROM crm_client_profiles WHERE Key_name = '{$idxName}'");
                if (empty($chk)) {
                    $this->execute("ALTER TABLE crm_client_profiles ADD INDEX `{$idxName}` (`{$colName}`)");
                }
            }
        }

        // 3. Seed default crm_acquisition_strategy in platform table (note: column is `key`)
        if ($this->hasTable('platform')) {
            $this->execute(
                "INSERT IGNORE INTO platform (`key`, `value`) VALUES ('crm_acquisition_strategy', 'demo_first')"
            );
        }

        // 4. Seed new prioritized FTD & Plan Expansion CRM automation rules
        if ($this->hasTable('crm_automation_rules')) {
            $rules = [
                [
                    'new_user_try_demo',
                    'New Unfunded User: Try Risk-Free Demo',
                    'Unfunded signup (no deposit, 0 demo trades) invited warmly to explore the free Demo account first (adapts to enabled Options / CFDs modules).',
                    'suggest_only',
                    48,
                    1000.00,
                    '{"strategy":"demo_first","min_hours_since_reg":6,"max_hours_since_reg":168,"require_zero_demo":true}',
                    'Be warm and zero-pressure. Invite them to try the free $10,000 Demo first (mention Options Demo or CFDs Demo ONLY if enabled). Do not push for a deposit yet.'
                ],
                [
                    'demo_trader_bridge_to_plan',
                    'Demo Trader (Non-Pro / Mixed Results) → Paid Plan Bridge',
                    'Unfunded user practicing on Demo with mixed or negative results — gently introduces paid Plan benefits so they do not have to guess trades manually.',
                    'suggest_only',
                    72,
                    1000.00,
                    '{"strategy":"demo_first","min_demo_trades":2,"max_win_rate":55}',
                    'Empathize that manual trading takes time to master. Softly bridge them to starting with an entry deposit + Basic Plan (highlight Options AI Automation for structured daily cycles and/or CFDs tighter spreads & leverage — ONLY if enabled). Never guarantee profits.'
                ],
                [
                    'demo_winner_ready_to_deposit',
                    'Winning Demo Trader Ready to Deposit',
                    'Unfunded user with profitable Demo momentum (3+ trades, positive PnL) — congratulates them and invites transitioning to a real deposit & entry Plan.',
                    'suggest_only',
                    72,
                    1000.00,
                    '{"strategy":"demo_first","min_demo_trades":3,"require_positive_pnl":true}',
                    'Congratulate them warmly on their exact simulated Demo profit and trade count. Suggest starting modestly with a real deposit + entry Plan to turn momentum into withdrawable returns. Never guarantee future profits.'
                ],
                [
                    'direct_unfunded_to_plan',
                    'Direct Unfunded Signup → Deposit & Entry Plan',
                    'Used when admin selects Direct-to-Plan strategy: guides new unfunded signups directly to their first deposit and entry paid Plan.',
                    'suggest_only',
                    72,
                    1000.00,
                    '{"strategy":"direct_plan","min_hours_since_reg":12}',
                    'Friendly, non-pushy onboarding showing the easiest deposit rail and the benefits of activating an entry paid Plan (referencing ONLY enabled Options/CFDs features). Never guarantee profits.'
                ],
                [
                    'kyc_done_no_deposit',
                    'KYC Verified / Basic Done — Still Unfunded',
                    'User completed Basic KYC or POI verification but has not deposited yet — congratulates them and offers friction-free help with their first deposit.',
                    'suggest_only',
                    72,
                    1000.00,
                    '{"require_unfunded":true}',
                    'Congratulate them on completing verification. Offer gentle, helpful guidance to fund their account or bridge from Demo to a starter Plan without sounding pushy.'
                ],
                [
                    'active_plan_midcycle_topup',
                    'Active Plan Holder: Mid-Cycle Top-Up Opportunity',
                    'Active Basic/Premium plan holder earning cycle profits — highlights that top-ups are allowed anytime and immediately scale daily targets.',
                    'suggest_only',
                    96,
                    1000.00,
                    '{"min_days_active":4,"min_days_left":5}',
                    'Celebrate their realized cycle profit so far (funded amount vs current balance). Explain calmly that topping up anytime scales daily targets immediately without resetting their cycle.'
                ],
            ];

            $conn = $this->getAdapter()->getConnection();
            $stmt = $conn->prepare(
                "INSERT IGNORE INTO crm_automation_rules
                    (rule_key, name, description, is_enabled, execution_mode, cooldown_hours, min_ltv_manual_approval, conditions_json, ai_prompt_guidance, updated_at)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
            );
            foreach ($rules as $r) {
                $stmt->execute($r);
            }

            // Upgrade existing rules guidance for stronger non-pushy FTD & Upgrade positioning
            $upd1 = $conn->prepare("UPDATE crm_automation_rules SET description = ?, ai_prompt_guidance = ?, updated_at = UTC_TIMESTAMP() WHERE rule_key = 'plan_expiring_or_expired'");
            $upd1->execute([
                'Plan expiring within 5 days or recently expired — celebrate cycle profit and pitch rolling over + upgrading to the next higher plan tier.',
                'Cite their exact cycle performance (funded_amount -> balance and realized profit) and offer a smooth rollover + upgrade to the next higher plan tier (Basic -> Premium -> VIP), stating the exact funding gap and unlocked features.'
            ]);

            $upd2 = $conn->prepare("UPDATE crm_automation_rules SET description = ?, ai_prompt_guidance = ?, updated_at = UTC_TIMESTAMP() WHERE rule_key = 'deposit_abandonment'");
            $upd2->execute([
                'Unfunded user visited deposit pages 2+ times in 7 days with no pending deposit — gentle, helpful offer to pick the easiest funding method.',
                'Do NOT sound pushy or salesy. Simply ask if they ran into any question about crypto networks, bank transfer, or payment options, and offer to walk them through their first deposit smoothly.'
            ]);
        }
    }

    public function down()
    {
        if ($this->hasTable('crm_automation_rules')) {
            $keys = [
                'new_user_try_demo',
                'demo_trader_bridge_to_plan',
                'demo_winner_ready_to_deposit',
                'direct_unfunded_to_plan',
                'kyc_done_no_deposit',
                'active_plan_midcycle_topup',
            ];
            $in = "'" . implode("','", $keys) . "'";
            $this->execute("DELETE FROM crm_automation_rules WHERE rule_key IN ({$in})");
        }
        if ($this->hasTable('platform')) {
            $this->execute("DELETE FROM platform WHERE `key` = 'crm_acquisition_strategy'");
        }
        if ($this->hasTable('crm_client_profiles')) {
            $cols = [
                'demo_trades_count', 'demo_wins_count', 'demo_net_pnl', 'last_demo_trade_at',
                'deposit_readiness_score', 'expansion_readiness_score',
                'active_plan_funded', 'active_plan_profit', 'active_plan_days_left', 'conversion_track',
            ];
            $existingCols = [];
            foreach ($this->fetchAll("SHOW COLUMNS FROM crm_client_profiles") as $r) {
                $existingCols[$r['Field']] = true;
            }
            foreach ($cols as $c) {
                if (isset($existingCols[$c])) {
                    $this->execute("ALTER TABLE crm_client_profiles DROP COLUMN `{$c}`");
                }
            }
        }
        if ($this->hasTable('users')) {
            $idx = $this->fetchAll("SHOW INDEX FROM users WHERE Key_name = 'idx_users_role_excluded'");
            if (!empty($idx)) {
                $this->execute("ALTER TABLE users DROP INDEX idx_users_role_excluded");
            }
            if ($this->table('users')->hasColumn('excluded_from_system')) {
                $this->execute("ALTER TABLE users DROP COLUMN excluded_from_system");
            }
        }
    }
}
