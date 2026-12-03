<?php

use Phinx\Migration\AbstractMigration;

class AddClosedStatusToUsers extends AbstractMigration
{
    public function up()
    {
        $this->execute("ALTER TABLE users MODIFY COLUMN status ENUM('active', 'suspended', 'closed') NOT NULL DEFAULT 'active'");

        $users = $this->table('users');
        if (!$users->hasColumn('closed_reasons')) {
            $users->addColumn('closed_reasons', 'text', ['null' => true, 'after' => 'status'])
                  ->update();
        }
        if (!$users->hasColumn('closed_at')) {
            $users->addColumn('closed_at', 'datetime', ['null' => true, 'after' => 'closed_reasons'])
                  ->update();
        }
    }

    public function down()
    {
        $this->execute("UPDATE users SET status = 'suspended' WHERE status = 'closed'");

        $users = $this->table('users');
        if ($users->hasColumn('closed_at')) {
            $users->removeColumn('closed_at')->update();
        }
        if ($users->hasColumn('closed_reasons')) {
            $users->removeColumn('closed_reasons')->update();
        }

        $this->execute("ALTER TABLE users MODIFY COLUMN status ENUM('active', 'suspended') NOT NULL DEFAULT 'active'");
    }
}
