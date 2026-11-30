<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';

use App\Controllers\Api\StatusController;

function assert_status_visibility(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

// P1-7: anonymous callers of /api/status must never receive the server host.
$row = ['id' => 1, 'host' => '10.0.0.1', 'name' => 'x'];
$public = StatusController::filterPublicRow($row, false);
assert_status_visibility(!array_key_exists('host', $public), 'anonymous response must not contain host');
assert_status_visibility(($public['id'] ?? null) === 1, 'anonymous response must keep id');
assert_status_visibility(($public['name'] ?? null) === 'x', 'anonymous response must keep name');

// Logged-in callers keep the full row, host included.
$auth = StatusController::filterPublicRow($row, true);
assert_status_visibility(array_key_exists('host', $auth), 'authenticated response must keep host');
assert_status_visibility($auth['host'] === '10.0.0.1', 'authenticated response must keep host value');
assert_status_visibility($auth === $row, 'authenticated response must be the unchanged row');

// Only host is removed: public design fields, metrics and service data survive.
$full = [
    'id' => 7,
    'name' => 'srv-7',
    'location' => 'Jakarta',
    'host' => '192.0.2.7',
    'type' => 'vps',
    'provider' => 'Example Cloud',
    'label' => 'web',
    'active' => 1,
    'status' => 'online',
    'last_seen' => '2026-11-30 10:00:00',
    'cpu_load' => 0.5,
    'ram_total' => 2048,
    'ram_used' => 1024,
    'ram_used_pct' => 50.0,
    'hdd_total' => 4096,
    'hdd_used' => 2048,
    'hdd_used_pct' => 50.0,
    'services_summary' => ['up' => 1, 'down' => 0, 'unknown' => 0],
];
$expectedKeys = array_values(array_filter(
    array_keys($full),
    static fn (string $key): bool => $key !== 'host'
));
$filtered = StatusController::filterPublicRow($full, false);
sort($expectedKeys);
$actualKeys = array_keys($filtered);
sort($actualKeys);
assert_status_visibility($actualKeys === $expectedKeys, 'anonymous response must drop only the host key');
assert_status_visibility(!array_key_exists('host', $filtered), 'anonymous response must not contain host');
assert_status_visibility($filtered['services_summary'] === ['up' => 1, 'down' => 0, 'unknown' => 0], 'anonymous response must keep services_summary');
assert_status_visibility($filtered['provider'] === 'Example Cloud', 'anonymous response must keep provider');
assert_status_visibility($filtered['location'] === 'Jakarta', 'anonymous response must keep location');
assert_status_visibility(count($full) === count($filtered) + 1, 'anonymous response must remove exactly one key');

// A row without host is returned unchanged for anonymous callers.
$noHost = ['id' => 2, 'name' => 'y'];
assert_status_visibility(StatusController::filterPublicRow($noHost, false) === $noHost, 'row without host must be unchanged');

// Callers pass arrays by value: the source row is never mutated.
$source = ['id' => 3, 'host' => '198.51.100.3', 'name' => 'z'];
StatusController::filterPublicRow($source, false);
assert_status_visibility(array_key_exists('host', $source), 'filter must not mutate the caller row');

echo "status_public_visibility_test passed\n";
