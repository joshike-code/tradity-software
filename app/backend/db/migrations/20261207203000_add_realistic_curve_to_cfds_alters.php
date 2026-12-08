<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddRealisticCurveToCfdsAlters extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('cfds_alters')) {
            return;
        }

        $this->execute(
            "ALTER TABLE cfds_alters MODIFY COLUMN curve_style ENUM('realistic', 'organic', 'live_overlay', 'smooth') NOT NULL DEFAULT 'realistic'"
        );

        $table = $this->table('cfds_alters');
        if (!$table->hasColumn('pullback_intensity')) {
            $this->execute(
                "ALTER TABLE cfds_alters ADD COLUMN pullback_intensity ENUM('calm', 'natural', 'choppy') NOT NULL DEFAULT 'natural' AFTER curve_style"
            );
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('cfds_alters')) {
            return;
        }

        $this->execute("UPDATE cfds_alters SET curve_style = 'organic' WHERE curve_style = 'realistic'");

        $table = $this->table('cfds_alters');
        if ($table->hasColumn('pullback_intensity')) {
            $this->execute("ALTER TABLE cfds_alters DROP COLUMN pullback_intensity");
        }

        $this->execute(
            "ALTER TABLE cfds_alters MODIFY COLUMN curve_style ENUM('organic', 'live_overlay', 'smooth') NOT NULL DEFAULT 'organic'"
        );
    }
}
