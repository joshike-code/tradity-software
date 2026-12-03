<?php

require_once __DIR__ . '/../../services/OptionsMarketScheduleService.php';

class SyntheticPriceEngine
{
    private $candles;
    private $markets = []; // symbol => normalized market row
    private $providerMap = []; // uppercase Finnhub/provider symbol => [symbol, ...]
    private $globalSettings = [];
    private $nextTickAtMs = []; // symbol => next scheduled ms timestamp
    private $finnhubLatestQuote = []; // symbol => ['price' => float, 'tsMs' => int, 'receivedAtMs' => int]
    private $finnhubReanchored = [];  // symbol => bool
    private $finnhubLastGlobalTickMs = 0;
    private $finnhubAliveSinceMs = 0;

    public function __construct(OptionsCandleStore $candleStore)
    {
        $this->candles = $candleStore;
    }

    public function getFinnhubFeedState(string $symbol): array
    {
        $quote = $this->finnhubLatestQuote[$symbol] ?? null;
        return [
            'lastFinnhubTickMs'       => $quote ? (int)$quote['receivedAtMs'] : 0,
            'finnhubGlobalLastTickMs' => $this->finnhubLastGlobalTickMs,
            'finnhubAliveSinceMs'     => $this->finnhubAliveSinceMs,
        ];
    }

    public function getFinnhubGlobalMeta(): array
    {
        return [
            'finnhubGlobalLastTickMs' => $this->finnhubLastGlobalTickMs,
            'finnhubAliveSinceMs'     => $this->finnhubAliveSinceMs,
        ];
    }

    public function setMarkets(array $markets, array $globalSettings): void
    {
        $nowMs = (int)round(microtime(true) * 1000);
        $this->globalSettings = $globalSettings;
        $this->markets = [];
        $this->providerMap = [];

        foreach ($markets as $m) {
            $sym = (string)$m['symbol'];
            // Preserve live RAM price if already ticking
            $latest = $this->candles->getLatestTick($sym);
            if ($latest) {
                $m['last_price'] = (float)$latest['price'];
            }
            $this->markets[$sym] = $m;

            if (!empty($m['provider_symbol'])) {
                $prov = strtoupper(trim((string)$m['provider_symbol']));
                if (!isset($this->providerMap[$prov])) {
                    $this->providerMap[$prov] = [];
                }
                $this->providerMap[$prov][] = $sym;
            }

            if (!isset($this->nextTickAtMs[$sym])) {
                // Stagger initial schedule slightly so ticks spread across the loop cleanly
                $this->nextTickAtMs[$sym] = $nowMs + (abs(crc32($sym)) % 400);
            }
        }
    }

    public function getMarket(string $symbol): ?array
    {
        return $this->markets[$symbol] ?? null;
    }

    public function getAllMarkets(): array
    {
        return $this->markets;
    }

    public function getFinnhubProviderSymbols(): array
    {
        $symbols = [];
        foreach ($this->markets as $m) {
            if (($m['feed_source'] ?? '') === 'finnhub' && !empty($m['provider_symbol'])) {
                $symbols[] = (string)$m['provider_symbol'];
            }
        }
        return array_values(array_unique($symbols));
    }

    /**
     * Advance all due synthetic, derived_basket, and finnhub markets on natural cadence.
     * Returns list of tick events:
     * [['symbol' => ..., 'price' => ..., 'time' => ..., 'digits' => ..., 'tickResult' => ...], ...]
     */
    public function stepDueTicks(int $nowMs): array
    {
        if (isset($this->globalSettings['options_enabled']) && (int)$this->globalSettings['options_enabled'] !== 1) {
            return [];
        }

        $nowSec = (int)floor($nowMs / 1000);
        $volMult = max(0.05, (float)($this->globalSettings['global_volatility_multiplier'] ?? 1.0));
        $speedMult = max(0.25, (float)($this->globalSettings['tick_speed_multiplier'] ?? 1.0));
        $emitted = [];

        foreach ($this->markets as $sym => &$m) {
            $feed = (string)($m['feed_source'] ?? 'synthetic');
            if ($feed !== 'synthetic' && $feed !== 'derived_basket' && $feed !== 'finnhub') {
                continue;
            }

            $dueMs = $this->nextTickAtMs[$sym] ?? $nowMs;
            if ($nowMs < $dueMs) {
                continue;
            }

            $cadenceMs = max(500, (int)round(((int)$m['tick_interval_ms']) / $speedMult));
            $this->nextTickAtMs[$sym] = $nowMs + $cadenceMs;

            $schedule = OptionsMarketScheduleService::evaluateMarketStatus(
                $m,
                $this->globalSettings,
                $nowSec,
                $feed === 'finnhub' ? $this->getFinnhubFeedState($sym) : []
            );
            if (!empty($schedule['isClosed'])) {
                continue;
            }

            $digits = (int)($m['digits'] ?? 2);

            if ($feed === 'finnhub') {
                $quote = $this->finnhubLatestQuote[$sym] ?? null;
                if (!$quote || ($nowMs - (int)$quote['receivedAtMs']) > 180000) {
                    continue;
                }
                $newPrice = round((float)$quote['price'], $digits);
            } else {
                $latest = $this->candles->getLatestTick($sym);
                $currentPrice = $latest ? (float)$latest['price'] : (float)($m['last_price'] ?? $m['base_price']);
                $basePrice = max(0.0001, (float)$m['base_price']);
                $stepVol = max(0.000001, (float)$m['volatility']) * $volMult;
                $annVol = max(0.005, (float)($m['annualized_vol'] ?? 0.25)) * $volMult;

                $newPrice = $this->generateNextGbmPrice($currentPrice, $basePrice, $stepVol, $annVol, $cadenceMs, $digits);
            }

            $m['last_price'] = $newPrice;

            $tickResult = $this->candles->recordTick($sym, $newPrice, $nowMs, $digits, true);
            $emitted[] = [
                'symbol'     => $sym,
                'price'      => $newPrice,
                'time'       => $nowMs,
                'digits'     => $digits,
                'tickResult' => $tickResult,
            ];
        }
        unset($m);

        return $emitted;
    }

