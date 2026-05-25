<?php

/**
 * Reddit cache data access layer.
 *
 * Provides table existence checks and CRUD-like cache operations
 * for phrase-level Reddit counts.
 */

require_once __DIR__ . '/bootstrap.php';

function reddit_cache_table_exists(): bool
{
    static $checked = false;
    static $exists = false;

    if ($checked) {
        return $exists;
    }

    $checked = true;

    try {
        $pdo = db_connect();
        if (!$pdo) {
            $exists = false;
            return false;
        }

        $result = $pdo->query("SHOW TABLES LIKE '" . REDDIT_CACHE_TABLE . "'");
        $exists = $result->rowCount() > 0;
        return $exists;
    } catch (PDOException $e) {
        error_log('Error checking Reddit cache table existence: ' . $e->getMessage());
        $exists = false;
        return false;
    }
}

/**
 * Read cached Reddit count for a phrase if not expired.
 *
 * @param string $phrase Phrase text.
 * @return int|null Cached count or null when missing/expired.
 */
function get_cached_reddit_count(string $phrase)
{
    if (!reddit_cache_table_exists()) {
        error_log("Reddit cache table '" . REDDIT_CACHE_TABLE . "' does not exist. Please run setup/create_reddit_table.php first.");
        return null;
    }

    $pdo = db_connect();
    $hash = hash('sha256', strtolower(trim($phrase)));

    $stmt = $pdo->prepare(
        "SELECT count_value FROM " . REDDIT_CACHE_TABLE . "
        WHERE phrase_hash = ? AND expires_at > NOW()
        LIMIT 1"
    );
    $stmt->execute([$hash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['count_value'] : null;
}

/**
 * Store a phrase count in the Reddit cache table.
 *
 * @param string $phrase Phrase text.
 * @param int $count Count value returned from Reddit.
 */
function cache_reddit_count(string $phrase, int $count)
{
    if (!reddit_cache_table_exists()) {
        error_log("Reddit cache table '" . REDDIT_CACHE_TABLE . "' does not exist. Please run setup/create_reddit_table.php first.");
        return;
    }

    $pdo = db_connect();
    $hash = hash('sha256', strtolower(trim($phrase)));
    $ttl = (int)config_get('reddit.cache_ttl', REDDIT_CACHE_TTL);

    $stmt = $pdo->prepare(
        "INSERT INTO " . REDDIT_CACHE_TABLE . "
            (phrase_hash, phrase_text, count_value, cached_at, expires_at)
        VALUES
            (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
        ON DUPLICATE KEY UPDATE
            count_value = VALUES(count_value),
            cached_at = NOW(),
            expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND)"
    );
    $stmt->execute([$hash, $phrase, $count, $ttl, $ttl]);
}

/**
 * Remove expired cache rows.
 */
function cleanup_reddit_cache()
{
    if (!reddit_cache_table_exists()) {
        error_log("Reddit cache table '" . REDDIT_CACHE_TABLE . "' does not exist. Please run setup/create_reddit_table.php first.");
        return;
    }

    $pdo = db_connect();
    $pdo->exec('DELETE FROM ' . REDDIT_CACHE_TABLE . ' WHERE expires_at < NOW()');
}
