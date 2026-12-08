<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MakeAccountsLeverageNullableAndRemoveDefaultLeverage extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("ALTER TABLE accounts MODIFY COLUMN leverage INT(10) NULL DEFAULT NULL");
        $this->execute("DELETE FROM platform WHERE `key` = 'default_leverage'");
    }

    public function down(): void
    {
        $exists = $this->fetchRow("SELECT `key` FROM platform WHERE `key` = 'default_leverage'");
        if (!$exists) {
            $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('default_leverage', '1000')");
        }
        $this->execute("UPDATE accounts SET leverage = 1000 WHERE leverage IS NULL");
        $this->execute("ALTER TABLE accounts MODIFY COLUMN leverage INT(10) NOT NULL DEFAULT 1000");
    }
}
