<?php

use Phinx\Migration\AbstractMigration;

class AddIsEndedToChatMessages extends AbstractMigration
{
    public function up()
    {
        $table = $this->table('chat_messages');
        if (!$table->hasColumn('is_ended')) {
            $table->addColumn('is_ended', 'boolean', ['default' => false])
                  ->update();
        }
    }

    public function down()
    {
        $table = $this->table('chat_messages');
        if ($table->hasColumn('is_ended')) {
            $table->removeColumn('is_ended')
                  ->update();
        }
    }
}
