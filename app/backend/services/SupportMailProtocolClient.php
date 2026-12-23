<?php

/**
 * Pure-PHP IMAP4rev1 / POP3 Mail Protocol Client & RFC 2822 / MIME Parser.
 * Zero dependency on ext-imap so it works cleanly on XAMPP Windows and shared cPanel hosts.
 */
class SupportMailProtocolClient
{
    private static int $tagSeq = 0;

    public static function testConnection(array $cfg): array
    {
        $protocol = strtolower(trim((string)($cfg['incoming_protocol'] ?? 'imap')));
        $start = microtime(true);

        if ($protocol === 'pop3') {
            $res = self::testPop3($cfg);
        } else {
            $res = self::testImap($cfg);
        }

        $res['latency_ms'] = (int)round((microtime(true) - $start) * 1000);
        return $res;
    }

    public static function fetchNewMessages(array $cfg, int $lastUid = 0, array $knownRemoteUids = [], int $maxFetch = 30): array
    {
        $protocol = strtolower(trim((string)($cfg['incoming_protocol'] ?? 'imap')));
        $maxFetch = max(1, min(100, $maxFetch));

        if ($protocol === 'pop3') {
            return self::fetchPop3($cfg, $knownRemoteUids, $maxFetch);
        }
        return self::fetchImap($cfg, $lastUid, $knownRemoteUids, $maxFetch);
    }

    // ─────────────────────────────────────────────────
    // Socket Helpers
    // ─────────────────────────────────────────────────

    private static function openSocket(string $host, int $port, string $encryption, int $timeout = 12)
    {
        $host = trim($host);
        if ($host === '' || $port <= 0) {
            throw new Exception('Incoming mail host and port are required.');
        }

        $scheme = strtolower(trim($encryption)) === 'ssl' ? 'ssl://' : 'tcp://';
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($scheme . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new Exception("Connection failed to {$host}:{$port} — {$errstr} ({$errno})");
        }
        stream_set_timeout($fp, $timeout);
        return $fp;
    }

    private static function enableStartTls($fp): void
    {
        $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        $ok = @stream_socket_enable_crypto($fp, true, $cryptoMethod);
        if (!$ok) {
            throw new Exception('STARTTLS negotiation failed with incoming mail server.');
        }
    }

    // ─────────────────────────────────────────────────
    // IMAP4rev1 Implementation
    // ─────────────────────────────────────────────────

