<?php

declare(strict_types=1);

const SNAPSAVE_ACTION = 'https://snapsave.app/action.php?lang=en';
const SNAPSAVE_PAGE   = 'https://snapsave.app/instagram-reels-download';
const SNAPSAVE_TASK   = 'https://snapsave.app/task.php?token=';
const USER_AGENT      = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const ALPHABET        = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ+/';
const TIMEOUT         = 60;
const POLL_TIMEOUT    = 180;
const MAX_BYTES       = 0;
const API_KEY         = '';
const ERROR_BODY      = true;

const IG_HOSTS = [
    'instagram.com', 'www.instagram.com', 'm.instagram.com', 'web.instagram.com',
    'ddinstagram.com', 'www.ddinstagram.com', 'dd.ddinstagram.com',
    'kkinstagram.com', 'www.kkinstagram.com',
];

const IG_KINDS = ['reels', 'reel', 'p', 'tv', 'share'];

const SNAPSAVE_ERRORS = [
    'error_api_get_instagram' => 'upstream could not reach instagram',
    'error_invalid_url'       => 'unsupported instagram link',
    'error_api'               => 'upstream api error',
    'max_size'                => 'video exceeds upstream size limit',
    'error_stop'              => 'upstream conversion stopped',
];

final class ReelError extends RuntimeException
{
    public function __construct(string $message, private int $httpStatus = 502)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->httpStatus;
    }
}

function ig_canonical(string $raw): string
{
    $text = trim($raw);

    if ($text === '') {
        throw new ReelError('empty url', 400);
    }

    if (preg_match('/^[A-Za-z0-9_-]{6,}$/', $text)) {
        return 'https://www.instagram.com/reel/' . $text . '/';
    }

    if (!str_contains($text, '://')) {
        $text = 'https://' . $text;
    }

    $parts = parse_url($text);
    $host  = strtolower($parts['host'] ?? '');

    if (!in_array($host, IG_HOSTS, true)) {
        throw new ReelError('not an instagram host', 400);
    }

    $seg = [];
    foreach (explode('/', $parts['path'] ?? '') as $piece) {
        if ($piece !== '') {
            $seg[] = rawurldecode($piece);
        }
    }

    if (count($seg) >= 3 && $seg[0] === 'share' && in_array($seg[1], IG_KINDS, true)) {
        return 'https://www.instagram.com/reel/' . $seg[2] . '/';
    }

    if (count($seg) >= 3 && in_array($seg[1], IG_KINDS, true)) {
        $kind = in_array($seg[1], ['reel', 'reels', 'share'], true) ? 'reel' : $seg[1];
        return ig_build($kind, $seg[2]);
    }

    if (count($seg) >= 2 && in_array($seg[0], IG_KINDS, true)) {
        $kind = in_array($seg[0], ['reel', 'reels', 'share'], true) ? 'reel' : $seg[0];
        return ig_build($kind, $seg[1]);
    }

    throw new ReelError('not an instagram media link', 400);
}

function ig_build(string $kind, string $code): string
{
    return match ($kind) {
        'tv'    => 'https://www.instagram.com/tv/' . $code . '/',
        'p'     => 'https://www.instagram.com/p/' . $code . '/',
        default => 'https://www.instagram.com/reel/' . $code . '/',
    };
}

function ig_code(string $canonical): string
{
    $seg = [];
    foreach (explode('/', (string) parse_url($canonical, PHP_URL_PATH)) as $piece) {
        if ($piece !== '') {
            $seg[] = $piece;
        }
    }

    return $seg[count($seg) - 1] ?? 'reel';
}

// ==================== Cloudflare Worker Support ====================

function ig_worker_url(): string
{
    $env = getenv('IG_WORKER_URL');
    if (is_string($env) && trim($env) !== '') {
        return rtrim(trim($env), '/');
    }
    return 'https://igs.sakibunlimitedst.workers.dev';
}

function ig_unescape_url(string $u): string
{
    $u = strtr($u, [
        '\\/'     => '/',
        '\\u0026' => '&',
        '\\u003d' => '=',
        '\\u003f' => '?',
        '\\u002f' => '/',
        '\\u002F' => '/',
        '\\u003D' => '=',
        '\\u003F' => '?',
        '&amp;'   => '&',
        '\\"'     => '"',
    ]);

    if (str_contains($u, '\\u')) {
        $decoded = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', static function (array $m): string {
            $code = hexdec($m[1]);
            if (function_exists('mb_chr')) {
                $c = mb_chr($code, 'UTF-8');
                return is_string($c) ? $c : '';
            }
            $j = json_decode('"\\u' . $m[1] . '"');
            return is_string($j) ? $j : '';
        }, $u);
        if (is_string($decoded)) {
            $u = $decoded;
        }
    }

    return $u;
}

