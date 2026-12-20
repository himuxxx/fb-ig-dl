<?php
/**
 * Telegram Webhook — Facebook & Instagram Video Downloader (Polished UI)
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

// ==================== Helpers ====================

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function u_shorten(string $s, int $max = 90): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($s, 'UTF-8') > $max) {
            return mb_substr($s, 0, $max - 1, 'UTF-8') . '…';
        }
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
    do {
        $b /= 1024;
        $i++;
    } while ($b >= 1024 && $i < count($units) - 1);
    return number_format($b, $b >= 10 ? 1 : 2) . ' ' . $units[$i];
}

function formatDur(int $seconds): string {
    if ($seconds <= 0) return '';
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return $h > 0
        ? sprintf('%d:%02d:%02d', $h, $m, $s)
        : sprintf('%02d:%02d', $m, $s);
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

function sendMessage(string $token, int $chatId, string $text, ?int $replyTo = null, ?array $keyboard = null): int {
    $p = [
        'chat_id'    => $chatId,
        'text'       => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($replyTo) $p['reply_to_message_id'] = $replyTo;
    if ($keyboard) $p['reply_markup'] = json_encode($keyboard);
    $r = tgCall($token, 'sendMessage', $p);
    return (int)($r['result']['message_id'] ?? 0);
}

function editMessage(string $token, int $chatId, int $msgId, string $text, ?array $keyboard = null): void {
    $p = [
        'chat_id'    => $chatId,
        'message_id' => $msgId,
        'text'       => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($keyboard) $p['reply_markup'] = json_encode($keyboard);
    tgCall($token, 'editMessageText', $p);
}

function editCaption(string $token, int $chatId, int $msgId, string $caption, ?array $keyboard = null): void {
    $p = [
        'chat_id'    => $chatId,
        'message_id' => $msgId,
        'caption'    => $caption,
        'parse_mode' => 'HTML',
    ];
    if ($keyboard) $p['reply_markup'] = json_encode($keyboard);
    tgCall($token, 'editMessageCaption', $p);
}

function answerCallback(string $token, string $id, string $text = '', bool $alert = false): void {
    tgCall($token, 'answerCallbackQuery', [
        'callback_query_id' => $id,
        'text'              => $text,
        'show_alert'        => $alert ? 'true' : 'false',
    ]);
}

function sendVideo(string $token, int $chatId, string $url, string $caption, ?int $replyTo = null, ?array $keyboard = null): array {
    $p = [
        'chat_id'            => $chatId,
        'video'              => $url,
        'caption'            => $caption,
        'parse_mode'         => 'HTML',
        'supports_streaming' => 'true',
    ];
    if ($replyTo) $p['reply_to_message_id'] = $replyTo;
    if ($keyboard) $p['reply_markup'] = json_encode($keyboard);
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

// ==================== UI Builders ====================

function mainKeyboard(): array {
    return [
        'inline_keyboard' => [
            [
                ['text' => '📘 Facebook', 'callback_data' => 'guide:fb'],
                ['text' => '📸 Instagram', 'callback_data' => 'guide:ig'],
            ],
            [
                ['text' => '💡 Tips & Help', 'callback_data' => 'guide:tips'],
            ],
        ],
    ];
}

function welcomeText(): string {
    return "🎬 <b>Social Media Video Downloader</b>\n"
         . "━━━━━━━━━━━━━━━━━━\n\n"
         . "Send me any <b>Facebook</b> or <b>Instagram</b> link and I'll deliver the video directly here.\n\n"
         . "📌 <b>Supported:</b>\n"
         . "• Facebook Reels, Watch, Videos\n"
         . "• Instagram Reels, Posts, IGTV\n\n"
         . "⚡ <i>Just paste the link below and hit send!</i>";
}

function guideText(string $key): string {
    if ($key === 'fb') {
        return "📘 <b>Facebook Download Guide</b>\n"
             . "━━━━━━━━━━━━━━━━━━\n\n"
             . "Send any link like:\n"
             . "• <code>https://www.facebook.com/watch/?v=...</code>\n"
             . "• <code>https://www.facebook.com/reel/...</code>\n"
             . "• <code>https://fb.watch/...</code>\n\n"
             . "✅ Public videos, reels & watch clips\n"
             . "❌ Private / restricted group videos won't work";
    }
    if ($key === 'ig') {
        return "📸 <b>Instagram Download Guide</b>\n"
             . "━━━━━━━━━━━━━━━━━━\n\n"
             . "Send any link like:\n"
             . "• <code>https://www.instagram.com/reel/...</code>\n"
             . "• <code>https://www.instagram.com/p/...</code>\n"
             . "• <code>https://www.instagram.com/tv/...</code>\n\n"
             . "✅ Public reels & posts\n"
             . "❌ Private accounts are not supported";
    }
    return "💡 <b>Tips & Troubleshooting</b>\n"
         . "━━━━━━━━━━━━━━━━━━\n\n"
         . "• ⏳ If download fails, wait a moment and resend the link.\n"
         . "• 🔒 Private videos cannot be downloaded.\n"
         . "• 📦 Very large videos may hit server limits.\n"
         . "• 🌐 Make sure you copied the full URL.\n"
         . "• 🔄 Temporary upstream block? Try again shortly.";
}

function backKeyboard(): array {
    return [
        'inline_keyboard' => [
            [['text' => '« Back to Home', 'callback_data' => 'menu:main']],
        ],
    ];
}

function extractIgCode(string $url): string {
    if (preg_match('~/(?:reel|reels|p|tv)/([A-Za-z0-9_-]{5,})~i', $url, $m)) {
        return $m[1];
    }
    return '';
}

function statusText(string $platform, string $url): string {
    $icon = $platform === 'Facebook' ? '📘' : '📸';
    return "🔄 <b>Fetching video...</b>\n"
         . "━━━━━━━━━━━━━━━━━━\n\n"
         . "{$icon} <b>Platform:</b> {$platform}\n"
         . "🔗 <b>Link:</b> <code>" . h(u_shorten($url, 60)) . "</code>\n\n"
         . "⏳ <i>Extracting direct stream, please wait...</i>";
}

function buildCaption(array $m): string {
    $lines = [];
    $lines[] = "🎬 <b>" . h(u_shorten($m['title'], 110)) . "</b>";
    $lines[] = "";
    $lines[] = "📱 <b>Platform:</b> " . h($m['platform']);

    if (!empty($m['id'])) {
        $lines[] = "🆔 <b>ID:</b> <code>" . h($m['id']) . "</code>";
    }
    if (!empty($m['duration'])) {
        $lines[] = "⏱ <b>Duration:</b> " . h($m['duration']);
    }
    if (!empty($m['size'])) {
        $lines[] = "📦 <b>Size:</b> " . h($m['size']);
    }
    if (!empty($m['resolution'])) {
        $lines[] = "📐 <b>Resolution:</b> " . h($m['resolution']);
    }
    if (!empty($m['quality'])) {
        $lines[] = "✨ <b>Quality:</b> " . h($m['quality']);
    }

    $out = implode("\n", $lines);
    if (function_exists('mb_strlen') && mb_strlen($out, 'UTF-8') > 1020) {
        $out = mb_substr($out, 0, 1017, 'UTF-8') . '...';
    } elseif (strlen($out) > 1020) {
        $out = substr($out, 0, 1017) . '...';
    }
    return $out;
}

function videoKeyboard(string $mediaUrl, string $sourceUrl, ?string $altUrl = null): array {
    $rows = [
        [
            ['text' => '📥 Direct Download', 'url' => $mediaUrl],
            ['text' => '🌐 Original Post', 'url' => $sourceUrl],
        ],
    ];
    if ($altUrl && $altUrl !== '' && $altUrl !== $mediaUrl) {
        $rows[] = [
            ['text' => '🎞 SD Version', 'url' => $altUrl],
            ['text' => '❓ Help', 'callback_data' => 'menu:main'],
        ];
    } else {
        $rows[] = [
            ['text' => '❓ Help', 'callback_data' => 'menu:main'],
        ];
    }
    return ['inline_keyboard' => $rows];
}

// ==================== Parse Update ====================

$raw = file_get_contents('php://input');
$update = json_decode((string)$raw, true);

if (!is_array($update)) {
    http_response_code(200);
    echo 'ok';
    exit;
}

// ---------- Callback Queries ----------
if (!empty($update['callback_query']) && is_array($update['callback_query'])) {
    $cb = $update['callback_query'];
    $cbId = (string)($cb['id'] ?? '');
    $data = (string)($cb['data'] ?? '');
    $cbMsg = $cb['message'] ?? null;
    $chatId = (int)($cbMsg['chat']['id'] ?? 0);
    $msgId  = (int)($cbMsg['message_id'] ?? 0);

    if ($cbId !== '') {
        answerCallback($botToken, $cbId);
    }

    if ($chatId > 0 && $msgId > 0) {
        if ($data === 'menu:main') {
            editMessage($botToken, $chatId, $msgId, welcomeText(), mainKeyboard());
        } elseif ($data === 'guide:fb') {
            editMessage($botToken, $chatId, $msgId, guideText('fb'), backKeyboard());
        } elseif ($data === 'guide:ig') {
            editMessage($botToken, $chatId, $msgId, guideText('ig'), backKeyboard());
        } elseif ($data === 'guide:tips') {
            editMessage($botToken, $chatId, $msgId, guideText('tips'), backKeyboard());
        }
    }

    http_response_code(200);
    echo 'ok';
    exit;
}

// ---------- Messages ----------
if (empty($update['message']) || !is_array($update['message'])) {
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

// Commands
if ($text !== '' && $text[0] === '/') {
    sendMessage($botToken, $chatId, welcomeText(), $msgId, mainKeyboard());
    http_response_code(200);
    echo 'ok';
    exit;
}

// Extract URL
if (!preg_match('~https?://[^\s<>"\']+~i', $text, $m)) {
    sendMessage(
        $botToken,
        $chatId,
        "❌ <b>No link found!</b>\n\nPlease send a valid Facebook or Instagram URL.",
        $msgId,
        mainKeyboard()
    );
    http_response_code(200);
    echo 'ok';
    exit;
}

$url  = rtrim($m[0], ".,;:!?\"'()[]{}");
$host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));

$isFb = (bool)preg_match('~(?:^|\.)(facebook\.com|fb\.watch|fb\.me)$~i', $host);
$isIg = (bool)preg_match('~(?:^|\.)(instagram\.com|instagr\.am)$~i', $host);

if (!$isFb && !$isIg) {
    sendMessage(
        $botToken,
        $chatId,
        "🚫 <b>Unsupported Link</b>\n\nI only support <b>Facebook</b> and <b>Instagram</b> links.",
        $msgId,
        mainKeyboard()
    );
    http_response_code(200);
    echo 'ok';
    exit;
}

$platform = $isFb ? 'Facebook' : 'Instagram';

// Status message
$procId = sendMessage($botToken, $chatId, statusText($platform, $url), $msgId);

// ---------- Base URL ----------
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
    editMessage($botToken, $chatId, $procId, "❌ <b>Server Error:</b> deployment URL unknown.");
    http_response_code(200);
    echo 'ok';
    exit;
}

// ---------- Fetch Media ----------
$mediaUrl   = '';
$altUrl     = null;
$mediaTitle = '';
$errorMsg   = '';

$meta = [
    'platform'   => $platform,
    'title'      => '',
    'id'         => '',
    'duration'   => '',
    'size'       => '',
    'resolution' => '',
    'quality'    => '',
];

if ($isFb) {
    $json = httpGetJson($baseUrl . '/api/fb-vdo_dwn.php?fb=' . urlencode($url), 45);
    if (!is_array($json)) {
        $errorMsg = 'Downloader timed out. The video may be slow or too large.';
    } elseif (($json['status'] ?? '') !== 'ok') {
        $errorMsg = (string)($json['message'] ?? 'Download failed.');
    } else {
        $links = is_array($json['links'] ?? null) ? $json['links'] : [];
        $best  = (string)($links['best'] ?? $links['hd'] ?? $links['sd'] ?? '');
        $sd    = (string)($links['sd'] ?? '');

        if ($best === '') {
            $errorMsg = 'No direct video link found (this video may require server-side rendering).';
        } else {
            $mediaUrl = $best;
            if ($sd !== '' && $sd !== $best) {
                $altUrl = $sd;
            }

            $rawTitle = trim((string)($json['title'] ?? ''));
            $dur      = trim((string)($json['duration'] ?? ''));
            $fbId     = trim((string)($json['id'] ?? ''));

            // Build a nicer title if upstream returned generic text
            if ($rawTitle === '' || strcasecmp($rawTitle, 'Facebook Video') === 0) {
                $rawTitle = 'Facebook Video';
                if ($dur !== '') {
                    $rawTitle .= ' • ' . $dur;
                } elseif ($fbId !== '') {
                    $rawTitle .= ' #' . $fbId;
                }
            }

            $meta['title']    = $rawTitle;
            $meta['id']       = $fbId;
            $meta['duration'] = $dur;

            // Try to get quality from first matching format
            $formats = is_array($json['formats'] ?? null) ? $json['formats'] : [];
            foreach ($formats as $f) {
                if (!is_array($f)) continue;
                if (($f['url'] ?? '') === $mediaUrl || ($f['direct_url'] ?? '') === $mediaUrl) {
                    $meta['quality'] = (string)($f['quality'] ?? ($f['resolution'] ?? ''));
                    if (!empty($f['file_size'])) {
                        $meta['size'] = formatBytes($f['file_size']);
                    }
                    break;
                }
            }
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
            if (!empty($json['filesize'])) {
                $meta['size'] = formatBytes($json['filesize']);
            }
        }
    }
}

if ($mediaUrl === '') {
    $err = $errorMsg !== '' ? $errorMsg : 'Could not download this video.';
    $errText = "⚠️ <b>Download Failed</b>\n"
             . "━━━━━━━━━━━━━━━━━━\n\n"
             . "<i>" . h($err) . "</i>\n\n"
             . "💡 <b>Try:</b>\n"
             . "• Make sure the link is public\n"
             . "• Wait a moment and send again";
    editMessage($botToken, $chatId, $procId, $errText, mainKeyboard());
    http_response_code(200);
    echo 'ok';
    exit;
}

if ($meta['title'] === '') {
    $meta['title'] = $platform . ' Video';
}

// ---------- Send Video ----------
$caption  = buildCaption($meta);
$keyboard = videoKeyboard($mediaUrl, $url, $altUrl);

$res = sendVideo($botToken, $chatId, $mediaUrl, $caption, $msgId, $keyboard);

if (!empty($res['ok'])) {
    // Delete status message
    if ($procId > 0) {
        tgCall($botToken, 'deleteMessage', [
            'chat_id'    => $chatId,
            'message_id' => $procId,
        ]);
    }

    // Enrich caption with real Telegram metadata (size / resolution / duration)
    $sentMsgId = (int)($res['result']['message_id'] ?? 0);
    $vid       = $res['result']['video'] ?? $res['result']['document'] ?? null;

    if ($sentMsgId > 0 && is_array($vid)) {
        $changed = false;

        if (!empty($vid['file_size'])) {
            $sz = formatBytes($vid['file_size']);
            if ($sz !== '' && $sz !== $meta['size']) {
                $meta['size'] = $sz;
                $changed = true;
            }
        }
        if (!empty($vid['width']) && !empty($vid['height'])) {
            $resStr = (int)$vid['width'] . '×' . (int)$vid['height'];
            if ($resStr !== $meta['resolution']) {
                $meta['resolution'] = $resStr;
                $changed = true;
            }
        }
        if (empty($meta['duration']) && !empty($vid['duration'])) {
            $durStr = formatDur((int)$vid['duration']);
            if ($durStr !== '') {
                $meta['duration'] = $durStr;
                $changed = true;
            }
        }

        if ($changed) {
            editCaption($botToken, $chatId, $sentMsgId, buildCaption($meta), $keyboard);
        }
    }
} else {
    $reason = (string)($res['description'] ?? 'unknown');
    $errText = "⚠️ <b>Failed to Send Video</b>\n"
             . "━━━━━━━━━━━━━━━━━━\n\n"
             . "<i>" . h($reason) . "</i>\n\n"
             . "The video might be too large or the link expired. Try resending the URL.";
    if ($procId > 0) {
        editMessage($botToken, $chatId, $procId, $errText, mainKeyboard());
    }
}

http_response_code(200);
echo 'ok';
