<?php

use Phinx\Migration\AbstractMigration;

class CreateTelegramSystemTables extends AbstractMigration
{
    public function up()
    {
        $this->execute("CREATE TABLE IF NOT EXISTS telegram_topics (
            id INT AUTO_INCREMENT PRIMARY KEY,
            chat_id VARCHAR(64) NOT NULL,
            topic_key VARCHAR(100) NOT NULL,
            thread_id BIGINT NOT NULL DEFAULT 0,
            title VARCHAR(128) NOT NULL,
            session_id INT DEFAULT NULL,
            user_id INT DEFAULT NULL,
            persona_id INT DEFAULT NULL,
            is_closed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uniq_chat_topic_key (chat_id, topic_key),
            KEY idx_chat_thread (chat_id, thread_id),
            KEY idx_session (session_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->execute("CREATE TABLE IF NOT EXISTS telegram_message_map (
            id INT AUTO_INCREMENT PRIMARY KEY,
            chat_id VARCHAR(64) NOT NULL,
            telegram_message_id BIGINT NOT NULL,
            thread_id BIGINT DEFAULT NULL,
            session_id INT NOT NULL,
            user_id INT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_chat_msg (chat_id, telegram_message_id),
            KEY idx_session (session_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down()
    {
        $this->execute("DROP TABLE IF EXISTS telegram_message_map");
        $this->execute("DROP TABLE IF EXISTS telegram_topics");
    }
}
