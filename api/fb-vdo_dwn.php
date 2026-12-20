<?php
// create by https://t.me/shakib2016

define('FB_UA', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36');
define('FD_HOME', 'https://fdownloader.net/en');
define('FD_SEARCH', 'https://v3.fdownloader.net/api/ajaxSearch');
define('FD_ORIGIN', 'https://fdownloader.net');

function fb_can(string $fn): bool
{
    if (!function_exists($fn)) {
        return false;
    }
    $off = (string)ini_get('disable_functions');
    if ($off === '') {
        return true;
    }
    foreach (explode(',', $off) as $name) {
        if (strcasecmp(trim($name), $fn) === 0) {
            return false;
        }
    }
    return true;
}

function fb_entities(string $s): string
{
    return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function fb_space(string $s): string
{
    $r = preg_replace('/\s+/u', ' ', $s);
    return trim($r !== null ? $r : preg_replace('/\s+/', ' ', $s));
}

function fb_text(string $html): string
{
    return fb_space(fb_entities(strip_tags($html)));
}

function fb_ms(float $t0): int
{
    return (int)round((microtime(true) - $t0) * 1000);
}

function fb_self(): string
{
    $s = isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : 'fb.php';
    $b = basename(str_replace('\\', '/', $s));
    return preg_match('/\.php[0-9]?$/i', $b) === 1 ? $b : 'fb.php';
}

function fb_out($data, int $status = 200, array $headers = []): void
{
    $base = isset($GLOBALS['__fb_ob']) ? (int)$GLOBALS['__fb_ob'] : 0;
    while (ob_get_level() > $base) {
        if (!@ob_end_clean()) {
            break;
        }
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-API-Key');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($headers as $k => $v) {
            header($k . ': ' . $v);
        }
    }
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($data, $flags);
    echo $json !== false ? $json : '{"status":"error","code":"encode_failed","message":"JSON encoding failed."}';
    exit;
}

function fb_err(int $status, string $code, string $message, array $extra = []): void
{
    fb_out(array_merge(['status' => 'error', 'code' => $code, 'message' => $message], $extra), $status);
}

function fb_cache_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $dir = '';
    $list = [];
    if (fb_can('sys_get_temp_dir')) {
        $list[] = [(string)sys_get_temp_dir(), false];
    }
    $up = trim((string)ini_get('upload_tmp_dir'));
    if ($up !== '') {
        $list[] = [$up, false];
    }
    $list[] = [__DIR__ . DIRECTORY_SEPARATOR . '.fb_cache', true];
    foreach ($list as $item) {
        $d = rtrim((string)$item[0], '/\\');
        if ($d === '') {
            continue;
        }
        if (!@is_dir($d) && !@mkdir($d, 0750, true) && !@is_dir($d)) {
            continue;
        }
        $probe = $d . DIRECTORY_SEPARATOR . '.fb_' . substr(hash('sha256', __FILE__), 0, 10) . '.tmp';
        if (@file_put_contents($probe, '1', LOCK_EX) === false) {
            @unlink($probe);
            continue;
        }
        @unlink($probe);
        if ($item[1]) {
            @file_put_contents($d . DIRECTORY_SEPARATOR . 'index.html', '', LOCK_EX);
            @file_put_contents($d . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\nDeny from all\n", LOCK_EX);
        }
        $dir = $d;
        break;
    }
    return $dir;
}

function fb_cache_box(string $key): ?array
{
    $dir = fb_cache_dir();
    if ($dir === '') {
        return null;
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'fb_' . substr(hash('sha256', 'fbapi|' . $key), 0, 32) . '.json';
    if (!@is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $box = json_decode($raw, true);
    if (!is_array($box) || !isset($box['t']) || !is_numeric($box['t']) || !array_key_exists('v', $box) || !is_array($box['v'])) {
        return null;
    }
    if ((time() - (int)$box['t']) > 86400) {
        @unlink($file);
        return null;
    }
    return ['t' => (int)$box['t'], 'v' => $box['v'], 'f' => $file];
}

function fb_cache_get(string $key, int $ttl): ?array
{
    if ($ttl <= 0) {
        return null;
    }
    $box = fb_cache_box($key);
    if ($box === null || (time() - $box['t']) > $ttl) {
        return null;
    }
    return $box['v'];
}

function fb_cache_set(string $key, array $value): void
{
    $dir = fb_cache_dir();
    if ($dir === '') {
        return;
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'fb_' . substr(hash('sha256', 'fbapi|' . $key), 0, 32) . '.json';
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode(['t' => time(), 'v' => $value], $flags);
    if (is_string($json)) {
        @file_put_contents($file, $json, LOCK_EX);
    }
}

function fb_cache_del(string $key): void
{
    $dir = fb_cache_dir();
    if ($dir === '') {
        return;
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'fb_' . substr(hash('sha256', 'fbapi|' . $key), 0, 32) . '.json';
    if (@is_file($file)) {
        @unlink($file);
    }
}

function fb_inflate(string $body, string $encoding): string
{
    $enc = strtolower(trim($encoding));
    if ($body === '' || $enc === '') {
        return $body;
    }
    if (($enc === 'gzip' || $enc === 'x-gzip') && fb_can('gzdecode')) {
        $d = @gzdecode($body);
        return is_string($d) ? $d : $body;
    }
    if ($enc === 'deflate') {
        if (fb_can('gzuncompress')) {
            $d = @gzuncompress($body);
            if (is_string($d)) {
                return $d;
            }
        }
        if (fb_can('gzinflate')) {
            $d = @gzinflate($body);
            if (is_string($d)) {
                return $d;
            }
        }
    }
    return $body;
}

function fb_write_all($fp, string $data): bool
{
    $len = strlen($data);
    $off = 0;
    while ($off < $len) {
        if (!is_resource($fp) || feof($fp)) {
            return false;
        }
        $n = @fwrite($fp, substr($data, $off));
        if ($n === false || $n === 0) {
            return false;
        }
        $off += $n;
    }
    return true;
}

function fb_read_n($fp, int $len, float $deadline): ?string
{
    $buf = '';
    while (strlen($buf) < $len) {
        $left = $deadline - microtime(true);
        if ($left <= 0 || !is_resource($fp) || feof($fp)) {
            return null;
        }
        @stream_set_timeout($fp, max(1, (int)ceil($left)), 0);
        $part = @fread($fp, min(65536, $len - strlen($buf)));
        if ($part === false) {
            return null;
        }
        if ($part === '') {
            $meta = stream_get_meta_data($fp);
            if (!empty($meta['timed_out']) || feof($fp)) {
                return null;
            }
            usleep(20000);
            continue;
        }
        $buf .= $part;
    }
    return $buf;
}

function fb_read_head($fp, float $deadline): ?string
{
    $raw = '';
    while (strpos($raw, "\r\n\r\n") === false) {
        if (microtime(true) >= $deadline || !is_resource($fp) || feof($fp)) {
            return null;
        }
        $line = @fgets($fp, 4096);
        if ($line === false) {
            return null;
        }
        if ($line === '') {
            $meta = stream_get_meta_data($fp);
            if (!empty($meta['timed_out']) || feof($fp)) {
                return null;
            }
            usleep(20000);
            continue;
        }
        $raw .= $line;
        if (strlen($raw) > 32768) {
            return null;
        }
    }
    return $raw;
}

function fb_headers(string $raw): array
{
    $lines = preg_split('/\r\n|\n/', trim($raw));
    $out = ['status' => 0, 'h' => []];
    if (!is_array($lines) || empty($lines)) {
        return $out;
    }
    $first = array_shift($lines);
    if (is_string($first) && preg_match('~^HTTP/\S+\s+(\d{3})~i', $first, $m)) {
        $out['status'] = (int)$m[1];
    }
    foreach ($lines as $line) {
        $p = strpos((string)$line, ':');
        if ($p === false) {
            continue;
        }
        $k = strtolower(trim(substr((string)$line, 0, $p)));
        $v = trim(substr((string)$line, $p + 1));
        if ($k !== '') {
            $out['h'][$k] = isset($out['h'][$k]) ? $out['h'][$k] . ', ' . $v : $v;
        }
    }
    return $out;
}

function fb_socket_http(string $method, string $url, ?string $body, array $headerLines, int $hop = 0): array
{
    if ($hop > 4) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Too many redirects'];
    }
    $u = @parse_url($url);
    if (!is_array($u) || empty($u['host'])) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Invalid URL'];
    }
    $scheme = strtolower((string)($u['scheme'] ?? 'https'));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Unsupported scheme'];
    }
    $tls = $scheme === 'https';
    $host = (string)$u['host'];
    $port = isset($u['port']) ? (int)$u['port'] : ($tls ? 443 : 80);
    $path = !empty($u['path']) ? (string)$u['path'] : '/';
    if (!empty($u['query'])) {
        $path .= '?' . $u['query'];
    }
    $transports = function_exists('stream_get_transports') ? (array)stream_get_transports() : [];
    if ($tls && !in_array('ssl', $transports, true) && !in_array('tls', $transports, true)) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'OpenSSL is disabled in PHP'];
    }
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!is_resource($fp)) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $errstr !== '' ? $errstr : 'Socket error ' . $errno];
    }
    try {
        @stream_set_timeout($fp, 20);
        $deadline = microtime(true) + 20;
        $hostHdr = $host . ($port !== ($tls ? 443 : 80) ? ':' . $port : '');
        $lines = ['Host: ' . $hostHdr, 'Accept-Encoding: gzip, deflate', 'Connection: close'];
        foreach ($headerLines as $hl) {
            if (stripos($hl, 'Host:') !== 0 && stripos($hl, 'Accept-Encoding:') !== 0 && stripos($hl, 'Content-Length:') !== 0) {
                $lines[] = $hl;
            }
        }
        if ($body !== null) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }
        $req = $method . ' ' . $path . " HTTP/1.1\r\n" . implode("\r\n", $lines) . "\r\n\r\n" . ($body !== null ? $body : '');
        if (!fb_write_all($fp, $req)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Socket write failed'];
        }
        $head = fb_read_head($fp, $deadline);
        if ($head === null) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Socket read timed out'];
        }
        $hp = fb_headers($head);
        $status = (int)$hp['status'];
        if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($hp['h']['location'])) {
            $loc = trim((string)$hp['h']['location']);
            if (strpos($loc, '//') === 0) {
                $loc = $scheme . ':' . $loc;
            } elseif (strpos($loc, '/') === 0) {
                $loc = $scheme . '://' . $hostHdr . $loc;
            } elseif (preg_match('~^https?://~i', $loc) !== 1) {
                $basePath = preg_replace('~/[^/]*$~', '/', (string)($u['path'] ?? '/'));
                $loc = $scheme . '://' . $hostHdr . (string)$basePath . $loc;
            }
            if ($status === 303 || (($status === 301 || $status === 302) && $method !== 'GET')) {
                return fb_socket_http('GET', $loc, null, ['User-Agent: ' . FB_UA, 'Accept: */*'], $hop + 1);
            }
            return fb_socket_http($method, $loc, $body, $headerLines, $hop + 1);
        }
        $raw = '';
        $max = 16 * 1024 * 1024;
        $te = isset($hp['h']['transfer-encoding']) ? strtolower((string)$hp['h']['transfer-encoding']) : '';
        if (strpos($te, 'chunked') !== false) {
            while (microtime(true) < $deadline) {
                $szLine = @fgets($fp, 128);
                if (!is_string($szLine)) {
                    return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Bad chunked response'];
                }
                $semi = strpos($szLine, ';');
                $hex = trim($semi !== false ? substr($szLine, 0, $semi) : $szLine);
                if ($hex === '' || !ctype_xdigit($hex)) {
                    return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Bad chunk size'];
                }
                $sz = hexdec($hex);
                if ($sz === 0) {
                    break;
                }
                if (!is_int($sz) || $sz < 0 || strlen($raw) + $sz > $max) {
                    return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Response too large'];
                }
                $chunk = fb_read_n($fp, $sz, $deadline);
                if ($chunk === null) {
                    return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Chunk read failed'];
                }
                $raw .= $chunk;
                @fgets($fp, 8);
            }
        } elseif (isset($hp['h']['content-length']) && preg_match('/^\d+$/', trim((string)$hp['h']['content-length']))) {
            $cl = (int)trim((string)$hp['h']['content-length']);
            if ($cl > $max) {
                return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Response too large'];
            }
            $got = $cl > 0 ? fb_read_n($fp, $cl, $deadline) : '';
            if ($got === null) {
                return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Body read failed'];
            }
            $raw = $got;
        } else {
            while (!feof($fp) && microtime(true) < $deadline && strlen($raw) < $max) {
                $part = @fread($fp, 65536);
                if (!is_string($part) || $part === '') {
                    break;
                }
                $raw .= $part;
            }
        }
        $raw = fb_inflate($raw, isset($hp['h']['content-encoding']) ? (string)$hp['h']['content-encoding'] : '');
        return ['ok' => $status >= 200 && $status < 400, 'status' => $status, 'body' => $raw, 'error' => null];
    } finally {
        @fclose($fp);
    }
}

