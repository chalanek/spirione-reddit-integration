<?php

/**
 * Reddit HTTP/client helpers.
 *
 * Contains low-level request logic and mapping helpers used by
 * both batch and single-phrase Reddit fetch workflows.
 */

require_once __DIR__ . '/bootstrap.php';

function reddit_get_search_context(int $from_ts, int $to_ts)
{
    $user_agent = (string)config_get('reddit.user_agent', 'web:spirione.emotion:1.0 (by /u/spirione)');
    $time_window = map_time_window($from_ts, $to_ts);

    $token = reddit_get_oauth_token($user_agent);
    if (is_string($token) && $token !== '') {
        return [
            'base_url' => 'https://oauth.reddit.com/search',
            'headers' => [
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
                'User-Agent: ' . $user_agent,
            ],
            'time_window' => $time_window,
            'oauth' => true,
        ];
    }

    return [
        'base_url' => 'https://www.reddit.com/search.json',
        'headers' => [
            'Accept: application/json',
            'User-Agent: ' . $user_agent,
        ],
        'time_window' => $time_window,
        'oauth' => false,
    ];
}

function reddit_get_oauth_token(string $user_agent)
{
    static $token = null;
    static $expires_at = 0;

    if ($token !== null && time() < $expires_at) {
        return $token;
    }

    $client_id = trim((string)config_get('reddit.client_id', ''));
    $client_secret = trim((string)config_get('reddit.client_secret', ''));
    if ($client_id === '' || $client_secret === '') {
        return null;
    }

    if (!function_exists('curl_init')) {
        return null;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://www.reddit.com/api/v1/access_token',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
        CURLOPT_USERPWD => $client_id . ':' . $client_secret,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => [
            'User-Agent: ' . $user_agent,
            'Content-Type: application/x-www-form-urlencoded',
        ],
    ]);

    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $status < 200 || $status >= 300) {
        if (function_exists('emo_log')) {
            emo_log('Reddit OAuth token request failed: status=' . $status . ' err=' . $err);
        }
        return null;
    }

    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['access_token'])) {
        if (function_exists('emo_log')) {
            emo_log('Reddit OAuth token response invalid');
        }
        return null;
    }

    $token = (string)$json['access_token'];
    $ttl = isset($json['expires_in']) ? (int)$json['expires_in'] : 3600;
    $expires_at = time() + max(60, $ttl - 60);

    if (function_exists('emo_log')) {
        emo_log('Reddit OAuth token acquired; using oauth.reddit.com');
    }

    return $token;
}

function reddit_http_get(string $url, int $timeout_seconds, string $user_agent): array
{
    if (!function_exists('curl_init')) {
        $headers = [
            'Accept: application/json',
            'User-Agent: ' . $user_agent,
        ];
        $body = http_get($url, $timeout_seconds, $headers);
        $status = 0;
        $error = null;
        if ($body === false) {
            $err = error_get_last();
            $error = $err['message'] ?? 'unknown error';
        }
        return [
            'body' => $body,
            'status' => $status,
            'error' => $error,
        ];
    }

    $ch = curl_init();

    $curl_opts = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout_seconds,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout_seconds),
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'User-Agent: ' . $user_agent,
        ],
    ];

    if (function_exists('config_get') && config_get('debug.log_api_calls')) {
        $msg = sprintf('[%s] API GET: %s (reddit, timeout: %ds)' . PHP_EOL, date('Y-m-d H:i:s'), $url, $timeout_seconds);
        @file_put_contents(LOG_PATH . '/api_calls.log', $msg, FILE_APPEND | LOCK_EX);
    }

    curl_setopt_array($ch, $curl_opts);

    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    $error = curl_error($ch);

    if (function_exists('config_get') && config_get('debug.log_api_calls')) {
        $body_size = $body === false ? 0 : strlen($body);
        $status_text = $status >= 200 && $status < 300 ? 'SUCCESS' : 'FAILED';
        $msg = sprintf('[%s] API %s: %s (%d bytes, status: %d, errno: %d, err: %s)' . PHP_EOL, date('Y-m-d H:i:s'), $status_text, $url, $body_size, $status, $errno, $error);
        @file_put_contents(LOG_PATH . '/api_calls.log', $msg, FILE_APPEND | LOCK_EX);
    }

    curl_close($ch);

    return [
        'body' => $body === false ? false : $body,
        'status' => (int)$status,
        'error' => $error ?: null,
    ];
}

/**
 * Map an absolute timestamp window to Reddit API `t` range.
 *
 * @param int $from_ts Start unix timestamp.
 * @param int $to_ts End unix timestamp.
 * @return string Reddit time-window token.
 */
function map_time_window(int $from_ts, int $to_ts): string
{
    $span = max(1, $to_ts - $from_ts);
    if ($span <= 3600) {
        return 'hour';
    }
    if ($span <= 86400) {
        return 'day';
    }
    if ($span <= 7 * 86400) {
        return 'week';
    }
    if ($span <= 31 * 86400) {
        return 'month';
    }
    return 'year';
}

/**
 * Execute one Reddit search request and return post count.
 *
 * @param string $phrase Phrase text.
 * @param int $from_ts Start unix timestamp.
 * @param int $to_ts End unix timestamp.
 * @return int Number of returned posts.
 */
function fetch_reddit_single_request(string $phrase, int $from_ts, int $to_ts): int
{
    $ctx = reddit_get_search_context($from_ts, $to_ts);
    $query = rawurlencode($phrase);
    $url = $ctx['base_url'] . "?q={$query}&sort=new&limit=100&t=" . $ctx['time_window'] . "&restrict_sr=0&raw_json=1";

    $cacert = defined('REDDIT_CACERT_PATH') ? REDDIT_CACERT_PATH : null;
    $resp = http_get_curl($url, 8, [
        'Accept: application/json',
        'User-Agent: ' . (string)config_get('reddit.user_agent', 'web:spirione.emotion:1.0 (by /u/spirione)'),
    ], $cacert);

    if (!empty($ctx['headers']) && is_array($ctx['headers'])) {
        $resp = http_get_curl($url, 8, $ctx['headers'], $cacert);
    }

    if ($resp['body'] === false || $resp['status'] >= 400) {
        return 0;
    }

    $data = json_decode($resp['body'], true);
    if (!is_array($data) || !isset($data['data']['children'])) {
        return 0;
    }

    return count($data['data']['children']);
}

/**
 * Check if Reddit endpoint is currently accessible from this host.
 *
 * Returns false for hard-blocked responses (403/429) so callers can
 * skip expensive batch requests and avoid log spam.
 */
function reddit_is_accessible(int $from_ts, int $to_ts)
{
    $ctx = reddit_get_search_context($from_ts, $to_ts);
    $url = $ctx['base_url'] . '?q=test&sort=new&limit=1&t=' . $ctx['time_window'] . '&restrict_sr=0&raw_json=1';

    $resp = http_get_curl($url, 5, $ctx['headers']);
    $status = isset($resp['status']) ? (int)$resp['status'] : 0;

    if ($status === 403 || $status === 429) {
        if (function_exists('emo_log')) {
            emo_log('Reddit probe blocked (status=' . $status . '). Reddit fetch will be skipped for this run.');
        }
        return false;
    }

    return true;
}
