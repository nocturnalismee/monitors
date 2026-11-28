<?php
declare(strict_types=1);

use App\Services\ServerStateService;

require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

$pdo = test_db();
$name = 'p1-1-' . bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO servers (name, active) VALUES (:n, 1)')->execute([':n' => $name]);
$sid = (int) $pdo->lastInsertId();

try {
    expect(ServerStateService::touchLatestMetric($sid, 100, '2026-11-28 10:00:00') === true, 'pointer moved to first metric');
    expect(ServerStateService::touchLatestMetric($sid, 99, '2026-11-28 09:59:00') === false, 'older metric cannot move pointer back');

    $row = db_one('SELECT latest_metric_id, latest_metric_recorded_at, last_seen_at FROM servers WHERE id = :id', [':id' => $sid]);
    expect((int) $row['latest_metric_id'] === 100, 'latest_metric_id stays at newest id');
    expect($row['latest_metric_recorded_at'] === '2026-11-28 10:00:00', 'recorded_at matches newest metric');
    expect($row['last_seen_at'] === '2026-11-28 10:00:00', 'last_seen_at matches newest metric');

    // Accepted by the id guard but timestamped earlier (delayed sample): the
    // pointer follows the metric, while last_seen_at must not regress.
    expect(ServerStateService::touchLatestMetric($sid, 101, '2026-11-28 09:00:00') === true, 'newer id advances pointer');

    $row = db_one('SELECT latest_metric_id, latest_metric_recorded_at, last_seen_at FROM servers WHERE id = :id', [':id' => $sid]);
    expect((int) $row['latest_metric_id'] === 101, 'pointer advanced');
    expect($row['latest_metric_recorded_at'] === '2026-11-28 09:00:00', 'pointer timestamp follows the metric');
    expect($row['last_seen_at'] === '2026-11-28 10:00:00', 'last_seen_at does not regress for a delayed sample');
} finally {
    $pdo->prepare('DELETE FROM servers WHERE id = :id')->execute([':id' => $sid]);
}
