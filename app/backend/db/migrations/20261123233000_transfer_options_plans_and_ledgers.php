<?php

use Phinx\Migration\AbstractMigration;

class TransferOptionsPlansAndLedgers extends AbstractMigration
{
    public function up()
    {
        // 1. Track active Options account separately from CFDs (users.current_account)
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            if (!$users->hasColumn('current_options_account')) {
                $users->addColumn('current_options_account', 'string', [
                    'limit'   => 200,
                    'null'    => true,
                    'default' => null,
                    'after'   => 'current_account',
                ])->update();
            }
        }

        // 2. Human-readable description column on payments table (for internal transfers & gateway labels)
        if ($this->hasTable('payments')) {
            $payments = $this->table('payments');
            if (!$payments->hasColumn('description')) {
                $payments->addColumn('description', 'string', [
                    'limit'   => 255,
                    'null'    => true,
                    'default' => null,
                    'after'   => 'status',
                ])->update();
            }
        }

        // 3. Admin-configurable trading/automation plans table
        if (!$this->hasTable('plans')) {
            $this->table('plans')
                ->addColumn('slug', 'string', ['limit' => 50, 'null' => false])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('description', 'text', ['null' => true])
                ->addColumn('icon', 'string', ['limit' => 255, 'null' => true])
                ->addColumn('daily_profit_min', 'decimal', ['precision' => 5, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('daily_profit_max', 'decimal', ['precision' => 5, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('max_leverage', 'integer', ['default' => 100, 'null' => false])
                ->addColumn('min_spread', 'decimal', ['precision' => 6, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('min_amount', 'decimal', ['precision' => 15, 'scale' => 2, 'default' => '1.00', 'null' => false])
                ->addColumn('duration_days', 'integer', ['default' => 30, 'null' => false])
                ->addColumn('ai_auto_trading', 'boolean', ['default' => false, 'null' => false])
                ->addColumn('managed_account', 'boolean', ['default' => false, 'null' => false])
                ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
                ->addColumn('sort_order', 'integer', ['default' => 0, 'null' => false])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['slug'], ['unique' => true, 'name' => 'uniq_plans_slug'])
                ->create();
        }

        // Seed Free, Basic, Premium, VIP plans idempotently
        $seedPlans = [
            [
                'slug'             => 'free',
                'name'             => 'Free',
                'description'      => 'Default manual trading in real account',
                'icon'             => 'static/images/free_plan.png',
                'daily_profit_min' => '0.00',
                'daily_profit_max' => '0.00',
                'max_leverage'     => 100,
                'min_spread'       => '2.50',
                'min_amount'       => '1.00',
                'duration_days'    => 0,
                'ai_auto_trading'  => 0,
                'managed_account'  => 0,
                'is_active'        => 1,
                'sort_order'       => 1,
            ],
            [
                'slug'             => 'basic',
                'name'             => 'Basic',
                'description'      => 'Starter plan for beginner traders',
                'icon'             => 'static/images/basic_plan.png',
                'daily_profit_min' => '5.00',
                'daily_profit_max' => '15.00',
                'max_leverage'     => 500,
                'min_spread'       => '0.00',
                'min_amount'       => '200.00',
                'duration_days'    => 30,
                'ai_auto_trading'  => 1,
                'managed_account'  => 1,
                'is_active'        => 1,
                'sort_order'       => 2,
            ],
            [
                'slug'             => 'premium',
                'name'             => 'Premium',
                'description'      => 'Premium plan for experienced traders',
                'icon'             => 'static/images/premium_plan.png',
                'daily_profit_min' => '8.00',
                'daily_profit_max' => '20.00',
                'max_leverage'     => 800,
                'min_spread'       => '0.00',
                'min_amount'       => '3000.00',
                'duration_days'    => 30,
                'ai_auto_trading'  => 1,
                'managed_account'  => 1,
                'is_active'        => 1,
                'sort_order'       => 3,
            ],
            [
                'slug'             => 'vip',
                'name'             => 'VIP',
                'description'      => 'Pro plan for professional traders',
                'icon'             => 'static/images/vip_plan.png',
                'daily_profit_min' => '20.00',
                'daily_profit_max' => '30.00',
                'max_leverage'     => 1000,
                'min_spread'       => '0.00',
                'min_amount'       => '10000.00',
                'duration_days'    => 30,
                'ai_auto_trading'  => 1,
                'managed_account'  => 1,
                'is_active'        => 1,
                'sort_order'       => 4,
            ],
        ];

        $adapter = $this->getAdapter();
        $pdo = $adapter->getConnection();

        $checkPlanStmt = $pdo->prepare("SELECT id FROM plans WHERE slug = ? LIMIT 1");
        $insertPlanStmt = $pdo->prepare(
            "INSERT INTO plans (slug, name, description, icon, daily_profit_min, daily_profit_max, max_leverage, min_spread, min_amount, duration_days, ai_auto_trading, managed_account, is_active, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        foreach ($seedPlans as $p) {
            $checkPlanStmt->execute([$p['slug']]);
            if (!$checkPlanStmt->fetch()) {
                $insertPlanStmt->execute([
                    $p['slug'],
                    $p['name'],
                    $p['description'],
                    $p['icon'],
                    $p['daily_profit_min'],
                    $p['daily_profit_max'],
                    $p['max_leverage'],
                    $p['min_spread'],
                    $p['min_amount'],
                    $p['duration_days'],
                    $p['ai_auto_trading'],
                    $p['managed_account'],
                    $p['is_active'],
                    $p['sort_order'],
                ]);
            }
        }

        // 4. User purchased plan accounts table
        if (!$this->hasTable('user_plans')) {
            $this->table('user_plans')
                ->addColumn('user_id', 'integer', ['null' => false])
                ->addColumn('id_hash', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('plan_id', 'integer', ['null' => false])
                ->addColumn('plan_slug', 'enum', ['values' => ['basic', 'premium', 'vip'], 'null' => false])
                ->addColumn('funded_amount', 'decimal', ['precision' => 15, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('balance', 'decimal', ['precision' => 15, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('profit', 'decimal', ['precision' => 15, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('daily_profit_min', 'decimal', ['precision' => 5, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('daily_profit_max', 'decimal', ['precision' => 5, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('max_leverage', 'integer', ['default' => 500, 'null' => false])
                ->addColumn('min_spread', 'decimal', ['precision' => 6, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('status', 'enum', ['values' => ['active', 'expired', 'closed'], 'default' => 'active', 'null' => false])
                ->addColumn('purchased_at', 'datetime', ['null' => false])
                ->addColumn('expires_at', 'datetime', ['null' => false])
                ->addColumn('closed_at', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['user_id'], ['name' => 'idx_user_plans_user_id'])
                ->addIndex(['status'], ['name' => 'idx_user_plans_status'])
                ->addIndex(['id_hash'], ['unique' => true, 'name' => 'uniq_user_plans_id_hash'])
                ->create();
        }

        // 5. v2 Options statement transactions table
        if (!$this->hasTable('options_transactions')) {
            $this->table('options_transactions')
                ->addColumn('user_id', 'integer', ['null' => false])
                ->addColumn('account', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('ref_id', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('type', 'enum', ['values' => ['Buy', 'Sell', 'Deposit', 'Withdrawal'], 'null' => false])
                ->addColumn('market_name', 'string', ['limit' => 100, 'null' => true, 'default' => null])
                ->addColumn('market_type', 'enum', ['values' => ['Rise', 'Fall'], 'null' => true, 'default' => null])
                ->addColumn('amount', 'decimal', ['precision' => 15, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('balance', 'decimal', ['precision' => 15, 'scale' => 2, 'default' => '0.00', 'null' => false])
                ->addColumn('date', 'datetime', ['null' => false])
                ->addIndex(['user_id'], ['name' => 'idx_options_tx_user_id'])
                ->addIndex(['account'], ['name' => 'idx_options_tx_account'])
                ->create();
        }

        // 6. Backfill Demo Options accounts for existing users who lack one
        $balRow = $pdo->query("SELECT `value` FROM platform WHERE `key` = 'demo_account_balance' LIMIT 1")->fetch();
        $levRow = $pdo->query("SELECT `value` FROM platform WHERE `key` = 'default_leverage' LIMIT 1")->fetch();
        $defaultBalance = $balRow ? (string)$balRow['value'] : '10000';
        $defaultLeverage = $levRow ? (int)$levRow['value'] : 1000;
        $now = gmdate('Y-m-d H:i:s');

        $usersList = $pdo->query("SELECT id, current_options_account FROM users WHERE role = 'user'")->fetchAll();
        $findDemoStmt = $pdo->prepare("SELECT id_hash FROM accounts WHERE user_id = ? AND service = 'options' AND type = 'demo' LIMIT 1");
        $findRealStmt = $pdo->prepare("SELECT id_hash FROM accounts WHERE user_id = ? AND service = 'options' AND type = 'real' LIMIT 1");
        $checkHashStmt = $pdo->prepare("SELECT id FROM accounts WHERE id_hash = ? LIMIT 1");
        $insertDemoStmt = $pdo->prepare("INSERT INTO accounts (user_id, id_hash, type, service, leverage, balance, date) VALUES (?, ?, 'demo', 'options', ?, ?, ?)");
        $updUserOptStmt = $pdo->prepare("UPDATE users SET current_options_account = ? WHERE id = ?");

        foreach ($usersList as $u) {
            $uid = (int)$u['id'];
            $findDemoStmt->execute([$uid]);
            $demoRow = $findDemoStmt->fetch();

            if ($demoRow) {
                $demoHash = (string)$demoRow['id_hash'];
            } else {
                do {
                    $demoHash = (string)mt_rand(1000000000, 9999999999);
                    $checkHashStmt->execute([$demoHash]);
                } while ($checkHashStmt->fetch());

                $insertDemoStmt->execute([$uid, $demoHash, $defaultLeverage, $defaultBalance, $now]);
            }

            if (empty($u['current_options_account'])) {
                $findRealStmt->execute([$uid]);
                $realRow = $findRealStmt->fetch();
                $activeOptHash = $realRow ? (string)$realRow['id_hash'] : $demoHash;
                $updUserOptStmt->execute([$activeOptHash, $uid]);
            }
        }
    }

    public function down()
    {
        if ($this->hasTable('options_transactions')) {
            $this->table('options_transactions')->drop()->save();
        }
        if ($this->hasTable('user_plans')) {
            $this->table('user_plans')->drop()->save();
        }
        if ($this->hasTable('plans')) {
            $this->table('plans')->drop()->save();
        }
        if ($this->hasTable('payments')) {
            $payments = $this->table('payments');
            if ($payments->hasColumn('description')) {
                $payments->removeColumn('description')->update();
            }
        }
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            if ($users->hasColumn('current_options_account')) {
                $users->removeColumn('current_options_account')->update();
            }
        }
    }
}
