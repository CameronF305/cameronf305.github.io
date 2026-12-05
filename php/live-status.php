<?php
/*
 * live-status.php — tells live.html where CameronF305 is live right now.
 *
 * Checks:
 *   YouTube  — @CameronF305 first, then @ChaoticCameron (shows whichever is live;
 *              defaults to @ChaoticCameron when neither is)
 *   Kick     — kick.com/CameronF305   (official API if keys are set up)
 *   Twitch   — twitch.tv/CameronF305  (official API if keys are set up)
 *
 * It also remembers the last time any platform was seen live ("lastLiveAt"),
 * so live.html can tell "the show already happened" apart from "the show was
 * postponed".
 *
 * Results are cached for 60 seconds so visitors never hammer the platforms.
 *
 * OFFICIAL APIs (recommended): put your Twitch/Kick developer keys in
 *   /home/cameronf/live-secrets.php   (OUTSIDE public_html, never in the repo)
 * containing:
 *   <?php return [
 *       'twitch_client_id' => '...', 'twitch_client_secret' => '...',
 *       'kick_client_id'   => '...', 'kick_client_secret'   => '...',
 *   ];
 * Without that file (or if an official API fails), the script falls back to
 * the unofficial checks.
 *
 * MANUAL OVERRIDE: set $FORCE_CHANNEL to 'main' or 'chaotic' to choose the
 * YouTube channel yourself. Leave it as '' for automatic.
 */

$FORCE_CHANNEL = '';

$YT_CHANNELS = [
    'main'    => 'CameronF305',
    'chaotic' => 'ChaoticCameron',
];
$KICK_SLUG     = 'cameronf305';
$TWITCH_LOGIN  = 'cameronf305';
$CACHE_SECONDS = 60;

$SECRETS_FILE = dirname(__DIR__, 2) . '/live-secrets.php';   // = /home/cameronf/live-secrets.php
$SECRETS = is_file($SECRETS_FILE) ? (include $SECRETS_FILE) : [];
if (!is_array($SECRETS)) $SECRETS = [];

$cacheFile = sys_get_temp_dir() . '/cf305_live_status.json';
$stateFile = sys_get_temp_dir() . '/cf305_live_state.json';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
}

$DEBUG = isset($_GET['debug']);
$DIAG  = [];   // with ?debug=1: which check ran and whether the platform answered (never shows keys)

if (!$DEBUG && $FORCE_CHANNEL === '' && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $CACHE_SECONDS) {
    readfile($cacheFile);
    exit;
}

$BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

/* Simple HTTP helper: GET by default, POST when $body is given. Returns the body or null. */
function http_req($url, $headers = [], $body = null) {
    global $BROWSER_UA;
    $headers[] = 'User-Agent: ' . $BROWSER_UA;
    $headers[] = 'Accept-Language: en-US,en;q=0.9';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ($body !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = $body; }
        curl_setopt_array($ch, $opts);
        $res  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($res !== false && $code >= 200 && $code < 300) ? $res : null;
    }
    $http = ['header' => implode("\r\n", $headers), 'timeout' => 6];
    if ($body !== null) { $http['method'] = 'POST'; $http['content'] = $body; }
    $res = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    return $res === false ? null : $res;
}

/* YouTube: returns the live video ID, or false if not live / check failed. */
function youtube_live_video($handle) {
    global $DIAG;
    $html = http_req('https://www.youtube.com/@' . $handle . '/live', ['Cookie: CONSENT=YES+1; SOCS=CAI']);
    $DIAG['youtube_' . $handle] = $html === null ? 'FAILED to reach YouTube'
        : (strpos($html, 'ytInitialData') !== false ? 'ok' : 'reached YouTube but got an unexpected page (consent/bot check?)');
    if ($html === null) return false;
    // When live, /live's canonical link points at the stream itself and the
    // page says isLiveNow:true (a scheduled/upcoming stream does not).
    if (preg_match('#<link rel="canonical" href="https://www\.youtube\.com/watch\?v=([\w-]{11})"#', $html, $m)
        && strpos($html, '"isLiveNow":true') !== false) {
        return $m[1];
    }
    return false;
}

/* App access tokens (client-credentials), cached in the temp folder until they expire. */
function app_token($name, $tokenUrl, $clientId, $clientSecret) {
    if (!$clientId || !$clientSecret) return null;
    $file = sys_get_temp_dir() . '/cf305_token_' . $name . '_' . md5($clientId) . '.json';
    $saved = is_file($file) ? json_decode(@file_get_contents($file), true) : null;
    if ($saved && !empty($saved['token']) && $saved['expires'] > time() + 60) return $saved['token'];
    $res = http_req($tokenUrl, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'grant_type'    => 'client_credentials',
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
    ]));
    $data = $res ? json_decode($res, true) : null;
    if (empty($data['access_token'])) return null;
    $expires = time() + (int)($data['expires_in'] ?? 3600);
    @file_put_contents($file, json_encode(['token' => $data['access_token'], 'expires' => $expires]));
    @chmod($file, 0600);
    return $data['access_token'];
}

