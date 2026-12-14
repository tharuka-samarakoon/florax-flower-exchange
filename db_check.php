<?php
require_once __DIR__.'/config.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
try {
    $pdo = db();
    $pdo->query('SELECT 1 FROM flowers, market_prices, market_status, orders, trades, notifications, activity_log LIMIT 0');
    $ready = $pdo->prepare('SELECT 1 FROM users WHERE email=? AND role=? AND active=1');
    $results = [];
    foreach (['buyer', 'seller'] as $role) {
        $ready->execute([$role.'@florax.test', $role]);
        $results[] = "Demo $role: " . ($ready->fetchColumn() ? 'READY' : 'MISSING_OR_INACTIVE');
    }
    echo "FloraX database connection: OK\n", implode("\n", $results), "\n";
} catch (Throwable $e) {
    http_response_code(503);
    echo "FloraX database connection: FAILED\n", dbIssue($e), "\n";
}
