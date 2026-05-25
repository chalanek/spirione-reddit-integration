<?php

/**
 * Phrase-level Reddit API functions.
 */

require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/client.php';

function fetch_reddit_phrase_data(string $phrase, int $from_ts, int $to_ts): array
{
    $count = fetch_reddit_phrase_count($phrase, $from_ts, $to_ts);

    return [
        'source' => 'reddit',
        'phrase' => $phrase,
        'count' => $count,
        'from_ts' => $from_ts,
        'to_ts' => $to_ts,
        'sentiment' => null,
    ];
}

/**
 * Fetch phrase count with cache-first behavior.
 *
 * @param string $phrase Phrase text.
 * @param int $from_ts Start unix timestamp.
 * @param int $to_ts End unix timestamp.
 * @return int Phrase count.
 */
function fetch_reddit_phrase_count(string $phrase, int $from_ts, int $to_ts): int
{
    if (!is_string($phrase) || strlen(trim($phrase)) === 0) {
        return 0;
    }

    if (!config_get('reddit.enabled', true)) {
        return 0;
    }

    $cached = get_cached_reddit_count($phrase);
    if ($cached !== null) {
        return $cached;
    }

    $count = fetch_reddit_single_request($phrase, $from_ts, $to_ts);
    cache_reddit_count($phrase, $count);

    return $count;
}
