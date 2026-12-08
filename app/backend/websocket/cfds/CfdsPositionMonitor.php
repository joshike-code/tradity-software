<?php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/CfdsMarketService.php';
require_once __DIR__ . '/../../services/CfdsTradeService.php';
require_once __DIR__ . '/CfdsAlterEngine.php';

class CfdsPositionMonitor
{
    private $alterEngine;

    /** @var array<string, array<string, array>> symbol => [position_id => raw row] */
    private $openBySymbol = [];

    /** @var array<string, array<string, array>> symbol => [position_id => raw row] */
    private $pendingBySymbol = [];

    public function __construct(CfdsAlterEngine $alterEngine)
    {
        $this->alterEngine = $alterEngine;
    }

    public function reloadFromDb(): void
    {
        $conn = Database::ensureConnection();
        $this->openBySymbol = [];
        $this->pendingBySymbol = [];

        $res = $conn->query("SELECT * FROM cfds_positions WHERE status IN ('open', 'pending') ORDER BY id ASC");
        if (!$res) return;

        while ($row = $res->fetch_assoc()) {
            $this->indexRow($row);
        }
    }

    public function indexRow(array $row): void
    {
        $sym = (string)($row['symbol'] ?? '');
        $pid = (string)($row['position_id'] ?? '');
        $st = (string)($row['status'] ?? '');
        if ($sym === '' || $pid === '') return;

        unset($this->openBySymbol[$sym][$pid], $this->pendingBySymbol[$sym][$pid]);

        if ($st === 'open') {
            $this->openBySymbol[$sym][$pid] = $row;
        } elseif ($st === 'pending') {
            $this->pendingBySymbol[$sym][$pid] = $row;
        }
    }

    public function unregisterPosition(string $symbol, string $positionId): void
    {
        unset($this->openBySymbol[$symbol][$positionId], $this->pendingBySymbol[$symbol][$positionId]);
    }

