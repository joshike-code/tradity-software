<?php

use Phinx\Migration\AbstractMigration;

class CreateOptionsTradeSystem extends AbstractMigration
{
    public function up()
    {
        // 1. Align accounts.balance precision with users.wallet_balance & options_transactions.balance
        if ($this->hasTable('accounts')) {
            $accounts = $this->table('accounts');
            if ($accounts->hasColumn('balance')) {
                $accounts->changeColumn('balance', 'decimal', [
                    'precision' => 15,
                    'scale'     => 2,
                    'null'      => false,
                    'default'   => '0.00',
                ])->update();
            }
        }

        // 2. Global Options Trade Settings (single-row admin config)
        if (!$this->hasTable('options_settings')) {
            $this->table('options_settings')
                ->addColumn('options_enabled', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('default_payout_rate', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '0.9500'])
                ->addColumn('default_allow_equals_payout_rate', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '0.9000'])
                ->addColumn('default_min_stake', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.35'])
                ->addColumn('default_max_stake', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '5000.00'])
                ->addColumn('default_max_payout', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '10000.00'])
                ->addColumn('max_open_contracts_per_user', 'integer', ['null' => false, 'default' => 25])
                ->addColumn('early_sell_enabled', 'boolean', ['null' => false, 'default' => 0])
                ->addColumn('respect_market_hours', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('global_volatility_multiplier', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '1.0000'])
                ->addColumn('tick_speed_multiplier', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '1.0000'])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->create();

            $this->execute("
                INSERT INTO options_settings
                    (id, options_enabled, default_payout_rate, default_allow_equals_payout_rate, default_min_stake, default_max_stake, default_max_payout, max_open_contracts_per_user, early_sell_enabled, respect_market_hours, global_volatility_multiplier, tick_speed_multiplier)
                VALUES
                    (1, 1, 0.9500, 0.9000, 0.35, 5000.00, 10000.00, 25, 0, 1, 1.0000, 1.0000)
                ON DUPLICATE KEY UPDATE id = id
            ");
        }

        // 3. Server-side Options Markets Catalog (replaces frontend marketList.js)
        if (!$this->hasTable('options_markets')) {
            $this->table('options_markets')
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('group_name', 'string', ['limit' => 80, 'null' => false])
                ->addColumn('category', 'string', ['limit' => 60, 'null' => false])
                ->addColumn('feed_source', 'enum', ['values' => ['synthetic', 'finnhub', 'derived_basket'], 'null' => false, 'default' => 'synthetic'])
                ->addColumn('provider_symbol', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('base_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('last_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('digits', 'integer', ['null' => false, 'default' => 2])
                ->addColumn('volatility', 'decimal', ['precision' => 12, 'scale' => 6, 'null' => false, 'default' => '0.150000'])
                ->addColumn('annualized_vol', 'decimal', ['precision' => 10, 'scale' => 4, 'null' => false, 'default' => '0.2500'])
                ->addColumn('tick_interval_ms', 'integer', ['null' => false, 'default' => 2000])
                ->addColumn('payout_rate', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '0.9500'])
                ->addColumn('allow_equals', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('allow_equals_payout_rate', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '0.9000'])
                ->addColumn('min_stake', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.35'])
                ->addColumn('max_stake', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '5000.00'])
                ->addColumn('max_payout', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '10000.00'])
                ->addColumn('durations_json', 'text', ['null' => false])
                ->addColumn('is_24_7', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('market_hours_profile', 'string', ['limit' => 32, 'null' => false, 'default' => '24_7'])
                ->addColumn('custom_hours_json', 'text', ['null' => true, 'default' => null])
                ->addColumn('schedule_override', 'enum', ['values' => ['auto', 'force_open', 'force_closed'], 'null' => false, 'default' => 'auto'])
                ->addColumn('is_active', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['symbol'], ['unique' => true, 'name' => 'uniq_options_markets_symbol'])
                ->addIndex(['category', 'group_name', 'sort_order'], ['name' => 'idx_options_markets_cat_sort'])
                ->create();

            $this->seedOptionsMarkets();
        }

        // 4. Authoritative Options Contracts Ledger (Open + Closed Trades)
        if (!$this->hasTable('options_contracts')) {
            $this->table('options_contracts', ['id' => false, 'primary_key' => ['id']])
                ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                ->addColumn('contract_id', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('user_id', 'integer', ['null' => false, 'signed' => false])
                ->addColumn('account', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('account_type', 'enum', ['values' => ['demo', 'real'], 'null' => false, 'default' => 'demo'])
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('market_name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('direction', 'enum', ['values' => ['Rise', 'Fall'], 'null' => false])
                ->addColumn('trade_mode', 'enum', ['values' => ['manual', 'auto'], 'null' => false, 'default' => 'manual'])
                ->addColumn('allow_equals', 'boolean', ['null' => false, 'default' => 0])
                ->addColumn('stake', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false])
                ->addColumn('payout_rate', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false])
                ->addColumn('potential_payout', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false])
                ->addColumn('payout', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.00'])
                ->addColumn('pnl', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.00'])
                ->addColumn('entry_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('exit_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('entry_time', 'biginteger', ['null' => false, 'signed' => false])
                ->addColumn('exit_time', 'biginteger', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('duration_unit', 'enum', ['values' => ['ticks', 'seconds', 'minutes', 'hours'], 'null' => false])
                ->addColumn('duration_value', 'integer', ['null' => false, 'signed' => false])
                ->addColumn('duration_seconds', 'integer', ['null' => false, 'signed' => false])
                ->addColumn('total_ticks', 'integer', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('ticks_elapsed', 'integer', ['null' => false, 'signed' => false, 'default' => 0])
                ->addColumn('expires_at_ms', 'biginteger', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('status', 'enum', ['values' => ['open', 'won', 'lost', 'sold'], 'null' => false, 'default' => 'open'])
                ->addColumn('close_reason', 'enum', ['values' => ['expiry', 'early_sell', 'admin'], 'null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('closed_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['contract_id'], ['unique' => true, 'name' => 'uniq_options_contracts_cid'])
                ->addIndex(['user_id', 'account', 'status', 'created_at'], ['name' => 'idx_oc_user_acc_status'])
                ->addIndex(['status', 'expires_at_ms'], ['name' => 'idx_oc_status_expiry'])
                ->addIndex(['symbol', 'status'], ['name' => 'idx_oc_symbol_status'])
                ->create();
        }

        // 5. Persistent 1m Options Candles Table for Chart History Continuity
        if (!$this->hasTable('options_candles')) {
            $this->table('options_candles', ['id' => false, 'primary_key' => ['symbol', 'bucket_ms']])
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('bucket_ms', 'biginteger', ['null' => false, 'signed' => false])
                ->addColumn('open', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('high', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('low', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('close', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('tick_count', 'integer', ['null' => false, 'signed' => false, 'default' => 0])
                ->addIndex(['bucket_ms'], ['name' => 'idx_options_candles_bucket'])
                ->create();
        }
    }

    private function seedOptionsMarkets(): void
    {
        $volDurations = json_encode([
            ['rangeStart' => 1, 'rangeEnd' => 10, 'unit' => 'ticks', 'quickPicks' => ['1 tick', '2 ticks', '4 ticks', '6 ticks', '7 ticks', '10 ticks']],
            ['rangeStart' => 15, 'rangeEnd' => 60, 'unit' => 'seconds', 'quickPicks' => ['15 sec', '20 sec', '25 sec', '30 sec', '40 sec', '45 sec']],
            ['rangeStart' => 1, 'rangeEnd' => 60, 'unit' => 'minutes', 'quickPicks' => ['2 min', '5 min', '10 min', '20 min', '30 min', '40 min']],
            ['rangeStart' => 1, 'rangeEnd' => 24, 'unit' => 'hours', 'quickPicks' => ['1 hr', '2 hr', '4 hr', '8 hr', '12 hr', '24 hr']],
        ]);
        $stdMinHourDurations = json_encode([
            ['rangeStart' => 15, 'rangeEnd' => 60, 'unit' => 'minutes', 'quickPicks' => ['15 min', '20 min', '25 min', '30 min', '40 min', '45 min']],
            ['rangeStart' => 1, 'rangeEnd' => 24, 'unit' => 'hours', 'quickPicks' => ['1 hr', '2 hr', '4 hr', '8 hr', '12 hr', '24 hr']],
        ]);
        $metalsDurations = json_encode([
            ['rangeStart' => 5, 'rangeEnd' => 60, 'unit' => 'minutes', 'quickPicks' => ['5 min', '10 min', '15 min', '20 min', '30 min', '45 min']],
            ['rangeStart' => 1, 'rangeEnd' => 24, 'unit' => 'hours', 'quickPicks' => ['1 hr', '2 hr', '4 hr', '8 hr', '12 hr', '24 hr']],
        ]);

        $markets = [
            // Volatility Indices (Derived, Synthetic 24/7)
            ['1HZ10V', 'Volatility 10 (1s) Index', 'Volatility Indices', 'Derived', 'synthetic', null, 6542.50, 2, 0.250000, 0.1000, 1000, 1, $volDurations, 1, '24_7'],
            ['R_25', 'Volatility 25 Index', 'Volatility Indices', 'Derived', 'synthetic', null, 1845.20, 2, 0.320000, 0.2500, 2000, 1, $volDurations, 1, '24_7'],
            ['1HZ50V', 'Volatility 50 (1s) Index', 'Volatility Indices', 'Derived', 'synthetic', null, 3920.80, 2, 0.720000, 0.5000, 1000, 1, $volDurations, 1, '24_7'],
            ['R_50', 'Volatility 50 Index', 'Volatility Indices', 'Derived', 'synthetic', null, 215.4000, 4, 0.085000, 0.5000, 2000, 1, $volDurations, 1, '24_7'],
            ['R_100', 'Volatility 100 Index', 'Volatility Indices', 'Derived', 'synthetic', null, 1420.60, 2, 1.350000, 1.0000, 2000, 1, $volDurations, 1, '24_7'],
            ['1HZ15V', 'Volatility 15 (1s) Index', 'Volatility Indices', 'Derived', 'synthetic', null, 4110.25, 2, 0.280000, 0.1500, 1000, 1, $volDurations, 1, '24_7'],
            ['1HZ30V', 'Volatility 30 (1s) Index', 'Volatility Indices', 'Derived', 'synthetic', null, 5240.90, 2, 0.480000, 0.3000, 1000, 1, $volDurations, 1, '24_7'],
            ['1HZ75V', 'Volatility 75 (1s) Index', 'Volatility Indices', 'Derived', 'synthetic', null, 7850.15, 2, 1.150000, 0.7500, 1000, 1, $volDurations, 1, '24_7'],
            ['R_75', 'Volatility 75 Index', 'Volatility Indices', 'Derived', 'synthetic', null, 198420.50, 2, 42.000000, 0.7500, 2000, 1, $volDurations, 1, '24_7'],

            // Forex basket (Derived, Synthetic/Basket)
            ['WLDUSD', 'USD Basket', 'Forex basket', 'Derived', 'derived_basket', null, 3412.50, 2, 0.450000, 0.1400, 2000, 1, $stdMinHourDurations, 1, '24_7'],
            ['WLDEUR', 'EUR Basket', 'Forex basket', 'Derived', 'derived_basket', null, 4180.20, 2, 0.400000, 0.1400, 2000, 1, $stdMinHourDurations, 1, '24_7'],
            ['WLDGBP', 'GBP Basket', 'Forex basket', 'Derived', 'derived_basket', null, 5230.80, 2, 0.500000, 0.1500, 2000, 1, $stdMinHourDurations, 1, '24_7'],
            ['WLDAUD', 'AUD Basket', 'Forex basket', 'Derived', 'derived_basket', null, 2980.10, 2, 0.350000, 0.1300, 2000, 1, $stdMinHourDurations, 1, '24_7'],

            // Major pairs (Forex, Finnhub)
            ['frxUSDCHF', 'USD/CHF', 'Major pairs', 'Forex', 'finnhub', 'OANDA:USD_CHF', 0.86650, 5, 0.000120, 0.0800, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxAUDJPY', 'AUD/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:AUD_JPY', 100.240, 3, 0.025000, 0.1000, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxUSDJPY', 'USD/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:USD_JPY', 152.420, 3, 0.028000, 0.0950, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURGBP', 'EUR/GBP', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_GBP', 0.83520, 5, 0.000100, 0.0700, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxGBPJPY', 'GBP/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:GBP_JPY', 197.850, 3, 0.036000, 0.1100, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURCHF', 'EUR/CHF', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_CHF', 0.93980, 5, 0.000110, 0.0750, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURAUD', 'EUR/AUD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_AUD', 1.64800, 5, 0.000220, 0.0900, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURUSD', 'EUR/USD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_USD', 1.08450, 5, 0.000140, 0.0850, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxUSDCAD', 'USD/CAD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:USD_CAD', 1.38920, 5, 0.000140, 0.0800, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURJPY', 'EUR/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_JPY', 165.300, 3, 0.030000, 0.0950, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxGBPAUD', 'GBP/AUD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:GBP_AUD', 1.97200, 5, 0.000260, 0.1000, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxAUDUSD', 'AUD/USD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:AUD_USD', 0.65820, 5, 0.000110, 0.0900, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURCAD', 'EUR/CAD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_CAD', 1.50650, 5, 0.000180, 0.0850, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxGBPUSD', 'GBP/USD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:GBP_USD', 1.29820, 5, 0.000180, 0.0900, 2000, 1, $stdMinHourDurations, 0, 'forex'],

            // Minor pairs (Forex, Finnhub) — fixed GBP/CHF & NZD/JPY symbols
            ['frxGBPCHF', 'GBP/CHF', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:GBP_CHF', 1.12450, 5, 0.000160, 0.0900, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxUSDMXN', 'USD/MXN', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:USD_MXN', 19.8500, 4, 0.003500, 0.1300, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxAUDCHF', 'AUD/CHF', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:AUD_CHF', 0.57040, 5, 0.000120, 0.0950, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxNZDJPY', 'NZD/JPY', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:NZD_JPY', 91.450, 3, 0.024000, 0.1050, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxUSDPLN', 'USD/PLN', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:USD_PLN', 4.0250, 4, 0.001200, 0.1150, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxGBPCAD', 'GBP/CAD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:GBP_CAD', 1.80300, 5, 0.000220, 0.0950, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxAUDNZD', 'AUD/NZD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:AUD_NZD', 1.09650, 5, 0.000120, 0.0650, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxEURNZD', 'EUR/NZD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:EUR_NZD', 1.80720, 5, 0.000240, 0.0950, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxGBPNZD', 'GBP/NZD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:GBP_NZD', 2.16280, 5, 0.000280, 0.1050, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxAUDCAD', 'AUD/CAD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:AUD_CAD', 0.91440, 5, 0.000140, 0.0850, 2000, 1, $stdMinHourDurations, 0, 'forex'],
            ['frxNZDUSD', 'NZD/USD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:NZD_USD', 0.60010, 5, 0.000110, 0.0950, 2000, 1, $stdMinHourDurations, 0, 'forex'],

            // American indices (Stocks & indices, Finnhub)
            ['OTC_NDX', 'US Tech 100', 'American indices', 'Stocks & indices', 'finnhub', 'OANDA:NAS100_USD', 20340.00, 2, 3.800000, 0.1800, 2000, 0, $stdMinHourDurations, 0, 'us_indices'],
            ['OTC_DJI', 'Wall Street 30', 'American indices', 'Stocks & indices', 'finnhub', 'OANDA:US30_USD', 42180.00, 2, 5.500000, 0.1400, 2000, 0, $stdMinHourDurations, 0, 'us_indices'],
            ['OTC_SPC', 'US 500', 'American indices', 'Stocks & indices', 'finnhub', 'OANDA:SPX500_USD', 5812.50, 2, 1.200000, 0.1500, 2000, 0, $stdMinHourDurations, 0, 'us_indices'],

            // Asian indices (Stocks & indices, Finnhub)
            ['OTC_N225', 'Japan 225', 'Asian indices', 'Stocks & indices', 'finnhub', 'OANDA:JP225_USD', 38800.00, 2, 4.500000, 0.1700, 2000, 0, $stdMinHourDurations, 0, 'asia_indices'],
            ['OTC_HSI', 'Hong Kong 50', 'Asian indices', 'Stocks & indices', 'finnhub', 'OANDA:HK33_HKD', 20450.00, 2, 3.600000, 0.2100, 2000, 0, $stdMinHourDurations, 0, 'asia_indices'],
            ['OTC_AS51', 'Australia 200', 'Asian indices', 'Stocks & indices', 'finnhub', 'OANDA:AU200_AUD', 8290.00, 2, 1.500000, 0.1300, 2000, 0, $stdMinHourDurations, 0, 'asia_indices'],

            // European indices (Stocks & indices, Finnhub)
            ['OTC_GDAXI', 'Germany 40', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:DE30_EUR', 19450.00, 2, 3.200000, 0.1600, 2000, 0, $stdMinHourDurations, 0, 'eu_indices'],
            ['OTC_FTSE', 'UK 100', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:UK100_GBP', 8240.00, 2, 1.500000, 0.1300, 2000, 0, $stdMinHourDurations, 0, 'eu_indices'],
            ['OTC_SX5E', 'Euro 50', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:EU50_EUR', 4940.00, 2, 1.100000, 0.1500, 2000, 0, $stdMinHourDurations, 0, 'eu_indices'],
            ['OTC_SSMI', 'Swiss 20', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:CH20_CHF', 12080.00, 2, 1.800000, 0.1200, 2000, 0, $stdMinHourDurations, 0, 'eu_indices'],
            ['OTC_FCHI', 'France 40', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:FR40_EUR', 7520.00, 2, 1.400000, 0.1500, 2000, 0, $stdMinHourDurations, 0, 'eu_indices'],
            ['OTC_AEX', 'Netherlands 25', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:NL25_EUR', 895.00, 2, 0.320000, 0.1500, 2000, 0, $stdMinHourDurations, 0, 'eu_indices'],

            // Metals (Commodities, Finnhub)
            ['frxXPTUSD', 'Platinum/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XPT_USD', 1012.00, 2, 0.450000, 0.1900, 2000, 0, $metalsDurations, 0, 'metals'],
            ['frxXPDUSD', 'Palladium/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XPD_USD', 1120.00, 2, 0.500000, 0.2400, 2000, 0, $metalsDurations, 0, 'metals'],
            ['frxXAUUSD', 'Gold/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XAU_USD', 2748.50, 2, 0.700000, 0.1500, 2000, 0, $metalsDurations, 0, 'metals'],
            ['frxXAGUSD', 'Silver/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XAG_USD', 33.85, 2, 0.060000, 0.2200, 2000, 0, $metalsDurations, 0, 'metals'],
        ];

        $pdo = $this->getAdapter()->getConnection();
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO options_markets
                (symbol, name, group_name, category, feed_source, provider_symbol, base_price, last_price, digits, volatility, annualized_vol, tick_interval_ms, payout_rate, allow_equals, allow_equals_payout_rate, min_stake, max_stake, max_payout, durations_json, is_24_7, market_hours_profile, schedule_override, is_active, sort_order)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.9500, ?, 0.9000, 0.35, 5000.00, 10000.00, ?, ?, ?, 'auto', 1, ?)
        ");

        $sort = 1;
        foreach ($markets as $m) {
            $stmt->execute([
                $m[0], // symbol
                $m[1], // name
                $m[2], // group_name
                $m[3], // category
                $m[4], // feed_source
                $m[5], // provider_symbol
                $m[6], // base_price
                $m[6], // last_price
                $m[7], // digits
                $m[8], // volatility
                $m[9], // annualized_vol
                $m[10], // tick_interval_ms
                $m[11], // allow_equals
                $m[12], // durations_json
                $m[13], // is_24_7
                $m[14], // market_hours_profile
                $sort++,
            ]);
        }
    }

    public function down()
    {
        if ($this->hasTable('options_candles')) {
            $this->table('options_candles')->drop()->save();
        }
        if ($this->hasTable('options_contracts')) {
            $this->table('options_contracts')->drop()->save();
        }
        if ($this->hasTable('options_markets')) {
            $this->table('options_markets')->drop()->save();
        }
        if ($this->hasTable('options_settings')) {
            $this->table('options_settings')->drop()->save();
        }
        if ($this->hasTable('accounts')) {
            $accounts = $this->table('accounts');
            if ($accounts->hasColumn('balance')) {
                $accounts->changeColumn('balance', 'decimal', [
                    'precision' => 10,
                    'scale'     => 2,
                    'null'      => false,
                    'default'   => '0.00',
                ])->update();
            }
        }
    }
}
