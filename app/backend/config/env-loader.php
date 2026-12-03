<?php
if (!function_exists('loadEnv')) {
    function loadEnv($filePath)
    {
        if (!file_exists($filePath)) {
            return false;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) {
                continue;
            }

            if (strpos($line, '=') !== false) {
                list($key, $value) = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                    $quote = $value[0];
                    $endPos = strpos($value, $quote, 1);
                    if ($endPos !== false) {
                        $value = substr($value, 1, $endPos - 1);
                    } else {
                        $value = trim($value, '"\'');
                    }
                } else {
                    // Strip inline comments preceded by whitespace (e.g. "value  #comment")
                    // while preserving unquoted values that contain '#' (e.g. passwords or #hex)
                    $value = trim((string)preg_replace('/\s+#.*$/', '', $value));
                }

                $_ENV[$key] = $value;
                putenv("$key=$value");
            }
        }

        return true;
    }
}
