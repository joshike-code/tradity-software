<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CrmTrackingService.php';
require_once __DIR__ . '/CrmProfileService.php';
require_once __DIR__ . '/CrmAiService.php';
require_once __DIR__ . '/SupportMailService.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/OnlineActivityService.php';

class CrmFeedService
{
    public static function getCommandCenterFeed(array $filters = [], array $perms = []): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        // Resurface expired snoozes automatically
        $conn->query("UPDATE crm_action_items SET status = 'open', snoozed_until = NULL, updated_at = UTC_TIMESTAMP() WHERE status = 'snoozed' AND snoozed_until IS NOT NULL AND snoozed_until <= UTC_TIMESTAMP()");

        $canMoneyDep = !empty($perms['is_superadmin']) || !empty($perms['manage_deposits']);
        $canMoneyWd = !empty($perms['is_superadmin']) || !empty($perms['manage_withdrawals']);
        $canUsers = !empty($perms['is_superadmin']) || !empty($perms['manage_users']);
        $canCrm = !empty($perms['is_superadmin']) || !empty($perms['manage_crm']);
        $canMail = !empty($perms['is_superadmin']) || !empty($perms['mail_users']) || $canCrm;

        $tab = strtolower(trim((string)($filters['tab'] ?? 'all')));
        $items = [];
        $userIds = [];

