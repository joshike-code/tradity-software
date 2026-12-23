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
            'plan_status'            => $profile['plan_status'],
            'plan_expires_at'        => $profile['plan_expires_at'],
            'recommended_plan_slug'  => $profile['recommended_plan_slug'],
            'plan_funding_gap'       => $profile['plan_funding_gap'],
            'plan_readiness_score'   => $profile['plan_readiness_score'],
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
        $recPlan = $p['recommended_plan_slug'] ? ucfirst((string)$p['recommended_plan_slug']) : 'a paid Plan';
        $gap = (float)$p['plan_funding_gap'];

        $insights = [];
        $tags = [];

        if ($p['plan_status'] === 'none' && $gap <= 0 && (float)$p['wallet_balance'] > 0 && $p['recommended_plan_slug']) {
            $planPitch = "{$name} already holds \${$wallet} in their wallet—enough to activate {$recPlan} with zero extra deposit.";
            $nextAction = "Send a personalized {$recPlan} activation guide via Support Mail or Andy AI.";
            $tags[] = 'plan-ready-wallet';
        } elseif ($gap > 0 && $p['recommended_plan_slug']) {
            $gapStr = number_format($gap, 2);
            $planPitch = "Just \${$gapStr} more in wallet funds unlocks {$recPlan} (current wallet: \${$wallet}).";
            $nextAction = "Invite {$name} to top up \${$gapStr} to qualify for {$recPlan}.";
            $tags[] = 'near-plan-gap';
        } elseif ($p['plan_status'] === 'expiring_soon') {
            $planPitch = "Current plan expires soon—ideal window to renew or upgrade to the next tier.";
            $nextAction = "Send a renewal/upgrade reminder referencing their active cycle.";
            $tags[] = 'plan-expiring';
        } else {
            $planPitch = "Keep monitoring page intent and Options activity to position {$recPlan}.";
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
            "SELECT user_id FROM crm_client_profiles
             WHERE profile_dirty = 1
             ORDER BY COALESCE(last_seen_at, updated_at) DESC, plan_readiness_score DESC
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
            // Sharp deterministic fallback briefing
            $headline = "{$kpis['ready_for_plan_count']} plan-ready lead(s) & " . ($kpis['pending_deposits_count'] + $kpis['pending_withdrawals_count'] + $kpis['pending_kyc_count']) . " pending review(s)";
            $summary = "{$kpis['paid_plan_users']} active paid Plan holder(s) ({$kpis['plan_conversion_rate']}% conversion). "
                . "Ready-to-buy prospects hold $" . number_format((float)$kpis['ready_for_plan_wallet'], 2) . " in wallets. "
                . "Pending reviews: {$kpis['pending_deposits_count']} deposit(s), {$kpis['pending_withdrawals_count']} withdrawal(s), {$kpis['pending_kyc_count']} KYC submission(s).";
            $priorities = [];
            if ($kpis['pending_withdrawals_count'] > 0) $priorities[] = "Review {$kpis['pending_withdrawals_count']} pending withdrawal(s) totaling $" . number_format((float)$kpis['pending_withdrawals_amount'], 2);
            if ($kpis['pending_deposits_count'] > 0) $priorities[] = "Verify {$kpis['pending_deposits_count']} pending deposit(s) totaling $" . number_format((float)$kpis['pending_deposits_amount'], 2);
            if ($kpis['ready_for_plan_count'] > 0) $priorities[] = "Pitch paid Plans to {$kpis['ready_for_plan_count']} wallet-ready prospect(s)";
            if ($kpis['expiring_plans_5d'] > 0) $priorities[] = "Follow up on {$kpis['expiring_plans_5d']} plan(s) expiring in 5 days";
            if (empty($priorities)) $priorities[] = "Monitor live visitor activity and follow up with active prospects.";
            $planCallout = $kpis['ready_for_plan_count'] > 0
                ? "{$kpis['ready_for_plan_count']} user(s) have high plan readiness holding $" . number_format((float)$kpis['ready_for_plan_wallet'], 2) . " combined."
                : "Guide new signups and Options traders toward your paid Plans.";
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

    public static function generateCustomPlanPitch(int $userId, string $channel = 'support_mail', ?string $targetPlanSlug = null): array
    {
        $data = CrmProfileService::getClient360($userId);
        $p = $data['profile'];
        $u = $data['user'];
        $planSlug = $targetPlanSlug ?: ($p['recommended_plan_slug'] ?: 'basic');
        $planName = ucfirst((string)$planSlug);
        $minAmount = 0.0;
        foreach ($data['plans_catalog'] as $pl) {
            if (strtolower((string)$pl['slug']) === strtolower((string)$planSlug)) {
                $planName = (string)$pl['name'];
                $minAmount = (float)$pl['min_amount'];
                break;
            }
        }
        $gap = max(0.0, round($minAmount - (float)$p['wallet_balance'], 2));
        $rule = [
            'name'               => "Plan Conversion Pitch ({$planName})",
            'description'        => "Convert/upgrade client to {$planName} plan.",
            'channel'            => $channel,
            'ai_prompt_guidance' => $gap <= 0
                ? "Their wallet already holds enough (\${$p['wallet_balance']}) to activate {$planName} with zero extra deposit."
                : "Mention they are only \${$gap} away from unlocking {$planName} (min \${$minAmount}).",
        ];
        $snapshot = [
            'name'                 => trim(($u['fname'] ?? '') . ' ' . ($u['lname'] ?? '')) ?: ($u['email'] ?? 'Trader'),
            'email'                => $u['email'] ?? '',
            'wallet_balance'       => $p['wallet_balance'],
            'net_deposits'         => $p['net_deposits'],
            'target_plan'          => $planName,
            'target_plan_min'      => $minAmount,
            'funding_gap'          => $gap,
            'current_plan'         => $p['active_plan_slug'],
            'plan_status'          => $p['plan_status'],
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
        $msg = $gap <= 0
            ? "Hi {$greet},\n\nGreat news — your current {$pName} wallet balance of \${$walletStr} already qualifies for our {$planName} Plan without making any additional deposit. Activating it gives you structured cycle benefits and full access to plan features.\n\nReply anytime if you'd like us to walk you through activating {$planName}!\n\nBest regards,\n{$pName} Support Team"
            : "Hi {$greet},\n\nWe noticed your interest in upgrading on {$pName}. You're only \${$gapStr} away from qualifying for our {$planName} Plan (minimum \${$minAmount}, current wallet: \${$walletStr}). Let us know if you have any questions about funding or plan features!\n\nBest regards,\n{$pName} Support Team";

        return [
            'success'        => true,
            'fallback'       => true,
            'subject'        => "Unlock Your {$planName} Plan on {$pName}",
            'message'        => $msg,
            'recommendation' => $gap <= 0 ? "Ready to buy {$planName} with existing balance." : "Close to {$planName} (\${$gapStr} gap).",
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
