<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateRateLimitsAndSecurityEvents extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('rate_limits')) {
            $rl = $this->table('rate_limits', [
                'id'          => false,
                'primary_key' => ['bucket_key'],
                'engine'      => 'InnoDB',
                'encoding'    => 'utf8mb4',
                'collation'   => 'utf8mb4_unicode_ci',
            ]);
            $rl
                ->addColumn('bucket_key', 'string', ['limit' => 191, 'null' => false])
                ->addColumn('scope', 'string', ['limit' => 48, 'null' => false])
                ->addColumn('hits', 'integer', ['signed' => false, 'null' => false, 'default' => 1])
                ->addColumn('window_start', 'datetime', ['null' => false])
                ->addColumn('window_expires_at', 'datetime', ['null' => false])
                ->addColumn('blocked_until', 'datetime', ['null' => true, 'default' => null])
                ->addColumn('last_ip', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('updated_at', 'datetime', ['null' => false])
                ->addIndex(['window_expires_at'], ['name' => 'idx_rl_expires'])
                ->addIndex(['blocked_until'], ['name' => 'idx_rl_blocked'])
                ->create();
        }

        if (!$this->hasTable('security_events')) {
            $se = $this->table('security_events', [
                'engine'    => 'InnoDB',
                'encoding'  => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ]);
            $se
                ->addColumn('event_type', 'string', ['limit' => 48, 'null' => false])
                ->addColumn('endpoint', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('ip_address', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->addColumn('identifier', 'string', ['limit' => 190, 'null' => true, 'default' => null])
                ->addColumn('details_json', 'text', ['null' => true, 'default' => null])
                ->addColumn('created_at', 'datetime', ['null' => false])
                ->addIndex(['created_at'], ['name' => 'idx_se_created'])
                ->addIndex(['ip_address', 'created_at'], ['name' => 'idx_se_ip_created'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('security_events')) {
            $this->table('security_events')->drop()->save();
        }
        if ($this->hasTable('rate_limits')) {
            $this->table('rate_limits')->drop()->save();
        }
    }
}
