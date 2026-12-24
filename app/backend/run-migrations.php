<?php
chdir(__DIR__);
require_once __DIR__ . '/core/response.php';
require_once __DIR__ . '/vendor/autoload.php';

// Manually load Phinx since it's not in composer.json
spl_autoload_register(function ($class) {
    if (strpos($class, 'Phinx\\') === 0) {
        $relativeClass = substr($class, 6); // Remove 'Phinx\' prefix
        $file = __DIR__ . '/vendor/robmorgan/phinx-0.x/src/Phinx/' . str_replace('\\', '/', $relativeClass) . '.php';
        if (file_exists($file)) {
            require $file;
            return true;
        }
    }
    return false;
});

use Phinx\Config\Config;
use Phinx\Migration\Manager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;

// Load config
$configArray = include __DIR__ . '/phinx.php';

// Create config object
$config = new Config($configArray);

// Determine if we're being included by another script
$isIncluded = (basename(__FILE__) !== basename($_SERVER['SCRIPT_FILENAME'] ?? ''));

// Fake input and output for CLI simulation
$input = new ArrayInput([]);

// If included with a progress callback, stream Phinx lines into the callback silently.
// Otherwise if included, suppress output using a memory stream.
$progressCallback = ($isIncluded && is_callable($GLOBALS['__install_progress_callback'] ?? null))
    ? $GLOBALS['__install_progress_callback']
    : null;

if ($progressCallback) {
    $migrationFiles = @glob(__DIR__ . '/db/migrations/*.php');
    $totalMigrations = is_array($migrationFiles) ? count($migrationFiles) : 1;
    $output = new class($progressCallback, max(1, $totalMigrations)) extends \Symfony\Component\Console\Output\Output {
        private $cb;
        private int $total;
        private int $done = 0;
        private string $buf = '';

        public function __construct(callable $cb, int $total)
        {
            parent::__construct();
            $this->cb = $cb;
            $this->total = $total;
        }

        private function humanize(string $name): string
        {
            return trim((string)preg_replace('/(?<!^)(?=[A-Z])/', ' ', $name));
        }

        protected function doWrite(string $message, bool $newline)
        {
            $this->buf .= $message . ($newline ? "\n" : '');
            while (($pos = strpos($this->buf, "\n")) !== false) {
                $line = trim(substr($this->buf, 0, $pos));
                $this->buf = substr($this->buf, $pos + 1);
                if ($line === '') {
                    continue;
                }
                if (preg_match('/==\s+\d+\s+([A-Za-z0-9_]+):\s+migrating/i', $line, $m)) {
                    ($this->cb)($this->done, $this->total, $this->humanize($m[1]), 'migrating');
                } elseif (preg_match('/==\s+\d+\s+([A-Za-z0-9_]+):\s+migrated/i', $line, $m)) {
                    $this->done++;
                    ($this->cb)($this->done, $this->total, $this->humanize($m[1]), 'migrated');
                }
            }
        }
    };
} elseif ($isIncluded) {
    $output = new StreamOutput(fopen('php://memory', 'w'));
} else {
    $output = new StreamOutput(fopen('php://output', 'w'));
}

// Create migration manager
$manager = new Manager($config, $input, $output);

$obLevel = ob_get_level();
if ($isIncluded) {
    ob_start();
}

try {
    $manager->migrate('development');

    // Return array if included from another script
    if ($isIncluded) {
        while (ob_get_level() > $obLevel) {
            ob_end_clean();
        }
        return [
            'status' => 'success',
            'message' => 'Migrations ran successfully.'
        ];
    }

    // If run directly (CLI or browser)
    echo "Migrations ran successfully.";
} catch (Throwable $e) {
    if ($isIncluded) {
        while (ob_get_level() > $obLevel) {
            ob_end_clean();
        }
    }

    $errorMessage = $e->getMessage();
    error_log("Migration error: " . $errorMessage);
    
    // Return array if included from another script
    if ($isIncluded) {
        return [
            'status' => 'error',
            'error' => $errorMessage
        ];
    }

    // If run directly (CLI or browser)
    echo "Migration failed: " . $errorMessage;
    http_response_code(500);
}