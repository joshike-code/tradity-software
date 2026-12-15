<?php

/**
 * Shared-hosting-safe static validator for AI-generated extension code.
 * Uses PHP's native tokenizer (token_get_all with TOKEN_PARSE) instead of exec('php -l').
 */
class ExtensionValidator
{
    private const MAX_CODE_BYTES = 204800; // 200 KB per asset

    private const BLOCKED_CLASSES = [
        'configservice', 'configcontroller',
        'updateservice', 'updatecontroller',
        'installservice', 'installcontroller',
        'envsyncservice',
    ];

    private const BLOCKED_FUNCTIONS = [
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen',
        'pcntl_exec', 'eval', 'assert', 'create_function', 'dl',
        'ini_set', 'ini_alter', 'putenv', 'apache_setenv',
        'chmod', 'chown', 'chgrp', 'symlink', 'link',
        'phpinfo', 'posix_kill', 'posix_mkfifo', 'posix_setpgid',
        'posix_setsid', 'posix_setuid', 'show_source', 'highlight_file',
    ];

    public static function validateSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $slug);
        $slug = trim((string)$slug, '-_');
        if (strlen($slug) < 2 || strlen($slug) > 60) {
            throw new \InvalidArgumentException('Extension slug must be between 2 and 60 valid characters (a-z, 0-9, -, _).');
        }
        return $slug;
    }

    public static function validatePhp(?string $code): array
    {
        $errors = [];
        $code = (string)$code;
        if (trim($code) === '') {
            return ['valid' => true, 'errors' => []];
        }

        if (strlen($code) > self::MAX_CODE_BYTES) {
            $errors[] = 'Backend PHP exceeds the 200 KB size limit.';
        }

        if (!preg_match('/^\s*<\?php\b/', $code)) {
            $errors[] = 'Backend PHP must start with an opening <?php tag.';
        }

        // Syntax check without exec()
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            $errors[] = 'PHP syntax error on line ' . $e->getLine() . ': ' . $e->getMessage();
            return ['valid' => false, 'errors' => $errors];
        } catch (\Throwable $e) {
            $errors[] = 'PHP tokenization error: ' . $e->getMessage();
            return ['valid' => false, 'errors' => $errors];
        }

        // Scan tokens for dangerous calls, backticks, eval, sensitive paths, and unsafe SQL
        $count = count($tokens);
        $inInterpString = false;
        $interpBuffer = '';
        $interpLine = 1;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if ($tok === '"') {
                if (!$inInterpString) {
                    $inInterpString = true;
                    $interpBuffer = '';
                    $interpLine = ($i > 0 && is_array($tokens[$i - 1])) ? (int)$tokens[$i - 1][2] : 1;
                } else {
                    self::scanStringLiteral($interpBuffer, $interpLine, $errors);
                    $inInterpString = false;
                    $interpBuffer = '';
                }
                continue;
            }

            if ($tok === '`') {
                $errors[] = 'Backtick shell execution operator is not allowed.';
                continue;
            }

            if (is_array($tok)) {
                $type = $tok[0];
                $text = strtolower((string)$tok[1]);
                $line = (int)$tok[2];

                if ($type === T_START_HEREDOC) {
                    $inInterpString = true;
                    $interpBuffer = '';
                    $interpLine = $line;
                    continue;
                }
                if ($type === T_END_HEREDOC) {
                    if ($inInterpString) {
                        self::scanStringLiteral($interpBuffer, $interpLine, $errors);
                        $inInterpString = false;
                        $interpBuffer = '';
                    }
                    continue;
                }
                if ($inInterpString) {
                    if ($type === T_ENCAPSED_AND_WHITESPACE) {
                        $interpBuffer .= (string)$tok[1];
                    } elseif ($type === T_VARIABLE) {
                        $interpBuffer .= ' ? ';
                    }
                }

                if ($type === T_EVAL) {
                    $errors[] = "Disallowed construct eval() on line $line.";
                }

                if ($type === T_STRING && in_array($text, self::BLOCKED_FUNCTIONS, true)) {
                    // Check if next non-whitespace/non-comment token is '('
                    $j = $i + 1;
                    while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $j++;
                    }
                    // Also allow method calls like $obj->exec() only if NOT preceded by -> or ::
                    $prevIdx = $i - 1;
                    while ($prevIdx >= 0 && is_array($tokens[$prevIdx]) && in_array($tokens[$prevIdx][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $prevIdx--;
                    }
                    $isMethodCall = $prevIdx >= 0 && is_array($tokens[$prevIdx]) && in_array($tokens[$prevIdx][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true);

                    if (!$isMethodCall && $j < $count && $tokens[$j] === '(') {
                        $errors[] = "Disallowed function call {$tok[1]}() on line $line.";
                    }
                }

                $isNameToken = ($type === T_STRING) || (defined('T_NAME_QUALIFIED') && $type === T_NAME_QUALIFIED) || (defined('T_NAME_FULLY_QUALIFIED') && $type === T_NAME_FULLY_QUALIFIED);
                if ($isNameToken) {
                    $normalizedClass = strtolower(ltrim($text, '\\'));
                    if (str_contains($normalizedClass, '\\')) {
                        $parts = explode('\\', $normalizedClass);
                        $normalizedClass = end($parts);
                    }
                    if (in_array($normalizedClass, self::BLOCKED_CLASSES, true)) {
                        $errors[] = "Reference to restricted internal class {$tok[1]} on line $line is not allowed.";
                    }
                }

                if ($type === T_CONSTANT_ENCAPSED_STRING) {
                    self::scanStringLiteral((string)$tok[1], $line, $errors);
                }
            }
        }

        if (
            preg_match('/if\s*\(\s*(?:!\s*isset\s*\(\s*\$extContext\s*\)|empty\s*\(\s*\$extContext\s*\)|!\s*\$extContext\b)\s*\)\s*\{[^}]*(?:Response::|http_response_code|\bexit\b|\bdie\b)/is', $code)
            || preg_match('/if\s*\(\s*(?:!\s*isset\s*\(\s*\$extContext\s*\)|empty\s*\(\s*\$extContext\s*\)|!\s*\$extContext\b)\s*\)\s*(?:Response::|http_response_code|\bexit\b|\bdie\b)/is', $code)
        ) {
            $errors[] = 'Do not call Response::error(), exit, or die when $extContext is unset. backend.php is included on every request during boot to register HookManager hooks (when $extContext is unset) and again on /api/ext/<slug>/<action> (when $extContext is set). Wrap endpoint routing inside if (isset($extContext)) { ... } instead.';
        }

        return [
            'valid' => empty($errors),
            'errors' => array_values(array_unique($errors)),
        ];
    }

    private static function scanStringLiteral(string $rawStr, int $line, array &$errors): void
    {
        if (preg_match('/(\.env\b|keys\.php|UpdateService\.php|UpdateController\.php|ConfigService\.php|ConfigController\.php|InstallService\.php|InstallController\.php|EnvSyncService\.php|AuthMiddleware\.php|routes[\/\\\\](config|update|install)\.php|sys_cache_dir|cfg_handler|\.\.\/\.\.)/i', $rawStr, $m)) {
            $errors[] = "Access to restricted path/file '{$m[1]}' on line $line is not allowed.";
        }
        if (preg_match('/\b(DROP\s+(?:TABLE|DATABASE|INDEX|VIEW)|TRUNCATE\s+TABLE|ALTER\s+(?:TABLE|DATABASE)|CREATE\s+(?:TABLE|DATABASE|TRIGGER|EVENT|PROCEDURE|FUNCTION)|RENAME\s+TABLE|GRANT\s+[^;]+\s+ON|REVOKE\s+[^;]+\s+ON)\b/i', $rawStr, $m)) {
            $errors[] = "Destructive/DDL SQL '{$m[1]}' on line $line is not allowed in extensions.";
        }
        if (preg_match('/\bDELETE\s+FROM\s+[`]?[a-zA-Z0-9_]+[`]?/i', $rawStr) && !preg_match('/\bWHERE\b/i', $rawStr)) {
            $errors[] = "Unfiltered DELETE query without a WHERE clause on line $line is not allowed.";
        }
        if (preg_match('/\bUPDATE\s+[`]?[a-zA-Z0-9_]+[`]?\s+SET\b/i', $rawStr) && !preg_match('/\bWHERE\b/i', $rawStr)) {
            $errors[] = "Unfiltered UPDATE query without a WHERE clause on line $line is not allowed.";
        }
        if (preg_match('/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM)\s+[`]?(?:extensions|extension_versions)[`]?\b/i', $rawStr)) {
            $errors[] = "Direct SQL writes to core extension tables on line $line are not allowed.";
        }
    }

    public static function validateJs(?string $code): array
    {
        $errors = [];
        $code = (string)$code;
        if (strlen($code) > self::MAX_CODE_BYTES) {
            $errors[] = 'Frontend JS exceeds the 200 KB size limit.';
        }
        if (preg_match('/\b(validatePasskey|LicenseValidator|validateOngoingLicense|validateInitialKey|licenseCheckConfigStatus|postLicenseConfig|getUpdates|handleUpdates|updateSoftware|pollUpdateStatus|postInstallData|submitInstallData|timeBomb|degiant|updateSubscription)\b|\/api\/(config|update|install)\b/i', $code, $m)) {
            $errors[] = "Reference to restricted internal symbol/endpoint '{$m[0]}' is not allowed in extensions.";
        }
        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    public static function validateCss(?string $code): array
    {
        $errors = [];
        $code = (string)$code;
        if (strlen($code) > self::MAX_CODE_BYTES) {
            $errors[] = 'Custom CSS exceeds the 200 KB size limit.';
        }
        if (preg_match('/<\s*\/?\s*script\b/i', $code)) {
            $errors[] = 'HTML <script> tags are not allowed inside CSS.';
        }
        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    public static function validateAll(?string $frontendJs, ?string $styleCss, ?string $backendPhp): array
    {
        $js = self::validateJs($frontendJs);
        $css = self::validateCss($styleCss);
        $php = self::validatePhp($backendPhp);

        $errors = array_merge($js['errors'], $css['errors'], $php['errors']);
        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }
}
