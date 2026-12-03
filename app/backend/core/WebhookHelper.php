<?php

class WebhookHelper
{
    /**
     * Case-insensitive HTTP header lookup safe for cPanel / Apache / LiteSpeed CGI / FastCGI.
     */
    public static function getHeader(string $name): string
    {
        $target = strtolower(trim($name));

        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (!empty($_SERVER[$serverKey])) {
            return trim((string)$_SERVER[$serverKey]);
        }

        $redirectKey = 'REDIRECT_' . $serverKey;
        if (!empty($_SERVER[$redirectKey])) {
            return trim((string)$_SERVER[$redirectKey]);
        }

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strtolower((string)$k) === $target && $v !== '') {
                        return trim((string)$v);
                    }
                }
            }
        }

        if (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strtolower((string)$k) === $target && $v !== '') {
                        return trim((string)$v);
                    }
                }
            }
        }

        return '';
    }

    /**
     * Returns frontend base URL with proper scheme (handles localhost/tradity-frontend in .env).
     */
    public static function getFrontendBaseUrl(): string
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $rawUrl = trim((string)($keys['platform']['url'] ?? ''));
        if ($rawUrl === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            return $scheme . '://' . $host;
        }

        if (!preg_match('#^https?://#i', $rawUrl)) {
            $isLocal = (strpos($rawUrl, 'localhost') !== false || strpos($rawUrl, '127.0.0.1') !== false);
            $scheme = $isLocal ? 'http' : 'https';
            $rawUrl = $scheme . '://' . ltrim($rawUrl, '/');
        }

        return rtrim($rawUrl, '/');
    }

    /**
     * Returns backend API root URL ending with '/' for webhook/callback registration.
     */
    public static function getBackendBaseUrl(): string
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $frontendUrl = self::getFrontendBaseUrl();
        $parsed = parse_url($frontendUrl);
        $scheme = $parsed['scheme'] ?? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
        $host = $_SERVER['HTTP_HOST'] ?? ($parsed['host'] ?? 'localhost');
        $hostLink = '/' . trim((string)($keys['system']['host_link'] ?? '/tradity-backend/'), '/') . '/';
        if ($hostLink === '//') {
            $hostLink = '/';
        }

        return $scheme . '://' . $host . $hostLink;
    }

    /**
     * Build return URL on frontend /payment/callback preserving source query param.
     */
    public static function buildFrontendCallbackUrl(string $method, string $txRef, ?string $source = null, array $extra = []): string
    {
        $params = array_merge([
            'method' => $method,
            'ref'    => $txRef,
        ], $extra);

        if (!empty($source)) {
            $params['from'] = $source;
        }

        return self::getFrontendBaseUrl() . '/payment/callback?' . http_build_query($params);
    }
}
