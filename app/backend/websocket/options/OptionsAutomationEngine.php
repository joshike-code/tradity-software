<?php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/OptionsAutomationService.php';
require_once __DIR__ . '/../../services/OptionsTradeService.php';
require_once __DIR__ . '/../../services/PlanService.php';
require_once __DIR__ . '/../../services/NotificationService.php';
require_once __DIR__ . '/../../utility/Logger.php';

class OptionsAutomationEngine
{
    private $candleStore;
    private $contractManager;
    /** @var callable */
    private $sendToUserFn;
    /** @var array<int, array> sessionId => session row */
    private $runningSessions = [];

    public function __construct(OptionsCandleStore $candleStore, OptionsContractManager $contractManager, callable $sendToUserFn)
    {
        $this->candleStore = $candleStore;
        $this->contractManager = $contractManager;
        $this->sendToUserFn = $sendToUserFn;
    }

    public function bootstrap(): void
    {
        OptionsAutomationService::ensureSchema();
        $conn = Database::ensureConnection();
        $res = $conn->query("SELECT * FROM options_automation_sessions WHERE status = 'running'");
        $this->runningSessions = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $this->runningSessions[(int)$row['id']] = $row;
            }
        }
    }

    public function reloadForUser(int $userId): void
    {
        OptionsAutomationService::ensureSchema();
        foreach ($this->runningSessions as $sid => $sess) {
            if ((int)$sess['user_id'] === $userId) {
                unset($this->runningSessions[$sid]);
            }
        }

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM options_automation_sessions WHERE user_id = ? AND status = 'running'");
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $this->runningSessions[(int)$row['id']] = $row;
            }
            $stmt->close();
        }

        $payload = OptionsAutomationService::getStatusPayload($userId);
        ($this->sendToUserFn)($userId, array_merge(['type' => 'options_automation_state'], $payload));
    }

    public function onTimerTick(int $nowMs): void
    {
        if (empty($this->runningSessions)) {
            return;
        }

        $nowSec = (int)floor($nowMs / 1000);
        foreach ($this->runningSessions as $sid => $sess) {
            if (($sess['status'] ?? '') !== 'running') {
                unset($this->runningSessions[$sid]);
                continue;
            }

            $userId = (int)$sess['user_id'];
            $endTs = !empty($sess['period_end_at']) ? strtotime((string)$sess['period_end_at'] . ' UTC') : 0;
            if ($endTs > 0 && $nowSec >= $endTs) {
                $this->completeSession($sid, $userId);
                continue;
            }

            if ($nowMs < (int)($sess['next_trade_at_ms'] ?? 0)) {
                continue;
            }

            if ($this->contractManager->hasOpenContractForAutomationSession($sid)) {
                continue;
            }

            $this->dispatchNextTrade($sid, $nowMs, $nowSec);
        }
    }

    private function dispatchNextTrade(int $sid, int $nowMs, int $nowSec): void
    {
        $session = OptionsAutomationService::getSessionById($sid);
        if (!$session || ($session['status'] ?? '') !== 'running') {
            unset($this->runningSessions[$sid]);
            return;
        }

        $userId = (int)$session['user_id'];
        $plan = PlanService::getActiveUserPlan($userId);
        if (!$plan || (int)$plan['id'] !== (int)$session['user_plan_id']) {
            $this->completeSession($sid, $userId);
            return;
        }

        $symbol = (string)$session['symbol'];
        $mktInfo = OptionsAutomationService::getMarketMinStakeAndPayout($symbol);
        $availBal = (float)$plan['balance'];
        if ($availBal < $mktInfo['minStake']) {
            // Pause briefly and retry later if insufficient balance
            $this->bumpNextTrade($sid, $nowMs + 15000);
            return;
        }

        $decoded = !empty($session['plot_json']) ? json_decode((string)$session['plot_json'], true) : [];
        $queue = is_array($decoded['queue'] ?? null) ? $decoded['queue'] : [];

        if (empty($queue)) {
            $sliceTarget = OptionsAutomationService::computeSliceTarget($session, $nowSec);
            $queue = OptionsAutomationService::generateTradeBatch(
                $sliceTarget,
                (float)$session['max_stake'],
                $availBal,
                (string)$session['plan_slug'],
                $mktInfo['payoutRate'],
                $mktInfo['minStake']
            );
            if (empty($queue)) {
                $this->bumpNextTrade($sid, $nowMs + 10000);
                return;
            }
        }

        $nextTrade = array_shift($queue);
        $stake = min((float)$session['max_stake'], round((float)$nextTrade['stake'], 2));
        if ($stake > $availBal) {
            $stake = max($mktInfo['minStake'], floor($availBal * 100) / 100);
        }
        if ($stake < $mktInfo['minStake']) {
            $this->bumpNextTrade($sid, $nowMs + 15000);
            return;
        }

        $latest = $this->candleStore->getLatestTick($symbol);
        $price = $latest ? (float)$latest['price'] : null;

        $buyRes = OptionsTradeService::buyContract($userId, [
            'account'             => (string)$session['plan_hash'],
            'symbol'              => $symbol,
            'direction'           => (string)$nextTrade['direction'],
            'mode'                => 'auto',
            'allowEquals'         => false,
            'durationUnit'        => (string)$nextTrade['durationUnit'],
            'durationValue'       => (int)$nextTrade['durationValue'],
            'stake'               => $stake,
            'automationSessionId' => $sid,
            'plannedOutcome'      => (string)$nextTrade['outcome'],
        ], $price, $nowMs);

        if (empty($buyRes['ok'])) {
            if (($buyRes['errorCode'] ?? '') === 'KYC_REQUIRED') {
                unset($this->runningSessions[$sid]);
                $nowStr = gmdate('Y-m-d H:i:s', $nowSec);
                $conn = Database::ensureConnection();
                $pStmt = $conn->prepare("UPDATE options_automation_sessions SET status = 'paused', updated_at = ? WHERE id = ?");
                if ($pStmt) {
                    $pStmt->bind_param("si", $nowStr, $sid);
                    $pStmt->execute();
                    $pStmt->close();
                }
                $statusPayload = OptionsAutomationService::getStatusPayload($userId);
                ($this->sendToUserFn)($userId, array_merge(['type' => 'options_automation_state'], $statusPayload));
                $slug = strtolower((string)($plan['plan_slug'] ?? ''));
                $planName = ($slug === 'vip') ? 'VIP' : ((string)($plan['name'] ?? '') ?: ucfirst($slug ?: 'Basic'));
                NotificationService::sendAutomationPausedNotification(
                    $userId,
                    $planName,
                    $mktInfo['marketName'] ?? $symbol,
                    'KYC verification is required to continue running automation.'
                );
                return;
            }
            $this->bumpNextTrade($sid, $nowMs + 8000);
            return;
        }

        $this->contractManager->registerOpenContractFromClient($buyRes['contract']);

        $newPlotJson = json_encode(['queue' => $queue]);
        $durDisplay = (string)($nextTrade['durationDisplay'] ?? ($nextTrade['durationValue'] . ' ' . $nextTrade['durationUnit']));
        $nowStr = gmdate('Y-m-d H:i:s', $nowSec);
        $fallbackNextMs = $nowMs + ((int)$nextTrade['durationSeconds'] * 1000) + 4000;

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            UPDATE options_automation_sessions
            SET current_stake = ?,
                current_duration_display = ?,
                next_trade_at_ms = ?,
                plot_json = ?,
                updated_at = ?
            WHERE id = ?
        ");
        $stmt->bind_param("dsissi", $stake, $durDisplay, $fallbackNextMs, $newPlotJson, $nowStr, $sid);
        $stmt->execute();
        $stmt->close();

        $this->runningSessions[$sid] = OptionsAutomationService::getSessionById($sid) ?: $session;

        ($this->sendToUserFn)($userId, [
            'type'           => 'options_contract_opened',
            'contract'       => $buyRes['contract'],
            'balance'        => $buyRes['balance'],
            'statementEntry' => $buyRes['statementEntry'],
            'account'        => $buyRes['account'],
            'accountType'    => $buyRes['accountType'],
        ]);
        ($this->sendToUserFn)($userId, [
            'type'        => 'options_balance_update',
            'account'     => $buyRes['account'],
            'accountType' => $buyRes['accountType'],
            'balance'     => $buyRes['balance'],
        ]);
        if (!empty($buyRes['statementEntry'])) {
            ($this->sendToUserFn)($userId, [
                'type'    => 'options_statement_entry',
                'account' => $buyRes['account'],
                'entry'   => $buyRes['statementEntry'],
            ]);
        }

        $statusPayload = OptionsAutomationService::getStatusPayload($userId);
        ($this->sendToUserFn)($userId, array_merge(['type' => 'options_automation_state'], $statusPayload));
    }

    public function onAutoContractSettled(array $settled): void
    {
        $contract = $settled['contract'] ?? null;
        if (!$contract) {
            return;
        }
        $sid = (int)($settled['automationSessionId'] ?? ($contract['automationSessionId'] ?? 0));
        if ($sid <= 0) {
            return;
        }

        $userId = (int)$settled['userId'];
        $pnl = round((float)($contract['pnl'] ?? 0), 2);
        $nowMs = (int)round(microtime(true) * 1000);
        // Pace next contract promptly after settlement for steady live execution
        $nextMs = $nowMs + random_int(2500, 5000);
        $nowStr = gmdate('Y-m-d H:i:s');

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("
            UPDATE options_automation_sessions
            SET contracts_count = contracts_count + 1,
                realized_profit = ROUND(realized_profit + ?, 2),
                period_realized_profit = ROUND(period_realized_profit + ?, 2),
                next_trade_at_ms = ?,
                updated_at = ?
            WHERE id = ?
        ");
        $stmt->bind_param("ddisi", $pnl, $pnl, $nextMs, $nowStr, $sid);
        $stmt->execute();
        $stmt->close();

        if (isset($this->runningSessions[$sid])) {
            $updated = OptionsAutomationService::getSessionById($sid);
            if ($updated && ($updated['status'] ?? '') === 'running') {
                $this->runningSessions[$sid] = $updated;
            } else {
                unset($this->runningSessions[$sid]);
            }
        }

        $statusPayload = OptionsAutomationService::getStatusPayload($userId);
        ($this->sendToUserFn)($userId, array_merge(['type' => 'options_automation_state'], $statusPayload));
    }

    private function bumpNextTrade(int $sid, int $nextMs): void
    {
        if (isset($this->runningSessions[$sid])) {
            $this->runningSessions[$sid]['next_trade_at_ms'] = $nextMs;
        }
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE options_automation_sessions SET next_trade_at_ms = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ii", $nextMs, $sid);
            $stmt->execute();
            $stmt->close();
        }
    }

    private function completeSession(int $sid, int $userId): void
    {
        unset($this->runningSessions[$sid]);
        PlanService::expireStalePlans($userId);
        $nowStr = gmdate('Y-m-d H:i:s');
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("UPDATE options_automation_sessions SET status = 'completed', updated_at = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("si", $nowStr, $sid);
            $stmt->execute();
            $stmt->close();
        }
        $statusPayload = OptionsAutomationService::getStatusPayload($userId);
        ($this->sendToUserFn)($userId, array_merge(['type' => 'options_automation_state'], $statusPayload));
    }
}
