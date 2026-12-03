<?php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/OptionsMarketService.php';
require_once __DIR__ . '/../../services/OptionsTradeService.php';

class OptionsContractManager
{
    /** @var array<string, array> contract_id => in-memory contract */
    private $openContracts = [];

    /** @var array<string, array<string, bool>> symbol => [contract_id => true] */
    private $openBySymbol = [];

    private $candleStore;

    public function __construct(OptionsCandleStore $candleStore)
    {
        $this->candleStore = $candleStore;
    }

    public function bootstrapOpenContracts(callable $onSettled): void
    {
        $conn = Database::ensureConnection();
        $res = $conn->query("SELECT * FROM options_contracts WHERE status = 'open' ORDER BY entry_time ASC");
        if (!$res) {
            return;
        }

        $nowMs = (int)round(microtime(true) * 1000);
        while ($row = $res->fetch_assoc()) {
            $contractId = (string)$row['contract_id'];
            $expiresAt = $row['expires_at_ms'] !== null ? (int)$row['expires_at_ms'] : null;

            if ($expiresAt !== null && $nowMs >= $expiresAt) {
                $sym = (string)$row['symbol'];
                $latest = $this->candleStore->getLatestTick($sym);
                $exitPrice = $latest ? (float)$latest['price'] : (float)$row['entry_price'];
                $settled = OptionsTradeService::settleContract($contractId, $exitPrice, $nowMs, 'expiry');
                if (!empty($settled['ok'])) {
                    $onSettled($settled);
                }
                continue;
            }

            $this->registerOpenContractRow($row);
        }
    }

    public function registerOpenContractFromClient(array $contract): void
    {
        $cid = (string)$contract['contractId'];
        $sym = (string)$contract['symbol'];
        $this->openContracts[$cid] = [
            'contract_id'           => $cid,
            'user_id'               => (int)$contract['userId'],
            'account'               => (string)$contract['account'],
            'account_type'          => (string)$contract['accountType'],
            'symbol'                => $sym,
            'market_name'           => (string)$contract['name'],
            'direction'             => (string)$contract['type'],
            'trade_mode'            => (string)$contract['mode'],
            'allow_equals'          => !empty($contract['allowEquals']) ? 1 : 0,
            'stake'                 => (float)$contract['stake'],
            'payout_rate'           => (float)$contract['payoutRate'],
            'potential_payout'      => (float)$contract['potentialPayout'],
            'entry_price'           => (float)$contract['entryPrice'],
            'entry_time'            => (int)$contract['entryTime'],
            'duration_unit'         => (string)$contract['durationUnit'],
            'duration_value'        => (int)$contract['durationValue'],
            'duration_seconds'      => (int)$contract['durationSeconds'],
            'total_ticks'           => $contract['totalTicks'] !== null ? (int)$contract['totalTicks'] : null,
            'ticks_elapsed'         => (int)($contract['currentTick'] ?? 0),
            'expires_at_ms'         => $contract['expiresAtMs'] !== null ? (int)$contract['expiresAtMs'] : null,
            'digits'                => (int)($contract['digits'] ?? 4),
            'automation_session_id' => !empty($contract['automationSessionId']) ? (int)$contract['automationSessionId'] : null,
            'planned_outcome'       => $contract['plannedOutcome'] ?? null,
            'settling'              => false,
        ];
        if (!isset($this->openBySymbol[$sym])) {
            $this->openBySymbol[$sym] = [];
        }
        $this->openBySymbol[$sym][$cid] = true;
    }

