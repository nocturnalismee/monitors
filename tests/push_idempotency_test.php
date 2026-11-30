<?php
declare(strict_types=1);

use App\Services\IngestService;

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

foreach (['ingest_dedup', 'metrics', 'servers'] as $table) {
    $row = db_one(
        'SELECT 1 AS ok FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1',
        [':t' => $table]
    );
    if ($row === null) {
        echo "SKIP push_idempotency (missing table {$table})\n";
        exit(0);
    }
}

$pdo = test_db();
$name = 'p1-4-' . bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO servers (name, active) VALUES (:n, 1)')->execute([':n' => $name]);
$sid = (int) $pdo->lastInsertId();

$sample = static function (float $cpu) use ($sid): array {
    return [
        'server_id' => $sid,
        'uptime' => 1200,
        'ram_total' => 1024,
        'ram_used' => 512,
        'hdd_total' => 20480,
        'hdd_used' => 10240,
        'cpu_load' => $cpu,
        'network_in_bps' => 1000,
        'network_out_bps' => 2000,
        'mail_mta' => 'postfix',
        'mail_queue_total' => 2,
        'panel_profile' => 'cpanel',
        'ingest_lag_ms' => 15,
    ];
};

$metricCount = static function () use ($pdo, $sid): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) AS c FROM metrics WHERE server_id = :s');
    $stmt->execute([':s' => $sid]);
    return (int) ($stmt->fetchColumn() ?: 0);
};

try {
    // 1. Same sample_id twice: one metric, second call flagged duplicate.
    $first = IngestService::recordSample($sid, $sample(1.5), 'sample-aaaa-0001');
    expect((int) $first['metric_id'] > 0, 'first push inserts a metric');
    expect($first['duplicate'] === false, 'first push is not a duplicate');
    expect(is_string($first['recorded_at']) && $first['recorded_at'] !== '', 'first push returns recorded_at');
    expect($metricCount() === 1, 'first push stores exactly one metric');
    $firstId = (int) $first['metric_id'];

    $second = IngestService::recordSample($sid, $sample(2.5), 'sample-aaaa-0001');
    expect($second['duplicate'] === true, 'replayed sample_id is a duplicate');
    expect((int) $second['metric_id'] === 0, 'duplicate does not report a metric id');
    expect(is_string($second['recorded_at']) && $second['recorded_at'] !== '', 'duplicate still returns recorded_at');
    expect($metricCount() === 1, 'replayed sample_id inserts no metric');
    expect((int) $pdo->query('SELECT latest_metric_id FROM servers WHERE id = ' . $sid)->fetchColumn() === $firstId,
        'duplicate does not move the latest metric pointer');
    expect($pdo->query('SELECT latest_metric_recorded_at FROM servers WHERE id = ' . $sid)->fetchColumn()
        === $first['recorded_at'], 'duplicate does not move latest_metric_recorded_at');

    // 2. A different sample_id is a new sample.
    $third = IngestService::recordSample($sid, $sample(3.5), 'sample-bbbb-0002');
    expect($third['duplicate'] === false, 'different sample_id is accepted');
    expect($metricCount() === 2, 'different sample_id adds a second metric');
    expect((int) $pdo->query('SELECT latest_metric_id FROM servers WHERE id = ' . $sid)->fetchColumn()
        === (int) $third['metric_id'], 'accepted sample advances the latest metric pointer');

    // 3. Invalid sample_id is rejected before any write.
    $invalidThrown = false;
    try {
        IngestService::recordSample($sid, $sample(4.5), '../../x');
    } catch (InvalidArgumentException) {
        $invalidThrown = true;
    }
    expect($invalidThrown, 'invalid sample_id throws InvalidArgumentException');
    expect($metricCount() === 2, 'invalid sample_id inserts nothing');

    $invalidThrown = false;
    try {
        IngestService::recordSample($sid, $sample(4.5), 'short');
    } catch (InvalidArgumentException) {
        $invalidThrown = true;
    }
    expect($invalidThrown, 'too-short sample_id throws InvalidArgumentException');
    expect($metricCount() === 2, 'too-short sample_id inserts nothing');

    // 4. Null sample_id stays backward compatible: every push lands.
    $nullFirst = IngestService::recordSample($sid, $sample(5.5), null);
    $nullSecond = IngestService::recordSample($sid, $sample(6.5), null);
    expect($nullFirst['duplicate'] === false && $nullSecond['duplicate'] === false, 'null sample_id is never deduplicated');
    expect($metricCount() === 4, 'null sample_id pushes both land');
    expect((int) $nullSecond['metric_id'] > (int) $nullFirst['metric_id'], 'null sample_id keeps metric ids increasing');

    // 5. Values are clamped, not passed through raw.
    $raw = $sample(-9.0);
    $raw['uptime'] = -5;
    $raw['ram_used'] = -1;
    $raw['network_in_bps'] = -100;
    $raw['mail_queue_total'] = -7;
    $raw['mail_mta'] = 'sendmail';
    $raw['panel_profile'] = 'not-a-panel';
    $clamped = IngestService::recordSample($sid, $raw, 'sample-cccc-0003');
    expect($clamped['duplicate'] === false, 'clamped sample is accepted');
    $row = db_one(
        'SELECT uptime, ram_used, network_in_bps, mail_queue_total, mail_mta, panel_profile
         FROM metrics WHERE id = :id',
        [':id' => (int) $clamped['metric_id']]
    );
    expect((int) $row['uptime'] === 0, 'negative uptime clamps to 0');
    expect((int) $row['ram_used'] === 0, 'negative ram_used clamps to 0');
    expect((int) $row['network_in_bps'] === 0, 'negative network_in_bps clamps to 0');
    expect((int) $row['mail_queue_total'] === 0, 'negative mail_queue_total clamps to 0');
    expect($row['mail_mta'] === 'none', 'unknown MTA falls back to none');
    expect($row['panel_profile'] === 'generic', 'unknown panel profile falls back to generic');

    // 6. The dedup row is committed with the metric (rollback of one rolls both).
    $dedupRow = db_one(
        'SELECT sample_id FROM ingest_dedup WHERE server_id = :s AND sample_id = :sid',
        [':s' => $sid, ':sid' => 'sample-cccc-0003']
    );
    expect($dedupRow !== null, 'accepted sample_id is recorded in ingest_dedup');

    // 7. recordSample never leaves a transaction open for the caller.
    expect($pdo->inTransaction() === false, 'recordSample leaves no open transaction');

    // 8. An active outer transaction is refused instead of being absorbed.
    $pdo->beginTransaction();
    $guardThrown = false;
    try {
        IngestService::recordSample($sid, $sample(7.5), 'sample-dddd-0004');
    } catch (LogicException) {
        $guardThrown = true;
    }
    expect($guardThrown, 'active outer transaction throws LogicException');
    expect($pdo->inTransaction() === true, 'guard leaves the caller transaction open');
    $pdo->rollBack();
    // 5 accepted samples above (first, third, null×2, clamped) and nothing from
    // the guarded call.
    expect($metricCount() === 5, 'guarded call wrote nothing');
} finally {
    $pdo->prepare('DELETE FROM ingest_dedup WHERE server_id = :s')->execute([':s' => $sid]);
    $pdo->prepare('DELETE FROM metrics WHERE server_id = :s')->execute([':s' => $sid]);
    $pdo->prepare('DELETE FROM servers WHERE id = :s')->execute([':s' => $sid]);
}

echo "ALL PASS push_idempotency\n";