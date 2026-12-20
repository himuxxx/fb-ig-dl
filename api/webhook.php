<?php
/**
 * Telegram Webhook — Facebook & Instagram Video Downloader
 * Auto-forward to channel + Clean UI
 * Env vars: BOT_TOKEN, TARGET_CHANNEL
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
@set_time_limit(60);

function envVal(string $k): string {
    $v = getenv($k);
    if (is_string($v) && $v !== '') return $v;
    if (isset($_ENV[$k]) && is_string($_ENV[$k])) return $_ENV[$k];
    if (isset($_SERVER[$k]) && is_string($_SERVER[$k])) return $_SERVER[$k];
    return '';
}

$botToken = envVal('BOT_TOKEN');
if ($botToken === '') {
    http_response_code(500);
    echo 'BOT_TOKEN missing';
    exit;
}

// ==================== Helpers ====================

function u_shorten(string $s, int $max = 100): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($s, 'UTF-8') > $max) return mb_substr($s, 0, $max - 1, 'UTF-8') . '…';
        return $s;
    }
    return strlen($s) > $max ? substr($s, 0, $max - 3) . '...' : $s;
}

function formatBytes($bytes): string {
    $b = (float)$bytes;
    if ($b <= 0) return '';
    if ($b < 1024) return number_format($b, 0) . ' B';
    $units = ['KB', 'MB', 'GB'];
    $i = -1;
    do { $b /= 1024; $i++; } while ($b >= 1024 && $i < count($units) - 1);
    return number_format($b, 2) . ' ' . $units[$i];
}

function formatDur(int $seconds): string {
    if ($seconds <= 0) return '';
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%02d:%02d', $m, $s);
}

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
    $p = ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => 'true'];
    if ($replyTo) $p['reply_to_message_id'] = $replyTo;
    $r = tgCall($token, 'sendMessage', $p);
    return (int)($r['result']['message_id'] ?? 0);
}

function editMessage(string $token, int $chatId, int $msgId, string $text): void {
    tgCall($token, 'editMessageText', [
        'chat_id' => $chatId, 'message_id' => $msgId,
        'text' => $text, 'disable_web_page_preview' => 'true',
    ]);
}

function editCaption(string $token, int $chatId, int $msgId, string $caption): void {
    tgCall($token, 'editMessageCaption', [
        'chat_id' => $chatId, 'message_id' => $msgId, 'caption' => $caption,
    ]);
}

function sendVideo(string $token, int $chatId, string $url, string $caption, ?int $replyTo = null): array {
    $p = [
        'chat_id' => $chatId, 'video' => $url, 'caption' => $caption,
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

// ==================== Text Builders ====================

function welcomeText(): string {
    return "🎬 Social Media Video Downloader\n"
         . "━━━━━━━━━━━━━━━━━━\n\n"
         . "Send me any Facebook or Instagram link and I'll deliver the video directly here.\n\n"
         . "📌 Supported:\n"
         . "• Facebook Reels, Watch, Videos\n"
         . "• Instagram Reels, Posts, IGTV\n\n"
         . "⚡ Just paste the link below and hit send!";
}

function extractIgCode(string $url): string {
    if (preg_match('~/(?:reel|reels|p|tv)/([A-Za-z0-9_-]{5,})~i', $url, $m)) return $m[1];
    return '';
}

function statusText(string $platform, string $url): string {
    $icon = $platform === 'Facebook' ? '📘' : '📸';
    return "🔄 Fetching video...\n"
         . "━━━━━━━━━━━━━━━━━━\n\n"
         . "{$icon} Platform: {$platform}\n"
         . "🔗 Link: " . u_shorten($url, 60) . "\n\n"
         . "⏳ Extracting direct stream, please wait...";
}

function buildCaption(array $m, bool $withChannelTag = false, string $userName = ''): string {
    $lines = [];
    $title = trim((string)($m['title'] ?? ''));
    if ($title === '') $title = ($m['platform'] ?? 'Video') . ' Video';
    $lines[] = "🎬 " . u_shorten($title, 110);
    if (!empty($m['platform']))   $lines[] = "📱 Platform: " . $m['platform'];
    if (!empty($m['id']))         $lines[] = "🆔 ID: " . $m['id'];
    if (!empty($m['duration']))   $lines[] = "⏱️ Duration: " . $m['duration'];
    if (!empty($m['size']))       $lines[] = "📦 Size: " . $m['size'];
    if (!empty($m['resolution'])) $lines[] = "📐 Resolution: " . $m['resolution'];
    $lines[] = "👨‍💻 BOT BY : @SHAKIB2016 🔥";

    if ($withChannelTag && $userName !== '') {
        $lines[] = "👤 By: " . $userName;
    }

    $out = implode("\n", $lines);
    if (function_exists('mb_strlen') && mb_strlen($out, 'UTF-8') > 1020) {
        $out = mb_substr($out, 0, 1017, 'UTF-8') . '...';
    } elseif (strlen($out) > 1020) {
        $out = substr($out, 0, 1017) . '...';
    }
    return $out;
}

// ==================== Parse Update ====================

$raw = file_get_contents('php://input');
$update = json_decode((string)$raw, true);

if (!is_array($update) || empty($update['message']) || !is_array($update['message'])) {
    http_response_code(200);
    echo 'ok';
    exit;
}

$msg    = $update['message'];
$chatId = (int)($msg['chat']['id'] ?? 0);
$msgId  = (int)($msg['message_id'] ?? 0);
$text   = trim((string)($msg['text'] ?? ''));

if ($chatId === 0) {
    http_response_code(200);
    echo 'ok';
    exit;
}

// User info (for channel tag)
$from = is_array($msg['from'] ?? null) ? $msg['from'] : [];
$userName = '';
if (!empty($from['username'])) {
    $userName = '@' . $from['username'];
} else {
    $full = trim((string)($from['first_name'] ?? '') . ' ' . (string)($from['last_name'] ?? ''));
    if ($full !== '') $userName = $full;
}

// Commands
if ($text !== '' && $text[0] === '/') {
    sendMessage($botToken, $chatId, welcomeText(), $msgId);
    http_response_code(200);
    echo 'ok';
    exit;
}

// Extract URL
if (!preg_match('~https?://[^\s<>"\']+~i', $text, $m)) {
    sendMessage($botToken, $chatId, "❌ No link found!\n\nPlease send a valid Facebook or Instagram URL.", $msgId);
    http_response_code(200);
    echo 'ok';
    exit;
}

$url  = rtrim($m[0], ".,;:!?\"'()[]{}");
$host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));

$isFb = (bool)preg_match('~(?:^|\.)(facebook\.com|fb\.watch|fb\.me)$~i', $host);
$isIg = (bool)preg_match('~(?:^|\.)(instagram\.com|instagr\.am)$~i', $host);

if (!$isFb && !$isIg) {
    sendMessage($botToken, $chatId, "🚫 Unsupported Link\n\nI only support Facebook and Instagram links.", $msgId);
    http_response_code(200);
    echo 'ok';
    exit;
}

$platform = $isFb ? 'Facebook' : 'Instagram';
$procId = sendMessage($botToken, $chatId, statusText($platform, $url), $msgId);

// ---------- Base URL ----------
$proto = 'https';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $proto = strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']);
} elseif (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') {
    $proto = 'https';
}
$hostHdr = (string)($_SERVER['HTTP_HOST'] ?? '');
if ($hostHdr === '') $hostHdr = envVal('VERCEL_URL');
$baseUrl = $hostHdr !== '' ? "$proto://$hostHdr" : '';

if ($baseUrl === '') {
    editMessage($botToken, $chatId, $procId, "❌ Server Error: deployment URL unknown.");
    http_response_code(200);
    echo 'ok';
    exit;
}

// ---------- Fetch Media ----------
$mediaUrl = '';
$errorMsg = '';
$meta = [
    'platform' => $platform, 'title' => '', 'id' => '',
    'duration' => '', 'size' => '', 'resolution' => '',
];

if ($isFb) {
    $json = httpGetJson($baseUrl . '/api/fb-vdo_dwn.php?fb=' . urlencode($url), 45);
    if (!is_array($json)) {
        $errorMsg = 'Downloader timed out. The video may be slow or too large.';
    } elseif (($json['status'] ?? '') !== 'ok') {
        $errorMsg = (string)($json['message'] ?? 'Download failed.');
    } else {
        $links = is_array($json['links'] ?? null) ? $json['links'] : [];
        $mediaUrl = (string)($links['best'] ?? $links['hd'] ?? $links['sd'] ?? '');
        if ($mediaUrl === '') {
            $errorMsg = 'No direct video link found (this video may require server-side rendering).';
        } else {
            $rawTitle = trim((string)($json['title'] ?? ''));
            $dur      = trim((string)($json['duration'] ?? ''));
            $fbId     = trim((string)($json['id'] ?? ''));

            if ($rawTitle === '' || strcasecmp($rawTitle, 'Facebook Video') === 0) {
                $rawTitle = 'Facebook Video' . ($dur !== '' ? ' • ' . $dur : ($fbId !== '' ? ' #' . $fbId : ''));
            }
            $meta['title']    = $rawTitle;
            $meta['id']       = $fbId;
            $meta['duration'] = $dur;
        }
    }
} else {
    $json = httpGetJson($baseUrl . '/api/ig-reel-down.php?reel=' . urlencode($url) . '&json=1', 45);
    if (!is_array($json)) {
        $errorMsg = 'Downloader timed out.';
    } elseif (($json['status'] ?? '') !== 'ok') {
        $errorMsg = (string)($json['error'] ?? 'Download failed.');
    } else {
        $mediaUrl = (string)($json['url'] ?? '');
        if ($mediaUrl === '') {
            $errorMsg = 'No downloadable video found for this reel.';
        } else {
            $code = extractIgCode($url);
            $meta['title'] = 'Instagram Reel' . ($code !== '' ? ' • ' . $code : '');
            $meta['id']    = $code;
        }
    }
}

if ($mediaUrl === '') {
    $err = $errorMsg !== '' ? $errorMsg : 'Could not download this video.';
    editMessage(
        $botToken,
        $chatId,
        $procId,
        "⚠️ Download Failed\n━━━━━━━━━━━━━━━━━━\n\n{$err}\n\n💡 Try:\n• Make sure the link is public\n• Wait a moment and send again"
    );
    http_response_code(200);
    echo 'ok';
    exit;
}

// ---------- Send Video ----------
$caption = buildCaption($meta);
$res = sendVideo($botToken, $chatId, $mediaUrl, $caption, $msgId);

if (!empty($res['ok'])) {
    if ($procId > 0) {
        tgCall($botToken, 'deleteMessage', ['chat_id' => $chatId, 'message_id' => $procId]);
    }

    $sentMsgId = (int)($res['result']['message_id'] ?? 0);
    $vid       = $res['result']['video'] ?? $res['result']['document'] ?? null;

    // Enrich caption with real Telegram metadata
    if ($sentMsgId > 0 && is_array($vid)) {
        $changed = false;
        if (!empty($vid['file_size'])) {
            $sz = formatBytes($vid['file_size']);
            if ($sz !== '' && $sz !== $meta['size']) { $meta['size'] = $sz; $changed = true; }
        }
        if (!empty($vid['width']) && !empty($vid['height'])) {
            $r = (int)$vid['width'] . '×' . (int)$vid['height'];
            if ($r !== $meta['resolution']) { $meta['resolution'] = $r; $changed = true; }
        }
        if (!empty($vid['duration'])) {
            $d = formatDur((int)$vid['duration']);
            if ($d !== '' && $d !== $meta['duration']) { $meta['duration'] = $d; $changed = true; }
        }
        if ($changed) {
            editCaption($botToken, $chatId, $sentMsgId, buildCaption($meta));
        }
    }

    // ---------- Auto-forward to channel ----------
    $channel = trim(envVal('TARGET_CHANNEL'));
    if ($channel !== '' && $sentMsgId > 0) {
        $chCaption = buildCaption($meta, true, $userName);
        tgCall($botToken, 'copyMessage', [
            'chat_id'      => $channel,
            'from_chat_id' => $chatId,
            'message_id'   => $sentMsgId,
            'caption'      => $chCaption,
        ]);
    }
} else {
    $reason = (string)($res['description'] ?? 'unknown');
    if ($procId > 0) {
        editMessage(
            $botToken,
            $chatId,
            $procId,
            "⚠️ Failed to Send Video\n━━━━━━━━━━━━━━━━━━\n\n{$reason}\n\nTry resending the URL."
        );
    }
}

http_response_code(200);
echo 'ok';