function fb_http(string $method, string $url, ?array $form = null, array $headers = []): array
{
    $method = strtoupper($method);
    $lines = ['User-Agent: ' . FB_UA, 'Accept-Language: en-US,en;q=0.9'];
    $hasAccept = false;
    foreach ($headers as $k => $v) {
        if (strtolower((string)$k) === 'accept') {
            $hasAccept = true;
        }
        $lines[] = $k . ': ' . $v;
    }
    if (!$hasAccept) {
        $lines[] = 'Accept: */*';
    }
    $body = $form !== null ? http_build_query($form, '', '&', PHP_QUERY_RFC3986) : null;
    $proxy = getenv('FB_UPSTREAM_PROXY');
    $proxy = is_string($proxy) ? trim($proxy) : '';

    if (fb_can('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            $curlLines = $lines;
            if ($body !== null) {
                $curlLines[] = 'Content-Length: ' . strlen($body);
            }
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => $curlLines,
                CURLOPT_ENCODING => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_NOSIGNAL => true,
            ];
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                if (defined('CURLOPT_REDIR_PROTOCOLS')) {
                    $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
            }
            if ($body !== null) {
                $opts[CURLOPT_POST] = true;
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
            if ($proxy !== '') {
                $opts[CURLOPT_PROXY] = $proxy;
                if (stripos($proxy, 'socks5h://') === 0 && defined('CURLPROXY_SOCKS5_HOSTNAME')) {
                    $opts[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5_HOSTNAME;
                } elseif (stripos($proxy, 'socks5://') === 0 && defined('CURLPROXY_SOCKS5')) {
                    $opts[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5;
                }
            }
            @curl_setopt_array($ch, $opts);
            $res = curl_exec($ch);
            $no = curl_errno($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);
            if (is_string($res) && $no === 0) {
                return ['ok' => $code >= 200 && $code < 400, 'status' => $code, 'body' => $res, 'error' => null];
            }
            return ['ok' => false, 'status' => $code, 'body' => '', 'error' => $err !== '' ? $err : 'cURL error ' . $no];
        }
    }

    if (filter_var((string)ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        $streamLines = array_merge($lines, ['Accept-Encoding: gzip, deflate', 'Connection: close']);
        $httpOpts = [
            'method' => $method,
            'header' => implode("\r\n", $streamLines),
            'timeout' => 20,
            'ignore_errors' => true,
            'follow_location' => 1,
            'max_redirects' => 6,
            'protocol_version' => 1.1,
        ];
        if ($body !== null) {
            $httpOpts['content'] = $body;
        }
        if ($proxy !== '' && preg_match('~^https?://~i', $proxy)) {
            $httpOpts['proxy'] = preg_replace('~^https?://~i', 'tcp://', $proxy);
            $httpOpts['request_fulluri'] = true;
        }
        $ctx = stream_context_create([
            'http' => $httpOpts,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        $block = '';
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hl) {
                if (preg_match('~^HTTP/\S+\s+\d{3}~i', (string)$hl)) {
                    $block = $hl . "\r\n";
                } else {
                    $block .= $hl . "\r\n";
                }
            }
        }
        $hp = fb_headers($block);
        $code = (int)$hp['status'];
        if (is_string($res)) {
            $enc = isset($hp['h']['content-encoding']) ? (string)$hp['h']['content-encoding'] : '';
            return ['ok' => $code >= 200 && $code < 400, 'status' => $code, 'body' => fb_inflate($res, $enc), 'error' => null];
        }
        $last = error_get_last();
        return ['ok' => false, 'status' => $code, 'body' => '', 'error' => is_array($last) && isset($last['message']) ? (string)$last['message'] : 'HTTP request failed'];
    }

    if (fb_can('stream_socket_client')) {
        return fb_socket_http($method, $url, $body, $lines);
    }

    return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Enable cURL, allow_url_fopen, or stream_socket_client in PHP settings.'];
}

function fb_api_headers(): array
{
    return [
        'Accept' => 'application/json, text/javascript, */*; q=0.01',
        'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8',
        'Origin' => FD_ORIGIN,
        'Referer' => FD_HOME . '/',
        'X-Requested-With' => 'XMLHttpRequest',
    ];
}

function fb_extract_url(string $input, int $depth = 0): string
{
    $in = fb_entities(trim($input));
    $zw = preg_replace('/^[\x{200B}-\x{200D}\x{FEFF}\s]+|[\x{200B}-\x{200D}\x{FEFF}\s]+$/u', '', $in);
    $in = $zw !== null ? $zw : $in;
    if ($in === '') {
        throw new InvalidArgumentException('Parameter "fb" is required. Example: ' . fb_self() . '?fb=https://www.facebook.com/share/v/...');
    }
    if (strlen($in) > 8192) {
        throw new InvalidArgumentException('URL is too long.');
    }
    if (preg_match('~https?://[^\s<>"\']+~i', $in, $m)) {
        $u = $m[0];
    } elseif (preg_match('~^(?:[\w-]+\.)*(?:facebook\.com|fb\.watch|fb\.me)/[^\s<>"\']+~i', $in, $m)) {
        $u = 'https://' . ltrim($m[0], '/');
    } else {
        throw new InvalidArgumentException('No valid Facebook video URL found in "fb".');
    }
    $u = rtrim($u, " \t\n\r\0\x0B.,;:!?\"'");
    while (substr($u, -1) === ')' && substr_count($u, ')') > substr_count($u, '(')) {
        $u = substr($u, 0, -1);
    }
    $u = rtrim($u, '.,;:!?');
    $p = @parse_url($u);
    if (!is_array($p) || empty($p['host'])) {
        throw new InvalidArgumentException('Malformed Facebook URL.');
    }
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        throw new InvalidArgumentException('Only http(s) URLs are supported.');
    }
    if (isset($p['user']) || isset($p['pass'])) {
        throw new InvalidArgumentException('URLs containing credentials are not allowed.');
    }
    $host = strtolower(rtrim((string)$p['host'], '.'));
    $ok = $host === 'facebook.com'
        || substr($host, -13) === '.facebook.com'
        || in_array($host, ['fb.watch', 'www.fb.watch', 'm.fb.watch', 'fb.me', 'www.fb.me'], true);
    if (!$ok) {
        throw new InvalidArgumentException('URL must belong to facebook.com or fb.watch.');
    }
    if (($host === 'l.facebook.com' || $host === 'lm.facebook.com') && !empty($p['query'])) {
        if ($depth >= 3) {
            throw new InvalidArgumentException('Too many Facebook redirect wrappers.');
        }
        $qs = [];
        parse_str((string)$p['query'], $qs);
        if (!empty($qs['u']) && is_string($qs['u'])) {
            return fb_extract_url($qs['u'], $depth + 1);
        }
    }
    $path = (string)($p['path'] ?? '/');
    if (($path === '' || $path === '/') && empty($p['query'])) {
        throw new InvalidArgumentException('Send a specific video, reel, watch, or post link (not the Facebook homepage).');
    }
    return $u;
}

function fb_video_key(string $url): string
{
    $p = @parse_url($url);
    if (!is_array($p)) {
        return 'u:' . $url;
    }
    $host = strtolower((string)($p['host'] ?? ''));
    $shortHost = preg_replace('/^(?:www|m|web|mbasic)\./i', '', $host);
    $host = $shortHost !== null ? $shortHost : $host;
    $path = (string)($p['path'] ?? '/');
    $qs = [];
    parse_str((string)($p['query'] ?? ''), $qs);
    if (!empty($qs['story_fbid']) && is_scalar($qs['story_fbid'])) {
        $tail = !empty($qs['id']) && is_scalar($qs['id']) ? ':' . (string)$qs['id'] : '';
        return 'story:' . (string)$qs['story_fbid'] . $tail;
    }
    if (!empty($qs['v']) && is_scalar($qs['v']) && preg_match('/^\d+$/', (string)$qs['v'])) {
        return 'id:' . (string)$qs['v'];
    }
    if (preg_match('~/(?:videos|reels?|watch|posts)(?:/[^/?&]+)?/(\d{6,}|pfbid\w+)~i', $path, $m)) {
        return 'id:' . $m[1];
    }
    if (preg_match('~/(pfbid\w+)~i', $path, $m)) {
        return 'id:' . $m[1];
    }
    if (in_array($host, ['fb.watch', 'fb.me'], true) && preg_match('~^/([A-Za-z0-9_-]+)~', $path, $m)) {
        return 'short:' . $host . '/' . $m[1];
    }
    if (preg_match('~^/share/([vrp])/([A-Za-z0-9_-]+)~i', $path, $m)) {
        return 'share:' . strtolower($m[1]) . '/' . $m[2];
    }
    foreach (['mibextid', 'rdid', 'share_url', 'fs', 's', 'ref', 'refsrc', 'locale', '__cft__', '__tn__', '_rdr', 'paipv', 'eav', 'sfnsn'] as $drop) {
        unset($qs[$drop]);
    }
    ksort($qs);
    $q = http_build_query($qs, '', '&', PHP_QUERY_RFC3986);
    return 'u:' . $host . rtrim($path, '/') . ($q !== '' ? '?' . $q : '');
}

function fb_var(string $html, string $name): ?string
{
    if (preg_match('~\b' . preg_quote($name, '~') . '\s*=\s*["\']([^"\']*)["\']~', $html, $m)) {
        return fb_entities($m[1]);
    }
    return null;
}

function fb_boot(bool $refresh = false): array
{
    $box = fb_cache_box('bootstrap');
    if (!$refresh && $box !== null && (time() - $box['t']) <= 300 && !empty($box['v']['search_url'])) {
        return $box['v'];
    }
    $cfg = [
        'k_exp' => '',
        'k_token' => '',
        'search_url' => FD_SEARCH,
        'convert_url' => 'https://s9.vidcdn.app/api/json/convert',
        'prefix' => 'FDownloader.net',
    ];
    if ($box !== null && !empty($box['v']['search_url'])) {
        $cfg = array_merge($cfg, $box['v']);
    }
    $resp = fb_http('GET', FD_HOME, null, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']);
    if ($resp['ok'] && $resp['body'] !== '') {
        $html = $resp['body'];
        $exp = fb_var($html, 'k_exp');
        $tok = fb_var($html, 'k_token');
        $search = fb_var($html, 'k_url_search');
        $convert = fb_var($html, 'k_url_convert');
        $prefix = fb_var($html, 'k_prefix_name');
        if ($exp !== null && preg_match('/^\d+$/', $exp)) {
            $cfg['k_exp'] = $exp;
        }
        if ($tok !== null && preg_match('/^[A-Za-z0-9_-]{8,}$/', $tok)) {
            $cfg['k_token'] = $tok;
        }
        if ($search !== null && preg_match('~^https://[\w.-]+/api/ajaxSearch$~i', $search)) {
            $cfg['search_url'] = $search;
        }
        if ($convert !== null && preg_match('~^https://[\w.-]+/api/json/convert$~i', $convert)) {
            $cfg['convert_url'] = $convert;
        }
        if ($prefix !== null && $prefix !== '' && strlen($prefix) <= 120) {
            $cfg['prefix'] = $prefix;
        }
        fb_cache_set('bootstrap', $cfg);
    }
    return $cfg;
}

function fb_search_once(string $fbUrl, array $boot, string $cfToken): array
{
    $form = [
        'k_exp' => (string)$boot['k_exp'],
        'k_token' => (string)$boot['k_token'],
        'q' => $fbUrl,
        'lang' => 'en',
        'web' => 'fdownloader.net',
        'v' => 'v2',
        'w' => '',
        'cftoken' => $cfToken,
    ];
    $resp = fb_http('POST', (string)$boot['search_url'], $form, fb_api_headers());
    $json = json_decode((string)$resp['body'], true);
    if (!$resp['ok']) {
        return [
            'http' => (int)$resp['status'],
            'json' => is_array($json) ? $json : null,
            'error' => $resp['error'] !== null ? (string)$resp['error'] : 'Upstream HTTP ' . (int)$resp['status'],
        ];
    }
    if (!is_array($json)) {
        return ['http' => (int)$resp['status'], 'json' => null, 'error' => 'Upstream returned invalid JSON'];
    }
    return ['http' => (int)$resp['status'], 'json' => $json, 'error' => null];
}

function fb_search(string $fbUrl, array &$boot, ?string $cfToken, bool $refresh): array
{
    $up = fb_search_once($fbUrl, $boot, $cfToken !== null ? $cfToken : '');
    if (!$refresh && $cfToken === null && ($up['json'] === null || in_array((int)$up['http'], [403, 419, 429], true))) {
        $fresh = fb_boot(true);
        if ($fresh !== $boot) {
            $boot = $fresh;
            $up = fb_search_once($fbUrl, $boot, '');
        }
    }
    return $up;
}

function fb_jwt(string $url): array
{
    $p = @parse_url($url);
    if (!is_array($p) || empty($p['query'])) {
        return [];
    }
    $qs = [];
    parse_str((string)$p['query'], $qs);
    if (empty($qs['token']) || !is_string($qs['token'])) {
        return [];
    }
    $seg = explode('.', $qs['token']);
    if (count($seg) < 2 || $seg[1] === '') {
        return [];
    }
    $b64 = strtr($seg[1], '-_', '+/');
    $mod = strlen($b64) % 4;
    if ($mod > 0) {
        $b64 .= str_repeat('=', 4 - $mod);
    }
    $raw = base64_decode($b64, true);
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function fb_dur_label(string $text): ?string
{
    if (preg_match('/\b(?:(?:\d{1,3}:)?\d{1,2}:\d{2})\b/', fb_space($text), $m)) {
        return $m[0];
    }
    return null;
}

function fb_dur_sec(?string $label): ?int
{
    if ($label === null || !preg_match('/^(?:(\d{1,3}):)?(\d{1,2}):(\d{2})$/', $label, $m)) {
        return null;
    }
    $h = isset($m[1]) && $m[1] !== '' ? (int)$m[1] : 0;
    return $h * 3600 + (int)$m[2] * 60 + (int)$m[3];
}

function fb_res(?string $text): ?string
{
    if ($text !== null && preg_match('/(\d{3,4})\s*p/i', $text, $m)) {
        return (int)$m[1] . 'p';
    }
    return null;
}

function fb_rank(?string $res): int
{
    return $res !== null ? (int)$res : 0;
}

function fb_attrs(string $tag): array
{
    $out = [];
    if (preg_match_all('~([a-zA-Z_:][\w:.-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))~', $tag, $m, PREG_SET_ORDER)) {
        foreach ($m as $it) {
            $val = '';
            foreach ([2, 3, 4] as $i) {
                if (isset($it[$i]) && $it[$i] !== '') {
                    $val = $it[$i];
                    break;
                }
            }
            $out[strtolower($it[1])] = fb_entities($val);
        }
    }
    return $out;
}

function fb_input(string $html, string $id): ?string
{
    if (preg_match_all('~<input\b[^>]*>~i', $html, $tags)) {
        foreach ($tags[0] as $tag) {
            $a = fb_attrs($tag);
            if (isset($a['id']) && strcasecmp($a['id'], $id) === 0 && isset($a['value'])) {
                return trim($a['value']);
            }
        }
    }
    return null;
}

function fb_ready_row(string $label, string $downloadUrl, int $idx): array
{
    $jwt = fb_jwt($downloadUrl);
    $direct = isset($jwt['url']) && is_string($jwt['url']) && preg_match('~^https?://~i', $jwt['url']) ? $jwt['url'] : $downloadUrl;
    $isHd = stripos($label, 'HD') !== false && stripos($label, 'SD') === false;
    $isSd = stripos($label, 'SD') !== false;
    $res = fb_res($label);
    $exp = isset($jwt['exp']) && is_numeric($jwt['exp']) ? (int)$jwt['exp'] : null;
    return [
        'quality' => $label,
        'resolution' => $res,
        'tag' => $isHd ? 'hd' : ($isSd ? 'sd' : 'ready'),
        'format' => 'mp4',
        'has_audio' => true,
        'needs_render' => false,
        'url' => $direct,
        'direct_url' => $direct,
        'download_url' => $downloadUrl,
        'filename' => isset($jwt['filename']) && is_string($jwt['filename']) ? $jwt['filename'] : null,
        'expires_at' => $exp,
        'expires_in' => $exp !== null ? max(0, $exp - time()) : null,
        '_r' => fb_rank($res),
        '_i' => $idx,
    ];
}

function fb_render_row(string $quality, string $videoUrl, ?string $vtype, ?string $vcodec, ?string $audioUrl, string $baseQuery, int $idx): array
{
    $quality = fb_space($quality);
    $res = fb_res($quality);
    $type = $vtype !== null && trim($vtype) !== '' ? trim($vtype) : 'video/mp4';
    $codec = $vcodec !== null && trim($vcodec) !== '' ? trim($vcodec) : null;
    return [
        'quality' => $quality,
        'resolution' => $res,
        'tag' => 'render',
        'format' => 'mp4',
        'has_audio' => false,
        'needs_render' => true,
        'note' => 'Video-only stream. Open render_api to get merged MP4 with audio.',
        'video_url' => $videoUrl,
        'video_type' => $type,
        'video_codec' => $codec,
        'audio_url' => $audioUrl,
        'render_api' => fb_self() . '?' . $baseQuery . '&render=' . rawurlencode($res !== null ? $res : $quality),
        '_r' => fb_rank($res),
        '_i' => $idx,
    ];
}

function fb_parse_dom(string $html, string $baseQuery, array &$st): void
{
    if (!class_exists('DOMDocument') || !class_exists('DOMXPath')) {
        return;
    }
    $prev = function_exists('libxml_use_internal_errors') ? libxml_use_internal_errors(true) : false;
    $doc = new DOMDocument('1.0', 'UTF-8');
    $flags = 0;
    foreach (['LIBXML_NOERROR', 'LIBXML_NOWARNING', 'LIBXML_NONET'] as $c) {
        if (defined($c)) {
            $flags |= constant($c);
        }
    }
    $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div>' . $html . '</div></body></html>';
    $loaded = @$doc->loadHTML($wrapped, $flags);
    if (function_exists('libxml_clear_errors')) {
        libxml_clear_errors();
    }
    if (function_exists('libxml_use_internal_errors')) {
        libxml_use_internal_errors($prev);
    }
    if (!$loaded) {
        return;
    }
    $xp = new DOMXPath($doc);
    $one = function (string $q, $ctx = null) use ($xp) {
        $list = $ctx === null ? @$xp->query($q) : @$xp->query($q, $ctx);
        return $list !== false && $list->length > 0 ? $list->item(0) : null;
    };

    $n = $one('//*[@id="FbId"]');
    if ($n instanceof DOMElement) {
        $st['id'] = trim($n->getAttribute('value'));
    }
    $n = $one('//div[contains(@class,"detail")]//h3');
    if ($n === null) {
        $n = $one('//h3');
    }
    if ($n !== null && fb_space((string)$n->textContent) !== '') {
        $st['title'] = fb_space((string)$n->textContent);
    }
    $ps = @$xp->query('//div[contains(@class,"detail")]//p | //p');
    if ($ps !== false) {
        foreach ($ps as $p) {
            $d = fb_dur_label((string)$p->textContent);
            if ($d !== null) {
                $st['duration'] = $d;
                break;
            }
        }
    }
    $n = $one('//div[contains(@class,"thumbnail")]//img[@src]');
    if (!$n instanceof DOMElement || trim($n->getAttribute('src')) === '') {
        $n = $one('//img[contains(@src,"fbcdn.net")]');
    }
    if ($n instanceof DOMElement && trim($n->getAttribute('src')) !== '') {
        $st['thumbnail'] = trim(fb_entities($n->getAttribute('src')));
    }
    $n = $one('//video[@id="vid"]');
    if (!$n instanceof DOMElement) {
        $n = $one('//video');
    }
    if ($n instanceof DOMElement) {
        if (trim($n->getAttribute('src')) !== '') {
            $st['preview_url'] = trim(fb_entities($n->getAttribute('src')));
        } else {
            $src = $one('.//source[@src]', $n);
            if ($src instanceof DOMElement && trim($src->getAttribute('src')) !== '') {
                $st['preview_url'] = trim(fb_entities($src->getAttribute('src')));
            }
        }
        if ($st['thumbnail'] === null && trim($n->getAttribute('poster')) !== '') {
            $st['thumbnail'] = trim(fb_entities($n->getAttribute('poster')));
        }
    }
    $n = $one('//*[@id="audioUrl"]');
    if ($n instanceof DOMElement && trim($n->getAttribute('value')) !== '') {
        $st['audio_url'] = trim(fb_entities($n->getAttribute('value')));
    }
    $n = $one('//*[@id="audioType"]');
    if ($n instanceof DOMElement && trim($n->getAttribute('value')) !== '') {
        $st['audio_type'] = trim($n->getAttribute('value'));
    }

    $rows = @$xp->query('//tr[.//td[contains(@class,"video-quality")]]');
    if ($rows === false) {
        return;
    }
    foreach ($rows as $tr) {
        if (!$tr instanceof DOMElement) {
            continue;
        }
        $qn = $one('.//td[contains(@class,"video-quality")]', $tr);
        $label = $qn !== null ? fb_space((string)$qn->textContent) : '';
        if ($label === '') {
            continue;
        }
        $idx = count($st['formats']);
        $a = $one('.//a[contains(@class,"download-link-fb")][@href]', $tr);
        if (!$a instanceof DOMElement || trim($a->getAttribute('href')) === '') {
            $a = $one('.//a[contains(@href,"dl.snapcdn.app")][@href]', $tr);
        }
        if ($a instanceof DOMElement && trim($a->getAttribute('href')) !== '') {
            $st['formats'][] = fb_ready_row($label, trim(fb_entities($a->getAttribute('href'))), $idx);
            continue;
        }
        $b = $one('.//*[@data-videourl]', $tr);
        if ($b instanceof DOMElement && trim($b->getAttribute('data-videourl')) !== '') {
            $fq = trim($b->getAttribute('data-fquality'));
            $st['formats'][] = fb_render_row(
                $fq !== '' ? $fq : $label,
                trim(fb_entities($b->getAttribute('data-videourl'))),
                $b->getAttribute('data-videotype'),
                $b->getAttribute('data-videocodec'),
                $st['audio_url'],
                $baseQuery,
                $idx
            );
            continue;
        }
        $mp = $one('.//*[@data-fquality and contains(translate(@onclick,"MP3","mp3"),"mp3")]', $tr);
        if ($mp instanceof DOMElement) {
            $rawQ = trim($mp->getAttribute('data-fquality'));
            $kbps = preg_replace('/\D+/', '', $rawQ !== '' ? $rawQ : $label);
        } elseif (stripos($label, 'kbps') !== false || stripos($label, 'mp3') !== false) {
            $kbps = preg_replace('/\D+/', '', $label);
        } else {
            $kbps = '';
        }
        if (is_string($kbps) && $kbps !== '') {
            $st['mp3'][] = $kbps;
        }
    }
}

function fb_parse_regex(string $html, string $baseQuery, array &$st, bool $withRows): void
{
    if ($st['id'] === '') {
        $v = fb_input($html, 'FbId');
        if ($v !== null) {
            $st['id'] = $v;
        }
    }
    if ($st['audio_url'] === null) {
        $v = fb_input($html, 'audioUrl');
        if ($v !== null && $v !== '') {
            $st['audio_url'] = $v;
        }
    }
    $v = fb_input($html, 'audioType');
    if ($v !== null && $v !== '') {
        $st['audio_type'] = $v;
    }
    if ($st['title'] === 'Facebook Video' && preg_match('~<h3\b[^>]*>([\s\S]*?)</h3>~i', $html, $m)) {
        $t = fb_text($m[1]);
        if ($t !== '') {
            $st['title'] = $t;
        }
    }
    if ($st['thumbnail'] === null) {
        if (preg_match('~<div\b[^>]*class\s*=\s*["\'][^"\']*thumbnail[^"\']*["\'][^>]*>[\s\S]{0,4000}?<img\b([^>]*)>~i', $html, $m)
            || preg_match('~<img\b([^>]*fbcdn\.net[^>]*)>~i', $html, $m)) {
            $a = fb_attrs($m[1]);
            if (!empty($a['src'])) {
                $st['thumbnail'] = trim($a['src']);
            }
        }
    }
    if (preg_match('~<video\b([^>]*)>([\s\S]*?)</video>~i', $html, $m)) {
        $a = fb_attrs($m[1]);
        if ($st['preview_url'] === null && !empty($a['src'])) {
            $st['preview_url'] = trim($a['src']);
        } elseif ($st['preview_url'] === null && preg_match('~<source\b([^>]*)>~i', $m[2], $sm)) {
            $sa = fb_attrs($sm[1]);
            if (!empty($sa['src'])) {
                $st['preview_url'] = trim($sa['src']);
            }
        }
        if ($st['thumbnail'] === null && !empty($a['poster'])) {
            $st['thumbnail'] = trim($a['poster']);
        }
    }
    if ($st['duration'] === null) {
        if (preg_match('~<p\b[^>]*>\s*(?:[^0-9<]{0,30})?((?:\d{1,3}:)?\d{1,2}:\d{2})\s*</p>~i', $html, $m)) {
            $st['duration'] = $m[1];
        } else {
            $d = fb_dur_label(strip_tags($html));
            if ($d !== null) {
                $st['duration'] = $d;
            }
        }
    }
    if (!$withRows || !preg_match_all('~<tr\b[^>]*>([\s\S]*?)</tr>~i', $html, $rows)) {
        return;
    }
    foreach ($rows[1] as $row) {
        if (!preg_match('~<td\b([^>]*class\s*=\s*["\'][^"\']*video-quality[^"\']*["\'][^>]*)>([\s\S]*?)</td>~i', $row, $qm)) {
            continue;
        }
        $label = fb_text($qm[2]);
        if ($label === '') {
            continue;
        }
        $idx = count($st['formats']);
        $done = false;
        if (preg_match_all('~<(?:a|button)\b([^>]*)>~i', $row, $tags)) {
            foreach ($tags[1] as $tag) {
                $a = fb_attrs($tag);
                if (!empty($a['href']) && (stripos((string)($a['class'] ?? ''), 'download-link-fb') !== false || stripos($a['href'], 'dl.snapcdn.app') !== false)) {
                    $st['formats'][] = fb_ready_row($label, trim($a['href']), $idx);
                    $done = true;
                    break;
                }
                if (!empty($a['data-videourl'])) {
                    $fq = !empty($a['data-fquality']) ? trim($a['data-fquality']) : $label;
                    $st['formats'][] = fb_render_row($fq, trim($a['data-videourl']), $a['data-videotype'] ?? null, $a['data-videocodec'] ?? null, $st['audio_url'], $baseQuery, $idx);
                    $done = true;
                    break;
                }
                if (!empty($a['data-fquality']) && ((isset($a['onclick']) && stripos($a['onclick'], 'mp3') !== false) || stripos($label, 'kbps') !== false)) {
                    $kbps = preg_replace('/\D+/', '', (string)$a['data-fquality']);
                    if (is_string($kbps) && $kbps !== '') {
                        $st['mp3'][] = $kbps;
                        $done = true;
                    }
                }
            }
        }
        if (!$done && (stripos($label, 'kbps') !== false || stripos($label, 'mp3') !== false)) {
            $kbps = preg_replace('/\D+/', '', $label);
            if (is_string($kbps) && $kbps !== '') {
                $st['mp3'][] = $kbps;
            }
        }
    }
}

function fb_parse(string $html, string $sourceUrl, array $boot, bool $isLive): array
{
    $meta = [
        'c_token' => '',
        'k_exp' => (string)$boot['k_exp'],
        'convert_url' => (string)$boot['convert_url'],
        'prefix' => (string)$boot['prefix'],
    ];
    $ct = fb_var($html, 'c_token');
    if ($ct !== null && preg_match('/^[A-Za-z0-9_-]{8,}$/', $ct)) {
        $meta['c_token'] = $ct;
    }
    $ke = fb_var($html, 'k_exp');
    if ($ke !== null && preg_match('/^\d+$/', $ke)) {
        $meta['k_exp'] = $ke;
    }
    $cu = fb_var($html, 'k_url_convert');
    if ($cu !== null && preg_match('~^https://[\w.-]+/api/json/convert$~i', $cu)) {
        $meta['convert_url'] = $cu;
    }

    $baseQuery = 'fb=' . rawurlencode($sourceUrl);
    $st = [
        'id' => '',
        'title' => 'Facebook Video',
        'duration' => null,
        'thumbnail' => null,
        'preview_url' => null,
        'audio_url' => null,
        'audio_type' => 'audio/mp4',
        'formats' => [],
        'mp3' => [],
    ];
    fb_parse_dom($html, $baseQuery, $st);
    if (empty($st['formats']) || $st['audio_url'] === null || $st['thumbnail'] === null || $st['duration'] === null || empty($st['mp3'])) {
        fb_parse_regex($html, $baseQuery, $st, empty($st['formats']));
    }

    usort($st['formats'], function (array $a, array $b): int {
        if ((int)$a['_r'] !== (int)$b['_r']) {
            return (int)$b['_r'] <=> (int)$a['_r'];
        }
        $aa = !empty($a['has_audio']) ? 1 : 0;
        $ba = !empty($b['has_audio']) ? 1 : 0;
        if ($aa !== $ba) {
            return $ba <=> $aa;
        }
        return (int)$a['_i'] <=> (int)$b['_i'];
    });

    $ready = [];
    $formats = [];
    foreach ($st['formats'] as $f) {
        unset($f['_r'], $f['_i']);
        $formats[] = $f;
        if (empty($f['needs_render']) && !empty($f['url'])) {
            $ready[] = $f;
        }
    }
    $hd = null;
    $sd = null;
    $hdDl = null;
    $sdDl = null;
    foreach ($ready as $f) {
        if ($f['tag'] === 'hd' && $hd === null) {
            $hd = (string)$f['url'];
            $hdDl = (string)$f['download_url'];
        } elseif ($f['tag'] === 'sd' && $sd === null) {
            $sd = (string)$f['url'];
            $sdDl = (string)$f['download_url'];
        }
    }
    if ($hd === null && !empty($ready)) {
        $hd = (string)$ready[0]['url'];
        $hdDl = (string)$ready[0]['download_url'];
    }
    if ($sd === null && count($ready) > 1) {
        $last = $ready[count($ready) - 1];
        if ((string)$last['url'] !== (string)$hd) {
            $sd = (string)$last['url'];
            $sdDl = (string)$last['download_url'];
        }
    }
    $mp3 = array_values(array_unique($st['mp3']));
    usort($mp3, function (string $a, string $b): int {
        return (int)$b <=> (int)$a;
    });

    return [
        'status' => 'ok',
        'source' => 'fdownloader.net',
        'id' => $st['id'] !== '' ? $st['id'] : null,
        'url' => $sourceUrl,
        'title' => $st['title'],
        'duration' => $st['duration'],
        'duration_seconds' => fb_dur_sec($st['duration']),
        'thumbnail' => $st['thumbnail'],
        'preview_url' => $st['preview_url'],
        'is_live' => $isLive,
        'links' => [
            'best' => $hd !== null ? $hd : $sd,
            'hd' => $hd,
            'sd' => $sd,
            'best_download' => $hd !== null ? $hdDl : $sdDl,
            'hd_download' => $hdDl,
            'sd_download' => $sdDl,
        ],
        'formats' => $formats,
        'audio' => [
            'url' => $st['audio_url'],
            'type' => $st['audio_type'],
            'mp3_bitrates_kbps' => $mp3,
            'mp3_render_api_example' => !empty($mp3) ? (fb_self() . '?' . $baseQuery . '&render=mp3&quality=' . $mp3[0]) : null,
        ],
        '_r' => [
            'c_token' => $meta['c_token'],
            'k_exp' => $meta['k_exp'],
            'convert_url' => $meta['convert_url'],
            'prefix' => $meta['prefix'],
            'audio_url' => $st['audio_url'],
            'audio_type' => $st['audio_type'],
            'fb_id' => $st['id'],
        ],
    ];
}

function fb_bytes(int $n): string
{
    if (fb_can('random_bytes')) {
        try {
            return random_bytes($n);
        } catch (Throwable $e) {
        }
    }
    if (fb_can('openssl_random_pseudo_bytes')) {
        $b = openssl_random_pseudo_bytes($n);
        if (is_string($b) && strlen($b) === $n) {
            return $b;
        }
    }
    $out = '';
    while (strlen($out) < $n) {
        $out .= hash('sha256', uniqid((string)mt_rand(), true) . microtime(true), true);
    }
    return substr($out, 0, $n);
}

function fb_mask(string $payload, string $key): string
{
    $len = strlen($payload);
    if ($len === 0) {
        return '';
    }
    return $payload ^ substr(str_repeat($key, (int)ceil($len / 4)), 0, $len);
}

function fb_ws_send($fp, string $payload, int $opcode = 1): bool
{
    $key = fb_bytes(4);
    $len = strlen($payload);
    $head = chr(0x80 | ($opcode & 0x0f));
    if ($len < 126) {
        $head .= chr(0x80 | $len);
    } elseif ($len <= 0xffff) {
        $head .= chr(0x80 | 126) . pack('n', $len);
    } else {
        $head .= chr(0x80 | 127) . pack('NN', 0, $len);
    }
    return fb_write_all($fp, $head . $key . fb_mask($payload, $key));
}

function fb_ws_wait(string $convertUrl, string $jobId, string $prefix): array
{
    $u = @parse_url($convertUrl);
    if (!is_array($u) || empty($u['host'])) {
        return ['done' => false, 'error' => 'Invalid convert URL'];
    }
    $host = strtolower((string)$u['host']);
    $tls = strtolower((string)($u['scheme'] ?? 'https')) !== 'http';
    $port = isset($u['port']) ? (int)$u['port'] : ($tls ? 443 : 80);
    $transports = function_exists('stream_get_transports') ? (array)stream_get_transports() : [];
    if ($tls && !in_array('ssl', $transports, true) && !in_array('tls', $transports, true)) {
        return ['done' => false, 'error' => 'PHP OpenSSL is required to wait for render status.'];
    }
    if (!fb_can('stream_socket_client')) {
        return ['done' => false, 'error' => 'stream_socket_client is disabled in PHP.'];
    }
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!is_resource($fp)) {
        return ['done' => false, 'error' => 'WebSocket connect failed: ' . ($errstr !== '' ? $errstr : (string)$errno), 'retry_convert' => true];
    }
    try {
        $key = base64_encode(fb_bytes(16));
        $path = '/sub/' . rawurlencode($jobId) . '?fname=' . rawurlencode($prefix);
        $hostHdr = $host . ($port !== ($tls ? 443 : 80) ? ':' . $port : '');
        $req = 'GET ' . $path . " HTTP/1.1\r\n"
            . 'Host: ' . $hostHdr . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . $key . "\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . 'Origin: ' . FD_ORIGIN . "\r\n"
            . 'User-Agent: ' . FB_UA . "\r\n\r\n";
        @stream_set_timeout($fp, 10);
        if (!fb_write_all($fp, $req)) {
            return ['done' => false, 'error' => 'WebSocket handshake write failed', 'retry_convert' => true];
        }
        $head = fb_read_head($fp, microtime(true) + 10);
        if ($head === null) {
            return ['done' => false, 'error' => 'WebSocket handshake timed out', 'retry_convert' => true];
        }
        $cut = strpos($head, "\r\n\r\n");
        $hp = fb_headers($cut !== false ? substr($head, 0, $cut) : $head);
        $pendingBuf = $cut !== false ? substr($head, $cut + 4) : '';
        if ((int)$hp['status'] !== 101) {
            return ['done' => false, 'error' => 'WebSocket upgrade rejected (HTTP ' . (int)$hp['status'] . ')', 'retry_convert' => true];
        }
        if (!empty($hp['h']['sec-websocket-accept'])) {
            $want = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            if (!hash_equals($want, trim((string)$hp['h']['sec-websocket-accept']))) {
                return ['done' => false, 'error' => 'WebSocket accept key mismatch', 'retry_convert' => true];
            }
        }
        $deadline = microtime(true) + 40;
        $progress = null;
        $frag = '';
        $fragOp = 0;
        $read = function (int $n) use ($fp, &$pendingBuf, $deadline): ?string {
            if ($n <= 0) {
                return '';
            }
            $out = '';
            if ($pendingBuf !== '') {
                $out = substr($pendingBuf, 0, $n);
                $pendingBuf = (string)substr($pendingBuf, strlen($out));
            }
            if (strlen($out) < $n) {
                $more = fb_read_n($fp, $n - strlen($out), $deadline);
                if ($more === null) {
                    return null;
                }
                $out .= $more;
            }
            return $out;
        };

        while (microtime(true) < $deadline) {
            $hdr = $read(2);
            if ($hdr === null || strlen($hdr) < 2) {
                break;
            }
            $b1 = ord($hdr[0]);
            $b2 = ord($hdr[1]);
            $fin = ($b1 & 0x80) !== 0;
            $op = $b1 & 0x0f;
            $masked = ($b2 & 0x80) !== 0;
            $len = $b2 & 0x7f;
            if ($len === 126) {
                $ext = $read(2);
                if ($ext === null) {
                    break;
                }
                $un = unpack('nlen', $ext);
                $len = is_array($un) ? (int)$un['len'] : -1;
            } elseif ($len === 127) {
                $ext = $read(8);
                if ($ext === null) {
                    break;
                }
                $un = unpack('Nhi/Nlo', $ext);
                if (!is_array($un) || (int)$un['hi'] !== 0) {
                    return ['done' => false, 'error' => 'WebSocket frame too large'];
                }
                $len = (int)$un['lo'];
            }
            if ($len < 0 || $len > 4 * 1024 * 1024) {
                return ['done' => false, 'error' => 'Unexpected WebSocket frame size'];
            }
            $mk = '';
            if ($masked) {
                $got = $read(4);
                if ($got === null || strlen($got) !== 4) {
                    break;
                }
                $mk = $got;
            }
            $payload = $len > 0 ? $read($len) : '';
            if ($payload === null) {
                break;
            }
            if ($masked && $mk !== '') {
                $payload = fb_mask($payload, $mk);
            }
            if ($op === 9) {
                @fb_ws_send($fp, $payload, 10);
                continue;
            }
            if ($op === 10) {
                continue;
            }
            if ($op === 8) {
                break;
            }
            if ($op === 1 || $op === 2 || $op === 0) {
                if ($op === 0) {
                    $frag .= $payload;
                } else {
                    $frag = $payload;
                    $fragOp = $op;
                }
                if (!$fin || $fragOp !== 1) {
                    continue;
                }
                $msg = json_decode($frag, true);
                $frag = '';
                if (!is_array($msg)) {
                    continue;
                }
                $act = isset($msg['action']) && is_scalar($msg['action']) ? strtolower((string)$msg['action']) : '';
                if ($act === 'progress' && isset($msg['value']) && is_numeric($msg['value'])) {
                    $progress = max(0, min(99, (int)$msg['value']));
                    continue;
                }
                if ($act === 'success') {
                    foreach (['d_url', 'url', 'result'] as $uk) {
                        if (!empty($msg[$uk]) && is_string($msg[$uk]) && preg_match('~^https?://~i', $msg[$uk])) {
                            @fb_ws_send($fp, '', 8);
                            $size = isset($msg['fileSize']) && is_scalar($msg['fileSize']) ? (string)$msg['fileSize'] : null;
                            return ['done' => true, 'url' => $msg[$uk], 'file_size' => $size];
                        }
                    }
                }
                if ($act === 'error' || $act === 'fail' || $act === 'failed') {
                    return ['done' => false, 'error' => 'Upstream render failed', 'retry_convert' => true];
                }
            }
        }
        return ['done' => false, 'pending' => true, 'progress' => $progress, 'error' => 'Still converting. Request the same render URL again in a few seconds.'];
    } finally {
        @fclose($fp);
    }
}

function fb_render_ok(array $base, string $url, ?string $size, ?string $jobId, float $t0, bool $cached = false): array
{
    $jwt = fb_jwt($url);
    $exp = isset($jwt['exp']) && is_numeric($jwt['exp']) ? (int)$jwt['exp'] : null;
    $out = array_merge($base, [
        'status' => 'ok',
        'type' => 'render',
        'url' => $url,
        'download_url' => $url,
        'filename' => isset($jwt['filename']) && is_string($jwt['filename']) ? $jwt['filename'] : null,
        'file_size' => $size,
        'expires_at' => $exp,
        'expires_in' => $exp !== null ? max(0, $exp - time()) : null,
        'cached' => $cached,
        'elapsed_ms' => fb_ms($t0),
    ]);
    if ($jobId !== null && $jobId !== '') {
        $out['job_id'] = $jobId;
    }
    return $out;
}

function fb_render(array $parsed, string $vkey, string $target, ?string $quality, float $t0): void
{
    if (!empty($parsed['is_live'])) {
        fb_err(409, 'live_stream', 'Live video cannot be rendered until the stream ends.');
    }
    $target = strtolower(trim($target));
    if ($target === 'audio') {
        $target = 'mp3';
    }
    $r = isset($parsed['_r']) && is_array($parsed['_r']) ? $parsed['_r'] : [];
    $formats = isset($parsed['formats']) && is_array($parsed['formats']) ? $parsed['formats'] : [];
    $links = isset($parsed['links']) && is_array($parsed['links']) ? $parsed['links'] : null;
    $mp3List = isset($parsed['audio']['mp3_bitrates_kbps']) && is_array($parsed['audio']['mp3_bitrates_kbps']) ? $parsed['audio']['mp3_bitrates_kbps'] : [];
    $base = ['id' => $parsed['id'] ?? null];
    $match = null;
    $q = '';

    if ($target === 'mp3') {
        $q = preg_replace('/\D+/', '', $quality !== null && trim($quality) !== '' ? $quality : '128');
        $allowed = !empty($mp3List) ? $mp3List : ['320', '256', '192', '128', '64'];
        if (!is_string($q) || !in_array($q, ['320', '256', '192', '128', '64'], true) || !in_array($q, $allowed, true)) {
            fb_err(400, 'invalid_quality', 'MP3 quality must be one of: ' . implode(', ', $allowed) . '.', ['available_mp3_qualities' => $allowed]);
        }
        $base['format'] = 'mp3';
        $base['quality'] = $q . 'kbps';
    } else {
        $want = preg_replace('/\s+/', '', $target);
        $want = $want !== null ? $want : '';
        if (preg_match('/^\d{3,4}$/', $want)) {
            $want .= 'p';
        }
        $avail = [];
        $alias = in_array($want, ['hd', 'best', 'mp4', '1', 'true'], true);
        foreach ($formats as $f) {
            if (!is_array($f) || empty($f['needs_render'])) {
                continue;
            }
            $fq = isset($f['quality']) ? (string)$f['quality'] : '';
            $avail[] = $fq;
            if ($match !== null || empty($f['video_url'])) {
                continue;
            }
            $norm = strtolower(preg_replace('/\s+/', '', $fq) ?? '');
            $res = isset($f['resolution']) && is_string($f['resolution']) ? strtolower($f['resolution']) : '';
            if ($alias || $want === $norm || ($res !== '' && $want === $res)) {
                $match = $f;
            }
        }
        if ($match === null) {
            fb_err(400, 'invalid_render_quality', 'Requested quality is unavailable for render.', [
                'available_render_qualities' => $avail,
                'ready_links' => $links,
            ]);
        }
        $base['format'] = 'mp4';
        $base['quality'] = !empty($match['resolution']) ? (string)$match['resolution'] : (string)$match['quality'];
    }

    $rkey = 'render:' . $vkey . ':' . $base['format'] . ':' . $base['quality'];
    $pkey = 'render_job:' . $vkey . ':' . $base['format'] . ':' . $base['quality'];
    $hit = fb_cache_get($rkey, 1800);
    if ($hit !== null && !empty($hit['url']) && is_string($hit['url']) && (empty($hit['expires_at']) || (int)$hit['expires_at'] > time() + 30)) {
        fb_out(fb_render_ok($base, $hit['url'], isset($hit['file_size']) ? (string)$hit['file_size'] : null, isset($hit['job_id']) ? (string)$hit['job_id'] : null, $t0, true), 200, ['X-Render-Cache' => 'HIT']);
    }

    $pend = fb_cache_get($pkey, 600);
    if ($pend !== null && !empty($pend['job_id']) && !empty($pend['convert_url'])) {
        $ws = fb_ws_wait((string)$pend['convert_url'], (string)$pend['job_id'], (string)($pend['prefix'] ?? 'FDownloader.net'));
        if (!empty($ws['done']) && !empty($ws['url'])) {
            fb_cache_del($pkey);
            $out = fb_render_ok($base, (string)$ws['url'], isset($ws['file_size']) ? (string)$ws['file_size'] : null, (string)$pend['job_id'], $t0);
            fb_cache_set($rkey, $out);
            fb_out($out);
        }
        if (!empty($ws['pending'])) {
            fb_out(array_merge($base, [
                'status' => 'processing',
                'type' => 'render',
                'job_id' => (string)$pend['job_id'],
                'progress' => $ws['progress'] ?? null,
                'message' => (string)$ws['error'],
                'elapsed_ms' => fb_ms($t0),
            ]), 202);
        }
        fb_cache_del($pkey);
    }

    $convertUrl = isset($r['convert_url']) ? (string)$r['convert_url'] : '';
    $audioUrl = isset($r['audio_url']) ? (string)$r['audio_url'] : '';
    if ($convertUrl === '' || $audioUrl === '') {
        fb_err(422, 'render_unavailable', 'No convertible audio metadata found for this video.', ['ready_links' => $links]);
    }
    $form = [
        'v_id' => (string)($r['fb_id'] ?? ''),
        'audioUrl' => $audioUrl,
        'audioType' => (string)($r['audio_type'] ?? 'audio/mp4'),
        'fname' => (string)($r['prefix'] ?? 'FDownloader.net'),
        'exp' => (string)($r['k_exp'] ?? ''),
        'token' => (string)($r['c_token'] ?? ''),
        'cv' => 'v2',
    ];
    if ($base['format'] === 'mp3') {
        $form['ftype'] = 'mp3';
        $form['fquality'] = $q;
    } else {
        $form['ftype'] = 'mp4';
        $form['videoUrl'] = (string)$match['video_url'];
        $form['videoType'] = isset($match['video_type']) ? (string)$match['video_type'] : 'video/mp4';
        $form['videoCodec'] = isset($match['video_codec']) && is_string($match['video_codec']) ? $match['video_codec'] : '';
        $form['fquality'] = (string)$match['quality'];
    }

    $resp = fb_http('POST', $convertUrl, $form, fb_api_headers());
    if (!$resp['ok']) {
        $lim = (int)$resp['status'] === 429;
        fb_err($lim ? 429 : 502, $lim ? 'rate_limited' : 'convert_http_error', $lim ? 'Render server is busy for this IP right now. Ready HD/SD links still work; retry shortly.' : 'Could not start conversion.', [
            'upstream_http' => (int)$resp['status'],
            'detail' => $resp['error'],
            'ready_links' => $links,
        ]);
    }
    $cj = json_decode((string)$resp['body'], true);
    if (!is_array($cj)) {
        fb_err(502, 'convert_bad_response', 'Convert server returned invalid JSON.', ['ready_links' => $links]);
    }
    $code = isset($cj['statusCode']) && is_numeric($cj['statusCode']) ? (int)$cj['statusCode'] : 0;
    $nowUrl = '';
    foreach (['d_url', 'url', 'result'] as $uk) {
        if (!empty($cj[$uk]) && is_string($cj[$uk]) && preg_match('~^https?://~i', $cj[$uk])) {
            $nowUrl = $cj[$uk];
            break;
        }
    }
    $size = isset($cj['fileSize']) && is_scalar($cj['fileSize']) && (string)$cj['fileSize'] !== '' ? (string)$cj['fileSize'] : null;
    if ($nowUrl !== '' && ($code === 200 || (isset($cj['status']) && $cj['status'] === 'success' && $code !== 300))) {
        $out = fb_render_ok($base, $nowUrl, $size, null, $t0);
        fb_cache_set($rkey, $out);
        fb_out($out, 200, ['X-Render-Cache' => 'MISS']);
    }
    if ($code === 300 && !empty($cj['jobId']) && is_scalar($cj['jobId'])) {
        $jobId = (string)$cj['jobId'];
        $prefix = (string)($r['prefix'] ?? 'FDownloader.net');
        fb_cache_set($pkey, ['job_id' => $jobId, 'convert_url' => $convertUrl, 'prefix' => $prefix]);
        $ws = fb_ws_wait($convertUrl, $jobId, $prefix);
        if (!empty($ws['done']) && !empty($ws['url'])) {
            fb_cache_del($pkey);
            $finalSize = isset($ws['file_size']) && $ws['file_size'] !== null ? (string)$ws['file_size'] : $size;
            $out = fb_render_ok($base, (string)$ws['url'], $finalSize, $jobId, $t0);
            fb_cache_set($rkey, $out);
            fb_out($out, 200, ['X-Render-Cache' => 'MISS']);
        }
        if (!empty($ws['pending'])) {
            fb_out(array_merge($base, [
                'status' => 'processing',
                'type' => 'render',
                'job_id' => $jobId,
                'progress' => $ws['progress'] ?? null,
                'message' => (string)$ws['error'],
                'elapsed_ms' => fb_ms($t0),
            ]), 202);
        }
        fb_cache_del($pkey);
        fb_err(502, 'convert_failed', (string)($ws['error'] ?? 'Conversion failed.'), ['job_id' => $jobId, 'ready_links' => $links]);
    }
    $msg = '';
    foreach (['mess', 'message', 'result', 'error'] as $mk) {
        if (!empty($cj[$mk]) && is_scalar($cj[$mk])) {
            $msg = fb_text((string)$cj[$mk]);
            break;
        }
    }
    fb_err(502, 'convert_rejected', $msg !== '' ? $msg : 'Conversion did not start.', ['ready_links' => $links]);
}

function fb_public(array $parsed, bool $cached, float $t0): array
{
    $out = $parsed;
    unset($out['_r']);
    $out['cached'] = $cached;
    $out['elapsed_ms'] = fb_ms($t0);
    return $out;
}

function fb_run(): void
{
    $t0 = microtime(true);
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
        $base = isset($GLOBALS['__fb_ob']) ? (int)$GLOBALS['__fb_ob'] : 0;
        while (ob_get_level() > $base) {
            if (!@ob_end_clean()) {
                break;
            }
        }
        if (!headers_sent()) {
            http_response_code(204);
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-API-Key');
            header('Access-Control-Max-Age: 86400');
        }
        exit;
    }

    $req = isset($_GET) && is_array($_GET) ? $_GET : [];
    if (!empty($_POST) && is_array($_POST)) {
        $req = array_merge($req, $_POST);
    }
    $scalar = function (string $k, ?string $def = null) use ($req): ?string {
        return isset($req[$k]) && is_scalar($req[$k]) ? (string)$req[$k] : $def;
    };

    if (defined('FB_API_KEY') && is_string(FB_API_KEY) && FB_API_KEY !== '') {
        $given = $scalar('key', '');
        if ($given === '' && !empty($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY'])) {
            $given = trim($_SERVER['HTTP_X_API_KEY']);
        }
        if ($given === '' || !hash_equals(FB_API_KEY, $given)) {
            fb_err(401, 'unauthorized', 'Missing or invalid API key.');
        }
    }

    $rawInput = $scalar('fb');
    if ($rawInput === null) {
        $rawInput = $scalar('url', '');
    }
    try {
        $fbUrl = fb_extract_url((string)$rawInput);
    } catch (InvalidArgumentException $e) {
        $self = fb_self();
        fb_err(400, 'invalid_url', $e->getMessage(), [
            'usage' => [
                'video' => $self . '?fb={facebook_url}',
                'hd_1080p' => $self . '?fb={facebook_url}&render=1080p',
                'mp3' => $self . '?fb={facebook_url}&render=mp3&quality=320',
            ],
        ]);
    }

    $refresh = filter_var((string)$scalar('refresh', ''), FILTER_VALIDATE_BOOLEAN);
    $target = trim((string)$scalar('render', ''));
    $quality = $scalar('quality');
    $cfRaw = trim((string)$scalar('cftoken', ''));
    $cf = $cfRaw !== '' ? $cfRaw : null;
    $vkey = fb_video_key($fbUrl);
    $ckey = 'video:' . $vkey;
    $cached = $refresh ? null : fb_cache_get($ckey, 600);

    if ($cached !== null && isset($cached['status'], $cached['_r']) && $cached['status'] === 'ok') {
        if ($target !== '') {
            fb_render($cached, $vkey, $target, $quality, $t0);
        }
        fb_out(fb_public($cached, true, $t0), 200, ['X-Cache' => 'HIT']);
    }

    $boot = fb_boot($refresh);
    $up = fb_search($fbUrl, $boot, $cf, $refresh);
    $payload = $up['json'];
    if (!is_array($payload)) {
        $http = (int)$up['http'];
        fb_err($http === 429 ? 429 : 502, $http === 429 ? 'rate_limited' : 'upstream_error', $http === 429 ? 'Upstream is rate-limiting this IP right now. Retry shortly.' : 'Could not reach upstream server.', [
            'upstream_http' => $http,
            'detail' => $up['error'],
        ]);
    }

    $ust = isset($payload['status']) && is_scalar($payload['status']) ? strtolower((string)$payload['status']) : '';
    $mess = isset($payload['mess']) && is_scalar($payload['mess']) ? fb_text((string)$payload['mess']) : '';
    if ($ust !== 'ok' || $mess !== '') {
        if ($mess === '') {
            $mess = 'Upstream returned an error.';
        }
        if (preg_match('/captcha|turnstile|verif/i', $mess) === 1) {
            fb_err($cf === null ? 400 : 422, 'turnstile_required', $mess, [
                'hint' => 'Browser verification was requested for this server IP. Retry shortly or pass a fresh &cftoken=... from fdownloader.net.',
            ]);
        }
        $priv = stripos($mess, 'private') !== false;
        $gone = !$priv && (stripos($mess, 'not found') !== false || stripos($mess, 'no data') !== false || stripos($mess, 'does not exist') !== false || stripos($mess, 'deleted') !== false);
        fb_err($priv ? 403 : ($gone ? 404 : 422), $priv ? 'private_or_unavailable' : ($gone ? 'not_found' : 'upstream_failed'), $mess);
    }

    $html = isset($payload['data']) && is_string($payload['data']) ? $payload['data'] : '';
    if (trim($html) === '') {
        fb_err(422, 'empty_result', 'No media data returned for this URL.');
    }
    $live = !empty($payload['live']) && (!is_scalar($payload['live']) || filter_var((string)$payload['live'], FILTER_VALIDATE_BOOLEAN));
    $parsed = fb_parse($html, $fbUrl, $boot, $live);
    if (empty($parsed['formats']) && empty($parsed['audio']['url'])) {
        $txt = fb_text($html);
        fb_err(422, 'no_media_found', $txt !== '' ? substr($txt, 0, 300) : 'No downloadable formats found for this URL.');
    }
    fb_cache_set($ckey, $parsed);

    if ($target !== '') {
        fb_render($parsed, $vkey, $target, $quality, $t0);
    }
    fb_out(fb_public($parsed, false, $t0), 200, ['X-Cache' => 'MISS']);
}

$GLOBALS['__fb_ob'] = ob_get_level();
ob_start();
@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('html_errors', '0');
@ini_set('default_charset', 'UTF-8');
if (fb_can('set_time_limit')) {
    @set_time_limit(65);
}

try {
    fb_run();
} catch (Throwable $e) {
    error_log('fb.php: ' . $e->getMessage());
    fb_err(500, 'internal_error', 'Unexpected server error while processing the request.');
}