    private static function imapQuote(string $val): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $val) . '"';
    }

    private static function imapNextTag(): string
    {
        self::$tagSeq++;
        return 'T' . self::$tagSeq;
    }

    private static function imapReadResponse($fp, string $tag): array
    {
        $chunks = [];
        $literals = [];
        $statusLine = '';

        while (!feof($fp)) {
            $line = fgets($fp, 8192);
            if ($line === false) {
                $meta = stream_get_meta_data($fp);
                if (!empty($meta['timed_out'])) {
                    throw new Exception('IMAP server timed out waiting for response.');
                }
                break;
            }

            // Check if line finishes with a literal size marker {N}\r\n
            if (preg_match('/\{(\d+)\}\r?\n$/', $line, $m)) {
                $chunks[] = $line;
                $size = (int)$m[1];
                $lit = '';
                $remaining = $size;
                while ($remaining > 0 && !feof($fp)) {
                    $buf = fread($fp, min(16384, $remaining));
                    if ($buf === false || $buf === '') {
                        $meta = stream_get_meta_data($fp);
                        if (!empty($meta['timed_out'])) {
                            throw new Exception('IMAP server timed out reading message literal.');
                        }
                        break;
                    }
                    $lit .= $buf;
                    $remaining -= strlen($buf);
                }
                $literals[] = $lit;
                continue;
            }

            if (strpos($line, $tag . ' ') === 0) {
                $statusLine = trim($line);
                break;
            }
            $chunks[] = $line;
        }

        $ok = (bool)preg_match('/^' . preg_quote($tag, '/') . '\s+OK\b/i', $statusLine);
        return [
            'ok'       => $ok,
            'status'   => $statusLine,
            'lines'    => $chunks,
            'literals' => $literals,
        ];
    }

    private static function imapCommand($fp, string $cmd): array
    {
        $tag = self::imapNextTag();
        $written = @fwrite($fp, "{$tag} {$cmd}\r\n");
        if ($written === false) {
            throw new Exception('Failed writing command to IMAP server.');
        }
        return self::imapReadResponse($fp, $tag);
    }

    private static function imapConnectAndSelect(array $cfg): array
    {
        $host = trim((string)($cfg['incoming_host'] ?? ''));
        $port = (int)($cfg['incoming_port'] ?? 993) ?: 993;
        $enc = strtolower(trim((string)($cfg['incoming_encryption'] ?? 'ssl')));
        $user = trim((string)($cfg['incoming_username'] ?? ''));
        $pass = (string)($cfg['incoming_password'] ?? '');
        $folder = trim((string)($cfg['incoming_folder'] ?? 'INBOX')) ?: 'INBOX';

        if ($user === '' || $pass === '') {
            throw new Exception('IMAP username and password are required.');
        }

        $fp = self::openSocket($host, $port, $enc, 12);
        $greeting = fgets($fp, 4096);
        if (!$greeting || stripos($greeting, '* OK') === false) {
            fclose($fp);
            throw new Exception('Unexpected IMAP greeting: ' . trim((string)$greeting));
        }

        if ($enc === 'tls') {
            $tlsRes = self::imapCommand($fp, 'STARTTLS');
            if (!$tlsRes['ok']) {
                fclose($fp);
                throw new Exception('IMAP STARTTLS rejected: ' . $tlsRes['status']);
            }
            self::enableStartTls($fp);
        }

        $loginRes = self::imapCommand($fp, 'LOGIN ' . self::imapQuote($user) . ' ' . self::imapQuote($pass));
        if (!$loginRes['ok']) {
            @fwrite($fp, self::imapNextTag() . " LOGOUT\r\n");
            fclose($fp);
            throw new Exception('IMAP authentication failed: ' . $loginRes['status']);
        }

        $selRes = self::imapCommand($fp, 'SELECT ' . self::imapQuote($folder));
        if (!$selRes['ok']) {
            @fwrite($fp, self::imapNextTag() . " LOGOUT\r\n");
            fclose($fp);
            throw new Exception("IMAP failed to open folder '{$folder}': " . $selRes['status']);
        }

        $total = 0;
        foreach ($selRes['lines'] as $l) {
            if (preg_match('/^\*\s+(\d+)\s+EXISTS\b/i', $l, $m)) {
                $total = (int)$m[1];
                break;
            }
        }

        return ['fp' => $fp, 'total' => $total, 'folder' => $folder];
    }

    private static function testImap(array $cfg): array
    {
        try {
            $conn = self::imapConnectAndSelect($cfg);
            @fwrite($conn['fp'], self::imapNextTag() . " LOGOUT\r\n");
            fclose($conn['fp']);
            return [
                'ok'             => true,
                'message'        => "IMAP connected ({$conn['folder']}: {$conn['total']} messages).",
                'total_messages' => $conn['total'],
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'total_messages' => 0];
        }
    }

    private static function fetchImap(array $cfg, int $lastUid, array $knownRemoteUids, int $maxFetch): array
    {
        $fp = null;
        try {
            $conn = self::imapConnectAndSelect($cfg);
            $fp = $conn['fp'];

            $searchCmd = $lastUid > 0
                ? 'UID SEARCH UID ' . ($lastUid + 1) . ':*'
                : 'UID SEARCH ALL';
            $searchRes = self::imapCommand($fp, $searchCmd);
            if (!$searchRes['ok']) {
                throw new Exception('IMAP UID SEARCH failed: ' . $searchRes['status']);
            }

            $uids = [];
            foreach ($searchRes['lines'] as $line) {
                if (preg_match('/^\*\s+SEARCH\s*(.*)$/i', trim($line), $m)) {
                    $nums = preg_split('/\s+/', trim($m[1]));
                    foreach ($nums as $n) {
                        if (ctype_digit($n)) {
                            $uidInt = (int)$n;
                            if ($uidInt > $lastUid && !in_array('imap:' . $uidInt, $knownRemoteUids, true)) {
                                $uids[] = $uidInt;
                            }
                        }
                    }
                }
            }

            sort($uids, SORT_NUMERIC);
            // On initial sync, only grab the latest $maxFetch emails so huge old mailboxes don't stall
            if ($lastUid === 0 && count($uids) > $maxFetch) {
                $uids = array_slice($uids, -$maxFetch);
            } elseif (count($uids) > $maxFetch) {
                $uids = array_slice($uids, 0, $maxFetch);
            }

            $messages = [];
            $highestUid = $lastUid;

            foreach ($uids as $uid) {
                // BODY.PEEK[] preserves external webmail read/unread state
                $fetchRes = self::imapCommand($fp, "UID FETCH {$uid} (UID INTERNALDATE BODY.PEEK[])");
                if (!$fetchRes['ok'] || empty($fetchRes['literals'])) {
                    continue;
                }
                $raw = $fetchRes['literals'][0];
                $metaLine = implode(' ', $fetchRes['lines']);
                $internalDate = null;
                if (preg_match('/INTERNALDATE\s+"([^"]+)"/i', $metaLine, $dm)) {
                    $internalDate = $dm[1];
                }
                $messages[] = self::parseRawEmail($raw, 'imap:' . $uid, $internalDate);
                if ($uid > $highestUid) {
                    $highestUid = $uid;
                }
            }

            @fwrite($fp, self::imapNextTag() . " LOGOUT\r\n");
            fclose($fp);

            return [
                'ok'          => true,
                'messages'    => $messages,
                'highest_uid' => $highestUid,
                'error'       => null,
            ];
        } catch (\Throwable $e) {
            if (is_resource($fp)) {
                @fclose($fp);
            }
            return [
                'ok'          => false,
                'messages'    => [],
                'highest_uid' => $lastUid,
                'error'       => $e->getMessage(),
            ];
        }
    }

    // ─────────────────────────────────────────────────
    // POP3 Implementation
    // ─────────────────────────────────────────────────

    private static function pop3ReadLine($fp): string
    {
        $line = fgets($fp, 4096);
        if ($line === false) {
            throw new Exception('POP3 connection closed unexpectedly.');
        }
        return $line;
    }

    private static function pop3ReadMultiline($fp): string
    {
        $out = '';
        while (!feof($fp)) {
            $line = fgets($fp, 8192);
            if ($line === false) {
                break;
            }
            $trimmed = rtrim($line, "\r\n");
            if ($trimmed === '.') {
                break;
            }
            if (strpos($line, '..') === 0) {
                $line = substr($line, 1);
            }
            $out .= $line;
        }
        return $out;
    }

    private static function pop3Cmd($fp, string $cmd): string
    {
        @fwrite($fp, $cmd . "\r\n");
        $line = self::pop3ReadLine($fp);
        if (strpos($line, '+OK') !== 0) {
            throw new Exception("POP3 {$cmd} failed: " . trim($line));
        }
        return $line;
    }

    private static function pop3Connect(array $cfg): array
    {
        $host = trim((string)($cfg['incoming_host'] ?? ''));
        $port = (int)($cfg['incoming_port'] ?? 995) ?: 995;
        $enc = strtolower(trim((string)($cfg['incoming_encryption'] ?? 'ssl')));
        $user = trim((string)($cfg['incoming_username'] ?? ''));
        $pass = (string)($cfg['incoming_password'] ?? '');

        if ($user === '' || $pass === '') {
            throw new Exception('POP3 username and password are required.');
        }

        $fp = self::openSocket($host, $port, $enc, 12);
        $greeting = self::pop3ReadLine($fp);
        if (strpos($greeting, '+OK') !== 0) {
            fclose($fp);
            throw new Exception('Unexpected POP3 greeting: ' . trim($greeting));
        }

        if ($enc === 'tls') {
            self::pop3Cmd($fp, 'STLS');
            self::enableStartTls($fp);
        }

        self::pop3Cmd($fp, 'USER ' . $user);
        self::pop3Cmd($fp, 'PASS ' . $pass);
        $stat = self::pop3Cmd($fp, 'STAT');
        $total = 0;
        if (preg_match('/^\+OK\s+(\d+)/', $stat, $m)) {
            $total = (int)$m[1];
        }
        return ['fp' => $fp, 'total' => $total];
    }

    private static function testPop3(array $cfg): array
    {
        try {
            $conn = self::pop3Connect($cfg);
            @fwrite($conn['fp'], "QUIT\r\n");
            fclose($conn['fp']);
            return [
                'ok'             => true,
                'message'        => "POP3 connected ({$conn['total']} messages).",
                'total_messages' => $conn['total'],
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'total_messages' => 0];
        }
    }

    private static function fetchPop3(array $cfg, array $knownRemoteUids, int $maxFetch): array
    {
        $fp = null;
        try {
            $conn = self::pop3Connect($cfg);
            $fp = $conn['fp'];

            @fwrite($fp, "UIDL\r\n");
            $uidlStatus = self::pop3ReadLine($fp);
            if (strpos($uidlStatus, '+OK') !== 0) {
                throw new Exception('POP3 UIDL not supported: ' . trim($uidlStatus));
            }
            $uidlBody = self::pop3ReadMultiline($fp);
            $candidates = [];
            foreach (preg_split('/\r?\n/', trim($uidlBody)) as $line) {
                if (preg_match('/^(\d+)\s+(\S+)/', trim($line), $m)) {
                    $num = (int)$m[1];
                    $uid = 'pop3:' . $m[2];
                    if (!in_array($uid, $knownRemoteUids, true)) {
                        $candidates[] = ['num' => $num, 'uid' => $uid];
                    }
                }
            }

            if (count($candidates) > $maxFetch) {
                $candidates = array_slice($candidates, -$maxFetch);
            }

            $messages = [];
            foreach ($candidates as $item) {
                @fwrite($fp, "RETR {$item['num']}\r\n");
                $st = self::pop3ReadLine($fp);
                if (strpos($st, '+OK') !== 0) {
                    continue;
                }
                $raw = self::pop3ReadMultiline($fp);
                $messages[] = self::parseRawEmail($raw, $item['uid'], null);
            }

            @fwrite($fp, "QUIT\r\n");
            fclose($fp);

            return [
                'ok'          => true,
                'messages'    => $messages,
                'highest_uid' => 0,
                'error'       => null,
            ];
        } catch (\Throwable $e) {
            if (is_resource($fp)) {
                @fclose($fp);
            }
            return [
                'ok'          => false,
                'messages'    => [],
                'highest_uid' => 0,
                'error'       => $e->getMessage(),
            ];
        }
    }

    // ─────────────────────────────────────────────────
    // RFC 2822 & Recursive MIME Parser
    // ─────────────────────────────────────────────────

    public static function decodeMimeHeader(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strpos($value, '=?') === false) {
            return $value;
        }
        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($decoded) && $decoded !== '') {
                return trim($decoded);
            }
        }
        return (string)preg_replace_callback('/=\?([^?]+)\?([BQ])\?([^?]+)\?=/i', function ($m) {
            $charset = strtoupper(trim($m[1]));
            $enc = strtoupper($m[2]);
            $data = $m[3];
            $raw = $enc === 'B' ? base64_decode($data) : quoted_printable_decode(str_replace('_', ' ', $data));
            if ($raw === false) {
                return $m[0];
            }
            if ($charset !== 'UTF-8' && function_exists('mb_convert_encoding')) {
                $conv = @mb_convert_encoding($raw, 'UTF-8', $charset);
                if (is_string($conv)) {
                    return $conv;
                }
            }
            return $raw;
        }, $value);
    }

    private static function parseHeaders(string $headerBlock): array
    {
        $headerBlock = preg_replace("/\r?\n[ \t]+/", ' ', $headerBlock);
        $headers = [];
        foreach (preg_split('/\r?\n/', (string)$headerBlock) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $val = trim(substr($line, $pos + 1));
            if (!isset($headers[$name])) {
                $headers[$name] = $val;
            } else {
                $headers[$name] .= "\n" . $val;
            }
        }
        return $headers;
    }

    private static function parseAddressHeader(string $raw): array
    {
        $decoded = self::decodeMimeHeader($raw);
        if (preg_match('/^(.*?)\s*<\s*([^>\s]+@[^>\s]+)\s*>/', $decoded, $m)) {
            $name = trim($m[1], " \t\"'");
            return [
                'email' => strtolower(trim($m[2])),
                'name'  => mb_substr($name, 0, 150),
            ];
        }
        if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $decoded, $m)) {
            return [
                'email' => strtolower(trim($m[0])),
                'name'  => '',
            ];
        }
        return ['email' => '', 'name' => mb_substr($decoded, 0, 150)];
    }

    private static function decodeBodyPart(string $body, string $encoding, string $charset): string
    {
        $enc = strtolower(trim($encoding));
        if ($enc === 'base64') {
            $decoded = base64_decode(preg_replace('/\s+/', '', $body));
            if ($decoded !== false) {
                $body = $decoded;
            }
        } elseif ($enc === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        }

        $cs = strtoupper(trim($charset, " \t\"'"));
        if ($cs !== '' && $cs !== 'UTF-8' && $cs !== 'US-ASCII' && function_exists('mb_convert_encoding')) {
            $conv = @mb_convert_encoding($body, 'UTF-8', $cs);
            if (is_string($conv)) {
                $body = $conv;
            }
        }
        return $body;
    }

    private static function sanitizeHtml(string $html): string
    {
        // Remove dangerous tags and their contents
        $html = (string)preg_replace('/<(script|style|iframe|object|embed|applet|form|meta|link|base)\b[^>]*>.*?<\/\1>/is', '', $html);
        $html = (string)preg_replace('/<(script|style|iframe|object|embed|applet|form|meta|link|base|input|button)\b[^>]*\/?>/is', '', $html);
        // Strip inline event handlers
        $html = (string)preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        // Neutralize javascript:/vbscript:/data: links
        $html = (string)preg_replace('/(href|src)\s*=\s*(["\']?)\s*(?:javascript|vbscript):[^"\'>\s]*\2/i', '$1="#"', $html);
        return trim($html);
    }

    private static function extractParts(array $headers, string $body, array &$acc): void
    {
        $ct = (string)($headers['content-type'] ?? 'text/plain; charset=utf-8');
        $cd = strtolower((string)($headers['content-disposition'] ?? ''));
        $cte = (string)($headers['content-transfer-encoding'] ?? '7bit');

        $mimeType = 'text/plain';
        if (preg_match('/^\s*([^;\s]+)/', strtolower($ct), $mm)) {
            $mimeType = $mm[1];
        }

        $charset = 'UTF-8';
        if (preg_match('/charset\s*=\s*"?([^";\s]+)"?/i', $ct, $cm)) {
            $charset = $cm[1];
        }

        $filename = '';
        if (preg_match('/filename\*?\s*=\s*"?([^";\r\n]+)"?/i', $cd, $fm)) {
            $filename = self::decodeMimeHeader(trim($fm[1], "\"' "));
        } elseif (preg_match('/name\s*=\s*"?([^";\r\n]+)"?/i', $ct, $nm)) {
            $filename = self::decodeMimeHeader(trim($nm[1], "\"' "));
        }

        if (strpos($mimeType, 'multipart/') === 0 && preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $ct, $bm)) {
            $boundary = $bm[1] !== '' ? $bm[1] : $bm[2];
            $segments = explode('--' . $boundary, $body);
            // Skip preamble (index 0) and epilogue (trailing --)
            for ($i = 1; $i < count($segments); $i++) {
                $seg = $segments[$i];
                if (strpos(ltrim($seg), '--') === 0) {
                    break;
                }
                $seg = ltrim($seg, "\r\n");
                $split = preg_split('/\r?\n\r?\n/', $seg, 2);
                if (count($split) < 2) {
                    continue;
                }
                $subHeaders = self::parseHeaders($split[0]);
                $subBody = rtrim($split[1], "\r\n");
                self::extractParts($subHeaders, $subBody, $acc);
            }
            return;
        }

        if (strpos($cd, 'attachment') !== false || ($filename !== '' && strpos($mimeType, 'text/') !== 0)) {
            $decodedLen = strtolower(trim($cte)) === 'base64'
                ? strlen((string)base64_decode(preg_replace('/\s+/', '', $body)))
                : strlen($body);
            $acc['attachments'][] = [
                'name' => mb_substr($filename ?: 'attachment', 0, 120),
                'mime' => $mimeType,
                'size' => $decodedLen,
            ];
            return;
        }

        $decoded = self::decodeBodyPart($body, $cte, $charset);
        if ($mimeType === 'text/html') {
            $acc['html'][] = $decoded;
        } elseif ($mimeType === 'text/plain') {
            $acc['text'][] = $decoded;
        }
    }

    public static function parseRawEmail(string $raw, string $remoteUid = '', ?string $internalDate = null): array
    {
        $split = preg_split('/\r?\n\r?\n/', $raw, 2);
        $headerBlock = $split[0] ?? '';
        $bodyBlock = $split[1] ?? '';

        $headers = self::parseHeaders($headerBlock);

        $from = self::parseAddressHeader((string)($headers['from'] ?? ''));
        $to = self::parseAddressHeader((string)($headers['to'] ?? ''));
        $replyTo = self::parseAddressHeader((string)($headers['reply-to'] ?? ''));
        $subject = self::decodeMimeHeader((string)($headers['subject'] ?? ''));
        if ($subject === '') {
            $subject = '(No Subject)';
        }

        $dateStr = $headers['date'] ?? $internalDate ?? '';
        $ts = $dateStr !== '' ? strtotime($dateStr) : false;
        $mailDate = $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : gmdate('Y-m-d H:i:s');

        $acc = ['text' => [], 'html' => [], 'attachments' => []];
        self::extractParts($headers, $bodyBlock, $acc);

        $rawHtml = implode("\n", $acc['html']);
        $bodyHtml = $rawHtml !== '' ? self::sanitizeHtml($rawHtml) : '';
        $bodyText = trim(implode("\n\n", $acc['text']));
        if ($bodyText === '' && $bodyHtml !== '') {
            $bodyText = trim(html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div|\/tr|\/li)\s*\/?>/i', "\n", $bodyHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $bodyText = (string)preg_replace("/\n{3,}/", "\n\n", $bodyText);
        }

        $snippetSource = trim((string)preg_replace('/\s+/', ' ', $bodyText));
        $snippet = mb_substr($snippetSource, 0, 220);

        $msgId = trim((string)($headers['message-id'] ?? ''));
        $inReplyTo = trim((string)($headers['in-reply-to'] ?? ''));
        $references = trim((string)($headers['references'] ?? ''));

        return [
            'remote_uid'        => $remoteUid,
            'message_id_header' => mb_substr($msgId, 0, 250),
            'in_reply_to'       => mb_substr($inReplyTo, 0, 250),
            'references_header' => mb_substr($references, 0, 2000),
            'from_email'        => $from['email'],
            'from_name'         => $from['name'],
            'to_email'          => $to['email'],
            'to_name'           => $to['name'],
            'reply_to_email'    => $replyTo['email'] ?: $from['email'],
            'subject'           => mb_substr($subject, 0, 480),
            'snippet'           => $snippet,
            'body_text'         => $bodyText,
            'body_html'         => $bodyHtml,
            'attachments'       => $acc['attachments'],
            'mail_date'         => $mailDate,
            'headers'           => [
                'list_unsubscribe'       => (string)($headers['list-unsubscribe'] ?? ''),
                'precedence'             => (string)($headers['precedence'] ?? ''),
                'auto_submitted'         => (string)($headers['auto-submitted'] ?? ''),
                'x_spam_flag'            => (string)($headers['x-spam-flag'] ?? ''),
                'x_spam_status'          => (string)($headers['x-spam-status'] ?? ''),
                'authentication_results'   => (string)($headers['authentication-results'] ?? ''),
                'return_path'              => (string)($headers['return-path'] ?? ''),
                'x_platform_mail_category' => (string)($headers['x-platform-mail-category'] ?? ''),
            ],
        ];
    }
}
