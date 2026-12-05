<?php
/*
 * live-status.php — tells live.html which YouTube channel to show.
 *
 * Checks youtube.com/@CameronF305/live first. If the main channel is live,
 * live.html shows the main channel; otherwise it shows @ChaoticCameron
 * (and says whether that one is live). Results are cached for 60 seconds so
 * page visitors never hammer YouTube.
 *
 * MANUAL OVERRIDE: set $FORCE_CHANNEL to 'main' or 'chaotic' to skip
 * auto-detection. Leave it as '' for automatic.
 */

$FORCE_CHANNEL = '';

$CHANNELS = [
    'main'    => 'CameronF305',
    'chaotic' => 'ChaoticCameron',
];
$CACHE_SECONDS = 60;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$cacheFile = sys_get_temp_dir() . '/cf305_live_status.json';
if ($FORCE_CHANNEL === '' && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $CACHE_SECONDS) {
    readfile($cacheFile);
    exit;
}

function fetch_page($url) {
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'Accept-Language: en-US,en;q=0.9',
        'Cookie: CONSENT=YES+1; SOCS=CAI',
    ];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $html = curl_exec($ch);
        curl_close($ch);
        return $html ?: null;
    }
    $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'timeout' => 6]]);
    $html = @file_get_contents($url, false, $ctx);
    return $html ?: null;
}

/* Returns the live video ID, false if not live, or null if the check failed. */
function youtube_live_video($handle) {
    $html = fetch_page('https://www.youtube.com/@' . $handle . '/live');
    if ($html === null) return null;
    // When live, /live's canonical link points at the stream itself, and the
    // page says isLiveNow:true (an upcoming/scheduled stream says false).
    if (preg_match('#<link rel="canonical" href="https://www\.youtube\.com/watch\?v=([\w-]{11})"#', $html, $m)
        && strpos($html, '"isLiveNow":true') !== false) {
        return $m[1];
    }
    return false;
}

$result = ['channel' => 'chaotic', 'live' => false, 'videoId' => null, 'forced' => false, 'checkedAt' => time()];

if ($FORCE_CHANNEL === 'main' || $FORCE_CHANNEL === 'chaotic') {
    $result['channel'] = $FORCE_CHANNEL;
    $result['forced'] = true;
    $vid = youtube_live_video($CHANNELS[$FORCE_CHANNEL]);
    if ($vid) { $result['live'] = true; $result['videoId'] = $vid; }
} else {
    $main = youtube_live_video($CHANNELS['main']);
    if ($main) {
        $result = array_merge($result, ['channel' => 'main', 'live' => true, 'videoId' => $main]);
    } else {
        $chaotic = youtube_live_video($CHANNELS['chaotic']);
        if ($chaotic) {
            $result = array_merge($result, ['live' => true, 'videoId' => $chaotic]);
        }
    }
}

$json = json_encode($result);
if (!$result['forced']) @file_put_contents($cacheFile, $json);
echo $json;
