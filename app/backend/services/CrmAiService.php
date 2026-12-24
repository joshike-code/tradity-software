<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CrmTrackingService.php';
require_once __DIR__ . '/CrmProfileService.php';
require_once __DIR__ . '/DeepSeekService.php';
require_once __DIR__ . '/PlatformService.php';

class CrmAiService
{
    public static function getPlatformName(): string
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $name = trim((string)($keys['platform']['name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($_ENV['PLATFORM_NAME'] ?? getenv('PLATFORM_NAME') ?: 'Platform'));
        }
        return $name !== '' ? $name : 'Platform';
    }

    public static function analyzeUser360(int $userId, bool $force = false): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        $data = CrmProfileService::getClient360($userId);
        $profile = $data['profile'];
        $user = $data['user'];

        if (!$force && empty($profile['profile_dirty']) && !empty($profile['last_ai_analyzed_at'])) {
            $ageSec = time() - strtotime((string)$profile['last_ai_analyzed_at'] . ' UTC');
            if ($ageSec < 1800) {
                return ['ok' => true, 'cached' => true, 'profile' => $profile];
            }
        }

        $snapshot = [
            'name'                   => trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? '')),
            'email'                  => $user['email'] ?? '',
            'country'                => $user['reg_country'] ?? '',
            'status'                 => $user['status'] ?? 'active',
            'wallet_balance'         => $profile['wallet_balance'],
            'ftd_completed'          => (bool)$profile['ftd_completed'],
            'total_deposits'         => $profile['total_deposits'],
            'total_withdrawals'      => $profile['total_withdrawals'],
            'net_deposits'           => $profile['net_deposits'],
            'pending_deposits_count' => $profile['pending_deposits_count'],
            'pending_withdrawals_count' => $profile['pending_withdrawals_count'],
            'basic_kyc_completed'    => !empty($user['basic_kyc_completed']),
            'poi_status'             => $user['poi_status'] ?? 'unverified',
            'poa_status'             => $user['poa_status'] ?? 'unverified',
            'active_plan_slug'       => $profile['active_plan_slug'],
            'active_plan_funded'     => $profile['active_plan_funded'] ?? 0,
            'active_plan_profit'     => $profile['active_plan_profit'] ?? 0,
            'active_plan_days_left'  => $profile['active_plan_days_left'] ?? null,
            'plan_status'            => $profile['plan_status'],
            'plan_expires_at'        => $profile['plan_expires_at'],
            'recommended_plan_slug'  => $profile['recommended_plan_slug'],
            'plan_funding_gap'       => $profile['plan_funding_gap'],
            'plan_readiness_score'   => $profile['plan_readiness_score'],
            'deposit_readiness_score'=> $profile['deposit_readiness_score'] ?? 0,
            'expansion_readiness_score' => $profile['expansion_readiness_score'] ?? 0,
            'conversion_track'       => $profile['conversion_track'] ?? 'ftd_demo_nudge',
            'acquisition_strategy'   => CrmProfileService::getAcquisitionStrategy(),
            'demo_trades_count'      => $profile['demo_trades_count'] ?? 0,
            'demo_wins_count'        => $profile['demo_wins_count'] ?? 0,
            'demo_net_pnl'           => $profile['demo_net_pnl'] ?? 0,
            'total_trades_count'     => $profile['total_trades_count'],
            'options_trades_count'   => $profile['options_trades_count'],
            'automation_status'      => $profile['automation_status'],
            'recent_pages'           => array_map(fn($v) => [
                'page' => $v['page_title'],
                'cat'  => $v['page_category'],
                'type' => $v['event_type'],
                'dwell_s' => $v['dwell_seconds'],
                'at'   => $v['visited_at'],
            ], array_slice($data['pages']['visits'] ?? [], 0, 15)),
            'recent_emails'          => array_map(fn($e) => [
                'dir'     => $e['direction'],
                'subject' => $e['subject'],
                'snippet' => mb_substr((string)$e['snippet'], 0, 140),
            ], array_slice($data['comms']['emails'] ?? [], 0, 5)),
            'recent_chats'           => array_map(fn($c) => [
                'handler' => $c['handler_type'],
                'last_msg'=> mb_substr((string)$c['last_message'], 0, 140),
                'count'   => $c['message_count'],
            ], array_slice($data['comms']['chats'] ?? [], 0, 4)),
            'admin_notes'            => array_map(fn($n) => mb_substr((string)$n['note'], 0, 140), array_slice($data['notes'] ?? [], 0, 5)),
        ];

        $ai = DeepSeekService::analyzeClient360Profile(
            $snapshot,
            self::getPlatformName(),
            $data['plans_catalog'],
            $data['feature_flags']
        );

        $now = gmdate('Y-m-d H:i:s');
        if (!empty($ai['success'])) {
            $insightsJson = json_encode($ai['ai_behavioral_insights'], JSON_UNESCAPED_SLASHES);
            $tagsJson = json_encode($ai['ai_tags'], JSON_UNESCAPED_SLASHES);
            $stageLocked = (int)$profile['stage_locked_by_admin'];
            $nextStage = (!$stageLocked && $ai['suggested_stage'] !== '') ? $ai['suggested_stage'] : $profile['lifecycle_stage'];

            $st = $conn->prepare(
                "UPDATE crm_client_profiles SET
                    lifecycle_stage = ?,
                    ai_summary = ?,
                    ai_plan_pitch_angle = ?,
                    ai_behavioral_insights_json = ?,
                    ai_next_best_action = ?,
                    ai_recommended_channel = ?,
                    ai_tags_json = ?,
                    engagement_score = ?,
                    conversion_likelihood = ?,
                    churn_risk_score = ?,
                    sentiment = ?,
                    profile_dirty = 0,
                    last_ai_analyzed_at = ?,
                    updated_at = ?
                 WHERE user_id = ?"
            );
            if ($st) {
                $st->bind_param(
                    'sssssssiiisssi',
                    $nextStage,
                    $ai['ai_summary'],
                    $ai['ai_plan_pitch_angle'],
                    $insightsJson,
                    $ai['ai_next_best_action'],
                    $ai['ai_recommended_channel'],
                    $tagsJson,
                    $ai['engagement_score'],
                    $ai['conversion_likelihood'],
                    $ai['churn_risk_score'],
                    $ai['sentiment'],
                    $now,
                    $now,
                    $userId
                );
                $st->execute();
                $st->close();
            }
            return ['ok' => true, 'fallback' => false, 'profile' => CrmProfileService::getProfileRow($userId)];
        }

        // Deterministic fallback summary when DeepSeek key isn't configured
        $fallback = self::buildDeterministicDossier($profile, $user);
        $insightsJson = json_encode($fallback['insights'], JSON_UNESCAPED_SLASHES);
        $tagsJson = json_encode($fallback['tags'], JSON_UNESCAPED_SLASHES);
        $st = $conn->prepare(
            "UPDATE crm_client_profiles SET
                ai_summary = COALESCE(NULLIF(ai_summary, ''), ?),
                ai_plan_pitch_angle = ?,
                ai_behavioral_insights_json = ?,
                ai_next_best_action = ?,
                ai_recommended_channel = ?,
                ai_tags_json = ?,
                profile_dirty = 0,
                last_ai_analyzed_at = ?,
                updated_at = ?
             WHERE user_id = ?"
        );
        if ($st) {
            $st->bind_param(
                'ssssssssi',
                $fallback['summary'],
                $fallback['plan_pitch'],
                $insightsJson,
                $fallback['next_action'],
                $fallback['channel'],
                $tagsJson,
                $now,
                $now,
                $userId
            );
            $st->execute();
            $st->close();
        }
        return ['ok' => true, 'fallback' => true, 'note' => $ai['error'] ?? 'Used smart heuristic profile', 'profile' => CrmProfileService::getProfileRow($userId)];
    }

    private static function buildDeterministicDossier(array $p, array $u): array
    {
        $name = trim(($u['fname'] ?? '') . ' ' . ($u['lname'] ?? '')) ?: ($u['email'] ?? 'Client');
        $wallet = number_format((float)$p['wallet_balance'], 2);
        $net = number_format((float)$p['net_deposits'], 2);
        $rawRecSlug = strtolower(trim((string)($p['recommended_plan_slug'] ?? '')));
        $recPlan = ($rawRecSlug !== '' && $rawRecSlug !== 'free') ? ucfirst($rawRecSlug) : 'Basic';
        $gap = (float)$p['plan_funding_gap'];

        $insights = [];
        $tags = [];

        $track = (string)($p['conversion_track'] ?? 'ftd_demo_nudge');
        $demoCnt = (int)($p['demo_trades_count'] ?? 0);
        $demoPnl = (float)($p['demo_net_pnl'] ?? 0);
        $planProfit = (float)($p['active_plan_profit'] ?? 0);
        $planDaysLeft = $p['active_plan_days_left'] ?? null;
        $optionsEnabled = PlatformService::isOptionsEnabled(true);
        $cfdsEnabled = PlatformService::isCfdsEnabled(true);
        $demoLabel = ($optionsEnabled && $cfdsEnabled) ? 'Options/CFDs Demo' : ($optionsEnabled ? 'Options Demo' : ($cfdsEnabled ? 'CFDs Demo' : 'Demo'));

        if ($track === 'plan_upgrade' || $p['plan_status'] === 'expiring_soon' || $p['plan_status'] === 'expired') {
            $planPitch = "Plan cycle ending/ended" . ($planProfit > 0 ? " (+\$" . number_format($planProfit, 2) . " profit)" : "") . " — prime window to roll matured funds and upgrade to {$recPlan}.";
            $nextAction = "Draft an upgrade/renewal pitch highlighting cycle performance and {$recPlan} benefits.";
            $tags[] = 'plan-upgrade';
        } elseif ($track === 'plan_topup' && $p['plan_status'] === 'active') {
            $dText = $planDaysLeft !== null ? "{$planDaysLeft}d left" : "active cycle";
            $planPitch = "Active plan holder ({$dText}" . ($planProfit > 0 ? ", +\$" . number_format($planProfit, 2) . " profit" : "") . ") — mid-cycle top-up scales daily targets immediately.";
            $nextAction = "Share a friendly mid-cycle top-up note showing how extra funding boosts daily targets.";
            $tags[] = 'plan-topup';
        } elseif ($track === 'ftd_demo_winner') {
            $planPitch = "{$name} earned +\$" . number_format($demoPnl, 2) . " simulated profit over {$demoCnt} {$demoLabel} trades — ideal moment to transition to a real deposit & {$recPlan}.";
            $nextAction = "Congratulate on Demo momentum and offer a low-pressure start with {$recPlan}.";
            $tags[] = 'demo-winner';
        } elseif ($track === 'ftd_demo_struggle') {
            $planPitch = "{$name} has tried {$demoCnt} {$demoLabel} trades with mixed results — gently introduce {$recPlan} so they do not have to guess trades manually.";
            $nextAction = "Send a supportive Demo-to-Plan bridge message via Andy AI or Support Mail.";
            $tags[] = 'demo-bridge';
        } elseif ($track === 'ftd_demo_nudge') {
            $planPitch = "Unfunded signup with 0 demo trades yet — invite warmly to explore the free \$10,000 {$demoLabel} first with zero pressure.";
            $nextAction = "Send a welcoming {$demoLabel} invite via Andy AI.";
            $tags[] = 'try-demo-first';
        } elseif ($track === 'ftd_direct_deposit') {
            $planPitch = "Unfunded signup (Direct-to-Plan strategy) — guide smoothly toward their first deposit and {$recPlan}.";
            $nextAction = "Share easiest deposit method and {$recPlan} overview.";
            $tags[] = 'ftd-direct';
        } elseif ($p['plan_status'] === 'none' && $gap <= 0 && (float)$p['wallet_balance'] > 0 && $p['recommended_plan_slug']) {
            $planPitch = "{$name} already holds \${$wallet} in their wallet—enough to activate {$recPlan} with zero extra deposit.";
            $nextAction = "Send a personalized {$recPlan} activation guide via Support Mail or Andy AI.";
            $tags[] = 'plan-ready-wallet';
        } elseif ($gap > 0 && $p['recommended_plan_slug']) {
            $gapStr = number_format($gap, 2);
            $planPitch = "Just \${$gapStr} more in wallet funds unlocks {$recPlan} (current wallet: \${$wallet}).";
            $nextAction = "Invite {$name} to top up \${$gapStr} to qualify for {$recPlan}.";
            $tags[] = 'near-plan-gap';
        } else {
            $planPitch = "Keep monitoring page intent and trading activity to position {$recPlan}.";
            $nextAction = "Review recent activity and engage via Andy AI or Support Mail.";
        }

        if ((int)$p['plans_page_visits_7d'] >= 2) {
            $insights[] = "Visited Plan pages {$p['plans_page_visits_7d']}× in the last 7 days.";
            $tags[] = 'plan-browser';
        }
        if ((int)$p['deposit_page_visits_7d'] >= 2 && (int)$p['pending_deposits_count'] === 0) {
            $insights[] = "Visited Deposit pages {$p['deposit_page_visits_7d']}× this week with no pending deposit.";
            $tags[] = 'deposit-hesitant';
        }
        if ((int)$p['options_trades_count'] > 0 && $p['plan_status'] !== 'active') {
            $insights[] = "Placed {$p['options_trades_count']} Options trade(s) without an active paid plan.";
            $tags[] = 'options-prospect';
        }
        if ((int)$p['unread_emails_count'] > 0) {
            $insights[] = "Has {$p['unread_emails_count']} unread support email(s) awaiting reply.";
        }
        if ((int)$p['friction_events_7d'] > 0) {
            $insights[] = "Hit {$p['friction_events_7d']} friction/drop-off event(s) in the last 7 days.";
            $tags[] = 'needs-help';
        }
        if (empty($insights)) {
            $insights[] = "Net Deposits: \${$net} · Page views (30d): {$p['total_page_views_30d']} · Chats: {$p['total_chat_sessions']}.";
        }

        $summary = "{$name} has \${$wallet} wallet balance (\${$net} net deposits), Plan status: {$p['plan_status']}, and Readiness score {$p['plan_readiness_score']}/100.";
        return [
            'summary'     => $summary,
            'plan_pitch'  => $planPitch,
            'insights'    => $insights,
            'next_action' => $nextAction,
            'channel'     => (int)$p['unread_emails_count'] > 0 ? 'support_mail' : 'andy_chat',
            'tags'        => array_slice(array_unique($tags), 0, 5),
        ];
    }

    public static function processDirtyProfilesBatch(int $limit = 6): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $limit = max(1, min(20, $limit));

        $res = $conn->query(
            "SELECT p.user_id FROM crm_client_profiles p
             INNER JOIN users u ON u.id = p.user_id
             WHERE p.profile_dirty = 1 AND u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0
             ORDER BY COALESCE(p.last_seen_at, p.updated_at) DESC, p.deposit_readiness_score DESC, p.expansion_readiness_score DESC, p.plan_readiness_score DESC
             LIMIT {$limit}"
        );
        if (!$res) {
            return ['processed' => 0];
        }
        $processed = 0;
        while ($r = $res->fetch_assoc()) {
            try {
                self::analyzeUser360((int)$r['user_id'], true);
                $processed++;
            } catch (\Throwable $e) {
                error_log('CrmAiService batch error: ' . $e->getMessage());
            }
        }
        return ['processed' => $processed];
    }

    public static function getOrGenerateExecutiveBriefing(bool $forceRefresh = false, string $type = 'live'): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        if (!$forceRefresh && $type === 'live') {
            $res = $conn->query("SELECT * FROM crm_ai_briefings WHERE briefing_type = 'live' ORDER BY id DESC LIMIT 1");
            $row = $res ? $res->fetch_assoc() : null;
            if ($row && (time() - strtotime((string)$row['created_at'] . ' UTC')) < 1200) {
                return [
                    'id'                 => (int)$row['id'],
                    'briefing_type'      => (string)$row['briefing_type'],
                    'headline'           => (string)$row['headline'],
                    'summary'            => (string)$row['summary'],
                    'priorities'         => json_decode((string)($row['priorities_json'] ?? '[]'), true) ?: [],
                    'plan_focus_callout' => (string)($row['plan_focus_callout'] ?? ''),
                    'created_at'         => (string)$row['created_at'],
                    'created_at_iso'     => gmdate('c', strtotime((string)$row['created_at'] . ' UTC') ?: time()),
                    'cached'             => true,
                ];
            }
        }

        $kpis = CrmProfileService::getSalesRetentionKpis(30);
        $pipe = CrmProfileService::getPipeline(['sort' => 'plan_readiness', 'limit' => 5]);
        $topProspects = array_map(fn($c) => [
            'name'        => $c['name'] ?? '',
            'wallet'      => $c['wallet_balance'] ?? 0,
            'plan_status' => $c['plan_status'] ?? 'none',
            'rec_plan'    => $c['recommended_plan_slug'] ?? null,
            'gap'         => $c['plan_funding_gap'] ?? 0,
            'score'       => $c['plan_readiness_score'] ?? 0,
        ], $pipe['clients'] ?? []);

        $urgent = [];
        $uRes = $conn->query("SELECT title, priority, source_type FROM crm_action_items WHERE status = 'open' ORDER BY priority_score DESC LIMIT 6");
        if ($uRes) {
            while ($ur = $uRes->fetch_assoc()) {
                $urgent[] = $ur;
            }
        }

        $ai = DeepSeekService::generateAdminExecutiveBriefing($kpis, $topProspects, $urgent, self::getPlatformName());
        if (!empty($ai['success'])) {
            $headline = $ai['headline'];
            $summary = $ai['summary'];
            $priorities = $ai['priorities'];
            $planCallout = $ai['plan_focus_callout'];
        } else {
            // Sharp deterministic fallback briefing (FTD #1, Expansion #2, Wallet→Plan #3)
            $pendTotal = (int)$kpis['pending_deposits_count'] + (int)$kpis['pending_withdrawals_count'] + (int)$kpis['pending_kyc_count'];
            $ftdLeads = (int)($kpis['ftd_leads_count'] ?? 0);
            $demoUsers = (int)($kpis['demo_active_users'] ?? 0);
            $expOpp = (int)($kpis['plan_expansion_count'] ?? 0);
            $stratLbl = ($kpis['acquisition_strategy'] ?? 'demo_first') === 'direct_plan' ? 'Direct-to-Plan' : 'Demo-First';
            $headline = "{$ftdLeads} FTD deposit lead(s), {$expOpp} plan expansion(s) & {$pendTotal} pending review(s)";
            $summary = "Total users: {$kpis['total_users']} (+{$kpis['new_users_7d']} this week) · {$kpis['ftd_users']} funded · {$kpis['paid_plan_users']} active paid Plan(s) ({$kpis['plan_conversion_rate']}% conv). "
                . "Strategy: {$stratLbl} with {$demoUsers} unfunded user(s) practicing on Demo and {$kpis['ready_for_plan_count']} wallet-ready prospect(s) holding $" . number_format((float)$kpis['ready_for_plan_wallet'], 2) . ".";
            $priorities = [];
            if ($kpis['pending_withdrawals_count'] > 0) $priorities[] = "Review {$kpis['pending_withdrawals_count']} pending withdrawal(s) totaling $" . number_format((float)$kpis['pending_withdrawals_amount'], 2);
            if ($kpis['pending_deposits_count'] > 0) $priorities[] = "Verify {$kpis['pending_deposits_count']} pending deposit(s) totaling $" . number_format((float)$kpis['pending_deposits_amount'], 2);
            if ($ftdLeads > 0) $priorities[] = "Nurture {$ftdLeads} unfunded FTD lead(s) ({$demoUsers} on Demo) using {$stratLbl}";
            if ($expOpp > 0) $priorities[] = "Pitch top-up / upgrade to {$expOpp} existing Plan holder(s) ({$kpis['expiring_plans_5d']} expiring soon)";
            if ($kpis['ready_for_plan_count'] > 0) $priorities[] = "Convert {$kpis['ready_for_plan_count']} wallet-funded prospect(s) to paid Plans";
            if (empty($priorities)) $priorities[] = "Monitor live visitor activity and follow up with active prospects.";
            $planCallout = $ftdLeads > 0
                ? "Priority #1: {$ftdLeads} unfunded lead(s) ready for non-pushy {$stratLbl} nurturing; Priority #2: {$expOpp} Plan holder(s) ready for top-up or tier upgrade."
                : ($expOpp > 0 ? "{$expOpp} Plan holder(s) primed for mid-cycle top-up or renewal upgrade." : "Guide new signups toward Demo practice and paid Plans.");
        }

        $pJson = json_encode($priorities, JSON_UNESCAPED_SLASHES);
        $kJson = json_encode($kpis, JSON_UNESCAPED_SLASHES);
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $conn->prepare(
            "INSERT INTO crm_ai_briefings (briefing_type, headline, summary, priorities_json, plan_focus_callout, kpi_snapshot_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $id = 0;
        if ($stmt) {
            $stmt->bind_param('sssssss', $type, $headline, $summary, $pJson, $planCallout, $kJson, $now);
            $stmt->execute();
            $id = (int)$conn->insert_id;
            $stmt->close();
        }

        return [
            'id'                 => $id,
            'briefing_type'      => $type,
            'headline'           => $headline,
            'summary'            => $summary,
            'priorities'         => $priorities,
            'plan_focus_callout' => $planCallout,
            'kpis'               => $kpis,
            'created_at'         => $now,
            'created_at_iso'     => gmdate('c', strtotime($now . ' UTC') ?: time()),
            'cached'             => false,
        ];
    }

    public static function generateCustomPlanPitch(int $userId, string $channel = 'support_mail', ?string $targetPlanSlug = null, string $pitchGoal = 'auto'): array
    {
        $data = CrmProfileService::getClient360($userId);
        $p = $data['profile'];
        $u = $data['user'];
        $catalog = array_values(array_filter(
            $data['plans_catalog'] ?? [],
            fn($pl) => strtolower(trim((string)($pl['slug'] ?? ''))) !== 'free'
        ));
        $defaultSlug = !empty($catalog) ? strtolower((string)$catalog[0]['slug']) : 'basic';
        $reqSlug = strtolower(trim((string)($targetPlanSlug ?: ($p['recommended_plan_slug'] ?? ''))));
        $planSlug = ($reqSlug !== '' && $reqSlug !== 'free') ? $reqSlug : $defaultSlug;
        $planName = ucfirst($planSlug);
        $minAmount = 0.0;
        foreach ($catalog as $pl) {
            if (strtolower((string)$pl['slug']) === $planSlug) {
                $planName = (string)$pl['name'];
                $minAmount = (float)$pl['min_amount'];
                break;
            }
        }
        $gap = max(0.0, round($minAmount - (float)$p['wallet_balance'], 2));
        $optionsEnabled = !empty($data['feature_flags']['options_enabled']);
        $cfdsEnabled = !empty($data['feature_flags']['cfds_enabled']);
        $demoLabel = ($optionsEnabled && $cfdsEnabled) ? 'Options Demo or CFDs Demo' : ($optionsEnabled ? 'Options Demo' : ($cfdsEnabled ? 'CFDs Demo' : 'Demo account'));
        $planPerk = ($optionsEnabled && $cfdsEnabled)
            ? 'AI-assisted Options Automation plus tighter CFDs spreads and higher leverage'
            : ($optionsEnabled ? 'hands-off Options AI Automation with structured daily cycles' : ($cfdsEnabled ? 'tighter CFDs spreads and higher leverage' : 'managed plan benefits'));

        $goal = strtolower(trim($pitchGoal));
        if ($goal === '' || $goal === 'auto') {
            $goal = (string)($p['conversion_track'] ?? 'wallet_to_plan');
        }
        $demoCnt = (int)($p['demo_trades_count'] ?? 0);
        $demoPnl = (float)($p['demo_net_pnl'] ?? 0);
        $planFunded = (float)($p['active_plan_funded'] ?? 0);
        $planProfit = (float)($p['active_plan_profit'] ?? 0);

        $ruleName = match ($goal) {
            'ftd_demo_nudge'     => "Demo-First Onboarding Invite ({$demoLabel})",
            'ftd_demo_struggle'  => "Demo → {$planName} Plan Bridge",
            'ftd_demo_winner'    => "Demo Winner → Real Deposit & {$planName}",
            'ftd_direct_deposit', 'ftd_deposit' => "First Deposit & {$planName} Starter",
            'plan_topup'         => "Mid-Cycle Plan Top-Up",
            'plan_upgrade'       => "End-of-Cycle Upgrade to {$planName}",
            default              => "Plan Conversion Pitch ({$planName})",
        };
        $guidance = match ($goal) {
            'ftd_demo_nudge'     => "Zero-pressure invite to explore the free \$10,000 {$demoLabel} first. Do NOT push for a deposit yet.",
            'ftd_demo_struggle'  => "They placed {$demoCnt} demo trades with mixed/negative results. Empathize and gently introduce {$planName} ({$planPerk}) so they do not have to guess trades manually.",
            'ftd_demo_winner'    => "Congratulate them on +\$" . number_format($demoPnl, 2) . " simulated profit across {$demoCnt} demo trades and invite starting modestly with a real deposit + {$planName}.",
            'ftd_direct_deposit', 'ftd_deposit' => "Friendly, non-pushy note introducing the easiest deposit method and {$planName} ({$planPerk}, min \${$minAmount}).",
            'plan_topup'         => "Celebrate their active plan profit (+\$" . number_format($planProfit, 2) . " on \${$planFunded} funded) and note top-ups are allowed anytime and immediately scale daily targets.",
            'plan_upgrade'       => "Celebrate cycle progress (+\$" . number_format($planProfit, 2) . ") and pitch rolling over + upgrading to {$planName} (gap \${$gap}).",
            default              => ($gap <= 0
                ? "Their wallet already holds enough (\${$p['wallet_balance']}) to activate {$planName} with zero extra deposit."
                : "Mention they are only \${$gap} away from unlocking {$planName} (min \${$minAmount})."),
        };

        $rule = [
            'name'               => $ruleName,
            'description'        => "Tailored outreach ({$goal}) for {$planName}.",
            'channel'            => $channel,
            'ai_prompt_guidance' => $guidance,
        ];
        $snapshot = [
            'name'                 => trim(($u['fname'] ?? '') . ' ' . ($u['lname'] ?? '')) ?: ($u['email'] ?? 'Trader'),
            'email'                => $u['email'] ?? '',
            'pitch_goal'           => $goal,
            'wallet_balance'       => $p['wallet_balance'],
            'net_deposits'         => $p['net_deposits'],
            'demo_trades_count'    => $demoCnt,
            'demo_wins_count'      => (int)($p['demo_wins_count'] ?? 0),
            'demo_net_pnl'         => $demoPnl,
            'active_plan_funded'   => $planFunded,
            'active_plan_profit'   => $planProfit,
            'active_plan_days_left'=> $p['active_plan_days_left'] ?? null,
            'target_plan'          => $planName,
            'target_plan_min'      => $minAmount,
            'funding_gap'          => $gap,
            'current_plan'         => $p['active_plan_slug'],
            'plan_status'          => $p['plan_status'],
            'options_enabled'      => $optionsEnabled,
            'cfds_enabled'         => $cfdsEnabled,
            'options_trades_count' => $p['options_trades_count'],
            'plans_page_visits_7d' => $p['plans_page_visits_7d'],
            'ai_summary'           => $p['ai_summary'],
        ];
        $ai = DeepSeekService::draftAutomationOutreach($rule, $snapshot, self::getPlatformName());
        if (!empty($ai['success'])) {
            return $ai;
        }
        $pName = self::getPlatformName();
        $greet = trim((string)($u['fname'] ?? '')) ?: 'there';
        $walletStr = number_format((float)$p['wallet_balance'], 2);
        $gapStr = number_format($gap, 2);
        $demoPnlStr = number_format(abs($demoPnl), 2);
        $profStr = number_format($planProfit, 2);

        $bodyCore = match ($goal) {
            'ftd_demo_nudge'     => "Welcome to {$pName}! No rush to fund your wallet right away — you have a free \$10,000 {$demoLabel} ready so you can practice at your own pace. Reply anytime if you'd like a quick walkthrough!",
            'ftd_demo_struggle'  => "We noticed you've been practicing on our {$demoLabel} ({$demoCnt} trades). Manual trading takes time to master — whenever you're ready, our {$planName} Plan unlocks {$planPerk} so you don't have to guess every trade manually.",
            'ftd_demo_winner'    => "Congrats on hitting +\$" . $demoPnlStr . " simulated profit across {$demoCnt} {$demoLabel} trades! Whenever you feel ready to transition from practice, starting modestly with a deposit and {$planName} lets you put that momentum to work.",
            'ftd_direct_deposit', 'ftd_deposit' => "When you're ready to get started on {$pName}, our {$planName} Plan (min \$" . number_format($minAmount, 0) . ") gives you full access to {$planPerk}. Happy to help you pick the easiest deposit option anytime!",
            'plan_topup'         => "Great momentum on your active {$pName} Plan" . ($planProfit > 0 ? " (+\${$profStr} profit so far)" : "") . "! Just a quick note: top-ups are allowed anytime during your active cycle and immediately scale up your daily targets without resetting your cycle.",
            'plan_upgrade'       => "Your current {$pName} Plan cycle is wrapping up" . ($planProfit > 0 ? " with +\${$profStr} realized profit" : "") . ". You can roll your matured balance directly into our {$planName} Plan (funding gap: \${$gapStr}) to unlock higher tier benefits!",
            default              => ($gap <= 0
                ? "Great news — your current {$pName} wallet balance of \${$walletStr} already qualifies for our {$planName} Plan without making any additional deposit."
                : "You're only \${$gapStr} away from qualifying for our {$planName} Plan (minimum \${$minAmount}, current wallet: \${$walletStr})."),
        };

        $msg = $channel === 'support_mail'
            ? "Hi {$greet},\n\n{$bodyCore}\n\nBest regards,\n{$pName} Support Team"
            : "Hi {$greet}, {$bodyCore}";

        $subject = match ($goal) {
            'ftd_demo_nudge'    => "Try Your Free \$10,000 {$demoLabel} on {$pName}",
            'ftd_demo_struggle' => "An Easier Way to Trade Beyond Demo on {$pName}",
            'ftd_demo_winner'   => "Great Momentum on Your {$demoLabel}, {$greet}!",
            'plan_topup'        => "Scale Your Active {$pName} Plan Anytime",
            'plan_upgrade'      => "Roll Over & Upgrade to {$planName} on {$pName}",
            default             => "Unlock Your {$planName} Plan on {$pName}",
        };

        return [
            'success'        => true,
            'fallback'       => true,
            'pitch_goal'     => $goal,
            'subject'        => $subject,
            'message'        => $msg,
            'recommendation' => $guidance,
        ];
    }

    public static function askDeepSeekCrm(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new Exception('Please enter a question for DeepSeek CRM.');
        }
        $plans = CrmProfileService::getPaidPlansCatalog();
        $parsed = DeepSeekService::parseCrmNaturalQuery($query, $plans, self::getPlatformName());

        if (!empty($parsed['success'])) {
            $filters = $parsed['filters'];
            $intro = $parsed['answer_intro'];
            $intent = $parsed['intent'];
        } else {
            // Smart keyword fallback when DeepSeek key isn't set
            $ql = strtolower($query);
            $filters = ['sort' => 'plan_readiness', 'limit' => 15];
            $intent = 'filter_clients';
            $intro = 'Matched clients using CRM quick filters.';
            if (strpos($ql, 'plan') !== false || strpos($ql, 'ready') !== false || strpos($ql, 'buy') !== false) {
                $filters['min_plan_readiness'] = 35;
                $intro = 'Top prospects ready to activate or upgrade to a paid Plan.';
            } elseif (strpos($ql, 'deposit') !== false) {
                $filters['visited_category'] = 'deposit';
                $intro = 'Users who visited deposit pages in the last 7 days.';
            } elseif (strpos($ql, 'vip') !== false || strpos($ql, 'risk') !== false) {
                $filters['sort'] = 'churn_risk';
                $filters['min_net_deposits'] = 500;
                $intro = 'High-value clients sorted by churn risk.';
            } elseif (strpos($ql, 'dormant') !== false || strpos($ql, 'inactive') !== false) {
                $filters['dormant_days'] = 14;
                $intro = 'Funded traders inactive for 14+ days.';
            } elseif (strpos($ql, 'pending') !== false || strpos($ql, 'withdraw') !== false) {
                $filters['has_pending_money'] = true;
                $intro = 'Clients with pending deposits or withdrawals.';
            } elseif (strpos($ql, 'kpi') !== false || strpos($ql, 'summary') !== false || strpos($ql, 'report') !== false) {
                $intent = 'explain_kpis';
                $intro = 'Here is your current Plans, Sales, and Retention KPI snapshot.';
            } else {
                $filters['search'] = $query;
            }
        }

        if ($intent === 'explain_kpis') {
            $kpis = CrmProfileService::getSalesRetentionKpis(30);
            return [
                'intent'  => 'explain_kpis',
                'answer'  => $intro,
                'filters' => $filters,
                'clients' => [],
                'kpis'    => $kpis,
            ];
        }

        $pipe = CrmProfileService::getPipeline($filters);
        return [
            'intent'  => 'filter_clients',
            'answer'  => $intro,
            'filters' => $filters,
            'clients' => $pipe['clients'] ?? [],
        ];
    }

    public static function sendDailyTelegramBriefingIfDue(bool $force = false): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        if (!$force) {
            $res = $conn->query("SELECT telegram_sent_at FROM crm_ai_briefings WHERE briefing_type = 'daily_telegram' AND telegram_sent_at IS NOT NULL ORDER BY id DESC LIMIT 1");
            $row = $res ? $res->fetch_assoc() : null;
            if ($row && !empty($row['telegram_sent_at'])) {
                $age = time() - strtotime((string)$row['telegram_sent_at'] . ' UTC');
                if ($age < (23 * 3600)) {
                    return ['ok' => true, 'skipped' => true, 'reason' => 'not_due'];
                }
            }
        }

        $briefing = self::getOrGenerateExecutiveBriefing(true, 'daily_telegram');
        $kpis = $briefing['kpis'] ?? CrmProfileService::getSalesRetentionKpis(30);

        require_once __DIR__ . '/TelegramService.php';
        $sent = TelegramService::sendDailyCrmExecutiveBriefing($briefing, $kpis);
        if ($sent && !empty($briefing['id'])) {
            $bid = (int)$briefing['id'];
            $conn->query("UPDATE crm_ai_briefings SET telegram_sent_at = UTC_TIMESTAMP() WHERE id = {$bid}");
        }
        return ['ok' => $sent, 'briefing_id' => $briefing['id'] ?? 0, 'sent' => $sent];
    }
}
