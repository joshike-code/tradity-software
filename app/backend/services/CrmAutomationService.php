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

    public static function runScheduledPass(int $maxTriggers = 8): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $maxTriggers = max(1, min(25, $maxTriggers));

        $rules = array_values(array_filter(self::getRules(), fn($r) => !empty($r['is_enabled'])));
        if (empty($rules)) {
            return ['ok' => true, 'triggered' => 0, 'reason' => 'no_enabled_rules'];
        }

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
            $candidates = self::findCandidatesForRule($conn, $rule, $planMap, 3);
            foreach ($candidates as $cand) {
                if ($triggered >= $maxTriggers) {
                    break;
                }
                $uid = (int)$cand['user_id'];
                if (self::isOnCooldown($conn, (string)$rule['rule_key'], $uid, (int)$rule['cooldown_hours'])) {
                    continue;
                }

                $recPlanSlug = strtolower((string)($cand['recommended_plan_slug'] ?? ''));
                $recPlan = $planMap[$recPlanSlug] ?? ($plans[0] ?? null);
                $recPlanName = $recPlan ? (string)$recPlan['name'] : 'Paid Plan';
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
                    default           => (in_array($rule['rule_key'], ['plan_bot_idle', 'unverified_kyc_blocker', 'deposit_abandonment'], true) ? 'andy_chat' : 'support_mail'),
                };

                $draft = self::buildDraftForRule($rule, $cand, $recPlanName, $recPlanMin, $channel);
                $isPlanRule = str_contains((string)$rule['rule_key'], 'plan') || $rule['rule_key'] === 'options_trader_no_plan';
                $sourceType = $rule['rule_key'] === 'vip_churn_or_dormant'
                    ? 'ai_risk_alert'
                    : ($isPlanRule ? 'plan_opportunity' : 'ai_opportunity');
                $priority = match ($rule['rule_key']) {
                    'vip_churn_or_dormant'    => ((float)$cand['net_deposits'] >= 1000 ? 'critical' : 'high'),
                    'idle_funds_plan_ready'   => 'high',
                    'plan_expiring_or_expired'=> 'high',
                    default                   => 'medium',
                };
                $pScore = match ($priority) {
                    'critical' => 930,
                    'high'     => 810,
                    default    => 680,
                } + min(50, (int)round(((int)$cand['plan_readiness_score']) / 2));

                $name = trim(($cand['fname'] ?? '') . ' ' . ($cand['lname'] ?? '')) ?: (string)$cand['email'];
                $title = match ($rule['rule_key']) {
                    'idle_funds_plan_ready'    => "Ready for {$recPlanName}: {$name} (\$" . number_format((float)$cand['wallet_balance'], 0) . " in wallet)",
                    'near_plan_threshold'      => "\$" . number_format((float)$cand['plan_funding_gap'], 0) . " away from {$recPlanName}: {$name}",
                    'plan_page_high_intent'    => "Hot Plan Browser: {$name} ({$cand['plans_page_visits_7d']}× views)",
                    'options_trader_no_plan'   => "Options Trader (No Plan): {$name}",
                    'plan_bot_idle'            => "Idle Plan Bot: {$name} ({$cand['active_plan_slug']})",
                    'plan_expiring_or_expired' => "Plan Renewal Opportunity: {$name} ({$cand['plan_status']})",
                    'deposit_abandonment'      => "Deposit Hesitation: {$name}",
                    'unverified_kyc_blocker'   => "KYC Incomplete: {$name}",
                    'vip_churn_or_dormant'     => "Retention Check: {$name} (\$" . number_format((float)$cand['net_deposits'], 0) . " LTV)",
                    default                    => "{$rule['name']}: {$name}",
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
                    'rule_key'         => $rule['rule_key'],
                    'recommended_plan' => $recPlanSlug,
                    'wallet_balance'   => (float)$cand['wallet_balance'],
                    'plan_funding_gap' => (float)$cand['plan_funding_gap'],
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

    private static function findCandidatesForRule($conn, array $rule, array $planMap, int $limit = 3): array
    {
        $minPaid = 200.0;
        if (!empty($planMap)) {
            $first = reset($planMap);
            $minPaid = max(1.0, (float)($first['min_amount'] ?? 200.0));
        }

        $where = match ($rule['rule_key']) {
            'idle_funds_plan_ready'    => "p.plan_status IN ('none','expired') AND p.wallet_balance >= {$minPaid}",
            'near_plan_threshold'      => "p.plan_status IN ('none','expired') AND p.wallet_balance > 0 AND p.plan_funding_gap > 0 AND p.plan_funding_gap <= ({$minPaid} * 0.6)",
            'plan_page_high_intent'    => "p.plan_status IN ('none','expired') AND p.plans_page_visits_7d >= 2",
            'options_trader_no_plan'   => "p.plan_status IN ('none','expired') AND (p.options_trades_count >= 2 OR p.options_page_visits_7d >= 3)",
            'plan_bot_idle'            => "p.plan_status = 'active' AND p.automation_status != 'running'",
            'plan_expiring_or_expired' => "p.plan_status IN ('expiring_soon','expired')",
            'deposit_abandonment'      => "p.deposit_page_visits_7d >= 2 AND p.pending_deposits_count = 0 AND p.ftd_completed = 0",
            'unverified_kyc_blocker'   => "p.kyc_page_visits_7d >= 1 AND u.poi_status = 'unverified' AND u.poi_submitted_at IS NULL",
            'vip_churn_or_dormant'     => "(p.lifecycle_stage IN ('dormant','at_risk') OR (p.ftd_completed = 1 AND p.last_seen_at IS NOT NULL AND p.last_seen_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 14 DAY)))",
            default                    => "1 = 0",
        };

        $sql = "SELECT p.*, u.fname, u.lname, u.email
                FROM crm_client_profiles p
                INNER JOIN users u ON u.id = p.user_id
                WHERE u.role = 'user' AND ({$where})
                ORDER BY p.plan_readiness_score DESC, p.net_deposits DESC, p.last_seen_at DESC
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

    private static function buildDraftForRule(array $rule, array $cand, string $planName, float $planMin, string $channel): array
    {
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
            'plan_status'            => $cand['plan_status'],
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

        $msg = match ($rule['rule_key']) {
            'idle_funds_plan_ready'    => "Hi {$greet}, your {$pName} wallet balance (\${$walletStr}) already qualifies for our {$planName} Plan—no extra deposit required. Reply if you'd like help activating it!",
            'near_plan_threshold'      => "Hi {$greet}, you're just \${$gapStr} away from qualifying for our {$planName} Plan on {$pName} (current balance: \${$walletStr}). Let us know if you need help topping up!",
            'plan_bot_idle'            => "Hi {$greet}, we noticed your active plan's Options Automation Bot isn't running yet. Switch to your Plan account (PLN...) in /automate or reply here and we'll help you get started!",
            'plan_expiring_or_expired' => "Hi {$greet}, your {$pName} Plan cycle is ending soon or has ended. Reply anytime if you'd like to renew or upgrade smoothly!",
            default                    => "Hi {$greet}, just checking in from {$pName} Support! Let us know if we can help with your account, funding, verification, or choosing the right plan.",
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
