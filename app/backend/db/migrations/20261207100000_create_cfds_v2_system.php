<?php

use Phinx\Migration\AbstractMigration;

class CreateCfdsV2System extends AbstractMigration
{
    public function up()
    {
        // 1. Ensure platform.cfds_enabled is enabled for the new v2 CFDs system
        $exists = $this->fetchRow("SELECT `key` FROM platform WHERE `key` = 'cfds_enabled'");
        if (!$exists) {
            $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('cfds_enabled', '1')");
        } else {
            $this->execute("UPDATE platform SET `value` = '1' WHERE `key` = 'cfds_enabled'");
        }

        // 2. Global CFDs Settings (single-row admin config)
        if (!$this->hasTable('cfds_settings')) {
            $this->table('cfds_settings')
                ->addColumn('cfds_enabled', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('default_leverage', 'integer', ['null' => false, 'default' => 100])
                ->addColumn('default_min_volume', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => '0.01'])
                ->addColumn('default_max_volume', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => '100.00'])
                ->addColumn('max_open_positions_per_user', 'integer', ['null' => false, 'default' => 50])
                ->addColumn('respect_market_hours', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('global_volatility_multiplier', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '1.0000'])
                ->addColumn('tick_speed_multiplier', 'decimal', ['precision' => 6, 'scale' => 4, 'null' => false, 'default' => '1.0000'])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->create();

            $this->execute("
                INSERT INTO cfds_settings
                    (id, cfds_enabled, default_leverage, default_min_volume, default_max_volume, max_open_positions_per_user, respect_market_hours, global_volatility_multiplier, tick_speed_multiplier)
                VALUES
                    (1, 1, 100, 0.01, 100.00, 50, 1, 1.0000, 1.0000)
                ON DUPLICATE KEY UPDATE id = id
            ");
        }

        // 3. Server-side CFDs Markets Catalog
        if (!$this->hasTable('cfds_markets')) {
            $this->table('cfds_markets')
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('group_name', 'string', ['limit' => 80, 'null' => false])
                ->addColumn('category', 'string', ['limit' => 60, 'null' => false])
                ->addColumn('feed_source', 'enum', ['values' => ['binance', 'finnhub', 'synthetic'], 'null' => false, 'default' => 'finnhub'])
                ->addColumn('provider_symbol', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('quote_currency', 'string', ['limit' => 12, 'null' => false, 'default' => 'USD'])
                ->addColumn('base_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('last_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('digits', 'integer', ['null' => false, 'default' => 2])
                ->addColumn('pip_size', 'decimal', ['precision' => 12, 'scale' => 6, 'null' => false, 'default' => '0.010000'])
                ->addColumn('contract_size', 'integer', ['null' => false, 'default' => 1])
                ->addColumn('spread', 'decimal', ['precision' => 12, 'scale' => 6, 'null' => false, 'default' => '0.010000'])
                ->addColumn('leverage', 'integer', ['null' => false, 'default' => 100])
                ->addColumn('commission_rate', 'decimal', ['precision' => 8, 'scale' => 4, 'null' => false, 'default' => '0.1500'])
                ->addColumn('swap_long', 'decimal', ['precision' => 10, 'scale' => 4, 'null' => false, 'default' => '0.0000'])
                ->addColumn('swap_short', 'decimal', ['precision' => 10, 'scale' => 4, 'null' => false, 'default' => '0.0000'])
                ->addColumn('min_volume', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => '0.01'])
                ->addColumn('max_volume', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => '100.00'])
                ->addColumn('volatility', 'decimal', ['precision' => 12, 'scale' => 6, 'null' => false, 'default' => '0.150000'])
                ->addColumn('annualized_vol', 'decimal', ['precision' => 10, 'scale' => 4, 'null' => false, 'default' => '0.2500'])
                ->addColumn('tick_interval_ms', 'integer', ['null' => false, 'default' => 1000])
                ->addColumn('is_24_7', 'boolean', ['null' => false, 'default' => 0])
                ->addColumn('market_hours_profile', 'string', ['limit' => 32, 'null' => false, 'default' => 'forex'])
                ->addColumn('custom_hours_json', 'text', ['null' => true, 'default' => null])
                ->addColumn('schedule_override', 'enum', ['values' => ['auto', 'force_open', 'force_closed'], 'null' => false, 'default' => 'auto'])
                ->addColumn('is_active', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['symbol'], ['unique' => true, 'name' => 'uniq_cfds_markets_symbol'])
                ->addIndex(['category', 'group_name', 'sort_order'], ['name' => 'idx_cfds_markets_cat_sort'])
                ->create();

            $this->seedCfdsMarkets();
        }

        // 4. Authoritative CFDs Positions & Pending Orders Ledger
        if (!$this->hasTable('cfds_positions')) {
            $this->table('cfds_positions', ['id' => false, 'primary_key' => ['id']])
                ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                ->addColumn('position_id', 'string', ['limit' => 40, 'null' => false])
                ->addColumn('user_id', 'integer', ['null' => false, 'signed' => false])
                ->addColumn('account', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('account_type', 'enum', ['values' => ['demo', 'real'], 'null' => false, 'default' => 'demo'])
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('market_name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('digits', 'integer', ['null' => false, 'default' => 2])
                ->addColumn('side', 'enum', ['values' => ['buy', 'sell'], 'null' => false])
                ->addColumn('order_type', 'enum', ['values' => ['market', 'limit', 'stop'], 'null' => false, 'default' => 'market'])
                ->addColumn('volume', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
                ->addColumn('initial_volume', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
                ->addColumn('leverage', 'integer', ['null' => false, 'default' => 100])
                ->addColumn('contract_size', 'integer', ['null' => false, 'default' => 1])
                ->addColumn('margin', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false])
                ->addColumn('fees', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.00'])
                ->addColumn('swap', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.00'])
                ->addColumn('trigger_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('entry_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('exit_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('stop_loss', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('take_profit', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('pnl', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.00'])
                ->addColumn('payout', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => false, 'default' => '0.00'])
                ->addColumn('status', 'enum', ['values' => ['pending', 'open', 'closed', 'cancelled'], 'null' => false, 'default' => 'open'])
                ->addColumn('close_reason', 'string', ['limit' => 80, 'null' => true, 'default' => null])
                ->addColumn('parent_position_id', 'string', ['limit' => 40, 'null' => true, 'default' => null])
                ->addColumn('opened_at_ms', 'biginteger', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('closed_at_ms', 'biginteger', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('closed_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['position_id'], ['unique' => true, 'name' => 'uniq_cfds_positions_pid'])
                ->addIndex(['user_id', 'account', 'status', 'created_at'], ['name' => 'idx_cfds_pos_user_acc_status'])
                ->addIndex(['symbol', 'status'], ['name' => 'idx_cfds_pos_symbol_status'])
                ->addIndex(['account', 'symbol', 'status'], ['name' => 'idx_cfds_pos_acc_sym_status'])
                ->create();
        }

        // 5. Persistent 1m CFDs Base Candles Table
        if (!$this->hasTable('cfds_candles')) {
            $this->table('cfds_candles', ['id' => false, 'primary_key' => ['symbol', 'bucket_ms']])
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('bucket_ms', 'biginteger', ['null' => false, 'signed' => false])
                ->addColumn('open', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('high', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('low', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('close', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('tick_count', 'integer', ['null' => false, 'signed' => false, 'default' => 0])
                ->addIndex(['bucket_ms'], ['name' => 'idx_cfds_candles_bucket'])
                ->create();
        }

        // 6. Advanced CFDs Chart & Price Alteration Rules Table
        if (!$this->hasTable('cfds_alters')) {
            $this->table('cfds_alters', ['id' => false, 'primary_key' => ['id']])
                ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                ->addColumn('alter_id', 'string', ['limit' => 40, 'null' => false])
                ->addColumn('scope', 'enum', ['values' => ['all_real', 'all_demo', 'account_real', 'account_demo', 'position'], 'null' => false])
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('account', 'string', ['limit' => 100, 'null' => true, 'default' => null])
                ->addColumn('user_id', 'integer', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('position_id', 'string', ['limit' => 40, 'null' => true, 'default' => null])
                ->addColumn('start_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('target_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('target_pnl', 'decimal', ['precision' => 15, 'scale' => 2, 'null' => true, 'default' => null])
                ->addColumn('duration_sec', 'integer', ['null' => false, 'default' => 60])
                ->addColumn('hold_sec', 'integer', ['null' => false, 'default' => 0])
                ->addColumn('revert_sec', 'integer', ['null' => false, 'default' => 20])
                ->addColumn('curve_style', 'enum', ['values' => ['organic', 'live_overlay', 'smooth'], 'null' => false, 'default' => 'organic'])
                ->addColumn('volatility_scale', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => false, 'default' => '1.00'])
                ->addColumn('post_action', 'enum', ['values' => ['close_and_revert', 'hold_and_revert', 'revert_immediately'], 'null' => false, 'default' => 'hold_and_revert'])
                ->addColumn('alter_chart', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('phase', 'enum', ['values' => ['active', 'holding', 'reverting', 'completed', 'cancelled'], 'null' => false, 'default' => 'active'])
                ->addColumn('started_at_ms', 'biginteger', ['null' => false, 'signed' => false])
                ->addColumn('phase_changed_at_ms', 'biginteger', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('revert_from_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('current_price', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => true, 'default' => null])
                ->addColumn('seed', 'integer', ['null' => false, 'default' => 12345])
                ->addColumn('note', 'string', ['limit' => 255, 'null' => true, 'default' => null])
                ->addColumn('created_by', 'integer', ['null' => true, 'signed' => false, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addColumn('completed_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['alter_id'], ['unique' => true, 'name' => 'uniq_cfds_alters_aid'])
                ->addIndex(['phase', 'symbol'], ['name' => 'idx_cfds_alters_phase_sym'])
                ->addIndex(['scope', 'account', 'symbol', 'phase'], ['name' => 'idx_cfds_alters_scope'])
                ->addIndex(['position_id'], ['name' => 'idx_cfds_alters_pos'])
                ->create();
        }

        // 7. Scoped Altered 1m Candles Table (persists altered chart history per scope/symbol)
        if (!$this->hasTable('cfds_altered_candles')) {
            $this->table('cfds_altered_candles', ['id' => false, 'primary_key' => ['scope_key', 'symbol', 'bucket_ms']])
                ->addColumn('scope_key', 'string', ['limit' => 120, 'null' => false])
                ->addColumn('symbol', 'string', ['limit' => 32, 'null' => false])
                ->addColumn('bucket_ms', 'biginteger', ['null' => false, 'signed' => false])
                ->addColumn('open', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('high', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('low', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('close', 'decimal', ['precision' => 18, 'scale' => 6, 'null' => false])
                ->addColumn('tick_count', 'integer', ['null' => false, 'signed' => false, 'default' => 0])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['bucket_ms'], ['name' => 'idx_cfds_alt_candles_bucket'])
                ->create();
        }
    }

    private function seedCfdsMarkets(): void
    {
        // [symbol, name, group_name, category, feed_source, provider_symbol, quote_currency, base_price, digits, pip_size, contract_size, spread, leverage, volatility, annualized_vol, is_24_7, market_hours_profile]
        $markets = [
            // Major pairs (Forex, Finnhub)
            ['frxUSDCHF', 'USD/CHF', 'Major pairs', 'Forex', 'finnhub', 'OANDA:USD_CHF', 'CHF', 0.88450, 5, 0.00010, 100000, 0.00020, 500, 0.000120, 0.0800, 0, 'forex'],
            ['frxAUDJPY', 'AUD/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:AUD_JPY', 'JPY', 100.240, 3, 0.01000, 100000, 0.02800, 500, 0.025000, 0.1000, 0, 'forex'],
            ['frxUSDJPY', 'USD/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:USD_JPY', 'JPY', 154.250, 3, 0.01000, 100000, 0.02800, 500, 0.028000, 0.0950, 0, 'forex'],
            ['frxEURGBP', 'EUR/GBP', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_GBP', 'GBP', 0.83150, 5, 0.00010, 100000, 0.00020, 500, 0.000100, 0.0700, 0, 'forex'],
            ['frxGBPJPY', 'GBP/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:GBP_JPY', 'JPY', 197.850, 3, 0.01000, 100000, 0.02800, 500, 0.036000, 0.1100, 0, 'forex'],
            ['frxEURCHF', 'EUR/CHF', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_CHF', 'CHF', 0.93100, 5, 0.00010, 100000, 0.00020, 500, 0.000110, 0.0750, 0, 'forex'],
            ['frxEURAUD', 'EUR/AUD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_AUD', 'AUD', 1.67250, 5, 0.00010, 100000, 0.00020, 500, 0.000220, 0.0900, 0, 'forex'],
            ['frxEURUSD', 'EUR/USD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_USD', 'USD', 1.08520, 5, 0.00010, 100000, 0.00020, 500, 0.000140, 0.0850, 0, 'forex'],
            ['frxUSDCAD', 'USD/CAD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:USD_CAD', 'CAD', 1.40250, 5, 0.00010, 100000, 0.00020, 500, 0.000140, 0.0800, 0, 'forex'],
            ['frxEURJPY', 'EUR/JPY', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_JPY', 'JPY', 165.300, 3, 0.01000, 100000, 0.02800, 500, 0.030000, 0.0950, 0, 'forex'],
            ['frxGBPAUD', 'GBP/AUD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:GBP_AUD', 'AUD', 1.95400, 5, 0.00010, 100000, 0.00020, 500, 0.000260, 0.1000, 0, 'forex'],
            ['frxAUDUSD', 'AUD/USD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:AUD_USD', 'USD', 0.64850, 5, 0.00010, 100000, 0.00020, 500, 0.000110, 0.0900, 0, 'forex'],
            ['frxEURCAD', 'EUR/CAD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:EUR_CAD', 'CAD', 1.52100, 5, 0.00010, 100000, 0.00020, 500, 0.000180, 0.0850, 0, 'forex'],
            ['frxGBPUSD', 'GBP/USD', 'Major pairs', 'Forex', 'finnhub', 'OANDA:GBP_USD', 'USD', 1.26850, 5, 0.00010, 100000, 0.00020, 500, 0.000180, 0.0900, 0, 'forex'],

            // Minor pairs (Forex, Finnhub)
            ['frxGBPCHF', 'GBP/CHF', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:GBP_CHF', 'CHF', 1.11950, 5, 0.00010, 100000, 0.00020, 500, 0.000160, 0.0900, 0, 'forex'],
            ['frxUSDMXN', 'USD/MXN', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:USD_MXN', 'MXN', 20.18000, 5, 0.00010, 100000, 0.00020, 500, 0.003500, 0.1300, 0, 'forex'],
            ['frxAUDCHF', 'AUD/CHF', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:AUD_CHF', 'CHF', 0.57300, 5, 0.00010, 100000, 0.00020, 500, 0.000120, 0.0950, 0, 'forex'],
            ['frxNZDJPY', 'NZD/JPY', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:NZD_JPY', 'JPY', 91.450, 3, 0.01000, 100000, 0.02800, 500, 0.024000, 0.1050, 0, 'forex'],
            ['frxUSDPLN', 'USD/PLN', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:USD_PLN', 'PLN', 4.05000, 5, 0.00010, 100000, 0.00020, 500, 0.001200, 0.1150, 0, 'forex'],
            ['frxGBPCAD', 'GBP/CAD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:GBP_CAD', 'CAD', 1.77850, 5, 0.00010, 100000, 0.00020, 500, 0.000220, 0.0950, 0, 'forex'],
            ['frxAUDNZD', 'AUD/NZD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:AUD_NZD', 'NZD', 1.09650, 5, 0.00010, 100000, 0.00020, 500, 0.000120, 0.0650, 0, 'forex'],
            ['frxEURNZD', 'EUR/NZD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:EUR_NZD', 'NZD', 1.83200, 5, 0.00010, 100000, 0.00020, 500, 0.000240, 0.0950, 0, 'forex'],
            ['frxGBPNZD', 'GBP/NZD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:GBP_NZD', 'NZD', 2.14200, 5, 0.00010, 100000, 0.00020, 500, 0.000280, 0.1050, 0, 'forex'],
            ['frxAUDCAD', 'AUD/CAD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:AUD_CAD', 'CAD', 0.91050, 5, 0.00010, 100000, 0.00020, 500, 0.000140, 0.0850, 0, 'forex'],
            ['frxNZDUSD', 'NZD/USD', 'Minor pairs', 'Forex', 'finnhub', 'OANDA:NZD_USD', 'USD', 0.59150, 5, 0.00010, 100000, 0.00020, 500, 0.000110, 0.0950, 0, 'forex'],

            // Cryptocurrencies (Binance 24/7)
            ['cryBTCUSD', 'BTC/USD', 'Cryptocurrencies', 'Cryptocurrencies', 'binance', 'btcusdt', 'USD', 92450.00, 2, 0.010000, 1, 33.280000, 100, 14.000000, 0.4500, 1, '24_7'],
            ['cryETHUSD', 'ETH/USD', 'Cryptocurrencies', 'Cryptocurrencies', 'binance', 'ethusdt', 'USD', 3420.50, 2, 0.010000, 1, 1.230000, 100, 1.400000, 0.5000, 1, '24_7'],

            // American indices (Finnhub)
            ['OTC_NDX', 'US Tech 100', 'American indices', 'Stocks & indices', 'finnhub', 'OANDA:NAS100_USD', 'USD', 21450.00, 2, 0.010000, 1, 7.720000, 100, 3.800000, 0.1800, 0, 'us_indices'],
            ['OTC_DJI', 'Wall Street 30', 'American indices', 'Stocks & indices', 'finnhub', 'OANDA:US30_USD', 'USD', 44280.00, 2, 0.010000, 1, 15.940000, 100, 5.500000, 0.1400, 0, 'us_indices'],
            ['OTC_SPC', 'US 500', 'American indices', 'Stocks & indices', 'finnhub', 'OANDA:SPX500_USD', 'USD', 6045.00, 2, 0.010000, 1, 2.180000, 100, 1.200000, 0.1500, 0, 'us_indices'],

            // Asian indices (Finnhub)
            ['OTC_N225', 'Japan 225', 'Asian indices', 'Stocks & indices', 'finnhub', 'OANDA:JP225_USD', 'JPY', 39150.00, 2, 0.010000, 1, 14.090000, 100, 4.500000, 0.1700, 0, 'asia_indices'],
            ['OTC_HSI', 'Hong Kong 50', 'Asian indices', 'Stocks & indices', 'finnhub', 'OANDA:HK33_HKD', 'HKD', 19850.00, 2, 0.010000, 1, 7.150000, 100, 3.600000, 0.2100, 0, 'asia_indices'],
            ['OTC_AS51', 'Australia 200', 'Asian indices', 'Stocks & indices', 'finnhub', 'OANDA:AU200_AUD', 'AUD', 8420.00, 2, 0.010000, 1, 3.030000, 100, 1.500000, 0.1300, 0, 'asia_indices'],

            // European indices (Finnhub)
            ['OTC_GDAXI', 'Germany 40', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:DE30_EUR', 'EUR', 20120.00, 2, 0.010000, 1, 7.240000, 100, 3.200000, 0.1600, 0, 'eu_indices'],
            ['OTC_FTSE', 'UK 100', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:UK100_GBP', 'GBP', 8310.00, 2, 0.010000, 1, 2.990000, 100, 1.500000, 0.1300, 0, 'eu_indices'],
            ['OTC_SX5E', 'Euro 50', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:EU50_EUR', 'EUR', 4950.00, 2, 0.010000, 1, 1.780000, 100, 1.100000, 0.1500, 0, 'eu_indices'],
            ['OTC_SSMI', 'Swiss 20', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:CH20_CHF', 'CHF', 11820.00, 2, 0.010000, 1, 4.260000, 100, 1.800000, 0.1200, 0, 'eu_indices'],
            ['OTC_FCHI', 'France 40', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:FR40_EUR', 'EUR', 7420.00, 2, 0.010000, 1, 2.670000, 100, 1.400000, 0.1500, 0, 'eu_indices'],
            ['OTC_AEX', 'Netherlands 25', 'European indices', 'Stocks & indices', 'finnhub', 'OANDA:NL25_EUR', 'EUR', 895.00, 2, 0.010000, 10, 0.320000, 100, 0.320000, 0.1500, 0, 'eu_indices'],

            // Metals (Commodities, Finnhub)
            ['frxXPTUSD', 'Platinum/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XPT_USD', 'USD', 965.50, 2, 0.010000, 10, 0.350000, 100, 0.450000, 0.1900, 0, 'metals'],
            ['frxXPDUSD', 'Palladium/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XPD_USD', 'USD', 985.00, 2, 0.010000, 10, 0.350000, 100, 0.500000, 0.2400, 0, 'metals'],
            ['frxXAUUSD', 'Gold/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XAU_USD', 'USD', 2642.80, 2, 0.010000, 1, 0.950000, 100, 0.700000, 0.1500, 0, 'metals'],
            ['frxXAGUSD', 'Silver/USD', 'Metals', 'Commodities', 'finnhub', 'OANDA:XAG_USD', 'USD', 31.45, 2, 0.010000, 10, 0.020000, 100, 0.060000, 0.2200, 0, 'metals'],
        ];

        $pdo = $this->getAdapter()->getConnection();
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO cfds_markets
                (symbol, name, group_name, category, feed_source, provider_symbol, quote_currency, base_price, last_price, digits, pip_size, contract_size, spread, leverage, commission_rate, swap_long, swap_short, min_volume, max_volume, volatility, annualized_vol, tick_interval_ms, is_24_7, market_hours_profile, schedule_override, is_active, sort_order)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.1500, 0.0000, 0.0000, 0.01, 100.00, ?, ?, 1000, ?, ?, 'auto', 1, ?)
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
                $m[6], // quote_currency
                $m[7], // base_price
                $m[7], // last_price
                $m[8], // digits
                $m[9], // pip_size
                $m[10], // contract_size
                $m[11], // spread
                $m[12], // leverage
                $m[13], // volatility
                $m[14], // annualized_vol
                $m[15], // is_24_7
                $m[16], // market_hours_profile
                $sort++,
            ]);
        }
    }

    public function down()
    {
        if ($this->hasTable('cfds_altered_candles')) {
            $this->table('cfds_altered_candles')->drop()->save();
        }
        if ($this->hasTable('cfds_alters')) {
            $this->table('cfds_alters')->drop()->save();
        }
        if ($this->hasTable('cfds_candles')) {
            $this->table('cfds_candles')->drop()->save();
        }
        if ($this->hasTable('cfds_positions')) {
            $this->table('cfds_positions')->drop()->save();
        }
        if ($this->hasTable('cfds_markets')) {
            $this->table('cfds_markets')->drop()->save();
        }
        if ($this->hasTable('cfds_settings')) {
            $this->table('cfds_settings')->drop()->save();
        }
    }
}
