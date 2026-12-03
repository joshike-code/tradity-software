<?php

use Phinx\Migration\AbstractMigration;

class UpgradeNotificationsV2 extends AbstractMigration
{
    public function up()
    {
        $table = $this->table('notifications');

        if (!$table->hasColumn('is_archived')) {
            $table->addColumn('is_archived', 'boolean', [
                'default' => false,
                'null' => false,
                'after' => 'is_read',
            ]);
        }

        if (!$table->hasColumn('read_at')) {
            $table->addColumn('read_at', 'datetime', [
                'null' => true,
                'default' => null,
                'after' => 'is_archived',
            ]);
        }

        if (!$table->hasColumn('archived_at')) {
            $table->addColumn('archived_at', 'datetime', [
                'null' => true,
                'default' => null,
                'after' => 'read_at',
            ]);
        }

        if (!$table->hasColumn('snoozed_until')) {
            $table->addColumn('snoozed_until', 'datetime', [
                'null' => true,
                'default' => null,
                'after' => 'archived_at',
            ]);
        }

        if (!$table->hasColumn('metadata')) {
            $table->addColumn('metadata', 'text', [
                'null' => true,
                'default' => null,
                'after' => 'snoozed_until',
            ]);
        }

        $table->changeColumn('type', 'enum', [
            'values' => ['info', 'success', 'warning', 'alert', 'admin_message'],
            'default' => 'info',
            'null' => true,
        ]);

        if (!$table->hasIndex(['user_id', 'is_archived', 'is_read', 'snoozed_until', 'created_at'])) {
            $table->addIndex(
                ['user_id', 'is_archived', 'is_read', 'snoozed_until', 'created_at'],
                ['name' => 'idx_notifications_user_inbox']
            );
        }

        $table->update();
    }

    public function down()
    {
        $table = $this->table('notifications');

        if ($table->hasIndexByName('idx_notifications_user_inbox')) {
            $table->removeIndexByName('idx_notifications_user_inbox');
        }

        foreach (['metadata', 'snoozed_until', 'archived_at', 'read_at', 'is_archived'] as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
            }
        }

        $table->changeColumn('type', 'enum', [
            'values' => ['info', 'success', 'warning', 'alert'],
            'default' => 'info',
            'null' => true,
        ]);

        $table->update();
    }
}