function parse_ig_html(string $html, string $code): array
{
    if (trim($html) === '') {
        return [];
    }

    $text = ig_unescape_url($html);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $videoUrl = '';

    // 1) JSON video_url
    if (preg_match('/"video_url"\s*:\s*"([^"]+)"/i', $text, $m)) {
        $videoUrl = ig_unescape_url($m[1]);
    }

    // 2) <video src="...">
    if ($videoUrl === '' && preg_match('/<video[^>]+src=["\']([^"\']+)["\']/i', $text, $m)) {
        $videoUrl = ig_unescape_url($m[1]);
    }

    // 3) <source src="...">
    if ($videoUrl === '' && preg_match('/<source[^>]+src=["\']([^"\']+)["\']/i', $text, $m)) {
        $videoUrl = ig_unescape_url($m[1]);
    }

    // 4) playable_url
    if ($videoUrl === '' && preg_match('/"playable_url(?:_hd)?"\s*:\s*"([^"]+)"/i', $text, $m)) {
        $videoUrl = ig_unescape_url($m[1]);
    }

    // 5) direct mp4 fallback (scontent / fbcdn / cdninstagram)
    if ($videoUrl === '' && preg_match('#https://[^"\'\\\\\s<>]+\.mp4[^"\'\\\\\s<>]*#i', $text, $m)) {
        $videoUrl = ig_unescape_url($m[0]);
    }

    // 6) SnapSave rapidcdn JWT fallback if present
    if ($videoUrl === '') {
        $rapid = first_video_link($html);
        if (!empty($rapid['url'])) {
            return $rapid;
        }
        return [];
    }

    $filename = '';
    if (preg_match('/"filename"\s*:\s*"([^"]+)"/i', $text, $m)) {
        $filename = ig_unescape_url($m[1]);
    }

    if ($filename === '') {
        $filename = 'instagram_' . $code . '.mp4';
    }

    return [
        'url'      => $videoUrl,
        'filename' => $filename,
    ];
}

function parse_worker_response(string $body, string $code): array
{
    $body = trim($body);
    if ($body === '') {
        return [];
    }

    $json = json_decode($body, true);
    if (is_array($json)) {
        // Direct URL fields
        foreach (['video_url', 'url', 'download_url', 'd_url', 'playable_url', 'video'] as $k) {
            if (!empty($json[$k]) && is_string($json[$k]) && preg_match('~^https?://~i', $json[$k])) {
                return [
                    'url'      => ig_unescape_url($json[$k]),
                    'filename' => is_string($json['filename'] ?? null) && $json['filename'] !== ''
                        ? (string)$json['filename']
                        : 'instagram_' . $code . '.mp4',
                ];
            }
        }

        // Nested objects
        foreach (['data', 'media', 'result', 'links'] as $k) {
            if (!empty($json[$k]) && is_array($json[$k])) {
                $sub = parse_worker_response((string)json_encode($json[$k]), $code);
                if (!empty($sub['url'])) {
                    return $sub;
                }
            }
        }

        // HTML inside JSON
        foreach (['contents', 'html', 'content', 'body'] as $k) {
            if (!empty($json[$k]) && is_string($json[$k])) {
                $parsed = parse_ig_html($json[$k], $code);
                if (!empty($parsed['url'])) {
                    return $parsed;
                }
            }
        }

        return [];
    }

    // Raw HTML response
    return parse_ig_html($body, $code);
}

function resolve_via_worker(string $canonical, string $code): array
{
    $base = ig_worker_url();
    if ($base === '') {
        return [];
    }

    $embed = 'https://www.instagram.com/p/' . $code . '/embed/captioned/';

    $candidates = [
        $base . '?url=' . rawurlencode($canonical),
        $base . '?reel=' . rawurlencode($canonical),
        $base . '?url=' . rawurlencode($embed),
        $base . '/' . rawurlencode($code),
    ];

    foreach ($candidates as $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => USER_AGENT,
            CURLOPT_HTTPHEADER     => ['Accept: */*', 'Accept-Language: en-US,en;q=0.9'],
        ]);
        $res    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($res) || trim($res) === '' || $status >= 400) {
            continue;
        }

        $media = parse_worker_response($res, $code);
        if (!empty($media['url'])) {
            if (empty($media['filename'])) {
                $media['filename'] = 'instagram_' . $code . '.mp4';
            }
            return $media;
        }
    }

    return [];
}

