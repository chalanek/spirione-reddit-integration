<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../src/config/config.php';
require_once __DIR__ . '/../src/core/database.php';

$pdo = db_connect();
if (!$pdo) {
    echo "Database connection failed\n";
    exit(1);
}

echo "=== Adding/updating Reddit runtime config keys ===\n";

$configs = [
    [
        'key' => 'reddit.enabled',
        'value' => '1',
        'type' => 'boolean',
        'category' => 'evaluation',
        'description' => 'Enable Reddit source for emotion aggregation',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.cache_ttl',
        'value' => '1800',
        'type' => 'integer',
        'category' => 'evaluation',
        'description' => 'Reddit cache TTL in seconds',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.sample_size',
        'value' => '25',
        'type' => 'integer',
        'category' => 'evaluation',
        'description' => 'How many non-cached phrases to fetch per run',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.window_hours',
        'value' => '24',
        'type' => 'integer',
        'category' => 'evaluation',
        'description' => 'Time window in hours for reddit phrase search',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.concurrency',
        'value' => '6',
        'type' => 'integer',
        'category' => 'evaluation',
        'description' => 'Parallel Reddit HTTP requests (preferred key)',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.timeout',
        'value' => '5',
        'type' => 'integer',
        'category' => 'evaluation',
        'description' => 'Per-request timeout (seconds) for Reddit API',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.user_agent',
        'value' => 'SpiriONE/1.0 (public search; contact: creator@spirione.net)',
        'type' => 'string',
        'category' => 'evaluation',
        'description' => 'User-Agent used for Reddit API calls',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
    [
        'key' => 'reddit.client_id',
        'value' => '',
        'type' => 'string',
        'category' => 'evaluation',
        'description' => 'Reddit OAuth app client_id (recommended on hosting)',
        'is_editable' => 1,
        'is_sensitive' => 1,
    ],
    [
        'key' => 'reddit.client_secret',
        'value' => '',
        'type' => 'string',
        'category' => 'evaluation',
        'description' => 'Reddit OAuth app client_secret (recommended on hosting)',
        'is_editable' => 1,
        'is_sensitive' => 1,
    ],
    [
        'key' => 'reddit.progress_delay_seconds',
        'value' => '0',
        'type' => 'integer',
        'category' => 'evaluation',
        'description' => 'Optional progress polling delay for non-CLI runs (seconds)',
        'is_editable' => 1,
        'is_sensitive' => 0,
    ],
];

$stmt = $pdo->prepare("\n    INSERT INTO spirione_config\n        (config_key, config_value, value_type, category, description, is_editable, is_sensitive, updated_by, updated_at)\n    VALUES\n        (:key, :value, :value_type, :category, :description, :is_editable, :is_sensitive, 'system', NOW())\n    ON DUPLICATE KEY UPDATE\n        config_value = VALUES(config_value),\n        value_type = VALUES(value_type),\n        category = VALUES(category),\n        description = VALUES(description),\n        is_editable = VALUES(is_editable),\n        is_sensitive = VALUES(is_sensitive),\n        updated_at = NOW()\n");

foreach ($configs as $cfg) {
    try {
        $ok = $stmt->execute([
            ':key' => $cfg['key'],
            ':value' => $cfg['value'],
            ':value_type' => $cfg['type'],
            ':category' => $cfg['category'],
            ':description' => $cfg['description'],
            ':is_editable' => $cfg['is_editable'],
            ':is_sensitive' => $cfg['is_sensitive'],
        ]);

        echo ($ok ? 'Inserted/updated ' : 'Failed ') . $cfg['key'] . "\n";
    } catch (Throwable $e) {
        echo 'Error for ' . $cfg['key'] . ': ' . $e->getMessage() . "\n";
    }
}

try {
    $delete_stmt = $pdo->prepare('DELETE FROM spirione_config WHERE config_key = ?');
    $delete_stmt->execute(['reddit.parallel_requests']);
    echo "Removed legacy key emotion.reddit.parallel_requests (if existed)\n";
} catch (Throwable $e) {
    echo 'Failed to remove legacy key emotion.reddit.parallel_requests: ' . $e->getMessage() . "\n";
}

echo "=== Done ===\n";
