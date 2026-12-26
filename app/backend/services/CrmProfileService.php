<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/CrmTrackingService.php';
require_once __DIR__ . '/PlanService.php';
require_once __DIR__ . '/PlatformService.php';
require_once __DIR__ . '/OnlineActivityService.php';

class CrmProfileService
{
    public static function getAcquisitionStrategy(): string
    {
        try {
            $val = strtolower(trim((string)PlatformService::getSetting('crm_acquisition_strategy', 'demo_first')));
            return $val === 'direct_plan' ? 'direct_plan' : 'demo_first';
        } catch (\Throwable $e) {
            return 'demo_first';
        }
    }

    public static function setAcquisitionStrategy(string $strategy): string
    {
        $norm = strtolower(trim($strategy));
        if (!in_array($norm, ['demo_first', 'direct_plan'], true)) {
            throw new Exception("Strategy must be 'demo_first' or 'direct_plan'.");
        }
        PlatformService::upsertSettings(['crm_acquisition_strategy' => $norm]);
        return $norm;
    }

    public static function getPaidPlansCatalog(): array
    {
        try {
            $plans = PlanService::getAllPlans(true);
            // 'free' (nominal $1 DB value) is the default unpurchased tier on signup, NOT a purchasable plan.
            $paid = array_values(array_filter(
                $plans,
                fn($p) => !empty($p['is_active'])
                    && strtolower(trim((string)($p['slug'] ?? ''))) !== 'free'
                    && (float)($p['min_amount'] ?? 0) > 0
            ));
            usort($paid, function ($a, $b) {
                $cmp = (float)$a['min_amount'] <=> (float)$b['min_amount'];
                return $cmp !== 0 ? $cmp : ((int)($a['sort_order'] ?? 0) <=> (int)($b['sort_order'] ?? 0));
            });
            return $paid;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function ensureProfileRow(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $conn->query("INSERT IGNORE INTO crm_client_profiles (user_id, profile_dirty, updated_at) VALUES ({$userId}, 1, UTC_TIMESTAMP())");
    }

    public static function markDirty(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        try {
            $conn = Database::ensureConnection();
            CrmTrackingService::ensureTables($conn);
            $conn->query("INSERT INTO crm_client_profiles (user_id, profile_dirty, updated_at) VALUES ({$userId}, 1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE profile_dirty = 1, updated_at = UTC_TIMESTAMP()");
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }

    public static function refreshUserMetrics(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        require_once __DIR__ . '/EmailRiskService.php';
        EmailRiskService::ensureSchema($conn);
        self::ensureProfileRow($userId);

        $uRes = $conn->query("SELECT id, fname, lname, email, status, COALESCE(is_suspicious, 0) AS is_suspicious, wallet_balance, first_deposit, basic_kyc_completed, poi_status, poi_submitted_at, poa_status, poa_submitted_at, tax_info_required, tax_info_filled, date_registered FROM users WHERE id = {$userId} LIMIT 1");
        $user = $uRes ? $uRes->fetch_assoc() : null;
        if (!$user) {
            return null;
        }

        // Preserve admin lock & AI fields
        $exRes = $conn->query("SELECT * FROM crm_client_profiles WHERE user_id = {$userId} LIMIT 1");
        $existing = $exRes ? $exRes->fetch_assoc() : [];

        // Central USD Wallet balance (lives on users.wallet_balance; fallback to real account balance)
        $walletBalance = round((float)($user['wallet_balance'] ?? 0), 2);
        if ($walletBalance <= 0) {
            try {
                $accRes = $conn->query("SELECT COALESCE(SUM(balance), 0) AS b FROM accounts WHERE user_id = {$userId} AND LOWER(service) IN ('wallet','usd','main','central')");
                if ($accRes && ($ar = $accRes->fetch_assoc())) {
                    $walletBalance = round((float)$ar['b'], 2);
                }
            } catch (\Throwable $e) {}
        }

        // Payments (deposits / withdrawals / FTD)
        $totalDeposits = 0.0;
        $totalWithdrawals = 0.0;
        $pendingDepCount = 0;
        $pendingDepAmt = 0.0;
        $ftdCompleted = (strtolower((string)($user['first_deposit'] ?? 'no')) === 'yes') ? 1 : 0;
        $ftdAmount = 0.0;
        $ftdAt = null;
        try {
            $pRes = $conn->query(
                "SELECT
                    COALESCE(SUM(CASE WHEN type = 'credit' AND status IN ('completed','approved','success') AND method NOT IN ('bot_trade','order','transfer') THEN amount ELSE 0 END), 0) AS dep_sum,
                    COALESCE(SUM(CASE WHEN type = 'debit' AND status IN ('completed','approved','success') AND method NOT IN ('bot_trade','order','transfer') THEN amount ELSE 0 END), 0) AS wd_sum,
                    SUM(CASE WHEN type = 'credit' AND status = 'pending' AND method IN ('crypto','bank','upi','paymento','card','paypal') THEN 1 ELSE 0 END) AS pdep_cnt,
                    COALESCE(SUM(CASE WHEN type = 'credit' AND status = 'pending' AND method IN ('crypto','bank','upi','paymento','card','paypal') THEN amount ELSE 0 END), 0) AS pdep_sum
                 FROM payments
                 WHERE user_id = {$userId}"
            );
            if ($pRes && ($pr = $pRes->fetch_assoc())) {
                $totalDeposits = round((float)$pr['dep_sum'], 2);
                $totalWithdrawals = round((float)$pr['wd_sum'], 2);
                $pendingDepCount = (int)$pr['pdep_cnt'];
                $pendingDepAmt = round((float)$pr['pdep_sum'], 2);
            }
            $ftdRes = $conn->query(
                "SELECT amount, date FROM payments
                 WHERE user_id = {$userId} AND type = 'credit' AND status IN ('completed','approved','success') AND method NOT IN ('bot_trade','order','transfer')
                 ORDER BY date ASC, id ASC LIMIT 1"
            );
            if ($ftdRes && ($fr = $ftdRes->fetch_assoc())) {
                $ftdCompleted = 1;
                $ftdAmount = round((float)$fr['amount'], 2);
                $ftdAt = !empty($fr['date']) ? (string)$fr['date'] : null;
            }
        } catch (\Throwable $e) {}

        $pendingWdCount = 0;
        $pendingWdAmt = 0.0;
        try {
            $wRes = $conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(amount), 0) AS s FROM pending_withdrawals WHERE user_id = {$userId}");
            if ($wRes && ($wr = $wRes->fetch_assoc())) {
                $pendingWdCount = (int)$wr['c'];
                $pendingWdAmt = round((float)$wr['s'], 2);
            }
        } catch (\Throwable $e) {}

        $netDeposits = round($totalDeposits - $totalWithdrawals, 2);

        // Plans (user_plans + active paid catalog)
        $activePlanSlug = null;
        $planStatus = 'none';
        $planExpiresAt = null;
        $activePlanFunded = 0.0;
        $activePlanProfit = 0.0;
        $activePlanDaysLeft = null;
        try {
            $upRes = $conn->query("SELECT plan_slug, status, funded_amount, balance, profit, expires_at FROM user_plans WHERE user_id = {$userId} ORDER BY id DESC LIMIT 1");
            if ($upRes && ($upr = $upRes->fetch_assoc())) {
                $st = strtolower((string)($upr['status'] ?? ''));
                $slug = strtolower((string)($upr['plan_slug'] ?? ''));
                $exp = $upr['expires_at'] ?? null;
                $funded = round((float)($upr['funded_amount'] ?? 0), 2);
                $bal = round((float)($upr['balance'] ?? 0), 2);
                $prof = isset($upr['profit']) ? round((float)$upr['profit'], 2) : max(0.0, round($bal - $funded, 2));
                if ($prof == 0.0 && $bal > $funded) {
                    $prof = round($bal - $funded, 2);
                }
                if ($slug !== '' && $slug !== 'free') {
                    if ($st === 'active') {
                        $activePlanSlug = $slug;
                        $planExpiresAt = $exp;
                        $activePlanFunded = $funded;
                        $activePlanProfit = $prof;
                        $expTs = $exp ? strtotime((string)$exp . ' UTC') : false;
                        if ($expTs !== false) {
                            $daysLeft = (int)ceil(($expTs - time()) / 86400);
                            $activePlanDaysLeft = max(0, $daysLeft);
                            $planStatus = ($expTs - time()) <= (5 * 86400) ? 'expiring_soon' : 'active';
                        } else {
                            $planStatus = 'active';
                        }
                    } elseif ($st === 'expired' || $st === 'closed') {
                        $activePlanSlug = $slug;
                        $planExpiresAt = $exp;
                        $activePlanFunded = $funded;
                        $activePlanProfit = $prof;
                        $activePlanDaysLeft = 0;
                        $planStatus = 'expired';
                    }
                }
            }
        } catch (\Throwable $e) {}

        // Trading, Demo Engagement & Options Automation (strictly respecting enabled modules)
        $optionsEnabled = PlatformService::isOptionsEnabled(true);
        $cfdsEnabled = PlatformService::isCfdsEnabled(true);
        $optionsTrades = 0;
        $cfdsTrades = 0;
        $openPositions = 0;
        $autoStatus = 'none';
        $demoTradesCount = 0;
        $demoWinsCount = 0;
        $demoNetPnl = 0.0;
        $lastDemoTradeAt = null;

        if ($optionsEnabled) {
            try {
                $or = $conn->query(
                    "SELECT COUNT(*) AS total,
                            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_c,
                            SUM(CASE WHEN account_type = 'demo' THEN 1 ELSE 0 END) AS d_cnt,
                            SUM(CASE WHEN account_type = 'demo' AND status = 'won' THEN 1 ELSE 0 END) AS d_wins,
                            COALESCE(SUM(CASE WHEN account_type = 'demo' THEN pnl ELSE 0 END), 0) AS d_pnl,
                            MAX(CASE WHEN account_type = 'demo' THEN created_at ELSE NULL END) AS d_last
                     FROM options_contracts WHERE user_id = {$userId}"
                );
                if ($or && ($row = $or->fetch_assoc())) {
                    $optionsTrades = (int)$row['total'];
                    $openPositions += (int)$row['open_c'];
                    $demoTradesCount += (int)$row['d_cnt'];
                    $demoWinsCount += (int)$row['d_wins'];
                    $demoNetPnl += (float)$row['d_pnl'];
                    if (!empty($row['d_last'])) {
                        $lastDemoTradeAt = (string)$row['d_last'];
                    }
                }
            } catch (\Throwable $e) {}
            try {
                $ar = $conn->query("SELECT status FROM options_automation_sessions WHERE user_id = {$userId} ORDER BY id DESC LIMIT 1");
                if ($ar && ($row = $ar->fetch_assoc())) {
                    $autoStatus = (string)($row['status'] ?? 'none');
                }
            } catch (\Throwable $e) {}
        }

        if ($cfdsEnabled) {
            try {
                $cr = $conn->query(
                    "SELECT COUNT(*) AS total,
                            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_c,
                            SUM(CASE WHEN account_type = 'demo' THEN 1 ELSE 0 END) AS d_cnt,
                            SUM(CASE WHEN account_type = 'demo' AND status = 'closed' AND pnl > 0 THEN 1 ELSE 0 END) AS d_wins,
                            COALESCE(SUM(CASE WHEN account_type = 'demo' THEN pnl ELSE 0 END), 0) AS d_pnl,
                            MAX(CASE WHEN account_type = 'demo' THEN created_at ELSE NULL END) AS d_last
                     FROM cfds_positions WHERE user_id = {$userId}"
                );
                if ($cr && ($row = $cr->fetch_assoc())) {
                    $cfdsTrades = (int)$row['total'];
                    $openPositions += (int)$row['open_c'];
                    $demoTradesCount += (int)$row['d_cnt'];
                    $demoWinsCount += (int)$row['d_wins'];
                    $demoNetPnl += (float)$row['d_pnl'];
                    if (!empty($row['d_last']) && (!$lastDemoTradeAt || $row['d_last'] > $lastDemoTradeAt)) {
                        $lastDemoTradeAt = (string)$row['d_last'];
                    }
                }
            } catch (\Throwable $e) {}
        }
        $demoNetPnl = round($demoNetPnl, 2);
        $totalTrades = $optionsTrades + $cfdsTrades;

        // Page visit aggregates (last 7d / 30d)
        $pv30d = 0;
        $depVisits7d = 0;
        $kycVisits7d = 0;
        $planVisits7d = 0;
        $optVisits7d = 0;
        $friction7d = 0;
        $lastPageSlug = $existing['last_page_slug'] ?? null;
        $lastSeenAt = $existing['last_seen_at'] ?? null;
        try {
            $cut30 = gmdate('Y-m-d H:i:s', time() - (30 * 86400));
            $cut7 = gmdate('Y-m-d H:i:s', time() - (7 * 86400));
            $vr = $conn->query(
                "SELECT
                    SUM(CASE WHEN event_type = 'page_view' AND visited_at >= '{$cut30}' THEN 1 ELSE 0 END) AS pv30,
                    SUM(CASE WHEN event_type = 'page_view' AND page_category = 'deposit' AND visited_at >= '{$cut7}' THEN 1 ELSE 0 END) AS dep7,
                    SUM(CASE WHEN event_type = 'page_view' AND page_category = 'kyc' AND visited_at >= '{$cut7}' THEN 1 ELSE 0 END) AS kyc7,
                    SUM(CASE WHEN event_type = 'page_view' AND page_category = 'plans' AND visited_at >= '{$cut7}' THEN 1 ELSE 0 END) AS pln7,
                    SUM(CASE WHEN event_type = 'page_view' AND page_category IN ('options','automation') AND visited_at >= '{$cut7}' THEN 1 ELSE 0 END) AS opt7,
                    SUM(CASE WHEN event_type = 'friction' AND visited_at >= '{$cut7}' THEN 1 ELSE 0 END) AS fric7,
                    MAX(visited_at) AS max_vis
                 FROM crm_page_visits
                 WHERE user_id = {$userId}"
            );
            if ($vr && ($row = $vr->fetch_assoc())) {
                $pv30d = (int)$row['pv30'];
                $depVisits7d = (int)$row['dep7'];
                $kycVisits7d = (int)$row['kyc7'];
                $planVisits7d = (int)$row['pln7'];
                $optVisits7d = (int)$row['opt7'];
                $friction7d = (int)$row['fric7'];
                if (!empty($row['max_vis']) && (!$lastSeenAt || $row['max_vis'] > $lastSeenAt)) {
                    $lastSeenAt = (string)$row['max_vis'];
                }
            }
            $lpRes = $conn->query("SELECT page_slug FROM crm_page_visits WHERE user_id = {$userId} ORDER BY visited_at DESC, id DESC LIMIT 1");
            if ($lpRes && ($lpr = $lpRes->fetch_assoc())) {
                $lastPageSlug = (string)$lpr['page_slug'];
            }
        } catch (\Throwable $e) {}

        // Support Mail & Andy Chat aggregates
        $totalEmails = 0;
        $unreadEmails = 0;
        $totalChats = 0;
        $openEsc = 0;
        try {
            $mr = $conn->query("SELECT COUNT(*) AS c, SUM(CASE WHEN folder = 'inbox' AND is_read = 0 THEN 1 ELSE 0 END) AS u FROM support_mail_messages WHERE linked_user_id = {$userId} AND folder != 'trash'");
            if ($mr && ($row = $mr->fetch_assoc())) {
                $totalEmails = (int)$row['c'];
                $unreadEmails = (int)$row['u'];
            }
        } catch (\Throwable $e) {}
        try {
            $cr = $conn->query("SELECT COUNT(*) AS c FROM chat_sessions WHERE user_id = {$userId}");
            if ($cr && ($row = $cr->fetch_assoc())) {
                $totalChats = (int)$row['c'];
            }
            $er = $conn->query("SELECT COUNT(*) AS c FROM chat_escalations WHERE user_id = {$userId} AND status IN ('open','claimed')");
            if ($er && ($row = $er->fetch_assoc())) {
                $openEsc = (int)$row['c'];
            }
        } catch (\Throwable $e) {}

        // Compute Recommended Plan, Funding Gap & Plan Readiness Score (0–100)
        $paidPlans = self::getPaidPlansCatalog();
        $recPlanSlug = null;
        $recPlanMin = 0.0;
        $fundingGap = 0.0;
        $readiness = 0;

        if (!empty($paidPlans)) {
            if ($planStatus === 'active' || $planStatus === 'expiring_soon') {
                // Recommend next tier upgrade if one exists
                $currentIdx = -1;
                foreach ($paidPlans as $i => $p) {
                    if (strtolower((string)$p['slug']) === $activePlanSlug) {
                        $currentIdx = $i;
                        break;
                    }
                }
                if ($currentIdx >= 0 && isset($paidPlans[$currentIdx + 1])) {
                    $next = $paidPlans[$currentIdx + 1];
                    $recPlanSlug = (string)$next['slug'];
                    $recPlanMin = (float)$next['min_amount'];
                    $fundingGap = max(0.0, round($recPlanMin - $walletBalance, 2));
                } else {
                    $recPlanSlug = $activePlanSlug;
                    $fundingGap = 0.0;
                }
                if ($planStatus === 'expiring_soon') {
                    $readiness += 45;
                } elseif ($autoStatus !== 'running') {
                    $readiness += 25;
                }
                if ($walletBalance >= $recPlanMin && $recPlanMin > 0 && $recPlanSlug !== $activePlanSlug) {
                    $readiness += 40;
                } elseif ($fundingGap > 0 && $recPlanMin > 0 && ($fundingGap / $recPlanMin) <= 0.4) {
                    $readiness += 20;
                }
            } else {
                // No active paid plan: pick highest affordable plan, else entry paid plan
                $highestAffordable = null;
                foreach ($paidPlans as $p) {
                    if ($walletBalance >= (float)$p['min_amount']) {
                        $highestAffordable = $p;
                    }
                }
                if ($highestAffordable) {
                    $recPlanSlug = (string)$highestAffordable['slug'];
                    $recPlanMin = (float)$highestAffordable['min_amount'];
                    $fundingGap = 0.0;
                    $readiness += 50; // Cash already in wallet!
                } else {
                    $entry = $paidPlans[0];
                    $recPlanSlug = (string)$entry['slug'];
                    $recPlanMin = (float)$entry['min_amount'];
                    $fundingGap = max(0.0, round($recPlanMin - $walletBalance, 2));
                    if ($recPlanMin > 0 && ($fundingGap / $recPlanMin) <= 0.40) {
                        $readiness += 32;
                    } elseif ($walletBalance > 0) {
                        $readiness += 15;
                    }
                }
                if ($planStatus === 'expired') {
                    $readiness += 30;
                }
            }
        }

        if ($planVisits7d >= 2) $readiness += 22;
        elseif ($planVisits7d === 1) $readiness += 10;
        if ($optionsTrades >= 2 || $optVisits7d >= 2) $readiness += 15;
        if ($depVisits7d >= 2) $readiness += 12;
        elseif ($depVisits7d === 1) $readiness += 6;
        if (($user['poi_status'] ?? '') === 'verified') $readiness += 8;
        if ($pendingDepCount > 0) $readiness += 15;
        $readiness = max(0, min(100, $readiness));

        // Compute FTD Deposit Readiness Score (0-100) for unfunded users
        $depositReadiness = 0;
        if ($ftdCompleted === 0 && $walletBalance <= 0) {
            if ($depVisits7d >= 2) $depositReadiness += 30;
            elseif ($depVisits7d === 1) $depositReadiness += 15;
            if (($user['poi_status'] ?? '') === 'verified') $depositReadiness += 25;
            elseif (!empty($user['basic_kyc_completed'])) $depositReadiness += 15;
            if ($demoTradesCount >= 3) $depositReadiness += 28;
            elseif ($demoTradesCount >= 1) $depositReadiness += 16;
            if ($planVisits7d >= 1) $depositReadiness += 15;
            if ($totalChats >= 1) $depositReadiness += 10;
            if ($pv30d >= 5) $depositReadiness += 8;
            $depositReadiness = max(0, min(100, $depositReadiness));
        }

        // Compute Plan Expansion Readiness Score (0-100) for active/expired plan holders
        $expansionReadiness = 0;
        $hasNextTier = false;
        if (!empty($paidPlans) && $activePlanSlug) {
            foreach ($paidPlans as $i => $pp) {
                if (strtolower((string)$pp['slug']) === $activePlanSlug && isset($paidPlans[$i + 1])) {
                    $hasNextTier = true;
                    break;
                }
            }
        }
        if ($planStatus !== 'none') {
            if ($planStatus === 'expiring_soon') $expansionReadiness += 45;
            elseif ($planStatus === 'expired') $expansionReadiness += 40;
            if ($activePlanProfit > 0) $expansionReadiness += 25;
            if ($planStatus === 'active' && $hasNextTier) $expansionReadiness += 20;
            if ($walletBalance > 0) $expansionReadiness += 15;
            if ($planVisits7d >= 1) $expansionReadiness += 15;
            $expansionReadiness = max(0, min(100, $expansionReadiness));
        }

        // Determine prioritized Conversion Track
        $strategy = self::getAcquisitionStrategy();
        if ($planStatus === 'expiring_soon' || $planStatus === 'expired') {
            $conversionTrack = 'plan_upgrade';
        } elseif ($planStatus === 'active' && ($hasNextTier || $activePlanProfit > 0)) {
            $conversionTrack = 'plan_topup';
        } elseif ($ftdCompleted === 0 && $walletBalance <= 0) {
            if ($strategy === 'direct_plan') {
                $conversionTrack = 'ftd_direct_deposit';
            } elseif ($demoTradesCount >= 3 && $demoNetPnl > 0) {
                $conversionTrack = 'ftd_demo_winner';
            } elseif ($demoTradesCount >= 2) {
                $conversionTrack = 'ftd_demo_struggle';
            } else {
                $conversionTrack = 'ftd_demo_nudge';
            }
        } elseif ($walletBalance > 0 && $planStatus === 'none') {
            $conversionTrack = 'wallet_to_plan';
        } else {
            $conversionTrack = 'retention';
        }

        // Deterministic engagement & churn scores (refined further by DeepSeek)
        $engagement = max(0, min(100, ($pv30d * 2) + ($planVisits7d * 6) + ($totalTrades * 3) + ($totalChats * 8) + ($totalEmails * 6)));
        $daysSinceSeen = $lastSeenAt ? (int)floor((time() - strtotime($lastSeenAt . ' UTC')) / 86400) : 999;
        $churnRisk = (int)($existing['churn_risk_score'] ?? 15);
        if ($ftdCompleted) {
            if ($daysSinceSeen >= 21) $churnRisk = max($churnRisk, 78);
            elseif ($daysSinceSeen >= 14) $churnRisk = max($churnRisk, 60);
            if ($pendingWdCount > 0) $churnRisk = max($churnRisk, 65);
            if ($friction7d >= 2) $churnRisk = max($churnRisk, 55);
        }
        $churnRisk = max(0, min(100, $churnRisk));

        // Deterministic lifecycle stage (respect admin lock)
        $stageLocked = (int)($existing['stage_locked_by_admin'] ?? 0);
        $stage = (string)($existing['lifecycle_stage'] ?? 'new_lead');
        if (!$stageLocked) {
            $kycPending = (!empty($user['poi_submitted_at']) && ($user['poi_status'] ?? '') === 'unverified')
                || (!empty($user['poa_submitted_at']) && ($user['poa_status'] ?? '') === 'unverified')
                || (!empty($user['tax_info_required']) && empty($user['tax_info_filled']));
            if (strtolower((string)($user['status'] ?? '')) === 'suspended' || !empty($user['is_suspicious'])) {
                $stage = 'compliance_hold';
            } elseif ($netDeposits >= 1000.0 || in_array($activePlanSlug, ['premium', 'vip'], true) && $planStatus === 'active') {
                $stage = ($daysSinceSeen >= 14 || $pendingWdCount > 0) ? 'at_risk' : 'vip';
            } elseif ($kycPending) {
                $stage = 'kyc_pending';
            } elseif ($ftdCompleted && $daysSinceSeen >= 28) {
                $stage = 'churned';
            } elseif ($ftdCompleted && $daysSinceSeen >= 14) {
                $stage = 'dormant';
            } elseif ($planStatus === 'active' || $planStatus === 'expiring_soon' || ($ftdCompleted && $totalTrades > 0)) {
                $stage = 'active_trader';
            } elseif ($walletBalance > 0 && $readiness >= 45) {
                $stage = 'ftd_ready';
            } elseif ($planVisits7d >= 2 || $depVisits7d >= 2 || $readiness >= 35) {
                $stage = 'hot_prospect';
            } else {
                $stage = 'new_lead';
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $st = $conn->prepare(
            "UPDATE crm_client_profiles SET
                lifecycle_stage = ?,
                wallet_balance = ?,
                ftd_completed = ?,
                ftd_amount = ?,
                ftd_at = ?,
                total_deposits = ?,
                total_withdrawals = ?,
                net_deposits = ?,
                pending_deposits_count = ?,
                pending_deposits_amount = ?,
                pending_withdrawals_count = ?,
                pending_withdrawals_amount = ?,
                total_trades_count = ?,
                open_positions_count = ?,
                options_trades_count = ?,
                automation_status = ?,
                active_plan_slug = ?,
                plan_status = ?,
                plan_expires_at = ?,
                recommended_plan_slug = ?,
                plan_funding_gap = ?,
                plan_readiness_score = ?,
                total_page_views_30d = ?,
                deposit_page_visits_7d = ?,
                kyc_page_visits_7d = ?,
                plans_page_visits_7d = ?,
                options_page_visits_7d = ?,
                friction_events_7d = ?,
                last_page_slug = COALESCE(?, last_page_slug),
                last_seen_at = COALESCE(?, last_seen_at),
                total_emails_count = ?,
                unread_emails_count = ?,
                total_chat_sessions = ?,
                open_escalations_count = ?,
                engagement_score = ?,
                churn_risk_score = ?,
                demo_trades_count = ?,
                demo_wins_count = ?,
                demo_net_pnl = ?,
                last_demo_trade_at = ?,
                deposit_readiness_score = ?,
                expansion_readiness_score = ?,
                active_plan_funded = ?,
                active_plan_profit = ?,
                active_plan_days_left = ?,
                conversion_track = ?,
                updated_at = ?
             WHERE user_id = ?"
        );
        if ($st) {
            $st->bind_param(
                'sdidsdddididiiisssssdiiiiiiissiiiiiiiidsiiddissi',
                $stage,
                $walletBalance,
                $ftdCompleted,
                $ftdAmount,
                $ftdAt,
                $totalDeposits,
                $totalWithdrawals,
                $netDeposits,
                $pendingDepCount,
                $pendingDepAmt,
                $pendingWdCount,
                $pendingWdAmt,
                $totalTrades,
                $openPositions,
                $optionsTrades,
                $autoStatus,
                $activePlanSlug,
                $planStatus,
                $planExpiresAt,
                $recPlanSlug,
                $fundingGap,
                $readiness,
                $pv30d,
                $depVisits7d,
                $kycVisits7d,
                $planVisits7d,
                $optVisits7d,
                $friction7d,
                $lastPageSlug,
                $lastSeenAt,
                $totalEmails,
                $unreadEmails,
                $totalChats,
                $openEsc,
                $engagement,
                $churnRisk,
                $demoTradesCount,
                $demoWinsCount,
                $demoNetPnl,
                $lastDemoTradeAt,
                $depositReadiness,
                $expansionReadiness,
                $activePlanFunded,
                $activePlanProfit,
                $activePlanDaysLeft,
                $conversionTrack,
                $now,
                $userId
            );
            $st->execute();
            $st->close();
        }

        return self::getProfileRow($userId);
    }

    public static function getProfileRow(int $userId): ?array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $res = $conn->query("SELECT * FROM crm_client_profiles WHERE user_id = {$userId} LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            return null;
        }
        return self::formatProfileRow($row);
    }

    public static function formatProfileRow(array $row): array
    {
        $insights = !empty($row['ai_behavioral_insights_json']) ? json_decode((string)$row['ai_behavioral_insights_json'], true) : [];
        $tags = !empty($row['ai_tags_json']) ? json_decode((string)$row['ai_tags_json'], true) : [];
        $lifeCats = !empty($row['lifetime_category_counts_json']) ? json_decode((string)$row['lifetime_category_counts_json'], true) : [];
        return [
            'user_id'                    => (int)$row['user_id'],
            'lifecycle_stage'            => (string)$row['lifecycle_stage'],
            'stage_locked_by_admin'      => (int)$row['stage_locked_by_admin'],
            'assigned_admin_id'          => $row['assigned_admin_id'] ? (int)$row['assigned_admin_id'] : null,
            'desk_name'                  => $row['desk_name'],
            'referrer_id'                => $row['referrer_id'] ? (int)$row['referrer_id'] : null,
            'wallet_balance'             => round((float)$row['wallet_balance'], 2),
            'ftd_completed'              => (int)$row['ftd_completed'],
            'ftd_amount'                 => round((float)$row['ftd_amount'], 2),
            'ftd_at'                     => $row['ftd_at'],
            'total_deposits'             => round((float)$row['total_deposits'], 2),
            'total_withdrawals'          => round((float)$row['total_withdrawals'], 2),
            'net_deposits'               => round((float)$row['net_deposits'], 2),
            'pending_deposits_count'     => (int)$row['pending_deposits_count'],
            'pending_deposits_amount'    => round((float)$row['pending_deposits_amount'], 2),
            'pending_withdrawals_count'  => (int)$row['pending_withdrawals_count'],
            'pending_withdrawals_amount' => round((float)$row['pending_withdrawals_amount'], 2),
            'total_trades_count'         => (int)$row['total_trades_count'],
            'open_positions_count'       => (int)$row['open_positions_count'],
            'options_trades_count'       => (int)$row['options_trades_count'],
            'automation_status'          => (string)$row['automation_status'],
            'active_plan_slug'           => $row['active_plan_slug'],
            'plan_status'                => (string)$row['plan_status'],
            'plan_expires_at'            => $row['plan_expires_at'],
            'recommended_plan_slug'      => (strtolower(trim((string)($row['recommended_plan_slug'] ?? ''))) === 'free')
                ? 'basic'
                : $row['recommended_plan_slug'],
            'plan_funding_gap'           => round((float)$row['plan_funding_gap'], 2),
            'plan_readiness_score'       => (int)$row['plan_readiness_score'],
            'total_page_views_30d'       => (int)$row['total_page_views_30d'],
            'lifetime_page_views'        => (int)$row['lifetime_page_views'],
            'lifetime_category_counts'   => is_array($lifeCats) ? $lifeCats : [],
            'top_interest_category'      => $row['top_interest_category'],
            'deposit_page_visits_7d'     => (int)$row['deposit_page_visits_7d'],
            'kyc_page_visits_7d'         => (int)$row['kyc_page_visits_7d'],
            'plans_page_visits_7d'       => (int)$row['plans_page_visits_7d'],
            'options_page_visits_7d'     => (int)$row['options_page_visits_7d'],
            'friction_events_7d'         => (int)$row['friction_events_7d'],
            'last_page_slug'             => $row['last_page_slug'],
            'last_seen_at'               => $row['last_seen_at'],
            'last_seen_iso'              => !empty($row['last_seen_at']) ? gmdate('c', strtotime((string)$row['last_seen_at'] . ' UTC') ?: time()) : null,
            'total_emails_count'         => (int)$row['total_emails_count'],
            'unread_emails_count'        => (int)$row['unread_emails_count'],
            'total_chat_sessions'        => (int)$row['total_chat_sessions'],
            'open_escalations_count'     => (int)$row['open_escalations_count'],
            'engagement_score'           => (int)$row['engagement_score'],
            'conversion_likelihood'      => (int)$row['conversion_likelihood'],
            'churn_risk_score'           => (int)$row['churn_risk_score'],
            'sentiment'                  => (string)$row['sentiment'],
            'ai_summary'                 => $row['ai_summary'],
            'ai_plan_pitch_angle'        => $row['ai_plan_pitch_angle'],
            'ai_behavioral_insights'     => is_array($insights) ? $insights : [],
            'ai_next_best_action'        => $row['ai_next_best_action'],
            'ai_recommended_channel'     => (string)$row['ai_recommended_channel'],
            'ai_tags'                    => is_array($tags) ? $tags : [],
            'demo_trades_count'          => (int)($row['demo_trades_count'] ?? 0),
            'demo_wins_count'            => (int)($row['demo_wins_count'] ?? 0),
            'demo_win_rate'              => (int)($row['demo_trades_count'] ?? 0) > 0
                ? round(((int)($row['demo_wins_count'] ?? 0) / (int)$row['demo_trades_count']) * 100, 1)
                : 0.0,
            'demo_net_pnl'               => round((float)($row['demo_net_pnl'] ?? 0), 2),
            'last_demo_trade_at'         => $row['last_demo_trade_at'] ?? null,
            'deposit_readiness_score'    => (int)($row['deposit_readiness_score'] ?? 0),
            'expansion_readiness_score'  => (int)($row['expansion_readiness_score'] ?? 0),
            'active_plan_funded'         => round((float)($row['active_plan_funded'] ?? 0), 2),
            'active_plan_profit'         => round((float)($row['active_plan_profit'] ?? 0), 2),
            'active_plan_days_left'      => array_key_exists('active_plan_days_left', $row) && $row['active_plan_days_left'] !== null ? (int)$row['active_plan_days_left'] : null,
            'conversion_track'           => (string)($row['conversion_track'] ?? 'ftd_demo_nudge'),
            'profile_dirty'              => (int)$row['profile_dirty'],
            'last_ai_analyzed_at'        => $row['last_ai_analyzed_at'],
            'last_ai_outreach_at'        => $row['last_ai_outreach_at'],
            'updated_at'                 => $row['updated_at'],
        ];
    }

    public static function refreshAllActiveMetrics(int $limit = 60): int
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $limit = max(1, min(250, $limit));

        // Prioritize users missing a profile, dirty profiles, or recently registered/active (skip excluded test users)
        $sql = "SELECT u.id
                FROM users u
                LEFT JOIN crm_client_profiles p ON p.user_id = u.id
                WHERE u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0
                ORDER BY
                    CASE WHEN p.id IS NULL THEN 0 WHEN p.profile_dirty = 1 THEN 1 ELSE 2 END ASC,
                    COALESCE(p.last_seen_at, u.date_registered) DESC
                LIMIT {$limit}";
        $res = $conn->query($sql);
        if (!$res) {
            return 0;
        }
        $count = 0;
        while ($r = $res->fetch_assoc()) {
            self::refreshUserMetrics((int)$r['id']);
            $count++;
        }
        return $count;
    }

    public static function getClient360(int $userId): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        require_once __DIR__ . '/EmailRiskService.php';
        EmailRiskService::ensureSchema($conn);
        $profile = self::refreshUserMetrics($userId);
        if (!$profile) {
            throw new Exception('Client not found.');
        }

        $onlineCutoff = OnlineActivityService::getCutoffUtc();
        $uRes = $conn->query(
            "SELECT u.id, u.fname, u.lname, u.email, u.phone, u.ip_address, u.reg_country, u.status, u.first_deposit,
                    COALESCE(u.is_suspicious, 0) AS is_suspicious,
                    COALESCE(u.risk_score, 0) AS risk_score,
                    u.risk_reasons_json, u.risk_source, u.suspicious_flagged_at, u.suspicious_cleared_at,
                    COALESCE((SELECT a.online_status FROM accounts a WHERE a.user_id = u.id AND a.online_status IN ('online','away') AND a.last_heartbeat IS NOT NULL AND a.last_heartbeat > '{$onlineCutoff}' ORDER BY CASE WHEN a.online_status = 'online' THEN 0 ELSE 1 END, a.last_heartbeat DESC LIMIT 1), 'offline') AS online_status,
                    (SELECT MAX(a.last_activity) FROM accounts a WHERE a.user_id = u.id) AS last_activity,
                    u.basic_kyc_completed, u.financial_assessment_completed,
                    u.poi_country, u.poi_type, u.poi_front_image, u.poi_back_image, u.poi_selfie_image, u.poi_status, u.poi_submitted_at, u.poi_reject_reason,
                    u.poa_method, u.poa_address, u.poa_latitude, u.poa_longitude, u.poa_status, u.poa_submitted_at, u.poa_reject_reason,
                    u.tax_info_required, u.tax_info_filled, u.date_registered
             FROM users u WHERE u.id = {$userId} LIMIT 1"
        );
        $user = $uRes ? $uRes->fetch_assoc() : [];
        if (!$user) {
            throw new Exception('Client not found.');
        }
        $user['is_suspicious'] = !empty($user['is_suspicious']) ? 1 : 0;
        $user['risk_score'] = (int)($user['risk_score'] ?? 0);
        $decReasons = !empty($user['risk_reasons_json']) ? json_decode((string)$user['risk_reasons_json'], true) : [];
        $user['risk_reasons'] = is_array($decReasons) ? array_values($decReasons) : [];

        // Pending Deposits with proof paths
        $pendingDeposits = [];
        try {
            $pdRes = $conn->query(
                "SELECT id, tx_ref, method, amount, coin, network, address, bank_name, account_number, upi_id, ifsc_code, branch, description, proof, status, date
                 FROM payments
                 WHERE user_id = {$userId} AND type = 'credit' AND status = 'pending'
                 ORDER BY date DESC, id DESC"
            );
            if ($pdRes) {
                while ($r = $pdRes->fetch_assoc()) {
                    $pendingDeposits[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Pending Withdrawals
        $pendingWithdrawals = [];
        try {
            $pwRes = $conn->query(
                "SELECT id, payment_ref, amount, account, coin, network, address, bank_name, branch, account_name, account_number, ifsc_code, upi_id, date
                 FROM pending_withdrawals
                 WHERE user_id = {$userId}
                 ORDER BY date DESC, id DESC"
            );
            if ($pwRes) {
                while ($r = $pwRes->fetch_assoc()) {
                    $pendingWithdrawals[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        $poiPending = (!empty($user['poi_submitted_at']) && ($user['poi_status'] ?? '') === 'unverified');
        $poaPending = (!empty($user['poa_submitted_at']) && ($user['poa_status'] ?? '') === 'unverified');

        // Accounts
        $accounts = [];
        try {
            $aRes = $conn->query("SELECT id, id_hash, service, type, balance, leverage FROM accounts WHERE user_id = {$userId} ORDER BY id ASC");
            if ($aRes) {
                while ($r = $aRes->fetch_assoc()) {
                    $accounts[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Recent payments (for timeline)
        $recentPayments = [];
        try {
            $rpRes = $conn->query(
                "SELECT id, tx_ref, method, amount, type, status, description, date
                 FROM payments WHERE user_id = {$userId} AND method NOT IN ('bot_trade','order')
                 ORDER BY date DESC, id DESC LIMIT 20"
            );
            if ($rpRes) {
                while ($r = $rpRes->fetch_assoc()) {
                    $recentPayments[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Page Visits
        $pages = CrmTrackingService::getUserPageVisits($userId, 60);

        // Support Mail threads
        $emails = [];
        try {
            $mRes = $conn->query(
                "SELECT id, folder, direction, from_email, from_name, to_email, subject, snippet, is_read, mail_date
                 FROM support_mail_messages
                 WHERE linked_user_id = {$userId} AND folder != 'trash'
                 ORDER BY mail_date DESC, id DESC LIMIT 15"
            );
            if ($mRes) {
                while ($r = $mRes->fetch_assoc()) {
                    $r['mail_date_iso'] = gmdate('c', strtotime((string)$r['mail_date'] . ' UTC') ?: time());
                    $emails[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Andy / Persona Chats
        $chats = [];
        try {
            $cRes = $conn->query(
                "SELECT cs.id AS session_id, cs.handler_type, cs.persona_id, cs.last_page, cs.last_message_at, cs.admin_ended,
                        (SELECT message FROM chat_messages cm WHERE cm.session_id = cs.id ORDER BY cm.id DESC LIMIT 1) AS last_message,
                        (SELECT COUNT(*) FROM chat_messages cm2 WHERE cm2.session_id = cs.id) AS message_count
                 FROM chat_sessions cs
                 WHERE cs.user_id = {$userId}
                 ORDER BY COALESCE(cs.last_message_at, cs.created_at) DESC
                 LIMIT 10"
            );
            if ($cRes) {
                while ($r = $cRes->fetch_assoc()) {
                    $chats[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Admin Notes
        $notes = [];
        try {
            $nRes = $conn->query("SELECT id, admin_email, note, created_at FROM crm_user_notes WHERE user_id = {$userId} ORDER BY id DESC LIMIT 30");
            if ($nRes) {
                while ($r = $nRes->fetch_assoc()) {
                    $notes[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Open Tasks & AI Opportunities for this user
        $tasks = [];
        try {
            $tRes = $conn->query("SELECT * FROM crm_action_items WHERE user_id = {$userId} AND status IN ('open','snoozed') ORDER BY priority_score DESC, id DESC LIMIT 20");
            if ($tRes) {
                while ($r = $tRes->fetch_assoc()) {
                    $tasks[] = $r;
                }
            }
        } catch (\Throwable $e) {}

        // Merge Unified 360° Timeline
        $timeline = [];
        foreach (array_slice($pages['visits'], 0, 25) as $v) {
            $timeline[] = [
                'category' => 'pages',
                'type'     => $v['event_type'],
                'title'    => $v['event_type'] === 'friction' ? "Friction on {$v['page_title']}" : "Visited {$v['page_title']}",
                'detail'   => $v['dwell_seconds'] > 0 ? "Stayed {$v['dwell_seconds']}s · {$v['device_type']}" : "{$v['page_category']} · {$v['device_type']}",
                'at'       => $v['visited_at'],
                'at_iso'   => $v['visited_at_iso'],
            ];
        }
        foreach ($recentPayments as $p) {
            $timeline[] = [
                'category' => 'money',
                'type'     => $p['type'] === 'credit' ? 'deposit' : 'withdrawal',
                'title'    => ucfirst((string)$p['type']) . " $" . number_format((float)$p['amount'], 2) . " ({$p['status']})",
                'detail'   => strtoupper((string)$p['method']) . (!empty($p['tx_ref']) ? " · {$p['tx_ref']}" : ''),
                'at'       => (string)$p['date'],
                'at_iso'   => gmdate('c', strtotime((string)$p['date'] . ' UTC') ?: time()),
            ];
        }
        foreach ($emails as $e) {
            $timeline[] = [
                'category' => 'comms',
                'type'     => 'email',
                'title'    => ($e['direction'] === 'outbound' ? 'Sent Email: ' : 'Email: ') . $e['subject'],
                'detail'   => (string)($e['snippet'] ?? ''),
                'at'       => (string)$e['mail_date'],
                'at_iso'   => (string)$e['mail_date_iso'],
            ];
        }
        foreach ($chats as $c) {
            $at = (string)($c['last_message_at'] ?: gmdate('Y-m-d H:i:s'));
            $timeline[] = [
                'category' => 'comms',
                'type'     => 'chat',
                'title'    => "Chat Session #{$c['session_id']} (" . ucfirst((string)$c['handler_type']) . ")",
                'detail'   => (string)($c['last_message'] ?? '') . " ({$c['message_count']} msgs)",
                'at'       => $at,
                'at_iso'   => gmdate('c', strtotime($at . ' UTC') ?: time()),
            ];
        }
        foreach ($notes as $n) {
            $timeline[] = [
                'category' => 'notes',
                'type'     => 'note',
                'title'    => 'Admin Note' . (!empty($n['admin_email']) ? " ({$n['admin_email']})" : ''),
                'detail'   => (string)$n['note'],
                'at'       => (string)$n['created_at'],
                'at_iso'   => gmdate('c', strtotime((string)$n['created_at'] . ' UTC') ?: time()),
            ];
        }
        usort($timeline, fn($a, $b) => strcmp($b['at_iso'], $a['at_iso']));
        $timeline = array_slice($timeline, 0, 50);

        require_once __DIR__ . '/KycService.php';
        return [
            'user'            => $user,
            'profile'         => $profile,
            'kyc_summary'     => KycService::getUserKycSummary($userId),
            'plans_catalog'   => self::getPaidPlansCatalog(),
            'feature_flags'   => [
                'options_enabled' => PlatformService::isOptionsEnabled(true),
                'cfds_enabled'    => PlatformService::isCfdsEnabled(true),
            ],
            'pending_reviews' => [
                'deposits'    => $pendingDeposits,
                'withdrawals' => $pendingWithdrawals,
                'kyc'         => [
                    'poi_pending'      => $poiPending,
                    'poa_pending'      => $poaPending,
                    'poi_status'       => (string)($user['poi_status'] ?? 'unverified'),
                    'poa_status'       => (string)($user['poa_status'] ?? 'unverified'),
                    'poi_country'      => $user['poi_country'] ?? '',
                    'poi_type'         => $user['poi_type'] ?? '',
                    'poi_front_image'  => $user['poi_front_image'] ?? '',
                    'poi_back_image'   => $user['poi_back_image'] ?? '',
                    'poi_selfie_image' => $user['poi_selfie_image'] ?? '',
                    'poi_submitted_at' => $user['poi_submitted_at'] ?? null,
                    'poa_method'       => $user['poa_method'] ?? '',
                    'poa_address'      => $user['poa_address'] ?? '',
                    'poa_latitude'     => $user['poa_latitude'] ?? '',
                    'poa_longitude'    => $user['poa_longitude'] ?? '',
                    'poa_submitted_at' => $user['poa_submitted_at'] ?? null,
                ],
                'total_count' => count($pendingDeposits) + count($pendingWithdrawals) + ($poiPending ? 1 : 0) + ($poaPending ? 1 : 0),
            ],
            'accounts'        => $accounts,
            'pages'           => $pages,
            'comms'           => [
                'emails' => $emails,
                'chats'  => $chats,
            ],
            'notes'           => $notes,
            'tasks'           => $tasks,
            'timeline'        => $timeline,
        ];
    }

    public static function getPipeline(array $filters = []): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);

        $stages = ['new_lead', 'hot_prospect', 'kyc_pending', 'ftd_ready', 'active_trader', 'vip', 'at_risk', 'dormant', 'churned', 'compliance_hold'];
        $stageCounts = array_fill_keys($stages, 0);
        $stageLtv = array_fill_keys($stages, 0.0);

        $scRes = $conn->query(
            "SELECT p.lifecycle_stage, COUNT(*) AS c, COALESCE(SUM(p.net_deposits), 0) AS ltv
             FROM crm_client_profiles p
             INNER JOIN users u ON u.id = p.user_id
             WHERE u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0
             GROUP BY p.lifecycle_stage"
        );
        if ($scRes) {
            while ($r = $scRes->fetch_assoc()) {
                $st = (string)$r['lifecycle_stage'];
                if (isset($stageCounts[$st])) {
                    $stageCounts[$st] = (int)$r['c'];
                    $stageLtv[$st] = round((float)$r['ltv'], 2);
                }
            }
        }

        $where = ["u.role = 'user'", "COALESCE(u.excluded_from_system, 0) = 0"];
        $types = '';
        $vals = [];

        $stage = strtolower(trim((string)($filters['stage'] ?? '')));
        if ($stage !== '' && in_array($stage, $stages, true)) {
            $where[] = "p.lifecycle_stage = ?";
            $types .= 's';
            $vals[] = $stage;
        }
        $planStatus = strtolower(trim((string)($filters['plan_status'] ?? '')));
        if ($planStatus !== '' && in_array($planStatus, ['none', 'active', 'expiring_soon', 'expired'], true)) {
            $where[] = "p.plan_status = ?";
            $types .= 's';
            $vals[] = $planStatus;
        }
        $visitedCat = strtolower(trim((string)($filters['visited_category'] ?? '')));
        if ($visitedCat === 'deposit') {
            $where[] = "p.deposit_page_visits_7d > 0";
        } elseif ($visitedCat === 'plans') {
            $where[] = "p.plans_page_visits_7d > 0";
        } elseif ($visitedCat === 'kyc') {
            $where[] = "p.kyc_page_visits_7d > 0";
        } elseif (in_array($visitedCat, ['options', 'automation'], true)) {
            $where[] = "p.options_page_visits_7d > 0";
        }
        if (!empty($filters['min_net_deposits']) && (float)$filters['min_net_deposits'] > 0) {
            $where[] = "p.net_deposits >= ?";
            $types .= 'd';
            $vals[] = (float)$filters['min_net_deposits'];
        }
        if (!empty($filters['min_wallet_balance']) && (float)$filters['min_wallet_balance'] > 0) {
            $where[] = "p.wallet_balance >= ?";
            $types .= 'd';
            $vals[] = (float)$filters['min_wallet_balance'];
        }
        if (!empty($filters['min_plan_readiness']) && (int)$filters['min_plan_readiness'] > 0) {
            $where[] = "p.plan_readiness_score >= ?";
            $types .= 'i';
            $vals[] = (int)$filters['min_plan_readiness'];
        }
        if (!empty($filters['has_pending_money'])) {
            $where[] = "(p.pending_deposits_count > 0 OR p.pending_withdrawals_count > 0)";
        }
        if (!empty($filters['has_friction'])) {
            $where[] = "p.friction_events_7d > 0";
        }
        if (!empty($filters['dormant_days']) && (int)$filters['dormant_days'] > 0) {
            $cut = gmdate('Y-m-d H:i:s', time() - ((int)$filters['dormant_days'] * 86400));
            $where[] = "p.ftd_completed = 1 AND (p.last_seen_at IS NULL OR p.last_seen_at < ?)";
            $types .= 's';
            $vals[] = $cut;
        }
        $search = trim((string)($filters['search'] ?? $filters['search_term'] ?? ''));
        if ($search !== '') {
            $where[] = "(u.email LIKE ? OR u.fname LIKE ? OR u.lname LIKE ?)";
            $like = '%' . $search . '%';
            $types .= 'sss';
            array_push($vals, $like, $like, $like);
        }

        $conversionTrack = strtolower(trim((string)($filters['conversion_track'] ?? '')));
        if ($conversionTrack !== '' && in_array($conversionTrack, ['ftd_demo_nudge', 'ftd_demo_struggle', 'ftd_demo_winner', 'ftd_direct_deposit', 'plan_topup', 'plan_upgrade', 'wallet_to_plan', 'retention'], true)) {
            $where[] = "p.conversion_track = ?";
            $types .= 's';
            $vals[] = $conversionTrack;
        }
        $sortMap = [
            'plan_readiness'      => 'COALESCE(p.plan_readiness_score, 0) DESC, COALESCE(p.wallet_balance, 0) DESC',
            'deposit_readiness'   => 'COALESCE(p.deposit_readiness_score, 0) DESC, COALESCE(p.demo_trades_count, 0) DESC',
            'expansion_readiness' => 'COALESCE(p.expansion_readiness_score, 0) DESC, COALESCE(p.active_plan_profit, 0) DESC',
            'net_deposits'        => 'COALESCE(p.net_deposits, 0) DESC',
            'wallet_balance'      => 'COALESCE(p.wallet_balance, 0) DESC',
            'churn_risk'          => 'COALESCE(p.churn_risk_score, 0) DESC',
            'last_seen'           => 'COALESCE(p.last_seen_at, u.date_registered) DESC',
        ];
        $sortKey = strtolower(trim((string)($filters['sort'] ?? 'plan_readiness')));
        $orderBy = $sortMap[$sortKey] ?? $sortMap['plan_readiness'];
        $limit = max(1, min(150, (int)($filters['limit'] ?? 80)));

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $onlineCutoff = OnlineActivityService::getCutoffUtc();
        $sql = "SELECT u.id AS uid, u.fname, u.lname, u.email, u.date_registered,
                       COALESCE((SELECT a.online_status FROM accounts a WHERE a.user_id = u.id AND a.online_status IN ('online','away') AND a.last_heartbeat IS NOT NULL AND a.last_heartbeat > '{$onlineCutoff}' ORDER BY CASE WHEN a.online_status = 'online' THEN 0 ELSE 1 END, a.last_heartbeat DESC LIMIT 1), 'offline') AS online_status,
                       p.*
                FROM users u
                LEFT JOIN crm_client_profiles p ON p.user_id = u.id
                {$whereSql}
                ORDER BY {$orderBy}
                LIMIT {$limit}";
        $stmt = $conn->prepare($sql);
        $clients = [];
        if ($stmt) {
            if ($types !== '') {
                $stmt->bind_param($types, ...$vals);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $formatted = !empty($r['user_id']) ? self::formatProfileRow($r) : [
                    'user_id' => (int)$r['uid'],
                    'lifecycle_stage' => 'new_lead',
                    'wallet_balance' => 0.0,
                    'net_deposits' => 0.0,
                    'plan_status' => 'none',
                    'plan_readiness_score' => 0,
                    'plan_funding_gap' => 0.0,
                    'recommended_plan_slug' => null,
                    'active_plan_slug' => null,
                    'churn_risk_score' => 0,
                    'engagement_score' => 0,
                    'ai_tags' => [],
                    'ai_behavioral_insights' => [],
                ];
                $formatted['user_id'] = (int)$r['uid'];
                $formatted['name'] = trim(((string)($r['fname'] ?? '')) . ' ' . ((string)($r['lname'] ?? ''))) ?: (string)$r['email'];
                $formatted['email'] = (string)$r['email'];
                $formatted['online_status'] = (string)($r['online_status'] ?? 'offline');
                $clients[] = $formatted;
            }
            $stmt->close();
        }

        return [
            'stage_counts' => $stageCounts,
            'stage_ltv'    => $stageLtv,
            'clients'      => $clients,
        ];
    }

    public static function getSalesRetentionKpis(int $days = 30): array
    {
        $conn = Database::ensureConnection();
        CrmTrackingService::ensureTables($conn);
        $days = max(7, min(365, $days));
        $since = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

        $k = [
            'period_days'                => $days,
            'acquisition_strategy'       => self::getAcquisitionStrategy(),
            'options_enabled'            => PlatformService::isOptionsEnabled(true),
            'cfds_enabled'               => PlatformService::isCfdsEnabled(true),
            'total_users'                => 0,
            'new_users_7d'               => 0,
            'unfunded_users'             => 0,
            'demo_active_users'          => 0,
            'ftd_leads_count'            => 0,
            'plan_expansion_count'       => 0,
            'active_plan_topup_count'    => 0,
            'kyc_verified_users'         => 0,
            'kyc_rate'                   => 0.0,
            'ftd_users'                  => 0,
            'ftd_rate'                   => 0.0,
            'paid_plan_users'            => 0,
            'plan_conversion_rate'       => 0.0,
            'expiring_plans_5d'          => 0,
            'expired_plans'              => 0,
            'ready_for_plan_count'       => 0,
            'ready_for_plan_wallet'      => 0.0,
            'period_deposits'            => 0.0,
            'period_withdrawals'         => 0.0,
            'period_net_deposits'        => 0.0,
            'pending_deposits_count'     => 0,
            'pending_deposits_amount'    => 0.0,
            'pending_withdrawals_count'  => 0,
            'pending_withdrawals_amount' => 0.0,
            'pending_kyc_count'          => 0,
            'dormant_traders_14d'        => 0,
            'at_risk_vips'               => 0,
            'options_active_traders'     => 0,
            'running_automations'        => 0,
            'open_cfds_positions'        => 0,
            'plan_tier_breakdown'        => [],
            'top_friction_pages'         => [],
            'automation_roi'             => ['triggers' => 0, 'sent' => 0, 'conversions' => 0],
        ];

        $cut7d = gmdate('Y-m-d H:i:s', time() - (7 * 86400));
        $uRes = $conn->query(
            "SELECT COUNT(*) AS tot,
                    SUM(CASE WHEN date_registered >= '{$cut7d}' THEN 1 ELSE 0 END) AS new7,
                    SUM(CASE WHEN poi_status = 'verified' THEN 1 ELSE 0 END) AS kyc_v,
                    SUM(CASE WHEN (poi_submitted_at IS NOT NULL AND poi_status = 'unverified') OR (poa_submitted_at IS NOT NULL AND poa_status = 'unverified') THEN 1 ELSE 0 END) AS pkyc
             FROM users
             WHERE role = 'user' AND COALESCE(excluded_from_system, 0) = 0"
        );
        if ($uRes && ($ur = $uRes->fetch_assoc())) {
            $k['total_users'] = (int)$ur['tot'];
            $k['new_users_7d'] = (int)$ur['new7'];
            $k['kyc_verified_users'] = (int)$ur['kyc_v'];
            $k['pending_kyc_count'] = (int)$ur['pkyc'];
        }

        $pRes = $conn->query(
            "SELECT
                SUM(CASE WHEN p.ftd_completed = 1 THEN 1 ELSE 0 END) AS ftd_c,
                SUM(CASE WHEN p.ftd_completed = 0 AND p.wallet_balance <= 0 THEN 1 ELSE 0 END) AS unf_c,
                SUM(CASE WHEN p.ftd_completed = 0 AND p.demo_trades_count > 0 THEN 1 ELSE 0 END) AS demo_u,
                SUM(CASE WHEN p.ftd_completed = 0 AND p.wallet_balance <= 0 AND (p.deposit_readiness_score >= 25 OR p.demo_trades_count > 0 OR p.deposit_page_visits_7d > 0 OR u.basic_kyc_completed = 1) THEN 1 ELSE 0 END) AS ftd_leads,
                SUM(CASE WHEN p.plan_status IN ('active','expiring_soon') THEN 1 ELSE 0 END) AS plan_c,
                SUM(CASE WHEN p.plan_status = 'expiring_soon' THEN 1 ELSE 0 END) AS exp_soon,
                SUM(CASE WHEN p.plan_status = 'expired' THEN 1 ELSE 0 END) AS exp_done,
                SUM(CASE WHEN p.plan_status IN ('expiring_soon','expired') OR (p.plan_status = 'active' AND p.expansion_readiness_score >= 35) THEN 1 ELSE 0 END) AS exp_opp,
                SUM(CASE WHEN p.plan_status = 'active' AND p.active_plan_slug IN ('basic','premium') AND p.expansion_readiness_score >= 35 THEN 1 ELSE 0 END) AS topup_opp,
                SUM(CASE WHEN p.plan_status IN ('none','expired') AND p.wallet_balance > 0 AND p.plan_readiness_score >= 45 THEN 1 ELSE 0 END) AS ready_c,
                COALESCE(SUM(CASE WHEN p.plan_status IN ('none','expired') AND p.wallet_balance > 0 AND p.plan_readiness_score >= 45 THEN p.wallet_balance ELSE 0 END), 0) AS ready_w,
                SUM(CASE WHEN p.lifecycle_stage = 'dormant' THEN 1 ELSE 0 END) AS dorm_c,
                SUM(CASE WHEN p.lifecycle_stage = 'at_risk' AND p.net_deposits >= 1000 THEN 1 ELSE 0 END) AS risk_vip
             FROM crm_client_profiles p
             INNER JOIN users u ON u.id = p.user_id
             WHERE u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0"
        );
        if ($pRes && ($pr = $pRes->fetch_assoc())) {
            $k['ftd_users'] = (int)$pr['ftd_c'];
            $k['unfunded_users'] = (int)$pr['unf_c'];
            $k['demo_active_users'] = (int)$pr['demo_u'];
            $k['ftd_leads_count'] = (int)$pr['ftd_leads'];
            $k['paid_plan_users'] = (int)$pr['plan_c'];
            $k['expiring_plans_5d'] = (int)$pr['exp_soon'];
            $k['expired_plans'] = (int)$pr['exp_done'];
            $k['plan_expansion_count'] = (int)$pr['exp_opp'];
            $k['active_plan_topup_count'] = (int)$pr['topup_opp'];
            $k['ready_for_plan_count'] = (int)$pr['ready_c'];
            $k['ready_for_plan_wallet'] = round((float)$pr['ready_w'], 2);
            $k['dormant_traders_14d'] = (int)$pr['dorm_c'];
            $k['at_risk_vips'] = (int)$pr['risk_vip'];
        }

        if ($k['total_users'] > 0) {
            $k['kyc_rate'] = round(($k['kyc_verified_users'] / $k['total_users']) * 100, 1);
            $k['ftd_rate'] = round(($k['ftd_users'] / $k['total_users']) * 100, 1);
            $k['plan_conversion_rate'] = round(($k['paid_plan_users'] / $k['total_users']) * 100, 1);
        }

        try {
            $payRes = $conn->query(
                "SELECT
                    COALESCE(SUM(CASE WHEN py.type = 'credit' AND py.status IN ('completed','approved','success') AND py.date >= '{$since}' THEN py.amount ELSE 0 END), 0) AS dep,
                    COALESCE(SUM(CASE WHEN py.type = 'debit' AND py.status IN ('completed','approved','success') AND py.date >= '{$since}' THEN py.amount ELSE 0 END), 0) AS wd,
                    SUM(CASE WHEN py.type = 'credit' AND py.status = 'pending' AND py.method IN ('crypto','bank','upi','paymento','card','paypal') THEN 1 ELSE 0 END) AS pdep_c,
                    COALESCE(SUM(CASE WHEN py.type = 'credit' AND py.status = 'pending' AND py.method IN ('crypto','bank','upi','paymento','card','paypal') THEN py.amount ELSE 0 END), 0) AS pdep_a
                 FROM payments py
                 INNER JOIN users u ON u.id = py.user_id
                 WHERE u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0
                   AND py.method NOT IN ('bot_trade','order','transfer')"
            );
            if ($payRes && ($r = $payRes->fetch_assoc())) {
                $k['period_deposits'] = round((float)$r['dep'], 2);
                $k['period_withdrawals'] = round((float)$r['wd'], 2);
                $k['period_net_deposits'] = round($k['period_deposits'] - $k['period_withdrawals'], 2);
                $k['pending_deposits_count'] = (int)$r['pdep_c'];
                $k['pending_deposits_amount'] = round((float)$r['pdep_a'], 2);
            }
            $wdRes = $conn->query(
                "SELECT COUNT(*) AS c, COALESCE(SUM(w.amount), 0) AS a
                 FROM pending_withdrawals w
                 INNER JOIN users u ON u.id = w.user_id
                 WHERE u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0"
            );
            if ($wdRes && ($w = $wdRes->fetch_assoc())) {
                $k['pending_withdrawals_count'] = (int)$w['c'];
                $k['pending_withdrawals_amount'] = round((float)$w['a'], 2);
            }
        } catch (\Throwable $e) {}

        // Plan tier breakdown
        try {
            $ptRes = $conn->query(
                "SELECT up.plan_slug, COUNT(*) AS c, COALESCE(SUM(up.funded_amount), 0) AS vol
                 FROM user_plans up
                 INNER JOIN users u ON u.id = up.user_id
                 WHERE up.status = 'active' AND u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0
                 GROUP BY up.plan_slug ORDER BY vol DESC"
            );
            if ($ptRes) {
                while ($r = $ptRes->fetch_assoc()) {
                    $k['plan_tier_breakdown'][] = [
                        'plan_slug' => (string)$r['plan_slug'],
                        'users'     => (int)$r['c'],
                        'volume'    => round((float)$r['vol'], 2),
                    ];
                }
            }
        } catch (\Throwable $e) {}

        // Options & CFDs pulse
        if (PlatformService::isOptionsEnabled(true)) {
            try {
                $oRes = $conn->query(
                    "SELECT COUNT(DISTINCT oc.user_id) AS u
                     FROM options_contracts oc
                     INNER JOIN users u ON u.id = oc.user_id
                     WHERE oc.created_at >= '{$since}' AND u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0"
                );
                if ($oRes && ($r = $oRes->fetch_assoc())) $k['options_active_traders'] = (int)$r['u'];
            } catch (\Throwable $e) {}
            try {
                $aRes = $conn->query(
                    "SELECT COUNT(*) AS c
                     FROM options_automation_sessions oa
                     INNER JOIN users u ON u.id = oa.user_id
                     WHERE oa.status = 'running' AND u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0"
                );
                if ($aRes && ($r = $aRes->fetch_assoc())) $k['running_automations'] = (int)$r['c'];
            } catch (\Throwable $e) {}
        }
        if (PlatformService::isCfdsEnabled(true)) {
            try {
                $cfRes = $conn->query(
                    "SELECT COUNT(*) AS c
                     FROM cfds_positions cp
                     INNER JOIN users u ON u.id = cp.user_id
                     WHERE cp.status = 'open' AND u.role = 'user' AND COALESCE(u.excluded_from_system, 0) = 0"
                );
                if ($cfRes && ($r = $cfRes->fetch_assoc())) $k['open_cfds_positions'] = (int)$r['c'];
            } catch (\Throwable $e) {}
        }

        // Top drop-off / friction pages
        try {
            $fRes = $conn->query(
                "SELECT pv.page_slug, MAX(pv.page_title) AS page_title, MAX(pv.page_category) AS page_category,
                        COUNT(*) AS total_events,
                        SUM(CASE WHEN pv.event_type = 'friction' THEN 1 ELSE 0 END) AS friction_hits,
                        COUNT(DISTINCT COALESCE(CAST(pv.user_id AS CHAR), pv.guest_token)) AS unique_visitors
                 FROM crm_page_visits pv
                 LEFT JOIN users u ON u.id = pv.user_id
                 WHERE pv.visited_at >= '{$since}'
                   AND (pv.user_id IS NULL OR COALESCE(u.excluded_from_system, 0) = 0)
                 GROUP BY pv.page_slug
                 HAVING friction_hits > 0 OR page_category IN ('deposit','kyc','plans')
                 ORDER BY friction_hits DESC, total_events DESC
                 LIMIT 8"
            );
            if ($fRes) {
                while ($r = $fRes->fetch_assoc()) {
                    $k['top_friction_pages'][] = [
                        'page_slug'       => (string)$r['page_slug'],
                        'page_title'      => (string)$r['page_title'],
                        'page_category'   => (string)$r['page_category'],
                        'total_events'    => (int)$r['total_events'],
                        'friction_hits'   => (int)$r['friction_hits'],
                        'unique_visitors' => (int)$r['unique_visitors'],
                    ];
                }
            }
        } catch (\Throwable $e) {}

        // Automation ROI
        try {
            $roiRes = $conn->query("SELECT COALESCE(SUM(triggers_count),0) AS t, COALESCE(SUM(conversions_count),0) AS c FROM crm_automation_rules");
            if ($roiRes && ($r = $roiRes->fetch_assoc())) {
                $k['automation_roi']['triggers'] = (int)$r['t'];
                $k['automation_roi']['conversions'] = (int)$r['c'];
            }
            $sentRes = $conn->query("SELECT COUNT(*) AS c FROM crm_automation_logs WHERE status = 'sent'");
            if ($sentRes && ($r = $sentRes->fetch_assoc())) {
                $k['automation_roi']['sent'] = (int)$r['c'];
            }
        } catch (\Throwable $e) {}

        return $k;
    }

    public static function updateProfileMeta(int $userId, array $input): array
    {
        $conn = Database::ensureConnection();
        self::ensureProfileRow($userId);

        $sets = [];
        $types = '';
        $vals = [];

        if (isset($input['lifecycle_stage'])) {
            $valid = ['new_lead', 'hot_prospect', 'kyc_pending', 'ftd_ready', 'active_trader', 'vip', 'at_risk', 'dormant', 'churned', 'compliance_hold'];
            $st = strtolower(trim((string)$input['lifecycle_stage']));
            if (in_array($st, $valid, true)) {
                $sets[] = 'lifecycle_stage = ?';
                $types .= 's';
                $vals[] = $st;
                $sets[] = 'stage_locked_by_admin = 1';
            }
        }
        if (array_key_exists('stage_locked_by_admin', $input)) {
            $sets[] = 'stage_locked_by_admin = ?';
            $types .= 'i';
            $vals[] = !empty($input['stage_locked_by_admin']) ? 1 : 0;
        }
        if (array_key_exists('assigned_admin_id', $input)) {
            $aid = (int)$input['assigned_admin_id'] > 0 ? (int)$input['assigned_admin_id'] : null;
            $sets[] = 'assigned_admin_id = ?';
            $types .= 'i';
            $vals[] = $aid;
        }
        if (array_key_exists('desk_name', $input)) {
            $desk = mb_substr(trim((string)$input['desk_name']), 0, 60) ?: null;
            $sets[] = 'desk_name = ?';
            $types .= 's';
            $vals[] = $desk;
        }

        if (!empty($sets)) {
            $sets[] = 'updated_at = UTC_TIMESTAMP()';
            $sql = 'UPDATE crm_client_profiles SET ' . implode(', ', $sets) . ' WHERE user_id = ?';
            $types .= 'i';
            $vals[] = $userId;
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                $stmt->bind_param($types, ...$vals);
                $stmt->execute();
                $stmt->close();
            }
        }

        return self::getProfileRow($userId) ?? [];
    }

    public static function addAdminNote(int $userId, string $note, int $adminId, string $adminEmail = ''): array
    {
        $conn = Database::ensureConnection();
        $note = trim($note);
        if ($note === '') {
            throw new Exception('Note cannot be empty.');
        }
        $stmt = $conn->prepare("INSERT INTO crm_user_notes (user_id, admin_id, admin_email, note, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())");
        if (!$stmt) {
            throw new Exception('Failed to save note.');
        }
        $aid = $adminId > 0 ? $adminId : null;
        $stmt->bind_param('iiss', $userId, $aid, $adminEmail, $note);
        $stmt->execute();
        $id = (int)$conn->insert_id;
        $stmt->close();

        self::markDirty($userId);

        return [
            'id'          => $id,
            'user_id'     => $userId,
            'admin_email' => $adminEmail,
            'note'        => $note,
            'created_at'  => gmdate('Y-m-d H:i:s'),
        ];
    }
}