// ==================== SnapSave Fallback ====================

function curl_handle(string $url, array $headers = [], string $cookie = ''): CurlHandle
{
    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_ENCODING       => '',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => array_merge([
            'User-Agent: ' . USER_AGENT,
            'Accept: */*',
            'Accept-Language: en-US,en;q=0.9',
            'Origin: https://snapsave.app',
            'Referer: ' . SNAPSAVE_PAGE,
        ], $headers),
    ]);

    if ($cookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $cookie);
    }

    return $ch;
}

function cookie_jar(string $rawHeaders): string
{
    $jar = [];

    if (preg_match_all('/^set-cookie:\s*([^;]+)/mi', $rawHeaders, $matches)) {
        foreach ($matches[1] as $pair) {
            $cut = strpos($pair, '=');
            if ($cut !== false) {
                $jar[trim(substr($pair, 0, $cut))] = trim(substr($pair, $cut + 1));
            }
        }
    }

    $parts = [];
    foreach ($jar as $name => $value) {
        $parts[] = $name . '=' . $value;
    }

    return implode('; ', $parts);
}

function upstream_cookie(): string
{
    $ch = curl_handle(SNAPSAVE_PAGE);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_HEADER, true);

    $response = curl_exec($ch);
    curl_close($ch);

    return is_string($response) ? cookie_jar($response) : '';
}

function base_token(string $token, int $from, int $to): string
{
    $source = substr(ALPHABET, 0, $from);
    $target = substr(ALPHABET, 0, $to);
    $value  = 0;
    $length = strlen($token);

    for ($i = $length - 1; $i >= 0; $i--) {
        $pos = strpos($source, $token[$i]);
        if ($pos !== false) {
            $value += $pos * ($from ** ($length - 1 - $i));
        }
    }

    $out = '';
    while ($value > 0) {
        $out   = $target[$value % $to] . $out;
        $value = intdiv($value, $to);
    }

    return $out === '' ? '0' : $out;
}

function unpack_payload(string $raw): string
{
    $marker = '}("';
    $start  = strrpos($raw, $marker);

    if ($start === false) {
        return $raw;
    }

    $start += 3;
    $end = strpos($raw, '",', $start);

    if ($end === false) {
        throw new ReelError('malformed upstream response', 502);
    }

    $payload = substr($raw, $start, $end - $start);
    $args    = [];

    foreach (explode(',', rtrim(rtrim(substr($raw, $end + 2), ';'), ')')) as $arg) {
        $args[] = trim(trim($arg), '"');
    }

    if (count($args) < 4) {
        throw new ReelError('unreadable decoder arguments', 502);
    }

    $key    = $args[1];
    $offset = (int) $args[2];
    $radix  = (int) $args[3];

    if ($radix <= 0 || $radix >= strlen($key)) {
        throw new ReelError('decoder key mismatch', 502);
    }

    $delimiter = $key[$radix];
    $bytes     = '';
    $i         = 0;
    $length    = strlen($payload);

    while ($i < $length) {
        $token = '';

        while ($i < $length && $payload[$i] !== $delimiter) {
            $token .= $payload[$i];
            $i++;
        }

        $i++;

        if ($token === '') {
            continue;
        }

        foreach (str_split($key) as $position => $symbol) {
            $token = str_replace($symbol, (string) $position, $token);
        }

        $code = (int) base_token($token, $radix, 10) - $offset;

        if ($code >= 0 && $code <= 255) {
            $bytes .= chr($code);
        }
    }

    if ($bytes !== '' && preg_match('//u', $bytes) !== 1) {
        $converted = function_exists('mb_convert_encoding')
            ? @mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1')
            : (function_exists('iconv') ? @iconv('ISO-8859-1', 'UTF-8//IGNORE', $bytes) : false);

        if (is_string($converted) && $converted !== '') {
            $bytes = $converted;
        }
    }

    return $bytes;
}