    public function syncFromClientResult(string $positionId): void
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? LIMIT 1");
        if (!$stmt) return;
        $stmt->bind_param("s", $positionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $this->indexRow($row);
        }
    }

    /**
     * Evaluate pending orders (trigger), open positions (SL/TP & live PnL), and push updates to owners.
     */
    public function onSymbolTick(
        string $symbol,
        float $liveMid,
        array $market,
        int $nowMs,
        array $byScopeKey,
        callable $sendToUserFn
    ): void {
        $pending = $this->pendingBySymbol[$symbol] ?? [];
        foreach ($pending as $pid => $order) {
            $effectiveMid = $this->alterEngine->resolveEffectiveMidForTarget(
                $symbol,
                $liveMid,
                (string)$order['account'],
                (string)$order['account_type'],
                $byScopeKey,
                null,
                false
            );
            $quote = CfdsMarketService::buildQuote($market, $effectiveMid);
            $side = strtolower((string)$order['side']) === 'sell' ? 'sell' : 'buy';
            $orderType = strtolower((string)$order['order_type']) === 'stop' ? 'stop' : 'limit';
            $trigger = (float)$order['trigger_price'];
            $checkPrice = ($side === 'buy') ? $quote['ask'] : $quote['bid'];

            $shouldTrigger = false;
            if ($side === 'buy' && $orderType === 'limit' && $checkPrice <= $trigger) $shouldTrigger = true;
            if ($side === 'buy' && $orderType === 'stop' && $checkPrice >= $trigger) $shouldTrigger = true;
            if ($side === 'sell' && $orderType === 'limit' && $checkPrice >= $trigger) $shouldTrigger = true;
            if ($side === 'sell' && $orderType === 'stop' && $checkPrice <= $trigger) $shouldTrigger = true;

            if ($shouldTrigger) {
                unset($this->pendingBySymbol[$symbol][$pid]);
                $actRes = CfdsTradeService::activatePendingOrder($pid, $checkPrice, $nowMs);
                if (!empty($actRes['ok'])) {
                    $this->syncFromClientResult($pid);
                    $sendToUserFn((int)$actRes['userId'], [
                        'type'     => 'cfds_position_activated',
                        'account'  => $actRes['account'],
                        'position' => $actRes['position'],
                        'pos'      => $actRes['position'],
                        'contract' => $actRes['position'],
                    ]);
                }
            }
        }

        $open = $this->openBySymbol[$symbol] ?? [];
        if (empty($open)) return;

        $liveUpdatesByUser = [];
        foreach ($open as $pid => $pos) {
            $effectiveMid = $this->alterEngine->resolveEffectiveMidForTarget(
                $symbol,
                $liveMid,
                (string)$pos['account'],
                (string)$pos['account_type'],
                $byScopeKey,
                $pid,
                false
            );
            $quote = CfdsMarketService::buildQuote($market, $effectiveMid);
            $side = strtolower((string)$pos['side']) === 'sell' ? 'sell' : 'buy';
            $exitQuote = ($side === 'buy') ? $quote['bid'] : $quote['ask'];
            $sl = $pos['stop_loss'] !== null ? (float)$pos['stop_loss'] : null;
            $tp = $pos['take_profit'] !== null ? (float)$pos['take_profit'] : null;

            $closeReason = null;
            $execExitPrice = $exitQuote;

            if ($sl !== null && $sl > 0) {
                if (($side === 'buy' && $exitQuote <= $sl) || ($side === 'sell' && $exitQuote >= $sl)) {
                    $closeReason = 'Stop Loss';
                    $execExitPrice = $sl;
                }
            }
            if ($closeReason === null && $tp !== null && $tp > 0) {
                if (($side === 'buy' && $exitQuote >= $tp) || ($side === 'sell' && $exitQuote <= $tp)) {
                    $closeReason = 'Take Profit';
                    $execExitPrice = $tp;
                }
            }

            if ($closeReason !== null) {
                unset($this->openBySymbol[$symbol][$pid]);
                $settled = CfdsTradeService::closePosition($pid, $execExitPrice, $closeReason, null, $nowMs);
                if (!empty($settled['ok'])) {
                    $uid = (int)$settled['userId'];
                    $sendToUserFn($uid, [
                        'type'        => 'cfds_position_closed',
                        'account'     => $settled['account'],
                        'accountType' => $settled['accountType'],
                        'position'    => $settled['position'],
                        'pos'         => $settled['position'],
                        'contract'    => $settled['position'],
                        'balance'     => $settled['balance'],
                        'profit'      => $settled['profit'],
                        'closeReason' => $closeReason,
                    ]);
                    $sendToUserFn($uid, [
                        'type'        => 'cfds_balance_update',
                        'account'     => $settled['account'],
                        'accountType' => $settled['accountType'],
                        'balance'     => $settled['balance'],
                    ]);
                }
                continue;
            }

            $uid = (int)$pos['user_id'];
            $acc = (string)$pos['account'];
            $pnl = CfdsTradeService::computePositionPnl($pos, $exitQuote);
            $liveUpdatesByUser[$uid . '|' . $acc][] = [
                'id'           => $pid,
                'positionId'   => $pid,
                'symbol'       => $symbol,
                'currentPrice' => round($exitQuote, (int)$pos['digits']),
                'profit'       => $pnl,
                'profitLoss'   => $pnl,
                'pnl'          => $pnl,
                'payout'       => round(max(0.0, (float)$pos['margin'] + $pnl), 2),
            ];
        }

        foreach ($liveUpdatesByUser as $key => $items) {
            [$uidStr, $accHash] = explode('|', $key, 2);
            $sendToUserFn((int)$uidStr, [
                'type'    => 'cfds_positions_update',
                'account' => $accHash,
                'updates' => $items,
            ]);
        }
    }

    public function handleAlterAutoClose(array $alter, float $closeMid, array $market, int $nowMs, callable $sendToUserFn): void
    {
        $scope = (string)($alter['scope'] ?? '');
        $sym = (string)($alter['symbol'] ?? '');
        $targetAccount = !empty($alter['account']) ? (string)$alter['account'] : null;
        $targetPosId = !empty($alter['position_id']) ? (string)$alter['position_id'] : null;

        $open = $this->openBySymbol[$sym] ?? [];
        foreach ($open as $pid => $pos) {
            $matches = false;
            if ($scope === 'position' && $targetPosId === $pid) {
                $matches = true;
            } elseif (($scope === 'account_real' || $scope === 'account_demo') && $targetAccount === (string)$pos['account']) {
                $matches = true;
            } elseif ($scope === 'all_real' && (string)$pos['account_type'] === 'real') {
                $matches = true;
            } elseif ($scope === 'all_demo' && (string)$pos['account_type'] === 'demo') {
                $matches = true;
            }
            if (!$matches) continue;

            unset($this->openBySymbol[$sym][$pid]);
            $quote = CfdsMarketService::buildQuote($market, $closeMid);
            $exitQuote = (strtolower((string)$pos['side']) === 'buy') ? $quote['bid'] : $quote['ask'];
            $settled = CfdsTradeService::closePosition($pid, $exitQuote, 'Market close', null, $nowMs);
            if (!empty($settled['ok'])) {
                $uid = (int)$settled['userId'];
                $sendToUserFn($uid, [
                    'type'        => 'cfds_position_closed',
                    'account'     => $settled['account'],
                    'accountType' => $settled['accountType'],
                    'position'    => $settled['position'],
                    'pos'         => $settled['position'],
                    'contract'    => $settled['position'],
                    'balance'     => $settled['balance'],
                    'profit'      => $settled['profit'],
                    'closeReason' => 'Market close',
                ]);
                $sendToUserFn($uid, [
                    'type'        => 'cfds_balance_update',
                    'account'     => $settled['account'],
                    'accountType' => $settled['accountType'],
                    'balance'     => $settled['balance'],
                ]);
            }
        }
    }
}
