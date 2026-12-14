<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/WalletService.php';
require_once __DIR__ . '/../services/TradeAccountService.php';
require_once __DIR__ . '/../services/TransactionService.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/PlanService.php';
require_once __DIR__ . '/../services/OptionsStatementService.php';
require_once __DIR__ . '/../services/OptionsAutomationService.php';
require_once __DIR__ . '/../services/KycService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';

class TransferService
{
    private const ALLOWED_TARGETS = ['wallet', 'cfds', 'options', 'basic', 'premium', 'vip'];
    private const PLAN_SLUGS = ['basic', 'premium', 'vip'];

    public static function executeTransfer(int $user_id, array $input)
    {
        $from   = strtolower(trim((string)($input['from'] ?? '')));
        $to     = strtolower(trim((string)($input['to'] ?? '')));
        $amount = isset($input['amount']) ? round(floatval($input['amount']), 2) : 0.0;

        if (!in_array($from, self::ALLOWED_TARGETS, true) || !in_array($to, self::ALLOWED_TARGETS, true)) {
            Response::error('Invalid transfer account selection.', 422);
        }
        if ($from === $to) {
            Response::error('Source and destination accounts cannot be the same.', 422);
        }
        if ($amount <= 0) {
            Response::error('Invalid transfer amount.', 422);
        }
        if ($from !== 'wallet' && $to !== 'wallet') {
            Response::error('Direct transfers must route through your Central Wallet.', 400);
        }

        $targetService = ($from === 'wallet') ? $to : $from;
        $ref = uniqid("tx_trf_");
        $conn = Database::getConnection();

        if ($targetService === 'cfds') {
            self::transferWithTradeService($conn, $user_id, $from, $to, 'cfds', $amount, $ref);
            return;
        }

        if ($targetService === 'options') {
            self::transferWithTradeService($conn, $user_id, $from, $to, 'options', $amount, $ref);
            return;
        }

        if (in_array($targetService, self::PLAN_SLUGS, true)) {
            self::transferWithPlan($conn, $user_id, $from, $to, $targetService, $amount, $ref);
            return;
        }

        Response::error('Unsupported transfer target.', 422);
    }

