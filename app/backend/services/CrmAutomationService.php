<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CrmTrackingService.php';
require_once __DIR__ . '/CrmProfileService.php';
require_once __DIR__ . '/CrmAiService.php';
require_once __DIR__ . '/DeepSeekService.php';
require_once __DIR__ . '/SupportMailService.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/NotificationService.php';

class CrmAutomationService
{
    public static function getRules(): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $rows = [];
        $res = $conn->query("SELECT * FROM crm_automation_rules ORDER BY id ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'id'                      => (int)$r['id'],
                    'rule_key'                => (string)$r['rule_key'],
                    'name'                    => (string)$r['name'],
                    'description'             => (string)($r['description'] ?? ''),
                    'is_enabled'              => (int)$r['is_enabled'],
                    'execution_mode'          => (string)$r['execution_mode'],
                    'conditions'              => !empty($r['conditions_json']) ? (json_decode((string)$r['conditions_json'], true) ?: []) : [],
                    'cooldown_hours'          => (int)$r['cooldown_hours'],
                    'min_ltv_manual_approval' => round((float)$r['min_ltv_manual_approval'], 2),
                    'ai_prompt_guidance'      => (string)($r['ai_prompt_guidance'] ?? ''),
                    'triggers_count'          => (int)$r['triggers_count'],
                    'conversions_count'       => (int)$r['conversions_count'],
                    'last_triggered_at'       => $r['last_triggered_at'],
                    'updated_at'              => $r['updated_at'],
                ];
            }
        }
        return $rows;
    }

    public static function updateRule(int $ruleId, array $input): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        if ($ruleId <= 0) {
            throw new Exception('Valid rule ID required.');
        }

        $sets = [];
        $types = '';
        $vals = [];

        if (isset($input['is_enabled'])) {
            $sets[] = 'is_enabled = ?';
            $types .= 'i';
            $vals[] = (filter_var($input['is_enabled'], FILTER_VALIDATE_BOOLEAN) || (string)$input['is_enabled'] === '1') ? 1 : 0;
        }
        if (isset($input['execution_mode'])) {
            $mode = strtolower(trim((string)$input['execution_mode']));
            if (in_array($mode, ['suggest_only', 'auto_andy_nudge', 'auto_email', 'auto_in_app'], true)) {
                $sets[] = 'execution_mode = ?';
                $types .= 's';
                $vals[] = $mode;
            }
        }
        if (isset($input['cooldown_hours'])) {
            $sets[] = 'cooldown_hours = ?';
            $types .= 'i';
            $vals[] = max(1, min(720, (int)$input['cooldown_hours']));
        }
        if (isset($input['min_ltv_manual_approval'])) {
            $sets[] = 'min_ltv_manual_approval = ?';
            $types .= 'd';
            $vals[] = max(0.0, (float)$input['min_ltv_manual_approval']);
        }
        if (isset($input['ai_prompt_guidance'])) {
            $sets[] = 'ai_prompt_guidance = ?';
            $types .= 's';
            $vals[] = mb_substr(trim((string)$input['ai_prompt_guidance']), 0, 1000);
        }

        if (!empty($sets)) {
            $sets[] = 'updated_at = UTC_TIMESTAMP()';
            $sql = 'UPDATE crm_automation_rules SET ' . implode(', ', $sets) . ' WHERE id = ?';
            $types .= 'i';
            $vals[] = $ruleId;
            $st = $conn->prepare($sql);
            if ($st) {
                $st->bind_param($types, ...$vals);
                $st->execute();
                $st->close();
            }
        }

        $res = $conn->query("SELECT * FROM crm_automation_rules WHERE id = {$ruleId} LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            throw new Exception('Rule not found.');
        }
        return [
            'id'                      => (int)$row['id'],
            'rule_key'                => (string)$row['rule_key'],
            'name'                    => (string)$row['name'],
            'is_enabled'              => (int)$row['is_enabled'],
            'execution_mode'          => (string)$row['execution_mode'],
            'cooldown_hours'          => (int)$row['cooldown_hours'],
            'min_ltv_manual_approval' => round((float)$row['min_ltv_manual_approval'], 2),
            'ai_prompt_guidance'      => (string)($row['ai_prompt_guidance'] ?? ''),
        ];
    }

    public static function getLogs(int $limit = 60): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $limit = max(1, min(200, $limit));
        $rows = [];
        $res = $conn->query(
            "SELECT l.*, u.fname, u.lname, u.email, r.name AS rule_name
             FROM crm_automation_logs l
             LEFT JOIN users u ON u.id = l.user_id
             LEFT JOIN crm_automation_rules r ON r.id = l.rule_id
             ORDER BY l.id DESC LIMIT {$limit}"
        );
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'id'             => (int)$r['id'],
                    'rule_key'       => (string)$r['rule_key'],
                    'rule_name'      => (string)($r['rule_name'] ?? $r['rule_key']),
                    'user_id'        => (int)$r['user_id'],
                    'user_name'      => trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: (string)($r['email'] ?? ''),
                    'user_email'     => (string)($r['email'] ?? ''),
                    'channel'        => (string)$r['channel'],
                    'execution_mode' => (string)$r['execution_mode'],
                    'subject'        => (string)($r['subject'] ?? ''),
                    'status'         => (string)$r['status'],
                    'converted'      => (int)$r['converted'],
                    'created_at'     => (string)$r['created_at'],
                ];
            }
        }
        return $rows;
    }

    public const FTD_RULES = [
        'new_user_try_demo',
        'demo_trader_bridge_to_plan',
        'demo_winner_ready_to_deposit',
        'direct_unfunded_to_plan',
        'kyc_done_no_deposit',
        'deposit_abandonment',
    ];

    public const EXPANSION_RULES = [
        'plan_expiring_or_expired',
        'active_plan_midcycle_topup',
    ];

    public static function funnelGroupForRule(string $ruleKey): string
    {
        if (in_array($ruleKey, self::FTD_RULES, true)) {
            return 'ftd';
        }
        if (in_array($ruleKey, self::EXPANSION_RULES, true)) {
            return 'expansion';
        }
        if (in_array($ruleKey, ['idle_funds_plan_ready', 'near_plan_threshold', 'plan_page_high_intent', 'options_trader_no_plan', 'plan_bot_idle'], true)) {
            return 'wallet_to_plan';
        }
        return 'retention';
    }

    public static function priorityForRule(string $ruleKey, array $cand): array
    {
        // Owner revenue hierarchy:
        // Tier 1 (Highest): Unfunded FTD deposit conversion (demo-first or direct)
        // Tier 2 (Co-Highest): Existing plan owner expansion (mid-cycle top-up + end-of-cycle upgrade)
        // Tier 3: Wallet-funded users without a plan (they already deposited)
        $netDep = (float)($cand['net_deposits'] ?? 0);
        $base = match ($ruleKey) {
            'plan_expiring_or_expired'     => ['high', 920],
            'deposit_abandonment'          => ['high', 915],
            'demo_winner_ready_to_deposit' => ['high', 910],
            'demo_trader_bridge_to_plan'   => ['high', 900],
            'active_plan_midcycle_topup'   => ['high', 895],
            'kyc_done_no_deposit'          => ['high', 895],
            'direct_unfunded_to_plan'      => ['high', 890],
            'new_user_try_demo'            => ['medium', 865],
            'vip_churn_or_dormant'         => [($netDep >= 1000 ? 'critical' : 'high'), ($netDep >= 1000 ? 935 : 860)],
            'idle_funds_plan_ready'        => ['medium', 800],
            'near_plan_threshold'          => ['medium', 775],
            'plan_page_high_intent'        => ['medium', 760],
            'options_trader_no_plan'       => ['medium', 745],
            'plan_bot_idle'                => ['medium', 740],
            'unverified_kyc_blocker'       => ['medium', 720],
            default                        => ['medium', 680],
        };
        $boost = 0;
        if (in_array($ruleKey, self::FTD_RULES, true)) {
            $boost = min(30, (int)round(((int)($cand['deposit_readiness_score'] ?? 0)) / 3.5));
        } elseif (in_array($ruleKey, self::EXPANSION_RULES, true)) {
            $boost = min(30, (int)round(((int)($cand['expansion_readiness_score'] ?? 0)) / 3.5));
        } else {
            $boost = min(30, (int)round(((int)($cand['plan_readiness_score'] ?? 0)) / 3.5));
        }
        return ['priority' => $base[0], 'score' => $base[1] + $boost];
    }

    public static function runScheduledPass(int $maxTriggers = 10): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $maxTriggers = max(1, min(30, $maxTriggers));

        $strategy = CrmProfileService::getAcquisitionStrategy();
        $optionsEnabled = PlatformService::isOptionsEnabled(true);
        $cfdsEnabled = PlatformService::isCfdsEnabled(true);

        $rules = array_values(array_filter(self::getRules(), fn($r) => !empty($r['is_enabled'])));
        if (empty($rules)) {
            return ['ok' => true, 'triggered' => 0, 'reason' => 'no_enabled_rules'];
        }

        // Sort rules by revenue priority: Tier 1 FTD -> Tier 2 Expansion -> Retention -> Tier 3 Wallet-to-Plan
        usort($rules, function ($a, $b) {
            $rank = fn($k) => match (self::funnelGroupForRule((string)$k)) {
                'ftd'            => 1,
                'expansion'      => 2,
                'retention'      => 3,
                'wallet_to_plan' => 4,
                default          => 5,
            };
            return $rank($a['rule_key']) <=> $rank($b['rule_key']);
        });

        // Pull active paid plans once
        $plans = CrmProfileService::getPaidPlansCatalog();
        $planMap = [];
        foreach ($plans as $p) {
            $planMap[strtolower((string)$p['slug'])] = $p;
        }

        $triggered = 0;
        $autoSent = 0;
        $suggested = 0;

        foreach ($rules as $rule) {
            if ($triggered >= $maxTriggers) {
                break;
            }
            $candidates = self::findCandidatesForRule($conn, $rule, $planMap, 3, $strategy, $optionsEnabled, $cfdsEnabled);
            foreach ($candidates as $cand) {
                if ($triggered >= $maxTriggers) {
                    break;
                }
                $uid = (int)$cand['user_id'];
                if (self::isOnCooldown($conn, (string)$rule['rule_key'], $uid, (int)$rule['cooldown_hours'])) {
                    continue;
                }

                $recPlanSlug = strtolower(trim((string)($cand['recommended_plan_slug'] ?? '')));
                if ($recPlanSlug === '' || $recPlanSlug === 'free') {
                    $recPlan = $plans[0] ?? null;
                    $recPlanSlug = $recPlan ? strtolower((string)$recPlan['slug']) : 'basic';
                } else {
                    $recPlan = $planMap[$recPlanSlug] ?? ($plans[0] ?? null);
                }
                $recPlanName = $recPlan ? (string)$recPlan['name'] : 'Basic';
                $recPlanMin = $recPlan ? (float)$recPlan['min_amount'] : 0.0;

                // VIP Manual-Approval Shield: never autopilot high-LTV clients
                $effectiveMode = (string)$rule['execution_mode'];
                if ($effectiveMode !== 'suggest_only' && (float)$cand['net_deposits'] >= (float)$rule['min_ltv_manual_approval']) {
                    $effectiveMode = 'suggest_only';
                }

                $channel = match ($effectiveMode) {
                    'auto_andy_nudge' => 'andy_chat',
                    'auto_email'      => 'support_mail',
                    'auto_in_app'     => 'in_app',
                    default           => (in_array($rule['rule_key'], ['plan_bot_idle', 'unverified_kyc_blocker', 'deposit_abandonment', 'new_user_try_demo', 'demo_trader_bridge_to_plan'], true) ? 'andy_chat' : 'support_mail'),
                };

                $draft = self::buildDraftForRule($rule, $cand, $recPlanName, $recPlanMin, $channel, $strategy, $optionsEnabled, $cfdsEnabled);
                $funnelGroup = self::funnelGroupForRule((string)$rule['rule_key']);
                $sourceType = $rule['rule_key'] === 'vip_churn_or_dormant'
                    ? 'ai_risk_alert'
                    : (in_array($funnelGroup, ['expansion', 'wallet_to_plan'], true) ? 'plan_opportunity' : 'ai_opportunity');
                $prioInfo = self::priorityForRule((string)$rule['rule_key'], $cand);
                $priority = $prioInfo['priority'];
                $pScore = $prioInfo['score'];

                $name = trim(($cand['fname'] ?? '') . ' ' . ($cand['lname'] ?? '')) ?: (string)$cand['email'];
                $demoCnt = (int)($cand['demo_trades_count'] ?? 0);
                $demoPnl = (float)($cand['demo_net_pnl'] ?? 0);
                $planProfit = (float)($cand['active_plan_profit'] ?? 0);
                $title = match ($rule['rule_key']) {
                    'new_user_try_demo'            => "Invite to Demo: {$name} (Unfunded Signup)",
                    'demo_trader_bridge_to_plan'   => "Demo → Plan Bridge: {$name} ({$demoCnt} demo trades)",
                    'demo_winner_ready_to_deposit' => "Demo Winner Ready to Deposit: {$name} (+\$" . number_format($demoPnl, 0) . " demo)",
                    'direct_unfunded_to_plan'      => "First Deposit Lead: {$name} (Direct-to-Plan)",
                    'kyc_done_no_deposit'          => "KYC Done, Unfunded: {$name}",
                    'active_plan_midcycle_topup'   => "Mid-Cycle Top-Up: {$name} (" . strtoupper((string)($cand['active_plan_slug'] ?? 'PLAN')) . ($planProfit > 0 ? ", +\$" . number_format($planProfit, 0) : "") . ")",
                    'idle_funds_plan_ready'        => "Ready for {$recPlanName}: {$name} (\$" . number_format((float)$cand['wallet_balance'], 0) . " in wallet)",
                    'near_plan_threshold'          => "\$" . number_format((float)$cand['plan_funding_gap'], 0) . " away from {$recPlanName}: {$name}",
                    'plan_page_high_intent'        => "Hot Plan Browser: {$name} ({$cand['plans_page_visits_7d']}× views)",
                    'options_trader_no_plan'       => "Options Trader (No Plan): {$name}",
                    'plan_bot_idle'                => "Idle Plan Bot: {$name} ({$cand['active_plan_slug']})",
                    'plan_expiring_or_expired'     => "Upgrade / Renew Plan: {$name} (" . strtoupper((string)($cand['active_plan_slug'] ?? 'PLAN')) . " → {$recPlanName})",
                    'deposit_abandonment'          => "Deposit Hesitation: {$name}",
                    'unverified_kyc_blocker'       => "KYC Incomplete: {$name}",
                    'vip_churn_or_dormant'         => "Retention Check: {$name} (\$" . number_format((float)$cand['net_deposits'], 0) . " LTV)",
                    default                        => "{$rule['name']}: {$name}",
                };

                $bucket = gmdate('Y_W');
                $dedupe = "rule:{$rule['rule_key']}:u:{$uid}:{$bucket}";
                $actionItemId = null;
                $logStatus = 'suggested';
                $itemStatus = 'open';

                if ($effectiveMode === 'auto_andy_nudge') {
                    $r = ChatService::sendProactiveAiNudge($uid, $draft['message'], ['rule_key' => $rule['rule_key']]);
                    $logStatus = !empty($r['ok']) ? 'sent' : 'failed';
                    $itemStatus = !empty($r['ok']) ? 'auto_executed' : 'open';
                    if (!empty($r['ok'])) $autoSent++;
                } elseif ($effectiveMode === 'auto_email') {
                    try {
                        SupportMailService::sendSupportEmail([
                            'to_email'       => (string)$cand['email'],
                            'to_name'        => $name,
                            'subject'        => $draft['subject'],
                            'body'           => $draft['message'],
                            'linked_user_id' => $uid,
                        ], 0);
                        $logStatus = 'sent';
                        $itemStatus = 'auto_executed';
                        $autoSent++;
                    } catch (\Throwable $e) {
                        $logStatus = 'failed';
                        $itemStatus = 'open';
                    }
                } elseif ($effectiveMode === 'auto_in_app') {
                    $ok = NotificationService::saveInAppNotification($uid, 'admin_message', mb_substr($draft['subject'], 0, 60), mb_substr($draft['message'], 0, 260), null, null);
                    $logStatus = $ok ? 'sent' : 'failed';
                    $itemStatus = $ok ? 'auto_executed' : 'open';
                    if ($ok) $autoSent++;
                } else {
                    $suggested++;
                }

                $metaJson = json_encode([
                    'rule_key'          => $rule['rule_key'],
                    'funnel_group'      => $funnelGroup,
                    'strategy'          => $strategy,
                    'recommended_plan'  => $recPlanSlug,
                    'wallet_balance'    => (float)$cand['wallet_balance'],
                    'plan_funding_gap'  => (float)$cand['plan_funding_gap'],
                    'demo_trades_count' => $demoCnt,
                    'demo_net_pnl'      => $demoPnl,
                    'active_plan_profit'=> $planProfit,
                ], JSON_UNESCAPED_SLASHES);

                $ins = $conn->prepare(
                    "INSERT IGNORE INTO crm_action_items
                        (dedupe_key, user_id, source_type, priority, priority_score, title, summary, ai_recommendation, suggested_channel, draft_subject, draft_message, meta_json, status, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
                );
                if ($ins) {
                    $summary = $draft['recommendation'] ?: (string)$rule['description'];
                    $ins->bind_param(
                        'sississssssss',
                        $dedupe,
                        $uid,
                        $sourceType,
                        $priority,
                        $pScore,
                        $title,
                        $summary,
                        $draft['recommendation'],
                        $channel,
                        $draft['subject'],
                        $draft['message'],
                        $metaJson,
                        $itemStatus
                    );
                    if ($ins->execute() && $ins->affected_rows > 0) {
                        $actionItemId = (int)$conn->insert_id;
                    }
                    $ins->close();
                }

                if ($actionItemId) {
                    $ls = $conn->prepare(
                        "INSERT INTO crm_automation_logs (rule_id, rule_key, user_id, action_item_id, channel, execution_mode, subject, message, status, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())"
                    );
                    if ($ls) {
                        $rid = (int)$rule['id'];
                        $ls->bind_param('isiisssss', $rid, $rule['rule_key'], $uid, $actionItemId, $channel, $effectiveMode, $draft['subject'], $draft['message'], $logStatus);
                        $ls->execute();
                        $ls->close();
                    }
                    $conn->query("UPDATE crm_automation_rules SET triggers_count = triggers_count + 1, last_triggered_at = UTC_TIMESTAMP() WHERE id = " . (int)$rule['id']);
                    if ($logStatus === 'sent') {
                        $conn->query("UPDATE crm_client_profiles SET last_ai_outreach_at = UTC_TIMESTAMP() WHERE user_id = {$uid}");
                    }
                    $triggered++;
                }
            }
        }

        self::checkRecentConversions($conn);

        return [
            'ok'        => true,
            'triggered' => $triggered,
            'suggested' => $suggested,
            'auto_sent' => $autoSent,
        ];
    }

    public static function findCandidatesForRule(
        $conn,
        array $rule,
        array $planMap,
        int $limit = 3,
        ?string $strategy = null,
        ?bool $optionsEnabled = null,
        ?bool $cfdsEnabled = null
    ): array {
        $strategy = $strategy ?: CrmProfileService::getAcquisitionStrategy();
        $optionsEnabled = $optionsEnabled ?? PlatformService::isOptionsEnabled(true);
        $cfdsEnabled = $cfdsEnabled ?? PlatformService::isCfdsEnabled(true);
        $minPaid = 200.0;
        $paidOnly = array_filter($planMap, fn($p, $slug) => strtolower((string)$slug) !== 'free' && (float)($p['min_amount'] ?? 0) > 0, ARRAY_FILTER_USE_BOTH);
        if (!empty($paidOnly)) {
            $first = reset($paidOnly);
            $minPaid = max(1.0, (float)($first['min_amount'] ?? 200.0));
        }

        $rk = (string)($rule['rule_key'] ?? '');
        // Strategy-gated rules
        if (in_array($rk, ['new_user_try_demo', 'demo_trader_bridge_to_plan', 'demo_winner_ready_to_deposit'], true) && $strategy !== 'demo_first') {
            return [];
        }
        if ($rk === 'new_user_try_demo' && !$optionsEnabled && !$cfdsEnabled) {
            return [];
        }
        if ($rk === 'direct_unfunded_to_plan' && $strategy !== 'direct_plan') {
            return [];
        }

        $where = match ($rk) {
            'new_user_try_demo'            => "p.ftd_completed = 0 AND p.wallet_balance <= 0 AND p.pending_deposits_count = 0 AND p.demo_trades_count = 0 AND u.date_registered <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 6 HOUR) AND u.date_registered >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 168 HOUR)",
            'demo_trader_bridge_to_plan'   => "p.ftd_completed = 0 AND p.wallet_balance <= 0 AND p.demo_trades_count >= 2 AND (p.demo_net_pnl <= 0 OR ((p.demo_wins_count * 100.0) / GREATEST(p.demo_trades_count, 1)) < 55)",
            'demo_winner_ready_to_deposit' => "p.ftd_completed = 0 AND p.wallet_balance <= 0 AND p.demo_trades_count >= 3 AND p.demo_net_pnl > 0",
            'direct_unfunded_to_plan'      => "p.ftd_completed = 0 AND p.wallet_balance <= 0 AND p.pending_deposits_count = 0 AND u.date_registered <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 12 HOUR)",
            'kyc_done_no_deposit'          => "p.ftd_completed = 0 AND p.wallet_balance <= 0 AND p.pending_deposits_count = 0 AND (u.basic_kyc_completed = 1 OR u.poi_status = 'verified')",
            'active_plan_midcycle_topup'   => "p.plan_status = 'active' AND p.active_plan_slug IN ('basic','premium') AND (p.active_plan_profit > 0 OR COALESCE(p.active_plan_days_left, 0) >= 5)",
            'idle_funds_plan_ready'        => "p.plan_status IN ('none','expired') AND p.wallet_balance >= {$minPaid}",
            'near_plan_threshold'          => "p.plan_status IN ('none','expired') AND p.wallet_balance > 0 AND p.plan_funding_gap > 0 AND p.plan_funding_gap <= ({$minPaid} * 0.6)",
            'plan_page_high_intent'        => "p.plan_status IN ('none','expired') AND p.plans_page_visits_7d >= 2",
            'options_trader_no_plan'       => $optionsEnabled ? "p.plan_status IN ('none','expired') AND (p.options_trades_count >= 2 OR p.options_page_visits_7d >= 3)" : "1 = 0",
            'plan_bot_idle'                => $optionsEnabled ? "p.plan_status = 'active' AND p.automation_status != 'running'" : "1 = 0",
            'plan_expiring_or_expired'     => "p.plan_status IN ('expiring_soon','expired')",
            'deposit_abandonment'          => "p.deposit_page_visits_7d >= 2 AND p.pending_deposits_count = 0 AND p.ftd_completed = 0",
            'unverified_kyc_blocker'       => "p.kyc_page_visits_7d >= 1 AND u.poi_status = 'unverified' AND u.poi_submitted_at IS NULL",
            'vip_churn_or_dormant'         => "(p.lifecycle_stage IN ('dormant','at_risk') OR (p.ftd_completed = 1 AND p.last_seen_at IS NOT NULL AND p.last_seen_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 14 DAY)))",
            default                        => "1 = 0",
        };

        $orderSql = match (self::funnelGroupForRule($rk)) {
            'ftd'       => 'p.deposit_readiness_score DESC, p.demo_trades_count DESC, p.last_seen_at DESC',
            'expansion' => 'p.expansion_readiness_score DESC, p.active_plan_profit DESC, p.last_seen_at DESC',
            default     => 'p.plan_readiness_score DESC, p.net_deposits DESC, p.last_seen_at DESC',
        };

        $sql = "SELECT p.*, u.fname, u.lname, u.email, u.basic_kyc_completed, u.poi_status, u.date_registered
                FROM crm_client_profiles p
                INNER JOIN users u ON u.id = p.user_id
                WHERE u.role = 'user'
                  AND COALESCE(u.excluded_from_system, 0) = 0
                  AND COALESCE(u.is_suspicious, 0) = 0
                  AND ({$where})
                ORDER BY {$orderSql}
                LIMIT {$limit}";
        $res = $conn->query($sql);
        $rows = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = $r;
            }
        }
        return $rows;
    }

    private static function isOnCooldown($conn, string $ruleKey, int $userId, int $cooldownHours): bool
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $cooldownHours) * 3600));
        $st = $conn->prepare("SELECT id FROM crm_automation_logs WHERE rule_key = ? AND user_id = ? AND created_at >= ? LIMIT 1");
        if (!$st) {
            return false;
        }
        $st->bind_param('sis', $ruleKey, $userId, $cutoff);
        $st->execute();
        $found = (bool)$st->get_result()->fetch_assoc();
        $st->close();
        return $found;
    }

    private static function buildDraftForRule(
        array $rule,
        array $cand,
        string $planName,
        float $planMin,
        string $channel,
        ?string $strategy = null,
        ?bool $optionsEnabled = null,
        ?bool $cfdsEnabled = null
    ): array {
        $strategy = $strategy ?: CrmProfileService::getAcquisitionStrategy();
        $optionsEnabled = $optionsEnabled ?? PlatformService::isOptionsEnabled(true);
        $cfdsEnabled = $cfdsEnabled ?? PlatformService::isCfdsEnabled(true);
        $ruleWithChan = array_merge($rule, ['channel' => $channel]);
        $snapshot = [
            'name'                   => trim(($cand['fname'] ?? '') . ' ' . ($cand['lname'] ?? '')) ?: 'Trader',
            'email'                  => (string)$cand['email'],
            'wallet_balance'         => (float)$cand['wallet_balance'],
            'net_deposits'           => (float)$cand['net_deposits'],
            'recommended_plan'       => $planName,
            'plan_min_amount'        => $planMin,
            'plan_funding_gap'       => (float)$cand['plan_funding_gap'],
            'active_plan_slug'       => $cand['active_plan_slug'],
            'active_plan_funded'     => (float)($cand['active_plan_funded'] ?? 0),
            'active_plan_profit'     => (float)($cand['active_plan_profit'] ?? 0),
            'active_plan_days_left'  => $cand['active_plan_days_left'] ?? null,
            'plan_status'            => $cand['plan_status'],
            'demo_trades_count'      => (int)($cand['demo_trades_count'] ?? 0),
            'demo_wins_count'        => (int)($cand['demo_wins_count'] ?? 0),
            'demo_net_pnl'           => (float)($cand['demo_net_pnl'] ?? 0),
            'conversion_track'       => (string)($cand['conversion_track'] ?? 'ftd_demo_nudge'),
            'acquisition_strategy'   => $strategy,
            'options_enabled'        => $optionsEnabled,
            'cfds_enabled'           => $cfdsEnabled,
            'plans_page_visits_7d'   => (int)$cand['plans_page_visits_7d'],
            'deposit_page_visits_7d' => (int)$cand['deposit_page_visits_7d'],
            'options_trades_count'   => (int)$cand['options_trades_count'],
            'ai_summary'             => (string)($cand['ai_summary'] ?? ''),
        ];
        $ai = DeepSeekService::draftAutomationOutreach($ruleWithChan, $snapshot, CrmAiService::getPlatformName());
        if (!empty($ai['success'])) {
            return $ai;
        }
        $pName = CrmAiService::getPlatformName();
        $greet = trim((string)($cand['fname'] ?? '')) ?: 'there';
        $walletStr = number_format((float)$cand['wallet_balance'], 2);
        $gapStr = number_format((float)$cand['plan_funding_gap'], 2);
        $demoCnt = (int)($cand['demo_trades_count'] ?? 0);
        $demoPnlStr = number_format(abs((float)($cand['demo_net_pnl'] ?? 0)), 2);
        $fundedStr = number_format((float)($cand['active_plan_funded'] ?? 0), 2);
        $profitStr = number_format((float)($cand['active_plan_profit'] ?? 0), 2);

        $demoLabel = ($optionsEnabled && $cfdsEnabled)
            ? 'Options Demo or CFDs Demo'
            : ($optionsEnabled ? 'Options Demo' : ($cfdsEnabled ? 'CFDs Demo' : 'Demo account'));
        $planPerk = ($optionsEnabled && $cfdsEnabled)
            ? 'AI-assisted Options Automation plus tighter CFDs spreads and higher leverage'
            : ($optionsEnabled ? 'hands-off Options AI Automation with structured daily cycles' : ($cfdsEnabled ? 'tighter CFDs spreads and higher leverage' : 'managed plan benefits'));

        $msg = match ($rule['rule_key']) {
            'new_user_try_demo'            => "Hi {$greet}, welcome to {$pName}! No rush to deposit — you have a free \$10,000 Demo ready to test the {$demoLabel} at your own pace. Reply anytime if you'd like a quick walkthrough!",
            'demo_trader_bridge_to_plan'   => "Hi {$greet}, I noticed you've placed {$demoCnt} practice trade(s) on your {$demoLabel}. Manual trading takes time to master — whenever you're ready, our entry {$planName} Plan unlocks {$planPerk} so you don't have to guess every move manually. Happy to answer any questions!",
            'demo_winner_ready_to_deposit' => "Hi {$greet}, congrats on reaching +\$" . $demoPnlStr . " simulated profit across {$demoCnt} trades on your {$demoLabel}! Whenever you feel ready to transition from practice, starting small with a deposit and our {$planName} Plan lets you put that momentum to work.",
            'direct_unfunded_to_plan'      => "Hi {$greet}, welcome to {$pName}! When you're ready to get started, our {$planName} Plan (min \$" . number_format($planMin, 0) . ") gives you access to {$planPerk}. Let us know if you'd like help picking the easiest deposit method!",
            'kyc_done_no_deposit'          => "Hi {$greet}, thanks for completing your verification on {$pName}! Your account is all set — whether you want to warm up on our {$demoLabel} or make your first deposit toward the {$planName} Plan, reply anytime and we'll help.",
            'deposit_abandonment'          => "Hi {$greet}, we noticed you checked out our Deposit page recently. If you had any question about crypto networks, bank transfer, or payment options on {$pName}, just reply here — happy to help!",
            'active_plan_midcycle_topup'   => "Hi {$greet}, great progress on your current {$pName} Plan" . ((float)($cand['active_plan_profit'] ?? 0) > 0 ? " (+\${$profitStr} cycle profit on \${$fundedStr} funded)" : "") . "! Just a quick tip: you can top up anytime during your active cycle and daily targets automatically scale up without resetting your timer.",
            'idle_funds_plan_ready'        => "Hi {$greet}, your {$pName} wallet balance (\${$walletStr}) already qualifies for our {$planName} Plan—no extra deposit required. Reply if you'd like help activating it!",
            'near_plan_threshold'          => "Hi {$greet}, you're just \${$gapStr} away from qualifying for our {$planName} Plan on {$pName} (current balance: \${$walletStr}). Let us know if you need help topping up!",
            'plan_bot_idle'                => "Hi {$greet}, we noticed your active plan's Options Automation Bot isn't running yet. Switch to your Plan account (PLN...) in /automate or reply here and we'll help you get started!",
            'plan_expiring_or_expired'     => "Hi {$greet}, your {$pName} Plan cycle is ending soon or has ended" . ((float)($cand['active_plan_profit'] ?? 0) > 0 ? " (with +\${$profitStr} cycle profit)" : "") . ". You can roll over smoothly or upgrade to {$planName} — reply anytime and we'll walk you through it!",
            default                        => "Hi {$greet}, just checking in from {$pName} Support! Let us know if we can help with your account, funding, verification, or choosing the right plan.",
        };

        return [
            'subject'        => "{$rule['name']} — {$pName}",
            'message'        => $channel === 'support_mail' ? $msg . "\n\nBest regards,\n{$pName} Support Team" : $msg,
            'recommendation' => (string)$rule['description'],
        ];
    }

    private static function checkRecentConversions($conn): void
    {
        try {
            $cut = gmdate('Y-m-d H:i:s', time() - (72 * 3600));
            $res = $conn->query("SELECT id, rule_id, rule_key, user_id, created_at FROM crm_automation_logs WHERE converted = 0 AND created_at >= '{$cut}' LIMIT 100");
            if (!$res) {
                return;
            }
            while ($log = $res->fetch_assoc()) {
                $uid = (int)$log['user_id'];
                $at = (string)$log['created_at'];
                $conv = false;
                if (str_contains((string)$log['rule_key'], 'plan') || $log['rule_key'] === 'options_trader_no_plan') {
                    $q = $conn->query("SELECT id FROM user_plans WHERE user_id = {$uid} AND purchased_at >= '{$at}' LIMIT 1");
                    $conv = (bool)($q && $q->fetch_assoc());
                } else {
                    $q = $conn->query("SELECT id FROM payments WHERE user_id = {$uid} AND type = 'credit' AND status IN ('completed','approved','success') AND date >= '{$at}' LIMIT 1");
                    $conv = (bool)($q && $q->fetch_assoc());
                }
                if ($conv) {
                    $lid = (int)$log['id'];
                    $conn->query("UPDATE crm_automation_logs SET converted = 1, converted_at = UTC_TIMESTAMP() WHERE id = {$lid}");
                    if (!empty($log['rule_id'])) {
                        $conn->query("UPDATE crm_automation_rules SET conversions_count = conversions_count + 1 WHERE id = " . (int)$log['rule_id']);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }
}
