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

// ... (এখানে ig_canonical, ig_build, ig_code ফাংশনগুলো আগের মতোই থাকবে) ...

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

    $patterns = [
        '/"video_url"\s*:\s*"([^"]+)"/i',
        '/"playable_url(?:_hd)?"\s*:\s*"([^"]+)"/i',
        '/"contentUrl"\s*:\s*"([^"]+)"/i',
        '/"video_versions"\s*:\s*\[\s*\{[^}]*?"url"\s*:\s*"([^"]+)"/i',
        '/<video[^>]+src=["\']([^"\']+)["\']/i',
        '/<source[^>]+src=["\']([^"\']+)["\']/i',
        '/<meta[^>]+property=["\']og:video["\'][^>]+content=["\']([^"\']+)["\']/i',
    ];

    $videoUrl = '';
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $candidate = ig_unescape_url($m[1]);
            if (preg_match('~^https?://~i', $candidate) && str_contains($candidate, '.mp4') || str_contains($candidate, 'video')) {
                $videoUrl = $candidate;
                break;
            }
        }
    }

    // JSON-LD fallback
    if ($videoUrl === '' && preg_match('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>([\s\S]*?)<\/script>/i', $text, $ld)) {
        $jsonLd = json_decode($ld[1], true);
        if (is_array($jsonLd)) {
            $videoUrl = $jsonLd['contentUrl'] ?? $jsonLd['video']['contentUrl'] ?? '';
            if (is_string($videoUrl)) {
                $videoUrl = ig_unescape_url($videoUrl);
            }
        }
    }

    // SnapSave rapidcdn fallback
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

    return ['url' => $videoUrl, 'filename' => $filename];
}

function parse_worker_response(string $body, string $code): array
{
    $body = trim($body);
    if ($body === '') {
        return [];
    }

    $json = json_decode($body, true);
    if (is_array($json)) {
        foreach (['video_url', 'url', 'download_url', 'd_url', 'playable_url', 'video', 'contentUrl'] as $k) {
            if (!empty($json[$k]) && is_string($json[$k]) && preg_match('~^https?://~i', $json[$k])) {
                return [
                    'url'      => ig_unescape_url($json[$k]),
                    'filename' => is_string($json['filename'] ?? null) && $json['filename'] !== ''
                        ? (string)$json['filename']
                        : 'instagram_' . $code . '.mp4',
                ];
            }
        }
        foreach (['data', 'media', 'result', 'links'] as $k) {
            if (!empty($json[$k]) && is_array($json[$k])) {
                $sub = parse_worker_response((string)json_encode($json[$k]), $code);
                if (!empty($sub['url'])) {
                    return $sub;
                }
            }
        }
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

    return parse_ig_html($body, $code);
}

function resolve_via_worker(string $canonical, string $code): array
{
    $base = ig_worker_url();
    if ($base === '') {
        return [];
    }

    $embed = 'https://www.instagram.com/p/' . $code . '/embed/captioned/';
    $embed2 = 'https://www.instagram.com/p/' . $code . '/embed/';
    $full = 'https://www.instagram.com/reel/' . $code . '/';

    $candidates = [
        $base . '?url=' . rawurlencode($canonical),
        $base . '?url=' . rawurlencode($embed),
        $base . '?url=' . rawurlencode($embed2),
        $base . '?url=' . rawurlencode($full),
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

        // Check for login/consent wall
        if (stripos($res, 'login') !== false && stripos($res, 'password') !== false) {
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

// ... (বাকি SnapSave fallback ও অন্যান্য ফাংশন আগের মতোই থাকবে) ...

function resolve(string $url): array
{
    $canonical = ig_canonical($url);
    $code      = ig_code($canonical);

    // 1) Cloudflare Worker first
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

// ... (clean_filename, open_upstream, stop, guard, deliver ফাংশন আগের মতোই) ...

// শেষে JSON mode ও deliver কল আগের মতোই থাকবে।
