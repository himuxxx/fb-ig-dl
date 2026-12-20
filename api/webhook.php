<?php
/**
 * Telegram Webhook — Facebook + Instagram Video Downloader
 * Env var required: BOT_TOKEN
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
@set_time_limit(60);

$botToken = getenv('BOT_TOKEN');
if (!$botToken) {
    $botToken = $_ENV['BOT_TOKEN'] ?? $_SERVER['BOT_TOKEN'] ?? '';
}
if ($botToken === '') {
    http_response_code(500);
    echo 'BOT_TOKEN missing';
    exit;
}

// ---------- Telegram helpers ----------
function tgCall(string $token, string $method, array $params): array {
    $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $params,
        CURLOPT_TIMEOUT        => 25,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    return is_array($j) ? $j : ['ok' => false, 'description' => 'bad json'];
}

function sendMessage(string $token, int $chatId, string $text, ?int $replyTo = null): int {
    $p = ['chat_id' => $chatId, 'text' => $text];
    if ($replyTo) $p['reply_to_message_id'] = $replyTo;
    $r = tgCall($token, 'sendMessage', $p);
    return (int)($r['result']['message_id'] ?? 0);
}

function editMessage(string $token, int $chatId, int $msgId, string $text): void {
    tgCall($token, 'editMessageText', [
        'chat_id'    => $chatId,
        'message_id' => $msgId,
        'text'       => $text,
    ]);
}

function sendVideo(string $token, int $chatId, string $url, string $caption, ?int $replyTo = null): array {
    $p = [
        'chat_id'            => $chatId,
        'video'              => $url,
        'caption'            => mb_substr($caption, 0, 1000),
        'supports_streaming' => 'true',
    ];
    if ($replyTo) $p['reply_to_message_id'] = $replyTo;
    return tgCall($token, 'sendVideo', $p);
}

function httpGetJson(string $url, int $timeout = 45): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    if (!is_string($res) || trim($res) === '') return null;
    $j = json_decode($res, true);
    if (is_array($j)) return $j;
    if (preg_match('/\{[\s\S]*\}/', $res, $m)) {
        $j = json_decode($m[0], true);
        if (is_array($j)) return $j;
    }
    return null;
}

// ---------- Read update ----------
$raw = file_get_contents('php://input');
$update = json_decode((string)$raw, true);

if (!is_array($update) || empty($update['message'])) {
    http_response_code(200);
    echo 'ok';
    exit;
}

$msg    = $update['message'];
$chatId = (int)($msg['chat']['id'] ?? 0);
$msgId  = (int)($msg['message_id'] ?? 0);
$text   = (string)($msg['text'] ?? '');

if ($chatId === 0) {
    http_response_code(200);
    echo 'ok';
    exit;
}

// Commands
if ($text !== '' && $text[0] === '/') {
    sendMessage($botToken, $chatId,
        "👋 Send me a Facebook or Instagram link.\n\nI'll download the video and send it here.",
        $msgId);
    http_response_code(200);
    echo 'ok';
    exit;
}

// Extract URL
if (!preg_match('~https?://[^\s<>"\']+~i', $text, $m)) {
    sendMessage($botToken, $chatId, '❌ Send a valid URL.', $msgId);
    http_response_code(200);
    echo 'ok';
    exit;
}
$url  = rtrim($m[0], ".,;:!?\"'()[]{}");
$host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));

$isFb = (bool)preg_match('~(?:^|\.)(facebook\.com|fb\.watch|fb\.me)$~i', $host);
$isIg = (bool)preg_match('~(?:^|\.)(instagram\.com|instagr\.am)$~i', $host);

if (!$isFb && !$isIg) {
    sendMessage($botToken, $chatId, '❌ Only Facebook and Instagram links are supported.', $msgId);
    http_response_code(200);
    echo 'ok';
    exit;
}

// Send "processing"
$procId = sendMessage($botToken, $chatId, '⏳ Downloading...', $msgId);

// ---------- Build self base URL (Vercel-safe) ----------
$proto = 'https';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $proto = strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']);
} elseif (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') {
    $proto = 'https';
}

$hostHdr = (string)($_SERVER['HTTP_HOST'] ?? '');
if ($hostHdr === '') {
    $hostHdr = (string)(getenv('VERCEL_URL') ?: ($_ENV['VERCEL_URL'] ?? ''));
}
$baseUrl = $hostHdr !== '' ? "$proto://$hostHdr" : '';

if ($baseUrl === '') {
    editMessage($botToken, $chatId, $procId, '❌ Deployment URL unknown.');
    http_response_code(200);
    echo 'ok';
    exit;
}

$mediaUrl   = '';
$mediaTitle = '';
$errorMsg   = '';

if ($isFb) {
    $json = httpGetJson($baseUrl . '/api/fb-vdo_dwn.php?fb=' . urlencode($url), 45);
    if (!is_array($json)) {
        $errorMsg = 'Downloader timeout.';
    } elseif (($json['status'] ?? '') !== 'ok') {
        $errorMsg = (string)($json['message'] ?? 'Download failed.');
    } else {
        $links = $json['links'] ?? [];
        $mediaUrl   = (string)($links['best'] ?? $links['hd'] ?? $links['sd'] ?? '');
        $mediaTitle = (string)($json['title'] ?? 'Facebook video');
        if ($mediaUrl === '') {
            $errorMsg = 'No direct link (video may need rendering).';
        }
    }
} else {
    $json = httpGetJson($baseUrl . '/api/ig-reel-down.php?reel=' . urlencode($url) . '&json=1', 45);
    if (!is_array($json)) {
        $errorMsg = 'Downloader timeout.';
    } elseif (($json['status'] ?? '') !== 'ok') {
        $errorMsg = (string)($json['error'] ?? 'Download failed.');
    } else {
        $mediaUrl   = (string)($json['url'] ?? '');
        $mediaTitle = 'Instagram reel';
        if ($mediaUrl === '') {
            $errorMsg = 'No downloadable video found.';
        }
    }
}

if ($mediaUrl === '') {
    editMessage($botToken, $chatId, $procId, '❌ ' . ($errorMsg !== '' ? $errorMsg : 'Failed.'));
    http_response_code(200);
    echo 'ok';
    exit;
}

// Send video
$res = sendVideo($botToken, $chatId, $mediaUrl, $mediaTitle, $msgId);

if (!empty($res['ok'])) {
    tgCall($botToken, 'deleteMessage', [
        'chat_id'    => $chatId,
        'message_id' => $procId,
    ]);
} else {
    editMessage($botToken, $chatId, $procId,
        '❌ Failed to send: ' . ($res['description'] ?? 'unknown'));
}

http_response_code(200);
echo 'ok';