        // 1. Live Pending Deposits
        if ($canMoneyDep && $tab !== 'snoozed') {
            try {
                $pdRes = $conn->query(
                    "SELECT p.id, p.user_id, p.tx_ref, p.method, p.amount, p.coin, p.network, p.proof, p.date,
                            u.fname, u.lname, u.email
                     FROM payments p
                     INNER JOIN users u ON u.id = p.user_id
                     WHERE p.type = 'credit' AND p.status = 'pending'
                       AND p.method IN ('crypto','bank','upi','paymento','card','paypal')
                       AND COALESCE(u.excluded_from_system, 0) = 0
                     ORDER BY p.date DESC, p.id DESC LIMIT 25"
                );
                if ($pdRes) {
                    while ($r = $pdRes->fetch_assoc()) {
                        $uid = (int)$r['user_id'];
                        $userIds[$uid] = true;
                        $amt = round((float)$r['amount'], 2);
                        $name = trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: $r['email'];
                        $isBig = $amt >= 1000.0;
                        $items[] = [
                            'id'                => 'dep_' . (int)$r['id'],
                            'is_persisted'      => false,
                            'source_type'       => 'pending_deposit',
                            'source_ref_id'     => (int)$r['id'],
                            'user_id'           => $uid,
                            'user_name'         => $name,
                            'user_email'        => (string)$r['email'],
                            'priority'          => $isBig ? 'critical' : 'high',
                            'priority_score'    => $isBig ? 940 : 860,
                            'title'             => "Pending Deposit: $" . number_format($amt, 2) . " (" . strtoupper((string)$r['method']) . ")",
                            'summary'           => (!empty($r['tx_ref']) ? "Ref: {$r['tx_ref']} · " : '') . (!empty($r['proof']) ? 'Receipt proof uploaded — click to review inside 360° drawer.' : 'Awaiting verification inside 360° drawer.'),
                            'suggested_channel' => 'review_drawer',
                            'tab_group'         => 'money_kyc',
                            'meta'              => ['amount' => $amt, 'method' => $r['method'], 'has_proof' => !empty($r['proof']), 'tx_ref' => $r['tx_ref']],
                            'created_at'        => (string)$r['date'],
                            'created_at_iso'    => gmdate('c', strtotime((string)$r['date'] . ' UTC') ?: time()),
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 2. Live Pending Withdrawals
        if ($canMoneyWd && $tab !== 'snoozed') {
            try {
                $pwRes = $conn->query(
                    "SELECT w.id, w.user_id, w.amount, w.payment_ref, w.coin, w.network, w.bank_name, w.date,
                            u.fname, u.lname, u.email
                     FROM pending_withdrawals w
                     INNER JOIN users u ON u.id = w.user_id
                     WHERE COALESCE(u.excluded_from_system, 0) = 0
                     ORDER BY w.date DESC, w.id DESC LIMIT 25"
                );
                if ($pwRes) {
                    while ($r = $pwRes->fetch_assoc()) {
                        $uid = (int)$r['user_id'];
                        $userIds[$uid] = true;
                        $amt = round((float)$r['amount'], 2);
                        $name = trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: $r['email'];
                        $method = !empty($r['coin']) ? strtoupper((string)$r['coin']) . (!empty($r['network']) ? " {$r['network']}" : '') : (!empty($r['bank_name']) ? 'Bank' : 'USD');
                        $items[] = [
                            'id'                => 'wd_' . (int)$r['id'],
                            'is_persisted'      => false,
                            'source_type'       => 'pending_withdrawal',
                            'source_ref_id'     => (int)$r['id'],
                            'user_id'           => $uid,
                            'user_name'         => $name,
                            'user_email'        => (string)$r['email'],
                            'priority'          => 'critical',
                            'priority_score'    => $amt >= 1000.0 ? 970 : 910,
                            'title'             => "Pending Withdrawal: $" . number_format($amt, 2) . " ({$method})",
                            'summary'           => (!empty($r['payment_ref']) ? "Ref: {$r['payment_ref']} · " : '') . 'Review client LTV, open trades & payout destination before approving.',
                            'suggested_channel' => 'review_drawer',
                            'tab_group'         => 'money_kyc',
                            'meta'              => ['amount' => $amt, 'method' => $method, 'payment_ref' => $r['payment_ref']],
                            'created_at'        => (string)$r['date'],
                            'created_at_iso'    => gmdate('c', strtotime((string)$r['date'] . ' UTC') ?: time()),
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 3. Live Pending KYC
        if ($canUsers && $tab !== 'snoozed') {
            try {
                $kRes = $conn->query(
                    "SELECT id, fname, lname, email, poi_status, poi_submitted_at, poi_type, poa_status, poa_submitted_at, poa_method
                     FROM users
                     WHERE role = 'user'
                        AND COALESCE(excluded_from_system, 0) = 0
                        AND ((poi_submitted_at IS NOT NULL AND poi_status = 'unverified')
                        OR (poa_submitted_at IS NOT NULL AND poa_status = 'unverified'))
                     ORDER BY COALESCE(poi_submitted_at, poa_submitted_at) DESC LIMIT 20"
                );
                if ($kRes) {
                    while ($r = $kRes->fetch_assoc()) {
                        $uid = (int)$r['id'];
                        $userIds[$uid] = true;
                        $name = trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: $r['email'];
                        $parts = [];
                        if (!empty($r['poi_submitted_at']) && $r['poi_status'] === 'unverified') $parts[] = 'POI (' . ($r['poi_type'] ?: 'ID') . ')';
                        if (!empty($r['poa_submitted_at']) && $r['poa_status'] === 'unverified') $parts[] = 'POA (' . ($r['poa_method'] ?: 'Address') . ')';
                        $at = (string)($r['poi_submitted_at'] ?: $r['poa_submitted_at'] ?: gmdate('Y-m-d H:i:s'));
                        $items[] = [
                            'id'                => 'kyc_' . $uid,
                            'is_persisted'      => false,
                            'source_type'       => 'pending_kyc',
                            'source_ref_id'     => $uid,
                            'user_id'           => $uid,
                            'user_name'         => $name,
                            'user_email'        => (string)$r['email'],
                            'priority'          => 'high',
                            'priority_score'    => 835,
                            'title'             => 'KYC Verification Waiting: ' . implode(' + ', $parts),
                            'summary'           => 'Inspect submitted documents / address preview inside Client 360° drawer before approving.',
                            'suggested_channel' => 'review_drawer',
                            'tab_group'         => 'money_kyc',
                            'meta'              => ['parts' => $parts],
                            'created_at'        => $at,
                            'created_at_iso'    => gmdate('c', strtotime($at . ' UTC') ?: time()),
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 4. Open Andy AI Escalations
        if ($canCrm && $tab !== 'snoozed') {
            try {
                $eRes = $conn->query(
                    "SELECT e.id, e.session_id, e.user_id, e.guest_name, e.guest_email, e.reason, e.summary, e.priority, e.created_at,
                            u.fname, u.lname, u.email
                     FROM chat_escalations e
                     LEFT JOIN users u ON u.id = e.user_id
                     WHERE e.status IN ('open','claimed')
                       AND (e.user_id IS NULL OR COALESCE(u.excluded_from_system, 0) = 0)
                     ORDER BY e.created_at DESC LIMIT 15"
                );
                if ($eRes) {
                    while ($r = $eRes->fetch_assoc()) {
                        $uid = !empty($r['user_id']) ? (int)$r['user_id'] : null;
                        if ($uid) $userIds[$uid] = true;
                        $name = $uid ? (trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: $r['email']) : ($r['guest_name'] ?: 'Guest Visitor');
                        $email = $uid ? (string)$r['email'] : (string)($r['guest_email'] ?? '');
                        $items[] = [
                            'id'                => 'esc_' . (int)$r['id'],
                            'is_persisted'      => false,
                            'source_type'       => 'andy_escalation',
                            'source_ref_id'     => (int)$r['id'],
                            'user_id'           => $uid,
                            'user_name'         => $name,
                            'user_email'        => $email,
                            'priority'          => in_array(strtolower((string)$r['priority']), ['urgent', 'high'], true) ? 'critical' : 'high',
                            'priority_score'    => strtolower((string)$r['priority']) === 'urgent' ? 980 : 920,
                            'title'             => "Andy Escalation: " . (string)$r['reason'],
                            'summary'           => (string)$r['summary'],
                            'suggested_channel' => 'andy_chat',
                            'tab_group'         => 'comms',
                            'meta'              => ['session_id' => (int)$r['session_id'], 'escalation_id' => (int)$r['id']],
                            'created_at'        => (string)$r['created_at'],
                            'created_at_iso'    => gmdate('c', strtotime((string)$r['created_at'] . ' UTC') ?: time()),
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 5. Unread Human Persona Chats
        if ($canCrm && $tab !== 'snoozed') {
            try {
                $pcRes = $conn->query(
                    "SELECT cs.id AS session_id, cs.user_id, cs.persona_id, cs.last_message_at,
                            u.fname, u.lname, u.email,
                            cp.name AS persona_name,
                            (SELECT COUNT(*) FROM chat_messages cm WHERE cm.session_id = cs.id AND cm.sender = 'user' AND cm.is_read = 0) AS unread_cnt,
                            (SELECT message FROM chat_messages cm2 WHERE cm2.session_id = cs.id AND cm2.sender = 'user' ORDER BY cm2.id DESC LIMIT 1) AS last_msg
                     FROM chat_sessions cs
                     LEFT JOIN users u ON u.id = cs.user_id
                     LEFT JOIN chat_personas cp ON cp.id = cs.persona_id
                     WHERE cs.handler_type = 'human' AND cs.admin_ended = 0
                       AND (cs.user_id IS NULL OR COALESCE(u.excluded_from_system, 0) = 0)
                     HAVING unread_cnt > 0
                     ORDER BY cs.last_message_at DESC LIMIT 15"
                );
                if ($pcRes) {
                    while ($r = $pcRes->fetch_assoc()) {
                        $uid = !empty($r['user_id']) ? (int)$r['user_id'] : null;
                        if ($uid) $userIds[$uid] = true;
                        $name = $uid ? (trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: $r['email']) : 'Client';
                        $at = (string)($r['last_message_at'] ?: gmdate('Y-m-d H:i:s'));
                        $items[] = [
                            'id'                => 'pchat_' . (int)$r['session_id'],
                            'is_persisted'      => false,
                            'source_type'       => 'persona_chat',
                            'source_ref_id'     => (int)$r['session_id'],
                            'user_id'           => $uid,
                            'user_name'         => $name,
                            'user_email'        => (string)($r['email'] ?? ''),
                            'priority'          => 'high',
                            'priority_score'    => 890,
                            'title'             => "Chat for " . ($r['persona_name'] ?: 'Support Agent') . " ({$r['unread_cnt']} unread)",
                            'summary'           => (string)($r['last_msg'] ?: 'New message waiting in live chat.'),
                            'suggested_channel' => 'andy_chat',
                            'tab_group'         => 'comms',
                            'meta'              => ['session_id' => (int)$r['session_id'], 'persona_id' => (int)$r['persona_id'], 'persona_name' => $r['persona_name']],
                            'created_at'        => $at,
                            'created_at_iso'    => gmdate('c', strtotime($at . ' UTC') ?: time()),
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 6. Unread Support Mails (Inbox only)
        if ($canMail && $tab !== 'snoozed') {
            try {
                $smRes = $conn->query(
                    "SELECT id, from_email, from_name, subject, snippet, linked_user_id, suggested_user_id, suggested_match_confidence, mail_date
                     FROM support_mail_messages
                     WHERE folder = 'inbox' AND is_read = 0
                     ORDER BY mail_date DESC, id DESC LIMIT 20"
                );
                if ($smRes) {
                    while ($r = $smRes->fetch_assoc()) {
                        $uid = !empty($r['linked_user_id']) ? (int)$r['linked_user_id'] : (!empty($r['suggested_user_id']) ? (int)$r['suggested_user_id'] : null);
                        if ($uid) $userIds[$uid] = true;
                        $items[] = [
                            'id'                => 'mail_' . (int)$r['id'],
                            'is_persisted'      => false,
                            'source_type'       => 'support_mail',
                            'source_ref_id'     => (int)$r['id'],
                            'user_id'           => $uid,
                            'user_name'         => (string)($r['from_name'] ?: $r['from_email']),
                            'user_email'        => (string)$r['from_email'],
                            'priority'          => 'high',
                            'priority_score'    => !empty($r['linked_user_id']) ? 875 : 820,
                            'title'             => 'Support Mail: ' . (string)($r['subject'] ?: '(No Subject)'),
                            'summary'           => (string)($r['snippet'] ?: ''),
                            'suggested_channel' => 'support_mail',
                            'draft_subject'     => 'Re: ' . (string)($r['subject'] ?: 'Your Inquiry'),
                            'tab_group'         => 'comms',
                            'meta'              => [
                                'message_id'        => (int)$r['id'],
                                'from_email'        => (string)$r['from_email'],
                                'linked_user_id'    => $r['linked_user_id'] ? (int)$r['linked_user_id'] : null,
                                'suggested_user_id' => $r['suggested_user_id'] ? (int)$r['suggested_user_id'] : null,
                                'match_confidence'  => (int)($r['suggested_match_confidence'] ?? 0),
                            ],
                            'created_at'        => (string)$r['mail_date'],
                            'created_at_iso'    => gmdate('c', strtotime((string)$r['mail_date'] . ' UTC') ?: time()),
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 7. Persisted AI Action Items (FTD Leads, Plan Expansion, Wallet→Plan, Risk Alerts, Callbacks)
        $statusFilter = $tab === 'snoozed' ? "status = 'snoozed'" : "status = 'open'";
        try {
            $aiRes = $conn->query(
                "SELECT a.*, u.fname, u.lname, u.email,
                        COALESCE(u.is_suspicious, 0) AS user_is_suspicious,
                        COALESCE(u.risk_score, 0) AS user_risk_score,
                        u.risk_source AS user_risk_source
                 FROM crm_action_items a
                 LEFT JOIN users u ON u.id = a.user_id
                 WHERE a.{$statusFilter}
                   AND (a.user_id IS NULL OR COALESCE(u.excluded_from_system, 0) = 0)
                 ORDER BY a.priority_score DESC, a.created_at DESC
                 LIMIT 80"
            );
            if ($aiRes) {
                $ftdRules = ['new_user_try_demo', 'demo_trader_bridge_to_plan', 'demo_winner_ready_to_deposit', 'direct_unfunded_to_plan', 'kyc_done_no_deposit', 'deposit_abandonment'];
                $expRules = ['plan_expiring_or_expired', 'active_plan_midcycle_topup'];
                while ($r = $aiRes->fetch_assoc()) {
                    $uid = !empty($r['user_id']) ? (int)$r['user_id'] : null;
                    if ($uid) $userIds[$uid] = true;
                    $st = (string)$r['source_type'];
                    $metaArr = !empty($r['meta_json']) ? (json_decode((string)$r['meta_json'], true) ?: []) : [];
                    $fg = (string)($metaArr['funnel_group'] ?? '');
                    $rk = (string)($metaArr['rule_key'] ?? '');
                    if ($fg === 'ftd' || in_array($rk, $ftdRules, true)) {
                        $tabGroup = 'ftd';
                    } elseif ($fg === 'expansion' || in_array($rk, $expRules, true)) {
                        $tabGroup = 'expansion';
                    } elseif ($fg === 'wallet_to_plan' || $st === 'plan_opportunity') {
                        $tabGroup = 'plans';
                    } else {
                        $tabGroup = 'ai_tasks';
                    }
                    $items[] = [
                        'id'                => (int)$r['id'],
                        'is_persisted'      => true,
                        'source_type'       => $st,
                        'source_ref_id'     => $r['source_ref_id'] ? (int)$r['source_ref_id'] : null,
                        'user_id'           => $uid,
                        'user_name'         => $uid ? (trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: (string)$r['email']) : 'System',
                        'user_email'        => (string)($r['email'] ?? ''),
                        'priority'          => (string)$r['priority'],
                        'priority_score'    => (int)$r['priority_score'],
                        'title'             => (string)$r['title'],
                        'summary'           => (string)$r['summary'],
                        'ai_recommendation' => (string)($r['ai_recommendation'] ?? ''),
                        'suggested_channel' => (string)$r['suggested_channel'],
                        'draft_subject'     => (string)($r['draft_subject'] ?? ''),
                        'draft_message'     => (string)($r['draft_message'] ?? ''),
                        'status'            => (string)$r['status'],
                        'snoozed_until'     => $r['snoozed_until'],
                        'due_at'            => $r['due_at'],
                        'tab_group'         => $tabGroup,
                        'meta'              => $metaArr,
                        'created_at'        => (string)$r['created_at'],
                        'created_at_iso'    => gmdate('c', strtotime((string)$r['created_at'] . ' UTC') ?: time()),
                    ];
                }
            }
        } catch (\Throwable $e) {}

        // Batch-enrich with CRM client profile snapshots
        $profilesMap = [];
        if (!empty($userIds)) {
            $idList = implode(',', array_map('intval', array_keys($userIds)));
            $prRes = $conn->query(
                "SELECT p.user_id, p.lifecycle_stage, p.wallet_balance, p.net_deposits, p.active_plan_slug, p.plan_status,
                        p.recommended_plan_slug, p.plan_funding_gap, p.plan_readiness_score, p.last_page_slug, p.churn_risk_score,
                        p.demo_trades_count, p.demo_wins_count, p.demo_net_pnl, p.deposit_readiness_score, p.expansion_readiness_score,
                        p.active_plan_funded, p.active_plan_profit, p.active_plan_days_left, p.conversion_track,
                        COALESCE(u.is_suspicious, 0) AS is_suspicious,
                        COALESCE(u.risk_score, 0) AS risk_score,
                        u.risk_source
                 FROM crm_client_profiles p
                 LEFT JOIN users u ON u.id = p.user_id
                 WHERE p.user_id IN ({$idList})"
            );
            if ($prRes) {
                while ($pr = $prRes->fetch_assoc()) {
                    if (strtolower(trim((string)($pr['recommended_plan_slug'] ?? ''))) === 'free') {
                        $pr['recommended_plan_slug'] = 'basic';
                    }
                    $profilesMap[(int)$pr['user_id']] = $pr;
                }
            }
        }
        foreach ($items as &$it) {
            $uid = $it['user_id'] ? (int)$it['user_id'] : 0;
            $it['client'] = $uid && isset($profilesMap[$uid]) ? $profilesMap[$uid] : null;
        }
        unset($it);

        // Tab counts (before filtering)
        $counts = [
            'all'       => 0,
            'ftd'       => 0,
            'expansion' => 0,
            'plans'     => 0,
            'money_kyc' => 0,
            'comms'     => 0,
            'ai_tasks'  => 0,
            'snoozed'   => 0,
        ];
        if ($tab === 'snoozed') {
            $counts['snoozed'] = count($items);
        } else {
            $counts['all'] = count($items);
            foreach ($items as $it) {
                $g = $it['tab_group'] ?? 'ai_tasks';
                if (isset($counts[$g])) {
                    $counts[$g]++;
                }
            }
            $snRes = $conn->query("SELECT COUNT(*) AS c FROM crm_action_items a LEFT JOIN users u ON u.id = a.user_id WHERE a.status = 'snoozed' AND (a.user_id IS NULL OR COALESCE(u.excluded_from_system, 0) = 0)");
            if ($snRes && ($sr = $snRes->fetch_assoc())) {
                $counts['snoozed'] = (int)$sr['c'];
            }
        }

        // Filter by active tab
        if (in_array($tab, ['ftd', 'expansion', 'plans', 'money_kyc', 'comms', 'ai_tasks'], true)) {
            $items = array_values(array_filter($items, fn($it) => ($it['tab_group'] ?? '') === $tab));
        }

        usort($items, function ($a, $b) {
            if ((int)$a['priority_score'] !== (int)$b['priority_score']) {
                return (int)$b['priority_score'] <=> (int)$a['priority_score'];
            }
            return strcmp((string)$b['created_at_iso'], (string)$a['created_at_iso']);
        });

        // Online / Recently Active Rail (fresh heartbeat TTL or visited within 20 mins)
        $onlineRail = [];
        $onlineCutoff = OnlineActivityService::getCutoffUtc();
        $liveOnlineCount = OnlineActivityService::getOnlineUsersCount();
        try {
            $cut = gmdate('Y-m-d H:i:s', time() - 1200);
            $oRes = $conn->query(
                "SELECT u.id, u.fname, u.lname, u.email,
                        COALESCE((SELECT a.online_status FROM accounts a WHERE a.user_id = u.id AND a.online_status IN ('online','away') AND a.last_heartbeat IS NOT NULL AND a.last_heartbeat > '{$onlineCutoff}' ORDER BY CASE WHEN a.online_status = 'online' THEN 0 ELSE 1 END, a.last_heartbeat DESC LIMIT 1), 'offline') AS online_status,
                        p.last_page_slug, p.last_seen_at, p.wallet_balance, p.active_plan_slug,
                        p.plan_status, p.plan_readiness_score, p.lifecycle_stage
                 FROM users u
                 LEFT JOIN crm_client_profiles p ON p.user_id = u.id
                 WHERE u.role = 'user'
                   AND COALESCE(u.excluded_from_system, 0) = 0
                   AND (
                       EXISTS (SELECT 1 FROM accounts a2 WHERE a2.user_id = u.id AND a2.online_status IN ('online','away') AND a2.last_heartbeat IS NOT NULL AND a2.last_heartbeat > '{$onlineCutoff}')
                       OR p.last_seen_at >= '{$cut}'
                   )
                 ORDER BY CASE WHEN online_status = 'online' THEN 0 WHEN online_status = 'away' THEN 1 ELSE 2 END ASC, COALESCE(p.plan_readiness_score, 0) DESC, p.last_seen_at DESC
                 LIMIT 14"
            );
            if ($oRes) {
                while ($r = $oRes->fetch_assoc()) {
                    $onlineRail[] = [
                        'user_id'              => (int)$r['id'],
                        'name'                 => trim(($r['fname'] ?? '') . ' ' . ($r['lname'] ?? '')) ?: (string)$r['email'],
                        'email'                => (string)$r['email'],
                        'online_status'        => (string)($r['online_status'] ?? 'offline'),
                        'last_page_slug'       => (string)($r['last_page_slug'] ?? ''),
                        'wallet_balance'       => round((float)($r['wallet_balance'] ?? 0), 2),
                        'active_plan_slug'     => $r['active_plan_slug'],
                        'plan_status'          => (string)($r['plan_status'] ?? 'none'),
                        'plan_readiness_score' => (int)($r['plan_readiness_score'] ?? 0),
                        'lifecycle_stage'      => (string)($r['lifecycle_stage'] ?? 'new_lead'),
                    ];
                }
            }
        } catch (\Throwable $e) {}

        $kpis = CrmProfileService::getSalesRetentionKpis(30);
        $pipeSnap = CrmProfileService::getPipeline(['limit' => 1]);
        $briefing = CrmAiService::getOrGenerateExecutiveBriefing(false, 'live');

        return [
            'items'             => array_slice($items, 0, 60),
            'counts'            => $counts,
            'kpis'              => $kpis,
            'briefing'          => $briefing,
            'online_count'      => $liveOnlineCount,
            'online_rail'       => $onlineRail,
            'pipeline_snapshot' => [
                'stage_counts' => $pipeSnap['stage_counts'],
                'stage_ltv'    => $pipeSnap['stage_ltv'],
            ],
        ];
    }

    public static function executeActionItem(int $itemId, array $input, int $adminId): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        $res = $conn->query("SELECT * FROM crm_action_items WHERE id = {$itemId} LIMIT 1");
        $item = $res ? $res->fetch_assoc() : null;
        if (!$item) {
            throw new Exception('Action item not found.');
        }
        $execAction = strtolower(trim((string)($input['exec_action'] ?? 'resolve')));
        $userId = !empty($item['user_id']) ? (int)$item['user_id'] : 0;
        $subject = trim((string)($input['subject'] ?? $item['draft_subject'] ?? 'Update from Support'));
        $message = trim((string)($input['message'] ?? $item['draft_message'] ?? ''));

        if ($execAction === 'snooze') {
            $hours = max(1, min(168, (int)($input['snooze_hours'] ?? 24)));
            $until = gmdate('Y-m-d H:i:s', time() + ($hours * 3600));
            $st = $conn->prepare("UPDATE crm_action_items SET status = 'snoozed', snoozed_until = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?");
            $st->bind_param('si', $until, $itemId);
            $st->execute();
            $st->close();
            return ['ok' => true, 'status' => 'snoozed', 'snoozed_until' => $until];
        }

        if ($execAction === 'dismiss') {
            $conn->query("UPDATE crm_action_items SET status = 'dismissed', resolved_by_admin_id = {$adminId}, resolved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = {$itemId}");
            return ['ok' => true, 'status' => 'dismissed'];
        }

        if ($execAction === 'resolve') {
            $conn->query("UPDATE crm_action_items SET status = 'resolved', resolved_by_admin_id = {$adminId}, resolved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = {$itemId}");
            return ['ok' => true, 'status' => 'resolved'];
        }

        if ($userId <= 0) {
            throw new Exception('This action item is not linked to a registered user.');
        }
        if ($message === '') {
            throw new Exception('Message text cannot be empty.');
        }

        $uRes = $conn->query("SELECT fname, lname, email FROM users WHERE id = {$userId} LIMIT 1");
        $user = $uRes ? $uRes->fetch_assoc() : null;
        if (!$user) {
            throw new Exception('Linked user not found.');
        }
        $userName = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? '')) ?: 'Client';

        if ($execAction === 'send_email') {
            SupportMailService::sendSupportEmail([
                'to_email'       => (string)$user['email'],
                'to_name'        => $userName,
                'subject'        => $subject,
                'body'           => $message,
                'linked_user_id' => $userId,
                'send_in_app'    => !empty($input['send_in_app']),
            ], $adminId);
            $channel = 'support_mail';
        } elseif ($execAction === 'send_andy_nudge') {
            $r = ChatService::sendProactiveAiNudge($userId, $message, ['action_item_id' => $itemId]);
            if (empty($r['ok'])) {
                throw new Exception($r['error'] ?? 'Could not send Andy AI nudge.');
            }
            $channel = 'andy_chat';
        } elseif ($execAction === 'send_in_app') {
            NotificationService::saveInAppNotification($userId, 'admin_message', mb_substr($subject, 0, 60), mb_substr($message, 0, 260), null, null);
            $channel = 'in_app';
        } else {
            throw new Exception('Unsupported execution action.');
        }

        $conn->query("UPDATE crm_action_items SET status = 'approved_executed', resolved_by_admin_id = {$adminId}, resolved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = {$itemId}");
        $conn->query("UPDATE crm_client_profiles SET last_ai_outreach_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE user_id = {$userId}");

        // Update matching automation log if present
        $lSt = $conn->prepare("UPDATE crm_automation_logs SET status = 'sent', channel = ?, subject = ?, message = ? WHERE action_item_id = ?");
        if ($lSt) {
            $lSt->bind_param('sssi', $channel, $subject, $message, $itemId);
            $lSt->execute();
            $lSt->close();
        }

        return ['ok' => true, 'status' => 'approved_executed', 'channel' => $channel];
    }

    public static function createCallbackTask(int $userId, array $input, int $adminId): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        $title = mb_substr(trim((string)($input['title'] ?? '')), 0, 190);
        if ($title === '') {
            throw new Exception('Task title is required.');
        }
        $summary = trim((string)($input['summary'] ?? 'Scheduled admin follow-up task.'));
        $priority = strtolower(trim((string)($input['priority'] ?? 'medium')));
        if (!in_array($priority, ['critical', 'high', 'medium', 'low'], true)) {
            $priority = 'medium';
        }
        $scoreMap = ['critical' => 920, 'high' => 800, 'medium' => 650, 'low' => 450];
        $pScore = $scoreMap[$priority];
        $dueAt = !empty($input['due_at']) ? date('Y-m-d H:i:s', strtotime((string)$input['due_at']) ?: time()) : gmdate('Y-m-d H:i:s', time() + 86400);
        $dedupe = 'task_' . $userId . '_' . bin2hex(random_bytes(5));

        $stmt = $conn->prepare(
            "INSERT INTO crm_action_items
                (dedupe_key, user_id, source_type, priority, priority_score, title, summary, suggested_channel, status, due_at, assigned_admin_id, created_at, updated_at)
             VALUES (?, ?, 'callback_task', ?, ?, ?, ?, 'support_mail', 'open', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        );
        if (!$stmt) {
            throw new Exception('Failed to create task.');
        }
        $aid = $adminId > 0 ? $adminId : null;
        $stmt->bind_param('sisisssi', $dedupe, $userId, $priority, $pScore, $title, $summary, $dueAt, $aid);
        $stmt->execute();
        $id = (int)$conn->insert_id;
        $stmt->close();

        return ['ok' => true, 'id' => $id, 'title' => $title, 'due_at' => $dueAt];
    }
}
