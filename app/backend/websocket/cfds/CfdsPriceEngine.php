<?php

require_once __DIR__ . '/../../services/CfdsMarketScheduleService.php';

class CfdsPriceEngine
{
    private $candles;
    private $markets = []; // symbol => normalized market row
    private $providerMap = []; // uppercase Finnhub/Binance provider symbol => [symbol, ...]
    private $globalSettings = [];
    private $nextTickAtMs = [];
    private $externalLatestQuote = []; // symbol => ['price' => float, 'tsMs' => int, 'receivedAtMs' => int]
    private $displayedPrice = []; // symbol => smoothed price last emitted to charts
    private $reanchored = [];
    private $finnhubLastGlobalTickMs = 0;
    private $finnhubAliveSinceMs = 0;

    public function __construct(CfdsCandleStore $candleStore)
    {
        $this->candles = $candleStore;
    }

    public function getFinnhubFeedState(string $symbol): array
    {
        $m = $this->markets[$symbol] ?? null;
        $isFinnhub = ($m['feed_source'] ?? '') === 'finnhub';
        $quote = $isFinnhub ? ($this->externalLatestQuote[$symbol] ?? null) : null;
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
            $latest = $this->candles->getLatestTick($sym);
            if ($latest) {
                $m['last_price'] = (float)$latest['price'];
            }
            if (!isset($this->displayedPrice[$sym]) || $this->displayedPrice[$sym] <= 0) {
                $this->displayedPrice[$sym] = (float)($m['last_price'] ?? $m['base_price'] ?? 100.0);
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

    public function getBinanceProviderSymbols(): array
    {
        $symbols = [];
        foreach ($this->markets as $m) {
            if (($m['feed_source'] ?? '') === 'binance' && !empty($m['provider_symbol'])) {
                $symbols[] = strtolower(trim((string)$m['provider_symbol']));
            }
        }
        return array_values(array_unique($symbols));
    }

    public function stepDueTicks(int $nowMs): array
    {
        if (isset($this->globalSettings['cfds_enabled']) && (int)$this->globalSettings['cfds_enabled'] !== 1) {
            return [];
        }

        $nowSec = (int)floor($nowMs / 1000);
        $volMult = max(0.05, (float)($this->globalSettings['global_volatility_multiplier'] ?? 1.0));
        $speedMult = max(0.25, (float)($this->globalSettings['tick_speed_multiplier'] ?? 1.0));
        $respectHours = isset($this->globalSettings['respect_market_hours']) ? ((int)$this->globalSettings['respect_market_hours'] === 1) : true;
        $emitted = [];

        foreach ($this->markets as $sym => &$m) {
            $feed = (string)($m['feed_source'] ?? 'finnhub');
            if (!in_array($feed, ['binance', 'finnhub', 'synthetic'], true)) {
                continue;
            }

            $dueMs = $this->nextTickAtMs[$sym] ?? $nowMs;
            if ($nowMs < $dueMs) {
                continue;
            }

            $baseInterval = max(200, (int)round(((int)($m['tick_interval_ms'] ?? 1000)) / 4));
            $cadenceMs = max(200, min(300, (int)round($baseInterval / $speedMult)));
            $this->nextTickAtMs[$sym] = $nowMs + $cadenceMs;

            $schedule = CfdsMarketScheduleService::evaluateMarketStatus(
                $m,
                $this->globalSettings,
                $nowSec,
                $feed === 'finnhub' ? $this->getFinnhubFeedState($sym) : []
            );
            if (!empty($schedule['isClosed'])) {
                continue;
            }

            $digits = (int)($m['digits'] ?? 2);
            $override = strtolower(trim((string)($m['schedule_override'] ?? 'auto')));
            $allowSyntheticFallback = ($feed === 'synthetic')
                || ($override === 'force_open')
                || (!$respectHours)
                || (strtoupper((string)($m['provider_symbol'] ?? '')) === 'OANDA:CH20_CHF');

            $quote = $this->externalLatestQuote[$sym] ?? null;
            $hasFreshExternal = $quote && ($nowMs - (int)$quote['receivedAtMs']) <= 60000;

            if ($feed !== 'synthetic' && $quote && ($nowMs - (int)$quote['receivedAtMs']) <= 180000 && ($hasFreshExternal || !$allowSyntheticFallback)) {
                $target = round((float)$quote['price'], $digits);
                $newPrice = $this->computeSmoothedExternalPrice($sym, $target, $m, $digits, $volMult);
            } elseif ($allowSyntheticFallback) {
                $latest = $this->candles->getLatestTick($sym);
                $currentPrice = $latest ? (float)$latest['price'] : (float)($m['last_price'] ?? $m['base_price']);
                $basePrice = max(0.0001, (float)$m['base_price']);
                $stepVol = max(0.000001, (float)$m['volatility']) * $volMult;
                $annVol = max(0.005, (float)($m['annualized_vol'] ?? 0.25)) * $volMult;
                $newPrice = $this->generateNextGbmPrice($currentPrice, $basePrice, $stepVol, $annVol, $cadenceMs, $digits);
                $this->displayedPrice[$sym] = $newPrice;
            } else {
                continue;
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

    public function ingestFinnhubTick(string $providerSymbol, float $price, int $tsMs): void
    {
        if (isset($this->globalSettings['cfds_enabled']) && (int)$this->globalSettings['cfds_enabled'] !== 1) {
            return;
        }
        $key = strtoupper(trim($providerSymbol));
        if (empty($this->providerMap[$key])) {
            return;
        }

        $nowMs = (int)round(microtime(true) * 1000);
        $this->finnhubLastGlobalTickMs = $nowMs;
        if ($this->finnhubAliveSinceMs === 0) {
            $this->finnhubAliveSinceMs = $nowMs;
        }

        $this->recordExternalQuoteForProviderKey($key, 'finnhub', $price, $tsMs, $nowMs);
    }

    public function ingestBinanceTick(string $providerSymbol, float $price, int $tsMs): void
    {
        if (isset($this->globalSettings['cfds_enabled']) && (int)$this->globalSettings['cfds_enabled'] !== 1) {
            return;
        }
        $key = strtoupper(trim($providerSymbol));
        if (empty($this->providerMap[$key])) {
            return;
        }

        $nowMs = (int)round(microtime(true) * 1000);
        $this->recordExternalQuoteForProviderKey($key, 'binance', $price, $tsMs, $nowMs);
    }

    private function recordExternalQuoteForProviderKey(
        string $key,
        string $expectedFeed,
        float $price,
        int $tsMs,
        int $nowMs
    ): void {
        foreach ($this->providerMap[$key] as $sym) {
            if (!isset($this->markets[$sym])) {
                continue;
            }
            $m = &$this->markets[$sym];
            if (($m['feed_source'] ?? '') !== $expectedFeed) {
                continue;
            }
            if (isset($m['is_active']) && (int)$m['is_active'] !== 1) {
                continue;
            }
            if (strtolower(trim((string)($m['schedule_override'] ?? 'auto'))) === 'force_closed') {
                continue;
            }

            $digits = (int)($m['digits'] ?? 2);
            $rounded = round($price, $digits);
            if ($rounded <= 0) {
                continue;
            }

            $this->externalLatestQuote[$sym] = [
                'price'        => $rounded,
                'tsMs'         => $tsMs > 0 ? $tsMs : $nowMs,
                'receivedAtMs' => $nowMs,
            ];

            if (!isset($this->reanchored[$sym])) {
                $this->reanchored[$sym] = true;
                $didReanchor = $this->candles->reanchorSymbolIfDiverged(
                    $sym,
                    $rounded,
                    $digits,
                    (float)($m['volatility'] ?? 0.25),
                    (int)($m['tick_interval_ms'] ?? 1000),
                    $nowMs
                );
                if ($didReanchor) {
                    $this->displayedPrice[$sym] = $rounded;
                    $m['last_price'] = $rounded;
                }
            }
        }
        unset($m);
    }

    private function computeSmoothedExternalPrice(
        string $sym,
        float $target,
        array $m,
        int $digits,
        float $volMult
    ): float {
        $pipSize = max(0.00001, (float)($m['pip_size'] ?? (1 / pow(10, $digits))));
        $spread = max($pipSize * 2.0, (float)($m['spread'] ?? ($pipSize * 2.0)));
        $stepVol = max($pipSize, (float)($m['volatility'] ?? $pipSize)) * $volMult;
        $latest = $this->candles->getLatestTick($sym);
        $current = (isset($this->displayedPrice[$sym]) && $this->displayedPrice[$sym] > 0)
            ? (float)$this->displayedPrice[$sym]
            : ($latest ? (float)$latest['price'] : $target);

        $diff = $target - $current;
        $band = max($pipSize * 3.0, min($spread * 0.35, $stepVol * 0.80));

        $u1 = max(1e-7, mt_rand(1, 999999) / 1000000.0);
        $u2 = mt_rand(1, 999999) / 1000000.0;
        $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);

        if (abs($diff) > $band) {
            $step = $diff * 0.28;
            $jitterCap = min($band * 0.55, abs($diff) * 0.25);
            $next = $current + $step + ($z * $jitterCap);
            $lowBound = max($pipSize, min($current, $target) - $band * 0.40);
            $highBound = max($current, $target) + $band * 0.40;
            $next = max($lowBound, min($highBound, $next));
        } else {
            $next = $current + ($diff * 0.30) + ($z * $band * 0.58);
            $lowBound = max($pipSize, $target - $band);
            $highBound = $target + $band;
            $next = max($lowBound, min($highBound, $next));
        }

        $newPrice = round(max($pipSize, $next), $digits);
        if (abs($newPrice - $current) < ($pipSize * 0.5)) {
            $nudgeDir = ($current <= $target) ? 1.0 : -1.0;
            $candidate = round(max($pipSize, $current + ($nudgeDir * $pipSize)), $digits);
            $lowBound = max($pipSize, round($target - $band, $digits));
            $highBound = round($target + $band, $digits);
            if ($candidate > $highBound || $candidate < $lowBound) {
                $candidate = round(max($pipSize, $current - ($nudgeDir * $pipSize)), $digits);
            }
            if (abs($candidate - $current) >= ($pipSize * 0.5)) {
                $newPrice = $candidate;
            }
        }

        $this->displayedPrice[$sym] = $newPrice;
        return $newPrice;
    }

    private function generateNextGbmPrice(
        float $currentPrice,
        float $basePrice,
        float $stepVol,
        float $annVol,
        int $cadenceMs,
        int $digits
    ): float {
        $u1 = max(1e-7, mt_rand(1, 999999) / 1000000.0);
        $u2 = mt_rand(1, 999999) / 1000000.0;
        $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);

        $dtSec = max(0.20, $cadenceMs / 1000.0);
        $sigma = $stepVol * sqrt($dtSec);
        $devRatio = ($currentPrice - $basePrice) / max(0.0001, $basePrice);
        $meanRevert = -$devRatio * 0.004 * $stepVol * max(0.25, $annVol);

        $next = $currentPrice + ($sigma * $z) + $meanRevert;
        $minFloor = pow(10, -max(2, $digits));
        return round(max($minFloor, $next), $digits);
    }
}
