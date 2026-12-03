<?php

use Phinx\Migration\AbstractMigration;

class UpgradeCrmChatSystem extends AbstractMigration
{
    public function up()
    {
        $messages = $this->table('chat_messages');
        if (!$messages->hasColumn('read_at')) {
            $messages->addColumn('read_at', 'datetime', ['null' => true, 'after' => 'is_read'])
                     ->update();
        }
        if (!$messages->hasIndex(['user_id', 'is_ended', 'created_at'])) {
            $messages->addIndex(['user_id', 'is_ended', 'created_at'], ['name' => 'idx_chat_user_ended_created'])
                     ->update();
        }
        if (!$messages->hasIndex(['user_id', 'sender', 'is_read', 'is_ended'])) {
            $messages->addIndex(['user_id', 'sender', 'is_read', 'is_ended'], ['name' => 'idx_chat_unread'])
                     ->update();
        }

        if (!$this->hasTable('chat_feedback')) {
            $feedback = $this->table('chat_feedback');
            $feedback->addColumn('user_id', 'integer')
                     ->addColumn('persona_id', 'integer')
                     ->addColumn('rating', 'enum', ['values' => ['up', 'down']])
                     ->addColumn('comment', 'text', ['null' => true])
                     ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                     ->addIndex(['user_id'])
                     ->addIndex(['persona_id'])
                     ->create();
        }
    }

    public function down()
    {
        if ($this->hasTable('chat_feedback')) {
            $this->table('chat_feedback')->drop()->save();
        }

        $messages = $this->table('chat_messages');
        if ($messages->hasIndexByName('idx_chat_unread')) {
            $messages->removeIndexByName('idx_chat_unread')->update();
        }
        if ($messages->hasIndexByName('idx_chat_user_ended_created')) {
            $messages->removeIndexByName('idx_chat_user_ended_created')->update();
        }
        if ($messages->hasColumn('read_at')) {
            $messages->removeColumn('read_at')->update();
        }
    }
}