    private static function transferWithTradeService(
        mysqli $conn,
        int $user_id,
        string $from,
        string $to,
        string $service,
        float $amount,
        string $ref
    ): void {
        $serviceLabel = $service === 'cfds' ? 'CFDs | Standard' : 'Options';

        $account = self::findRealServiceAccount($conn, $user_id, $service);
        if (!$account && $to === $service) {
            if ($service === 'options') {
                // Real Options creation is gated by KYC when trade KYC is configured
                $kycStatus = KycService::checkUserKycPermission('trade', $user_id);
                if (!$kycStatus['has_access']) {
                    Response::error($kycStatus['error_message'] ?? 'KYC verification required to activate real options trading.', 403);
                }
            }
            $account = TradeAccountService::createAccount($user_id, 'real', '0', $service);
        }
        if (!$account) {
            Response::error("Real {$serviceLabel} trading account not found.", 404);
        }
        if (($account['status'] ?? 'active') === 'suspended') {
            Response::error("{$serviceLabel} trading account is suspended.", 403);
        }

        $accountHash = (string)$account['id_hash'];

        $conn->begin_transaction();
        try {
            $uStmt = $conn->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
            $uStmt->bind_param("i", $user_id);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();

            $aStmt = $conn->prepare("SELECT id, id_hash, balance FROM accounts WHERE id_hash = ? AND user_id = ? LIMIT 1 FOR UPDATE");
            $aStmt->bind_param("si", $accountHash, $user_id);
            $aStmt->execute();
            $aRow = $aStmt->get_result()->fetch_assoc();
            $aStmt->close();

            if (!$uRow || !$aRow) {
                throw new \RuntimeException('Account record not found.', 404);
            }

            $walletBal  = (float)$uRow['wallet_balance'];
            $serviceBal = (float)$aRow['balance'];

            if (class_exists('HookManager')) {
                $gate = HookManager::applyFilters('transfer.before_execute', [
                    'allowed'         => true,
                    'message'         => '',
                    'code'            => 400,
                    'user_id'         => $user_id,
                    'from'            => $from,
                    'to'              => $to,
                    'service'         => $service,
                    'account_hash'    => $accountHash,
                    'amount'          => $amount,
                    'wallet_balance'  => $walletBal,
                    'service_balance' => $serviceBal,
                ]);
                if (is_array($gate) && array_key_exists('allowed', $gate) && !$gate['allowed']) {
                    $errMsg = trim((string)($gate['message'] ?? '')) ?: 'Transfer blocked by platform rule.';
                    $errCode = (int)($gate['code'] ?? 400);
                    if ($errCode < 400 || $errCode >= 500) {
                        $errCode = 400;
                    }
                    throw new \RuntimeException($errMsg, $errCode);
                }
            }

            if ($from === 'wallet') {
                if ($walletBal < $amount) {
                    throw new \RuntimeException('Insufficient wallet balance.', 402);
                }
                $newWalletBal  = round($walletBal - $amount, 2);
                $newServiceBal = round($serviceBal + $amount, 2);

                $updW = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?");
                $updW->bind_param("di", $amount, $user_id);
                $updW->execute();
                $updW->close();

                $updA = $conn->prepare("UPDATE accounts SET balance = balance + ?, first_deposit = 'yes' WHERE id = ?");
                $updA->bind_param("di", $amount, $aRow['id']);
                $updA->execute();
                $updA->close();

                PaymentService::recordTransfer($user_id, $service, 'out', $amount, $ref, "Transfer to {$serviceLabel}", $conn);

                if ($service === 'cfds') {
                    TransactionService::createTransaction($user_id, $accountHash, 'cfds', 'deposit', $ref, '+' . number_format($amount, 2, '.', ''), $newServiceBal);
                } else {
                    OptionsStatementService::createEntry($user_id, $accountHash, $ref, 'Deposit', $amount, $newServiceBal, null, null, $conn);
                }
            } else {
                if ($serviceBal < $amount) {
                    throw new \RuntimeException("Insufficient {$serviceLabel} account balance.", 402);
                }
                $newServiceBal = round($serviceBal - $amount, 2);
                $newWalletBal  = round($walletBal + $amount, 2);

                $updA = $conn->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
                $updA->bind_param("di", $amount, $aRow['id']);
                $updA->execute();
                $updA->close();

                $updW = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?");
                $updW->bind_param("di", $amount, $user_id);
                $updW->execute();
                $updW->close();

                PaymentService::recordTransfer($user_id, $service, 'in', $amount, $ref, "Transfer from {$serviceLabel}", $conn);

                if ($service === 'cfds') {
                    TransactionService::createTransaction($user_id, $accountHash, 'cfds', 'withdraw', $ref, '-' . number_format($amount, 2, '.', ''), $newServiceBal);
                } else {
                    OptionsStatementService::createEntry($user_id, $accountHash, $ref, 'Withdrawal', -$amount, $newServiceBal, null, null, $conn);
                }
            }

            $conn->commit();

            if ($from === 'wallet') {
                $ctaText = ($service === 'cfds') ? 'View CFDs' : 'View Options';
                $ctaLink = ($service === 'cfds') ? 'cfds' : 'options';
                NotificationService::sendTransferNotification($user_id, 'Central Wallet', $serviceLabel, $amount, $ref, $ctaText, $ctaLink);
            } else {
                NotificationService::sendTransferNotification($user_id, $serviceLabel, 'Central Wallet', $amount, $ref, 'View Portfolio', 'portfolio');
            }

            if ($service === 'cfds') {
                WebSocketNotificationQueue::queueCfdsBalanceUpdate(
                    $user_id,
                    $accountHash,
                    (string)($account['type'] ?? 'real'),
                    $newServiceBal
                );
            } elseif ($service === 'options') {
                $stmtType = ($from === 'wallet') ? 'Deposit' : 'Withdrawal';
                $stmtAmt = ($from === 'wallet') ? $amount : -$amount;
                WebSocketNotificationQueue::queueOptionsBalanceUpdate(
                    $user_id,
                    $accountHash,
                    (string)($account['type'] ?? 'real'),
                    $newServiceBal
                );
                WebSocketNotificationQueue::queueOptionsStatementEntry($user_id, $accountHash, [
                    'id'         => 'stmt-' . $ref,
                    'refId'      => $ref,
                    'account'    => $accountHash,
                    'type'       => $stmtType,
                    'name'       => '',
                    'marketType' => '',
                    'amount'     => round($stmtAmt, 2),
                    'balance'    => $newServiceBal,
                    'date'       => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }

            $updatedAccount = TradeAccountService::getAccountById($user_id, $accountHash);
            $allAccounts    = TradeAccountService::getUserAccounts($user_id);
            $planPayload    = PlanService::getUserPlansPayload($user_id);

            $transferPayload = [
                'message'        => 'Transfer completed successfully',
                'ref'            => $ref,
                'from'           => $from,
                'to'             => $to,
                'amount'         => $amount,
                'wallet_balance' => $newWalletBal,
                'trade_account'  => $updatedAccount,
                'accounts'       => $allAccounts,
                'active_plan'    => $planPayload['active_plan'],
                'expired_plan'   => $planPayload['expired_plan'],
                'cfd_limits'     => $planPayload['cfd_limits'],
            ];
            if (class_exists('HookManager')) {
                HookManager::doAction('transfer.executed', array_merge(['user_id' => $user_id], $transferPayload));
            }

            Response::success($transferPayload);
        } catch (\Throwable $e) {
            $conn->rollback();
            $code = (int)$e->getCode();
            if ($code >= 400 && $code < 500) {
                Response::error($e->getMessage(), $code);
            }
            error_log("TransferService::transferWithTradeService - " . $e->getMessage());
            Response::error('Transfer failed. Please try again.', 500);
        }
    }

    private static function transferWithPlan(
        mysqli $conn,
        int $user_id,
        string $from,
        string $to,
        string $planSlug,
        float $amount,
        string $ref
    ): void {
        PlanService::expireStalePlans($user_id);

        $planDef = PlanService::getPlanBySlug($planSlug);
        if (!$planDef) {
            Response::error('Selected plan was not found.', 404);
        }
        if ($from === 'wallet' && !$planDef['is_active']) {
            Response::error("{$planDef['name']} plan is currently disabled by administrator.", 403);
        }
        if ($from === 'wallet') {
            $kycStatus = KycService::checkUserKycPermission('trade', $user_id);
            if (!$kycStatus['has_access']) {
                Response::error($kycStatus['error_message'] ?? 'KYC_BASIC_REQUIRED', 403);
            }
        }

        $conn->begin_transaction();
        try {
            $uStmt = $conn->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
            $uStmt->bind_param("i", $user_id);
            $uStmt->execute();
            $uRow = $uStmt->get_result()->fetch_assoc();
            $uStmt->close();

            if (!$uRow) {
                throw new \RuntimeException('User not found.', 404);
            }
            $walletBal = (float)$uRow['wallet_balance'];

            $activeStmt = $conn->prepare("SELECT * FROM user_plans WHERE user_id = ? AND status = 'active' LIMIT 1 FOR UPDATE");
            $activeStmt->bind_param("i", $user_id);
            $activeStmt->execute();
            $activeRow = $activeStmt->get_result()->fetch_assoc();
            $activeStmt->close();

            $planTransferEvent = null;
            $newPlanBalance    = 0.0;
            $days              = 0;
            $expiresAt         = '';
            $planName          = (strtolower($planSlug) === 'vip') ? 'VIP' : ((string)($planDef['name'] ?? '') ?: ucfirst($planSlug));

            if ($from === 'wallet') {
                // Purchasing or topping up a plan
                if ($activeRow && strtolower((string)$activeRow['plan_slug']) !== $planSlug) {
                    $activeName = ucfirst((string)$activeRow['plan_slug']);
                    if (strtolower((string)$activeRow['plan_slug']) === 'vip') {
                        $activeName = 'VIP';
                    }
                    throw new \RuntimeException("You already have an active plan. You can top up your {$activeName} plan.", 400);
                }

                if ($walletBal < $amount) {
                    throw new \RuntimeException('Insufficient wallet balance.', 402);
                }

                $newWalletBal = round($walletBal - $amount, 2);

                if ($activeRow) {
                    // Top up existing active plan
                    $updW = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?");
                    $updW->bind_param("di", $amount, $user_id);
                    $updW->execute();
                    $updW->close();

                    $newPlanBalance = round((float)$activeRow['balance'] + $amount, 2);
                    $updP = $conn->prepare("UPDATE user_plans SET funded_amount = funded_amount + ?, balance = balance + ? WHERE id = ?");
                    $updP->bind_param("ddi", $amount, $amount, $activeRow['id']);
                    $updP->execute();
                    $updP->close();

                    OptionsStatementService::createEntry(
                        $user_id,
                        (string)$activeRow['id_hash'],
                        $ref,
                        'Deposit',
                        $amount,
                        $newPlanBalance,
                        "{$planDef['name']} Plan Top-Up",
                        null,
                        $conn
                    );

                    PaymentService::recordTransfer($user_id, $planSlug, 'out', $amount, $ref, "Top up {$planDef['name']} Plan", $conn);
                    $toppedUpPlanId = (int)$activeRow['id'];
                    $planTransferEvent = 'topup';
                } else {
                    // Purchasing a new plan - block if user still has unwithdrawn balance in an expired plan
                    $expPendingStmt = $conn->prepare(
                        "SELECT id, plan_slug, balance FROM user_plans WHERE user_id = ? AND status = 'expired' AND balance > 0 ORDER BY expires_at DESC, id DESC LIMIT 1 FOR UPDATE"
                    );
                    $expPendingStmt->bind_param("i", $user_id);
                    $expPendingStmt->execute();
                    $expPending = $expPendingStmt->get_result()->fetch_assoc();
                    $expPendingStmt->close();

                    if ($expPending) {
                        $expName = strtolower((string)$expPending['plan_slug']) === 'vip'
                            ? 'VIP'
                            : ucfirst((string)$expPending['plan_slug']);
                        throw new \RuntimeException(
                            "Please withdraw your remaining balance ($" . number_format((float)$expPending['balance'], 2) . " USD) from your expired {$expName} plan before purchasing a new plan.",
                            400
                        );
                    }

                    $minAmount = (float)$planDef['min_amount'];
                    if ($amount < $minAmount) {
                        throw new \RuntimeException(
                            "Minimum amount needed for {$planDef['name']} plan is $" . number_format($minAmount, 2) . " USD.",
                            422
                        );
                    }

                    $updW = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?");
                    $updW->bind_param("di", $amount, $user_id);
                    $updW->execute();
                    $updW->close();

                    $planHash = 'PLN' . mt_rand(100000000, 999999999);
                    $now = gmdate('Y-m-d H:i:s');
                    $days = max(1, (int)$planDef['duration_days']);
                    $expiresAt = gmdate('Y-m-d H:i:s', strtotime("+{$days} days"));
                    $zeroProfit = 0.00;
                    $planStatus = 'active';

                    $insStmt = $conn->prepare(
                        "INSERT INTO user_plans (
                            user_id, id_hash, plan_id, plan_slug, funded_amount, balance, profit,
                            daily_profit_min, daily_profit_max, max_leverage, min_spread, status, purchased_at, expires_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $insStmt->bind_param(
                        "isisdddddidsss",
                        $user_id,
                        $planHash,
                        $planDef['id'],
                        $planSlug,
                        $amount,
                        $amount,
                        $zeroProfit,
                        $planDef['daily_profit_min'],
                        $planDef['daily_profit_max'],
                        $planDef['max_leverage'],
                        $planDef['min_spread'],
                        $planStatus,
                        $now,
                        $expiresAt
                    );
                    if (!$insStmt->execute()) {
                        $insStmt->close();
                        throw new \RuntimeException('Failed to create plan account.', 500);
                    }
                    $insStmt->close();

                    OptionsStatementService::createEntry(
                        $user_id,
                        $planHash,
                        $ref,
                        'Deposit',
                        $amount,
                        $amount,
                        "{$planDef['name']} Plan Activation",
                        null,
                        $conn
                    );

                    PaymentService::recordTransfer($user_id, $planSlug, 'out', $amount, $ref, "{$planDef['name']} Plan Purchase", $conn);
                    $planTransferEvent = 'activated';
                }
            } else {
                // Transferring out from Plan -> Wallet (locked while active)
                if ($activeRow && strtolower((string)$activeRow['plan_slug']) === $planSlug) {
                    throw new \RuntimeException(
                        "Your {$planDef['name']} plan is active. Funds are locked until the plan duration expires.",
                        400
                    );
                }

                $expStmt = $conn->prepare(
                    "SELECT * FROM user_plans WHERE user_id = ? AND plan_slug = ? AND status = 'expired' AND balance > 0 ORDER BY expires_at DESC, id DESC LIMIT 1 FOR UPDATE"
                );
                $expStmt->bind_param("is", $user_id, $planSlug);
                $expStmt->execute();
                $expRow = $expStmt->get_result()->fetch_assoc();
                $expStmt->close();

                if (!$expRow) {
                    throw new \RuntimeException("No expired {$planDef['name']} plan balance available to transfer out.", 404);
                }

                $planBal = round((float)$expRow['balance'], 2);
                if (abs($amount - $planBal) > 0.005) {
                    throw new \RuntimeException(
                        "You must transfer the entire balance ($" . number_format($planBal, 2) . " USD) from your expired {$planDef['name']} plan.",
                        422
                    );
                }

                $amount       = $planBal;
                $newPlanBal   = 0.00;
                $newWalletBal = round($walletBal + $amount, 2);
                $now          = gmdate('Y-m-d H:i:s');

                $updP = $conn->prepare("UPDATE user_plans SET balance = ?, status = 'closed', closed_at = ? WHERE id = ?");
                $updP->bind_param("dsi", $newPlanBal, $now, $expRow['id']);
                $updP->execute();
                $updP->close();

                $updW = $conn->prepare("UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?");
                $updW->bind_param("di", $amount, $user_id);
                $updW->execute();
                $updW->close();

                OptionsStatementService::createEntry(
                    $user_id,
                    (string)$expRow['id_hash'],
                    $ref,
                    'Withdrawal',
                    -$amount,
                    $newPlanBal,
                    "{$planDef['name']} Plan Withdrawal",
                    null,
                    $conn
                );

                // Reset current_options_account away from disposed plan account if currently selected
                $uCurStmt = $conn->prepare("SELECT current_options_account FROM users WHERE id = ? LIMIT 1");
                if ($uCurStmt) {
                    $uCurStmt->bind_param("i", $user_id);
                    $uCurStmt->execute();
                    $uCurRow = $uCurStmt->get_result()->fetch_assoc();
                    $uCurStmt->close();
                    if ($uCurRow && (string)($uCurRow['current_options_account'] ?? '') === (string)$expRow['id_hash']) {
                        $fbStmt = $conn->prepare("SELECT id_hash FROM accounts WHERE user_id = ? AND service = 'options' ORDER BY FIELD(type, 'real', 'demo'), date DESC LIMIT 1");
                        if ($fbStmt) {
                            $fbStmt->bind_param("i", $user_id);
                            $fbStmt->execute();
                            $fbRow = $fbStmt->get_result()->fetch_assoc();
                            $fbStmt->close();
                            if ($fbRow && !empty($fbRow['id_hash'])) {
                                $rstStmt = $conn->prepare("UPDATE users SET current_options_account = ? WHERE id = ?");
                                if ($rstStmt) {
                                    $fbHash = (string)$fbRow['id_hash'];
                                    $rstStmt->bind_param("si", $fbHash, $user_id);
                                    $rstStmt->execute();
                                    $rstStmt->close();
                                }
                            }
                        }
                    }
                }

                PaymentService::recordTransfer($user_id, $planSlug, 'in', $amount, $ref, "Transfer from {$planDef['name']} Plan", $conn);
                $planTransferEvent = 'withdrawn';
            }

            $conn->commit();

            if ($planTransferEvent === 'activated') {
                NotificationService::sendPlanActivatedNotification($user_id, $planName, $planSlug, $amount, $days, $expiresAt);
                if (class_exists('HookManager')) {
                    HookManager::doAction('plan.activated', [
                        'user_id'       => $user_id,
                        'plan_slug'     => $planSlug,
                        'plan_name'     => $planName,
                        'amount'        => $amount,
                        'duration_days' => $days,
                        'expires_at'    => $expiresAt,
                        'ref'           => $ref,
                    ]);
                }
            } elseif ($planTransferEvent === 'topup') {
                NotificationService::sendPlanTopUpNotification($user_id, $planName, $planSlug, $amount, $newPlanBalance, $ref);
                if (class_exists('HookManager')) {
                    HookManager::doAction('plan.topped_up', [
                        'user_id'      => $user_id,
                        'plan_slug'    => $planSlug,
                        'plan_name'    => $planName,
                        'amount'       => $amount,
                        'new_balance'  => $newPlanBalance,
                        'user_plan_id' => (int)($toppedUpPlanId ?? 0),
                        'ref'          => $ref,
                    ]);
                }
            } elseif ($planTransferEvent === 'withdrawn') {
                NotificationService::sendPlanWithdrawnNotification($user_id, $planName, $amount, $ref);
                if (class_exists('HookManager')) {
                    HookManager::doAction('plan.withdrawn', [
                        'user_id'   => $user_id,
                        'plan_slug' => $planSlug,
                        'plan_name' => $planName,
                        'amount'    => $amount,
                        'ref'       => $ref,
                    ]);
                }
            }

            if (!empty($toppedUpPlanId)) {
                OptionsAutomationService::recalculateForTopUp($user_id, (int)$toppedUpPlanId);
            }

            $allAccounts = TradeAccountService::getUserAccounts($user_id);
            $planPayload = PlanService::getUserPlansPayload($user_id);

            $planTransferPayload = [
                'message'        => 'Transfer completed successfully',
                'ref'            => $ref,
                'from'           => $from,
                'to'             => $to,
                'amount'         => $amount,
                'wallet_balance' => $newWalletBal,
                'accounts'       => $allAccounts,
                'active_plan'    => $planPayload['active_plan'],
                'expired_plan'   => $planPayload['expired_plan'],
                'cfd_limits'     => $planPayload['cfd_limits'],
            ];
            if (class_exists('HookManager')) {
                HookManager::doAction('transfer.executed', array_merge(['user_id' => $user_id], $planTransferPayload));
            }

            Response::success($planTransferPayload);
        } catch (\Throwable $e) {
            $conn->rollback();
            $code = (int)$e->getCode();
            if ($code >= 400 && $code < 500) {
                Response::error($e->getMessage(), $code);
            }
            error_log("TransferService::transferWithPlan - " . $e->getMessage());
            Response::error('Plan transfer failed. Please try again.', 500);
        }
    }

    private static function findRealServiceAccount(mysqli $conn, int $user_id, string $service): ?array
    {
        $stmt = $conn->prepare("SELECT * FROM accounts WHERE user_id = ? AND type = 'real' AND service = ? ORDER BY date DESC LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("is", $user_id, $service);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ?: null;
    }
}
