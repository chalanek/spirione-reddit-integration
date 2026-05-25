<?php

/**
 * SpiriONE - Create Reddit Cache Table
 *
 * Creates the reddit_phrase_cache table for storing cached Reddit search results.
 */

require_once __DIR__ . '/../src/config/config.php';
require_once __DIR__ . '/../src/core/database.php';

try {
    $pdo = db_connect();

    $sql = "
        CREATE TABLE IF NOT EXISTS reddit_phrase_cache (
            cache_id INT AUTO_INCREMENT PRIMARY KEY,
            phrase_hash VARCHAR(64) NOT NULL,
            phrase_text VARCHAR(255) NOT NULL,
            count_value INT DEFAULT 0,
            cached_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            UNIQUE KEY unique_phrase (phrase_hash),
            INDEX idx_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ";

    $pdo->exec($sql);
    echo "Table 'reddit_phrase_cache' created successfully.\n";
} catch (PDOException $e) {
    echo "Error creating table: " . $e->getMessage() . "\n";
}