function jwt_payload(string $token): array
{
    $parts = explode('.', $token);

    if (count($parts) < 2) {
        return [];
    }

    $segment = strtr($parts[1], '-_', '+/');
    $segment .= str_repeat('=', (4 - strlen($segment) % 4) % 4);
    $json = base64_decode($segment, true);

    if ($json === false) {
        return [];
    }

    $data = json_decode($json, true);

    return is_array($data) ? $data : [];
}

function first_video_link(string $html): array
{
    $text = strtr($html, ['\\/' => '/', '&amp;' => '&', '\\"' => '"']);

    if (!preg_match_all('#https://d\.rapidcdn\.app/[^"\'\\\\ <>)\]]+#', $text, $matches)) {
        return [];
    }

    foreach (array_unique($matches[0]) as $url) {
        if (str_contains($url, '/thumb?')) {
            continue;
        }

        if (!preg_match('/[?&]token=([A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+)/', $url, $found)) {
            continue;
        }

        $payload = jwt_payload($found[1]);
        $direct  = $payload['url'] ?? null;

        if (!is_string($direct) || $direct === '') {
            continue;
        }

        $name = $payload['filename'] ?? null;

        return [
            'url'      => $direct,
            'filename' => is_string($name) && $name !== '' ? $name : '',
        ];
    }

    return [];
}

function task_token(string $html): string
{
    if (preg_match('/(?:get_progressApi|getTaskId)\s*\(\s*["\']([^"\']+)["\']/', $html, $found)) {
        return $found[1];
    }

    return '';
}

function poll_task(string $token, string $cookie): array
{
    $deadline = time() + POLL_TIMEOUT;

    while (time() < $deadline) {
        $ch       = curl_handle(SNAPSAVE_TASK . rawurlencode($token), [], $cookie);
        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (is_string($response) && $status < 400) {
            $data = json_decode($response, true);

            if (is_array($data)) {
                if (($data['status'] ?? null) === -1) {
                    throw new ReelError('upstream task failed', 422);
                }

                if (($data['progress'] ?? null) === 100 && !empty($data['download_url'])) {
                    $url = (string) $data['download_url'];

                    if (preg_match('/[?&]token=([A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+)/', $url, $found)) {
                        $payload = jwt_payload($found[1]);
                        $direct  = $payload['url'] ?? null;
                        $name    = $payload['filename'] ?? null;

                        if (is_string($direct) && $direct !== '') {
                            return [
                                'url'      => $direct,
                                'filename' => is_string($name) ? $name : '',
                            ];
                        }
                    }

                    return ['url' => $url, 'filename' => ''];
                }
            }
        }

        sleep(3);
    }

    throw new ReelError('upstream rendering timed out', 504);
}

function resolve(string $url): array
{
    $canonical = ig_canonical($url);
    $code      = ig_code($canonical);

    // 1) Cloudflare Worker first (bypasses IP block)
    $workerMedia = resolve_via_worker($canonical, $code);
    if ($workerMedia !== [] && ($workerMedia['url'] ?? '') !== '') {
        return $workerMedia;
    }

    // 2) SnapSave fallback
    $cookie = upstream_cookie();

    $ch = curl_handle(SNAPSAVE_ACTION, ['X-Requested-With: XMLHttpRequest'], $cookie);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['url' => $canonical]));
    curl_setopt($ch, CURLOPT_HEADER, true);

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new ReelError('upstream unreachable: ' . $error, 503);
    }

    $status     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $finalUrl   = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    $raw     = (string) $response;
    $headers = substr($raw, 0, $headerSize);
    $body    = substr($raw, $headerSize);
    $cookie  = cookie_jar($headers);

    if ($status === 403 || str_contains($finalUrl, '/blocked')) {
        throw new ReelError('upstream blocked the request', 503);
    }

    if ($status >= 400) {
        throw new ReelError('upstream returned ' . $status, 503);
    }

    $html = unpack_payload($body);

    foreach (SNAPSAVE_ERRORS as $needle => $message) {
        if (str_contains($html, $needle)) {
            throw new ReelError($message, 422);
        }
    }

    $media = first_video_link($html);

    if ($media === []) {
        $token = task_token($html);

        if ($token !== '') {
            $media = poll_task($token, $cookie);
        }
    }

    if ($media === [] || ($media['url'] ?? '') === '') {
        throw new ReelError('no downloadable media found', 422);
    }

    if ($media['filename'] === '') {
        $media['filename'] = 'instagram_' . $code . '.mp4';
    }

    return $media;
}

