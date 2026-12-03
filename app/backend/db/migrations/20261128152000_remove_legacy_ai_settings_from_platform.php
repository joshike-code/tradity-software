<?php

use Phinx\Migration\AbstractMigration;

class RemoveLegacyAiSettingsFromPlatform extends AbstractMigration
{
    public function up()
    {
        $this->execute(
            "DELETE FROM platform WHERE `key` IN ('ai_temperature', 'ai_autonomy', 'ai_suggestions_enabled', 'ai_default_expiry')"
        );
    }

    public function down()
    {
        $defaults = [
            'ai_suggestions_enabled' => '1',
            'ai_autonomy' => '0',
            'ai_temperature' => '0.7',
            'ai_default_expiry' => '60',
        ];

        foreach ($defaults as $key => $value) {
            $exists = $this->fetchRow("SELECT `key` FROM platform WHERE `key` = '$key'");
            if (!$exists) {
                $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('$key', '$value')");
            }
        }
    }
}