    private function registerOpenContractRow(array $row): void
    {
        $cid = (string)$row['contract_id'];
        $sym = (string)$row['symbol'];
        $market = OptionsMarketService::getMarketBySymbol($sym);
        $this->openContracts[$cid] = [
            'contract_id'           => $cid,
            'user_id'               => (int)$row['user_id'],
            'account'               => (string)$row['account'],
            'account_type'          => (string)$row['account_type'],
            'symbol'                => $sym,
            'market_name'           => (string)$row['market_name'],
            'direction'             => (string)$row['direction'],
            'trade_mode'            => (string)$row['trade_mode'],
            'allow_equals'          => (int)$row['allow_equals'],
            'stake'                 => (float)$row['stake'],
            'payout_rate'           => (float)$row['payout_rate'],
            'potential_payout'      => (float)$row['potential_payout'],
            'entry_price'           => (float)$row['entry_price'],
            'entry_time'            => (int)$row['entry_time'],
            'duration_unit'         => (string)$row['duration_unit'],
            'duration_value'        => (int)$row['duration_value'],
            'duration_seconds'      => (int)$row['duration_seconds'],
            'total_ticks'           => $row['total_ticks'] !== null ? (int)$row['total_ticks'] : null,
            'ticks_elapsed'         => (int)$row['ticks_elapsed'],
            'expires_at_ms'         => $row['expires_at_ms'] !== null ? (int)$row['expires_at_ms'] : null,
            'digits'                => $market ? (int)$market['digits'] : 4,
            'automation_session_id' => !empty($row['automation_session_id']) ? (int)$row['automation_session_id'] : null,
            'planned_outcome'       => $row['planned_outcome'] ?? null,
            'settling'              => false,
        ];
        if (!isset($this->openBySymbol[$sym])) {
            $this->openBySymbol[$sym] = [];
        }
        $this->openBySymbol[$sym][$cid] = true;
    }

    public function hasOpenContractForAutomationSession(int $sessionId): bool
    {
        foreach ($this->openContracts as $c) {
            if ((int)($c['automation_session_id'] ?? 0) === $sessionId) {
                return true;
            }
        }
        return false;
    }

    private function resolveExitPriceForSettlement(array $contract, float $marketPrice): float
    {
        $planned = $contract['planned_outcome'] ?? null;
        if (($contract['trade_mode'] ?? 'manual') !== 'auto' || !in_array($planned, ['win', 'loss'], true)) {
            return $marketPrice;
        }

        $digits = max(0, (int)($contract['digits'] ?? 2));
        $entryPrice = (float)$contract['entry_price'];
        $direction = (string)$contract['direction'];
        $allowEquals = ((int)($contract['allow_equals'] ?? 0) === 1);

        $marketMatches = OptionsTradeService::isDirectionWinning($direction, $entryPrice, $marketPrice, $allowEquals, $digits);
        if (($planned === 'win' && $marketMatches) || ($planned === 'loss' && !$marketMatches)) {
            return round($marketPrice, $digits);
        }

        $minStep = pow(10, -$digits);
        $delta = max($minStep * random_int(3, 22), abs($entryPrice) * (random_int(8, 22) / 100000.0));
        $wantHigher = ($planned === 'win') ? ($direction === 'Rise') : ($direction !== 'Rise');
        $exit = $wantHigher ? ($entryPrice + $delta) : ($entryPrice - $delta);
        return round($exit, $digits);
    }

    public function unregisterContract(string $contractId): void
    {
        if (isset($this->openContracts[$contractId])) {
            $sym = $this->openContracts[$contractId]['symbol'];
            unset($this->openBySymbol[$sym][$contractId]);
            if (empty($this->openBySymbol[$sym])) {
                unset($this->openBySymbol[$sym]);
            }
            unset($this->openContracts[$contractId]);
        }
    }

    public function hasOpenContract(string $contractId): bool
    {
        return isset($this->openContracts[$contractId]);
    }

