<?php

use Phinx\Migration\AbstractMigration;

class UpgradeCrmAndyAiSystem extends AbstractMigration
{
    public function up()
    {
        $personas = $this->table('chat_personas');
        if (!$personas->hasColumn('avatar')) {
            $personas->addColumn('avatar', 'string', ['limit' => 255, 'null' => true, 'after' => 'role'])
                     ->update();
        }

        if (!$this->hasTable('chat_sessions')) {
            $sessions = $this->table('chat_sessions', ['id' => false, 'primary_key' => ['id']]);
            $sessions->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                     ->addColumn('user_id', 'integer', ['null' => true])
                     ->addColumn('guest_token', 'string', ['limit' => 64, 'null' => true])
                     ->addColumn('guest_name', 'string', ['limit' => 100, 'null' => true])
                     ->addColumn('guest_email', 'string', ['limit' => 150, 'null' => true])
                     ->addColumn('handler_type', 'enum', ['values' => ['bot', 'human'], 'default' => 'bot'])
                     ->addColumn('persona_id', 'integer', ['null' => true])
                     ->addColumn('user_closed', 'boolean', ['default' => 0])
                     ->addColumn('user_closed_at', 'datetime', ['null' => true])
                     ->addColumn('admin_ended', 'boolean', ['default' => 0])
                     ->addColumn('admin_ended_at', 'datetime', ['null' => true])
                     ->addColumn('last_page', 'string', ['limit' => 120, 'null' => true])
                     ->addColumn('last_topic', 'string', ['limit' => 120, 'null' => true])
                     ->addColumn('last_message_at', 'datetime', ['null' => true])
                     ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                     ->addIndex(['user_id', 'admin_ended', 'user_closed'], ['name' => 'idx_chat_sess_user'])
                     ->addIndex(['guest_token', 'admin_ended'], ['name' => 'idx_chat_sess_guest'])
                     ->addIndex(['last_message_at'], ['name' => 'idx_chat_sess_last_msg'])
                     ->create();
        }

        $messages = $this->table('chat_messages');
        if (!$messages->hasColumn('session_id')) {
            $messages->addColumn('session_id', 'biginteger', ['null' => true, 'signed' => false, 'after' => 'id'])
                     ->update();
        }
        if (!$messages->hasColumn('metadata')) {
            $messages->addColumn('metadata', 'text', ['null' => true, 'after' => 'message'])
                     ->update();
        }
        if (!$messages->hasIndex(['session_id', 'id'])) {
            $messages->addIndex(['session_id', 'id'], ['name' => 'idx_chat_msg_session'])
                     ->update();
        }
        $this->execute("ALTER TABLE chat_messages MODIFY COLUMN sender ENUM('user','bot','admin','system') NOT NULL");

        if (!$this->hasTable('chat_escalations')) {
            $esc = $this->table('chat_escalations', ['id' => false, 'primary_key' => ['id']]);
            $esc->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                ->addColumn('session_id', 'biginteger', ['signed' => false])
                ->addColumn('user_id', 'integer', ['null' => true])
                ->addColumn('guest_token', 'string', ['limit' => 64, 'null' => true])
                ->addColumn('guest_name', 'string', ['limit' => 100, 'null' => true])
                ->addColumn('guest_email', 'string', ['limit' => 150, 'null' => true])
                ->addColumn('reason', 'string', ['limit' => 120])
                ->addColumn('summary', 'text')
                ->addColumn('priority', 'enum', ['values' => ['normal', 'high', 'urgent'], 'default' => 'normal'])
                ->addColumn('page_context', 'string', ['limit' => 150, 'null' => true])
                ->addColumn('status', 'enum', ['values' => ['open', 'claimed', 'resolved'], 'default' => 'open'])
                ->addColumn('claimed_by_admin_id', 'integer', ['null' => true])
                ->addColumn('claimed_persona_id', 'integer', ['null' => true])
                ->addColumn('email_sent', 'boolean', ['default' => 0])
                ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('claimed_at', 'datetime', ['null' => true])
                ->addColumn('resolved_at', 'datetime', ['null' => true])
                ->addIndex(['status', 'created_at'], ['name' => 'idx_chat_esc_status'])
                ->addIndex(['session_id'], ['name' => 'idx_chat_esc_session'])
                ->create();
        }

        if (!$this->hasTable('crm_user_notes')) {
            $notes = $this->table('crm_user_notes', ['id' => false, 'primary_key' => ['id']]);
            $notes->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                  ->addColumn('user_id', 'integer')
                  ->addColumn('admin_id', 'integer', ['null' => true])
                  ->addColumn('admin_email', 'string', ['limit' => 150, 'null' => true])
                  ->addColumn('note', 'text')
                  ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                  ->addIndex(['user_id', 'created_at'], ['name' => 'idx_crm_notes_user'])
                  ->create();
        }

        $this->execute("INSERT IGNORE INTO platform (`key`, `value`) VALUES ('andy_ai_enabled', '1'), ('andy_guest_enabled', '1'), ('andy_nudges_enabled', '1')");
    }

    public function down()
    {
        if ($this->hasTable('crm_user_notes')) {
            $this->table('crm_user_notes')->drop()->save();
        }
        if ($this->hasTable('chat_escalations')) {
            $this->table('chat_escalations')->drop()->save();
        }
        $messages = $this->table('chat_messages');
        if ($messages->hasIndexByName('idx_chat_msg_session')) {
            $messages->removeIndexByName('idx_chat_msg_session')->update();
        }
        if ($messages->hasColumn('metadata')) {
            $messages->removeColumn('metadata')->update();
        }
        if ($messages->hasColumn('session_id')) {
            $messages->removeColumn('session_id')->update();
        }
        if ($this->hasTable('chat_sessions')) {
            $this->table('chat_sessions')->drop()->save();
        }
        $personas = $this->table('chat_personas');
        if ($personas->hasColumn('avatar')) {
            $personas->removeColumn('avatar')->update();
        }
    }
}