/* Kick: official API first, then the public channel page data ("livestream": null when offline). */
function kick_is_live($slug) {
    global $SECRETS, $DIAG;
    $token = app_token('kick', 'https://id.kick.com/oauth/token',
                       $SECRETS['kick_client_id'] ?? '', $SECRETS['kick_client_secret'] ?? '');
    if ($token) {
        $json = http_req('https://api.kick.com/public/v1/channels?slug=' . urlencode($slug),
                         ['Authorization: Bearer ' . $token, 'Accept: application/json']);
        $data = $json ? json_decode($json, true) : null;
        if (isset($data['data'][0])) { $DIAG['kick'] = 'ok (official API)'; return !empty($data['data'][0]['stream']['is_live']); }
        $DIAG['kick_official'] = 'official API refused or failed, using fallback';
    } elseif (!empty($SECRETS['kick_client_id'])) {
        $DIAG['kick_official'] = 'could not get a Kick token (check the keys), using fallback';
    }
    $json = http_req('https://kick.com/api/v2/channels/' . $slug, ['Accept: application/json']);
    $DIAG['kick'] = $json === null ? 'FAILED to reach Kick (fallback)' : 'ok (fallback)';
    if ($json === null) return false;
    $data = json_decode($json, true);
    return is_array($data) && !empty($data['livestream']);
}

/* Twitch: official Helix API first, then Twitch's public web GraphQL endpoint. */
function twitch_is_live($login) {
    global $SECRETS, $DIAG;
    $id  = $SECRETS['twitch_client_id'] ?? '';
    $token = app_token('twitch', 'https://id.twitch.tv/oauth2/token', $id, $SECRETS['twitch_client_secret'] ?? '');
    if ($token) {
        $json = http_req('https://api.twitch.tv/helix/streams?user_login=' . urlencode($login),
                         ['Client-Id: ' . $id, 'Authorization: Bearer ' . $token]);
        $data = $json ? json_decode($json, true) : null;
        if (is_array($data) && isset($data['data'])) { $DIAG['twitch'] = 'ok (official API)'; return count($data['data']) > 0; }
        $DIAG['twitch_official'] = 'official API refused or failed, using fallback';
    } elseif (!empty($SECRETS['twitch_client_id'])) {
        $DIAG['twitch_official'] = 'could not get a Twitch token (check the keys), using fallback';
    }
    $query = json_encode(['query' => 'query { user(login: "' . $login . '") { stream { id } } }']);
    $json = http_req('https://gql.twitch.tv/gql', [
        'Client-Id: kimne78kx3ncx6brgo4mv6wki5h1ko',
        'Content-Type: application/json',
    ], $query);
    $data = $json ? json_decode($json, true) : null;
    $DIAG['twitch'] = isset($data['data']['user']) ? 'ok (fallback)' : 'FAILED to reach Twitch (fallback)';
    return !empty($data['data']['user']['stream']['id']);
}

/* ---------- YouTube ---------- */
$yt = ['channel' => 'chaotic', 'live' => false, 'videoId' => null];
if ($FORCE_CHANNEL === 'main' || $FORCE_CHANNEL === 'chaotic') {
    $yt['channel'] = $FORCE_CHANNEL;
    if ($vid = youtube_live_video($YT_CHANNELS[$FORCE_CHANNEL])) { $yt['live'] = true; $yt['videoId'] = $vid; }
} elseif ($vid = youtube_live_video($YT_CHANNELS['main'])) {
    $yt = ['channel' => 'main', 'live' => true, 'videoId' => $vid];
} elseif ($vid = youtube_live_video($YT_CHANNELS['chaotic'])) {
    $yt = ['channel' => 'chaotic', 'live' => true, 'videoId' => $vid];
}

/* ---------- Kick & Twitch ---------- */
$kickLive   = kick_is_live($KICK_SLUG);
$twitchLive = twitch_is_live($TWITCH_LOGIN);

$anyLive = $yt['live'] || $kickLive || $twitchLive;

/* ---------- Remember when we last saw a stream ---------- */
$state = is_file($stateFile) ? (json_decode(@file_get_contents($stateFile), true) ?: []) : [];
$lastLiveAt = isset($state['lastLiveAt']) ? (int)$state['lastLiveAt'] : 0;
if ($anyLive) {
    $lastLiveAt = time();
    @file_put_contents($stateFile, json_encode(['lastLiveAt' => $lastLiveAt]));
}

$result = [
    'youtube'    => $yt,
    'kick'       => ['live' => $kickLive],
    'twitch'     => ['live' => $twitchLive],
    'anyLive'    => $anyLive,
    'lastLiveAt' => $lastLiveAt,
    'forced'     => $FORCE_CHANNEL !== '',
    'checkedAt'  => time(),
];

if ($DEBUG) {
    $result['debug'] = $DIAG + [
        'keys_file_found' => is_file($SECRETS_FILE),
        'curl_available'  => function_exists('curl_init'),
    ];
}

$json = json_encode($result);
if (!$DEBUG && $FORCE_CHANNEL === '') @file_put_contents($cacheFile, $json);
echo $json;