    /**
     * Evaluate open contracts for a single symbol tick with ZERO MySQL queries.
     */
    public function onTick(
        string $symbol,
        float $price,
        int $tsMs,
        int $digits,
        bool $earlySellEnabled,
        callable $onUpdate,
        callable $onSettled
    ): void {
        if (empty($this->openBySymbol[$symbol])) {
            return;
        }

        $contractIds = array_keys($this->openBySymbol[$symbol]);
        foreach ($contractIds as $cid) {
            if (!isset($this->openContracts[$cid])) {
                continue;
            }
            $c = &$this->openContracts[$cid];
            if (!empty($c['settling'])) {
                continue;
            }

            // Ignore ticks at or before contract entry timestamp
            if ($tsMs <= $c['entry_time']) {
                continue;
            }

            $isTick = ($c['duration_unit'] === 'ticks');
            if ($isTick) {
                $c['ticks_elapsed']++;
            }

            $won = OptionsTradeService::isDirectionWinning(
                $c['direction'],
                $c['entry_price'],
                $price,
                ((int)$c['allow_equals'] === 1),
                $digits
            );
            $profitLoss = $won ? round($c['potential_payout'] - $c['stake'], 2) : -$c['stake'];
            $remainingSec = (!$isTick && $c['expires_at_ms'] !== null)
                ? max(0, (int)ceil(($c['expires_at_ms'] - $tsMs) / 1000))
                : 0;

            $isAuto = (($c['trade_mode'] ?? 'manual') === 'auto' || ($c['account_type'] ?? '') === 'plan');
            $indicativeSell = ($earlySellEnabled && !$isAuto)
                ? OptionsTradeService::calculateIndicativeSellValue($c, $price, $tsMs, $digits)
                : null;

            $shouldSettle = $isTick
                ? ($c['ticks_elapsed'] >= ($c['total_ticks'] ?? 5))
                : ($c['expires_at_ms'] !== null && $tsMs >= $c['expires_at_ms']);

            if ($shouldSettle) {
                $c['settling'] = true;
                $ticksFinal = $c['ticks_elapsed'];
                $exitPrice = $this->resolveExitPriceForSettlement($c, $price);
                unset($c);
                $this->unregisterContract($cid);

                $settled = OptionsTradeService::settleContract($cid, $exitPrice, $tsMs, 'expiry', $ticksFinal);
                if (!empty($settled['ok'])) {
                    $onSettled($settled);
                }
                continue;
            }

            $onUpdate($c['user_id'], [
                'type'                => 'options_contract_update',
                'contractId'          => $cid,
                'account'             => $c['account'],
                'symbol'              => $symbol,
                'currentPrice'        => $price,
                'profitLoss'          => $profitLoss,
                'status'              => $won ? 'won' : 'lost',
                'currentTick'         => $c['ticks_elapsed'],
                'totalTicks'          => $c['total_ticks'],
                'remainingSeconds'    => $remainingSec,
                'indicativeSellPrice' => $indicativeSell,
                'canSell'             => ($indicativeSell !== null),
            ]);
            unset($c);
        }
    }

    /**
     * Settle any time-based contracts whose expiry timestamp has elapsed (even if feed is quiet).
     */
    public function checkExpiredTimeContracts(int $nowMs, bool $earlySellEnabled, callable $onUpdate, callable $onSettled): void
    {
        if (empty($this->openContracts)) {
            return;
        }

        $ids = array_keys($this->openContracts);
        foreach ($ids as $cid) {
            if (!isset($this->openContracts[$cid])) {
                continue;
            }
            $c = $this->openContracts[$cid];
            if (!empty($c['settling']) || $c['duration_unit'] === 'ticks' || $c['expires_at_ms'] === null) {
                continue;
            }

            $sym = $c['symbol'];
            $latest = $this->candleStore->getLatestTick($sym);
            $price = $latest ? (float)$latest['price'] : (float)$c['entry_price'];

            if ($nowMs >= $c['expires_at_ms']) {
                $this->openContracts[$cid]['settling'] = true;
                $exitPrice = $this->resolveExitPriceForSettlement($c, $price);
                $this->unregisterContract($cid);

                $settled = OptionsTradeService::settleContract($cid, $exitPrice, $nowMs, 'expiry', $c['ticks_elapsed']);
                if (!empty($settled['ok'])) {
                    $onSettled($settled);
                }
            }
        }
    }
}
