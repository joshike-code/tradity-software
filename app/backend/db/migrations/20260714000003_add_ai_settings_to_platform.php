<?php

use Phinx\Migration\AbstractMigration;

class AddAiSettingsToPlatform extends AbstractMigration
{
    public function up()
    {
        $data = [
            ['key' => 'ai_suggestions_enabled', 'value' => '1'],
            ['key' => 'ai_autonomy', 'value' => '0'],
            ['key' => 'ai_temperature', 'value' => '0.7'],
            ['key' => 'ai_default_expiry', 'value' => '60'],
        ];

        foreach ($data as $entry) {
            $key = $entry['key'];
            $value = addslashes($entry['value']);

            $exists = $this->fetchRow("SELECT * FROM platform WHERE `key` = '$key'");

            if (!$exists) {
                $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('$key', '$value')");
            }
        }
    }

    public function down()
    {
        $keys = ['ai_suggestions_enabled', 'ai_autonomy', 'ai_temperature', 'ai_default_expiry'];
        foreach ($keys as $key) {
            $this->execute("DELETE FROM platform WHERE `key` = '$key'");
        }
    }
}