    /**
     * Ingest a real-time quote coming from Finnhub WebSocket into latest-quote buffer.
     * Actual emission happens on each market's natural tick cadence inside stepDueTicks().
     */
    public function ingestFinnhubTick(string $providerSymbol, float $price, int $tsMs): array
    {
        if (isset($this->globalSettings['options_enabled']) && (int)$this->globalSettings['options_enabled'] !== 1) {
            return [];
        }

        $key = strtoupper(trim($providerSymbol));
        if (empty($this->providerMap[$key])) {
            return [];
        }

        $nowMs = (int)round(microtime(true) * 1000);
        $nowSec = (int)floor($nowMs / 1000);
        $this->finnhubLastGlobalTickMs = $nowMs;
        if ($this->finnhubAliveSinceMs === 0) {
            $this->finnhubAliveSinceMs = $nowMs;
        }

        foreach ($this->providerMap[$key] as $sym) {
            if (!isset($this->markets[$sym])) {
                continue;
            }
            $m = &$this->markets[$sym];

            if (isset($m['is_active']) && (int)$m['is_active'] !== 1) {
                continue;
            }
            $override = strtolower(trim((string)($m['schedule_override'] ?? 'auto')));
            if ($override === 'force_closed') {
                continue;
            }

            $digits = (int)($m['digits'] ?? 4);
            $rounded = round($price, $digits);
            if ($rounded <= 0) {
                continue;
            }

            $this->finnhubLatestQuote[$sym] = [
                'price'        => $rounded,
                'tsMs'         => $tsMs > 0 ? $tsMs : $nowMs,
                'receivedAtMs' => $nowMs,
            ];
            $m['last_price'] = $rounded;

            $schedule = OptionsMarketScheduleService::evaluateMarketStatus(
                $m,
                $this->globalSettings,
                $nowSec,
                $this->getFinnhubFeedState($sym)
            );
            if (!empty($schedule['isClosed'])) {
                continue;
            }

            if (!isset($this->finnhubReanchored[$sym])) {
                $this->finnhubReanchored[$sym] = true;
                $this->candles->reanchorSymbolIfDiverged(
                    $sym,
                    $rounded,
                    $digits,
                    (float)($m['volatility'] ?? 0.25),
                    (int)($m['tick_interval_ms'] ?? 2000),
                    $nowMs
                );
            }
        }
        unset($m);

        return [];
    }

    private function generateNextGbmPrice(
        float $currentPrice,
        float $basePrice,
        float $stepVol,
        float $annVol,
        int $cadenceMs,
        int $digits
    ): float {
        // Box-Muller CSPRNG Standard Normal Z ~ N(0, 1)
        $u1 = max(1e-8, random_int(1, 10000000) / 10000000.0);
        $u2 = random_int(0, 10000000) / 10000000.0;
        $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);

        // Relative log step calibrated by both annualized_vol (standard GBM) & configured volatility band
        $dtSec = max(0.25, $cadenceMs / 1000.0);
        $relVol = max($annVol / sqrt(365.0 * 86400.0), ($stepVol / max(1.0, $basePrice)) * 0.6);
        $sigmaSqrtDt = $relVol * sqrt($dtSec);

        // Soft long-term mean reversion guard if price drifts > 65% from anchor base_price
        $logRatio = log(max(0.0001, $currentPrice) / max(0.0001, $basePrice));
        $drift = (abs($logRatio) > 0.50) ? (-0.002 * $logRatio) : 0.0;

        $next = $currentPrice * exp(($drift - 0.5 * $sigmaSqrtDt * $sigmaSqrtDt) + $sigmaSqrtDt * $z);

        // Fallback nudge only if rounding produces exact zero delta when volatility > 0
        $rounded = round(max(0.0001, $next), $digits);
        if ($rounded == round($currentPrice, $digits)) {
            $minStep = pow(10, -$digits);
            $sign = ($z >= 0) ? 1 : -1;
            $rounded = round(max(0.0001, $currentPrice + ($sign * $minStep * max(1, (int)round(abs($z))))), $digits);
        }

        return $rounded;
    }
}
