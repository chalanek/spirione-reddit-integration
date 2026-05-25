<?php

/**
 * Reddit integration bootstrap.
 *
 * Loads shared dependencies, defines constants, and provides
 * helper utilities for progress reporting and runtime config access.
 */

require_once __DIR__ . '/../../functions/http_helpers.php';
require_once __DIR__ . '/../../functions/security.php';
require_once __DIR__ . '/../../core/config_manager.php';
require_once __DIR__ . '/../../core/database.php';
require_once __DIR__ . '/../../functions/emo_logger.php';

if (!defined('REDDIT_CACERT_PATH')) {
    define('REDDIT_CACERT_PATH', __DIR__ . '/../../../certs/cacert.pem');
}

if (!defined('REDDIT_CACHE_TTL')) {
    define('REDDIT_CACHE_TTL', 1800);
}

if (!defined('REDDIT_CACHE_TABLE')) {
    define('REDDIT_CACHE_TABLE', 'reddit_phrase_cache');
}

function reddit_progress_file_path(): string
{
    global $progressFile;

    if (isset($progressFile) && is_string($progressFile) && $progressFile !== '') {
        return $progressFile;
    }

    return rtrim(LOG_PATH, "\\/") . DIRECTORY_SEPARATOR . 'emo_progress.log';
}

/**
 * Write a progress message to the currently resolved progress file.
 *
 * @param string $message Progress line to write.
 */
function reddit_progress_write(string $message)
{
    $path = reddit_progress_file_path();
    @file_put_contents($path, $message);
}

/**
 * Optionally pause execution in non-CLI environments.
 *
 * Delay is controlled by `reddit.progress_delay_seconds`.
 */
function reddit_progress_pause()
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $delay_seconds = (int)config_get('reddit.progress_delay_seconds', 0);
    if ($delay_seconds > 0) {
        sleep($delay_seconds);
    }
}

/**
 * Resolve concurrency for Reddit batch requests from config.
 *
 * Value is clamped to a safe runtime range.
 *
 * @return int Number of parallel requests.
 */
function reddit_get_concurrency(): int
{
    $concurrency = (int)config_get('reddit.concurrency', 6);
    return max(1, min(20, $concurrency));
}
