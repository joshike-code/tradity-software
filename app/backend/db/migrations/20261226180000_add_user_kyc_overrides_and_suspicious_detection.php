<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

final class AddUserKycOverridesAndSuspiciousDetection extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            $changed = false;

            if (!$users->hasColumn('kyc_overrides_json')) {
                $users->addColumn('kyc_overrides_json', 'text', [
                    'null'    => true,
                    'default' => null,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('is_suspicious')) {
                $users->addColumn('is_suspicious', 'integer', [
                    'limit'   => MysqlAdapter::INT_TINY,
                    'signed'  => false,
                    'null'    => false,
                    'default' => 0,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('risk_score')) {
                $users->addColumn('risk_score', 'integer', [
                    'limit'   => MysqlAdapter::INT_TINY,
                    'signed'  => false,
                    'null'    => false,
                    'default' => 0,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('risk_reasons_json')) {
                $users->addColumn('risk_reasons_json', 'text', [
                    'null'    => true,
                    'default' => null,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('risk_source')) {
                $users->addColumn('risk_source', 'string', [
                    'limit'   => 80,
                    'null'    => true,
                    'default' => null,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('suspicious_flagged_at')) {
                $users->addColumn('suspicious_flagged_at', 'datetime', [
                    'null'    => true,
                    'default' => null,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('suspicious_cleared_at')) {
                $users->addColumn('suspicious_cleared_at', 'datetime', [
                    'null'    => true,
                    'default' => null,
                ]);
                $changed = true;
            }
            if (!$users->hasColumn('suspicious_cleared_by')) {
                $users->addColumn('suspicious_cleared_by', 'integer', [
                    'null'    => true,
                    'default' => null,
                ]);
                $changed = true;
            }

            if ($users->hasColumn('role') && $users->hasColumn('is_suspicious') && !$users->hasIndex(['role', 'is_suspicious'])) {
                $users->addIndex(['role', 'is_suspicious'], ['name' => 'idx_users_suspicious']);
                $changed = true;
            }

            if ($changed) {
                $users->update();
            }
        }

        if (!$this->hasTable('suspicious_email_domains_cache')) {
            $cache = $this->table('suspicious_email_domains_cache', [
                'id'          => false,
                'primary_key' => ['domain'],
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
            ]);
            $cache
                ->addColumn('domain', 'string', ['limit' => 190, 'null' => false])
                ->addColumn('is_disposable', 'integer', ['limit' => MysqlAdapter::INT_TINY, 'signed' => false, 'null' => false, 'default' => 1])
                ->addColumn('source', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('mx_hosts', 'string', ['limit' => 255, 'null' => true, 'default' => null])
                ->addColumn('checked_at', 'datetime', ['null' => false])
                ->addIndex(['checked_at'], ['name' => 'idx_sedc_checked'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('suspicious_email_domains_cache')) {
            $this->table('suspicious_email_domains_cache')->drop()->save();
        }

        if ($this->hasTable('users')) {
            $users = $this->table('users');
            $changed = false;
            if ($users->hasIndex(['role', 'is_suspicious'])) {
                $users->removeIndex(['role', 'is_suspicious']);
                $changed = true;
            }
            foreach ([
                'suspicious_cleared_by',
                'suspicious_cleared_at',
                'suspicious_flagged_at',
                'risk_source',
                'risk_reasons_json',
                'risk_score',
                'is_suspicious',
                'kyc_overrides_json',
            ] as $col) {
                if ($users->hasColumn($col)) {
                    $users->removeColumn($col);
                    $changed = true;
                }
            }
            if ($changed) {
                $users->update();
            }
        }
    }
}