function clean_filename(string $name): string
{
    $base = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($name)) ?? '';

    if ($base === '' || $base === '.' || $base === '..') {
        return 'reel.mp4';
    }

    return $base;
}

function open_upstream(string $url, string $range): array
{
    $header = 'User-Agent: ' . USER_AGENT . "\r\n" . 'Referer: ' . SNAPSAVE_PAGE . "\r\n";

    if ($range !== '') {
        $header .= 'Range: ' . $range . "\r\n";
    }

    $stream = @fopen($url, 'rb', false, stream_context_create([
        'http' => [
            'method'          => 'GET',
            'header'          => $header,
            'follow_location' => 1,
            'ignore_errors'   => true,
            'timeout'         => TIMEOUT,
            'protocol_version' => 1.1,
        ],
        'ssl'  => ['verify_peer' => true],
    ]));

    if ($stream === false) {
        throw new ReelError('cdn stream unavailable', 502);
    }

    $status = 200;
    $length = '';
    $span   = '';

    foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $found)) {
            $status = (int) $found[1];
        } elseif (preg_match('/^content-length:\s*(\d+)/i', $line, $found)) {
            $length = $found[1];
        } elseif (preg_match('/^content-range:\s*(.+)$/i', $line, $found)) {
            $span = trim($found[1]);
        }
    }

    if ($status >= 400) {
        fclose($stream);
        throw new ReelError('cdn returned ' . $status, 502);
    }

    return [$stream, $status, $length, $span];
}

function stop(ReelError $error): never
{
    if (!empty($_GET['json'])) {
        if (!headers_sent()) {
            http_response_code($error->status());
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status' => 'error',
            'error'  => $error->getMessage(),
            'code'   => $error->status(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!ERROR_BODY) {
        http_response_code($error->status());
        exit;
    }

    if (!headers_sent()) {
        http_response_code($error->status());
        header('Content-Type: text/plain; charset=utf-8');
    }

    echo $error->getMessage();
    exit;
}

function guard(): void
{
    if (API_KEY === '') {
        return;
    }

    $sent = $_SERVER['HTTP_X_API_KEY'] ?? '';

    if (!hash_equals(API_KEY, $sent)) {
        stop(new ReelError('unauthorized', 401));
    }
}

function deliver(string $url, string $filename): void
{
    $range = isset($_SERVER['HTTP_RANGE']) ? trim((string) $_SERVER['HTTP_RANGE']) : '';

    if ($range !== '' && !preg_match('/^bytes=\d*-\d*$/', $range)) {
        $range = '';
    }

    [$stream, $status, $length, $span] = open_upstream($url, $range);

    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: video/mp4');
        header('Content-Disposition: attachment; filename="' . clean_filename($filename) . '"');

        if ($length !== '') {
            header('Content-Length: ' . $length);
        }

        if ($span !== '') {
            header('Content-Range: ' . $span);
        }

        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
    }

    $sent = 0;

    while (!feof($stream)) {
        $chunk = fread($stream, 65536);

        if ($chunk === false || $chunk === '') {
            continue;
        }

        $sent += strlen($chunk);

        if (MAX_BYTES > 0 && $sent > MAX_BYTES) {
            break;
        }

        echo $chunk;

        while (ob_get_level() > 0) {
            @ob_end_flush();
        }

        flush();

        if (connection_aborted()) {
            break;
        }
    }

    fclose($stream);
}

@ini_set('output_buffering', 'off');
@ini_set('zlib.output_compression', 'off');
@ini_set('max_execution_time', '300');
@ini_set('memory_limit', '256M');
@set_time_limit(300);
ignore_user_abort(false);

while (ob_get_level() > 0) {
    @ob_end_clean();
}

guard();

$input = isset($_GET['reel']) ? (string) $_GET['reel'] : '';

if ($input === '') {
    stop(new ReelError('missing reel parameter', 400));
}

try {
    $media = resolve($input);
} catch (ReelError $error) {
    stop($error);
} catch (Throwable $error) {
    stop(new ReelError('resolve failed', 500));
}

if (!empty($_GET['json'])) {
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'status'   => 'ok',
        'url'      => $media['url'],
        'filename' => $media['filename'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

deliver($media['url'], $media['filename']);
