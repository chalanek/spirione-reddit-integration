<?php

/**
 * Reddit batch orchestration.
 *
 * Handles cache-first batch workflow, optional sampling,
 * parallel fetch execution, and progress reporting.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/client.php';

function fetch_reddit_batch(array $phrases, int $from_ts, int $to_ts): array
{
    $sample_size = (int)config_get('reddit.sample_size', 25);
    $results = [];
    $to_fetch = [];

    reddit_progress_write('22|Checking Reddit cache...');
    if (function_exists('emo_log')) {
        emo_log('Checking Reddit cache...');
    }
    reddit_progress_pause();

    foreach ($phrases as $phrase) {
        $cached = get_cached_reddit_count($phrase);
        if ($cached !== null) {
            $results[$phrase] = $cached;
        } else {
            $to_fetch[] = $phrase;
        }
    }

    $cache_hits = count($phrases) - count($to_fetch);
    reddit_progress_write('24|Reddit cache: ' . $cache_hits . '/' . count($phrases) . ' hits...');
    if (function_exists('emo_log')) {
        emo_log('Reddit cache: ' . $cache_hits . '/' . count($phrases) . ' hits');
    }
    reddit_progress_pause();

    if (count($to_fetch) > $sample_size) {
        shuffle($to_fetch);
        $skipped = array_slice($to_fetch, $sample_size);
        $to_fetch = array_slice($to_fetch, 0, $sample_size);

        foreach ($skipped as $phrase) {
            $results[$phrase] = 0;
        }

        reddit_progress_write('26|Reddit sampling: ' . count($to_fetch) . ' to fetch, ' . count($skipped) . ' skipped...');
        if (function_exists('emo_log')) {
            emo_log('Reddit sampling: ' . count($to_fetch) . ' to fetch, ' . count($skipped) . ' skipped');
        }
        reddit_progress_pause();
    }

    if (!empty($to_fetch)) {
        if (!reddit_is_accessible($from_ts, $to_ts)) {
            foreach ($to_fetch as $phrase) {
                $results[$phrase] = 0;
            }

            reddit_progress_write('30|Reddit blocked on current host (403/429), skipping API fetch...');
            if (function_exists('emo_log')) {
                emo_log('Reddit blocked on current host (403/429), skipped API fetch for this run.');
            }
            reddit_progress_pause();

            return $results;
        }

        reddit_progress_write('28|Fetching Reddit data from API...');
        if (function_exists('emo_log')) {
            emo_log('Fetching Reddit data from API...');
        }
        reddit_progress_pause();

        $batch_results = fetch_reddit_parallel($to_fetch, $from_ts, $to_ts);
        foreach ($batch_results as $phrase => $count) {
            $results[$phrase] = $count;
            cache_reddit_count($phrase, $count);
        }

        reddit_progress_write('32|Reddit API fetch complete...');
        if (function_exists('emo_log')) {
            emo_log('Reddit API fetch complete');
        }
        reddit_progress_pause();
    }

    return $results;
}

/**
 * Fetch multiple phrase counts in parallel using curl_multi.
 *
 * @param array $phrases Phrase texts.
 * @param int $from_ts Start unix timestamp.
 * @param int $to_ts End unix timestamp.
 * @return array<string,int> Phrase => count map.
 */
function fetch_reddit_parallel(array $phrases, int $from_ts, int $to_ts): array
{
    $ctx = reddit_get_search_context($from_ts, $to_ts);
    $base_url = (string)($ctx['base_url'] ?? 'https://www.reddit.com/search.json');
    $headers = isset($ctx['headers']) && is_array($ctx['headers']) ? $ctx['headers'] : [
        'Accept: application/json',
        'User-Agent: ' . (string)config_get('reddit.user_agent', 'SpiriONE/1.0 (public search; contact: creator@spirione.net)'),
    ];
    $time_window = (string)($ctx['time_window'] ?? map_time_window($from_ts, $to_ts));
    $results = [];

    $concurrency = reddit_get_concurrency();
    $timeout = max(1, (int)config_get('reddit.timeout', 5));

    $to_process = [];
    foreach ($phrases as $phrase) {
        if (!is_string($phrase) || strlen($phrase) === 0) {
            continue;
        }
        if (strlen($phrase) > 200) {
            $results[$phrase] = 0;
            continue;
        }
        $to_process[] = $phrase;
    }

    $total = count($to_process);
    if ($total === 0) {
        return $results;
    }

    $batches = array_chunk($to_process, $concurrency);
    $processed = 0;

    foreach ($batches as $batch) {
        $mh = curl_multi_init();
        $handles = [];

        foreach ($batch as $phrase) {
            $query = rawurlencode($phrase);
            $url = "{$base_url}?q={$query}&sort=new&limit=100&t={$time_window}&restrict_sr=0&raw_json=1";

            $ch = curl_init();

            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HTTPHEADER => $headers,
            ]);

            if (function_exists('config_get') && config_get('debug.log_api_calls')) {
                $msg = sprintf('[%s] API GET: %s (reddit, timeout: %ds)' . PHP_EOL, date('Y-m-d H:i:s'), $url, $timeout);
                @file_put_contents(LOG_PATH . '/api_calls.log', $msg, FILE_APPEND | LOCK_EX);
            }

            curl_multi_add_handle($mh, $ch);
            $handles[(int)$ch] = ['handle' => $ch, 'phrase' => $phrase, 'url' => $url];
        }

        do {
            $mrc = curl_multi_exec($mh, $running);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);

        while ($running && $mrc === CURLM_OK) {
            if (curl_multi_select($mh) === -1) {
                usleep(100000);
            }
            do {
                $mrc = curl_multi_exec($mh, $running);
            } while ($mrc === CURLM_CALL_MULTI_PERFORM);
        }

        foreach ($handles as $hinfo) {
            $ch = $hinfo['handle'];
            $phrase = $hinfo['phrase'];
            $url = $hinfo['url'];

            $body = curl_multi_getcontent($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $err = curl_error($ch);

            $count = 0;
            if ($body !== false && $status === 200) {
                $data = json_decode($body, true);
                if (is_array($data) && isset($data['data']['children'])) {
                    $count = count($data['data']['children']);
                }
            } else {
                $emsg = "Reddit API fetch failed: {$url} status={$status} err={$err}";
                error_log($emsg);
                if (function_exists('emo_log')) {
                    emo_log($emsg);
                }
            }

            if (function_exists('config_get') && config_get('debug.log_api_calls')) {
                $body_size = $body === false ? 0 : strlen($body);
                $status_text = $status >= 200 && $status < 300 ? 'SUCCESS' : 'FAILED';
                $logmsg = sprintf('[%s] API %s: %s (%d bytes, status: %d, errno: %d, err: %s)' . PHP_EOL, date('Y-m-d H:i:s'), $status_text, $url, $body_size, $status, $errno, $err);
                @file_put_contents(LOG_PATH . '/api_calls.log', $logmsg, FILE_APPEND | LOCK_EX);
            }

            $results[$phrase] = $count;

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            $processed++;
            $progress = round(($processed / max(1, $total)) * 100);
            reddit_progress_write("29|Fetching Reddit data... ({$progress}%)");
            if (function_exists('emo_log')) {
                emo_log('Fetching Reddit data progress: ' . $progress . '%');
            }
        }

        curl_multi_close($mh);
        usleep(100000);
    }

    return $results;
}
