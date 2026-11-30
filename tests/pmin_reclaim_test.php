<?php
declare(strict_types=1);

use App\Services\RetentionService;

require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

/**
 * P1-5: retention may only reclaim raw metrics older than the cutoff once the
 * 300s rollup has covered that cutoff, and only as long as no server still
 * displays one of those rows.
 *
 * The partition DDL runs against a disposable table instead of the shared
 * `metrics` fixture, because a real reclaim permanently rewrites `pmin` and
 * would leave every later test run with an unusable layout. The disposable
 * table copies the fresh-install shape exactly — date-only pmin bound
 * (< '2026-08-01') plus pmax — so both production branches are covered:
 * - cutoff inside pmin  -> REORGANIZE (incl. the date-only reopen) + DROP;
 * - cutoff past pmin    -> TRUNCATE.
 * The production method `reclaimPminPartition(string): bool` is pinned to
 * `metrics`; tests reach the table-parameterized body through reflection.
 */

$pdo = test_db();

if (!RetentionService::metrics_is_partitioned()) {
    echo "SKIP pmin_reclaim: metrics is not partitioned\n";
    exit(0);
}

$hasPmin = db_one(
    "SELECT PARTITION_NAME AS p
     FROM information_schema.PARTITIONS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'metrics'
       AND PARTITION_NAME = 'pmin'"
);
if ($hasPmin === null) {
    echo "SKIP pmin_reclaim: metrics has no pmin partition\n";
    exit(0);
}

// Test-only handle on the table-parameterized body. No test table name is
// referenced from app/; production only ever passes 'metrics'.
$reclaimMethod = new ReflectionMethod(RetentionService::class, 'reclaimPminForTable');
$reclaimMethod->setAccessible(true);
$reclaim = static function (string $table, string $cutoff) use ($reclaimMethod): bool {
    return (bool) $reclaimMethod->invoke(null, $table, $cutoff);
};

$spike = 'p1_5_' . bin2hex(random_bytes(4));
$serverName = 'p1-5-' . bin2hex(random_bytes(4));

// expect() exits the process on failure, so a failed run leaves its table and
// server behind. Sweep those stale rows now; this run's own objects are unique.
$pdo->exec('DELETE FROM rollup_state');
$pdo->prepare('DELETE FROM servers WHERE name LIKE :n')->execute([':n' => 'p1-5-%']);
foreach (db_all("SHOW TABLES LIKE 'p1\\_5\\_%'") as $row) {
    $stale = (string) array_values($row)[0];
    if (preg_match('/^p1_5_[0-9a-f]{8}$/', $stale) === 1) {
        $pdo->exec("DROP TABLE IF EXISTS `{$stale}`");
    }
}

// Real date-only layout, the same literal schema.sql ships.
$pminBound = '2026-08-01';
$pminUpper = new DateTimeImmutable($pminBound . ' 00:00:00');
// Key equivalence fact (probed on MariaDB 12.3): RANGE COLUMNS compares a
// DATETIME row against a DATE literal by value, not by date part. < '2026-08-01'
// therefore means < '2026-08-01 00:00:00', so the midnight reopen is exactly
// equivalent and the last instant of the previous day would NOT be.
$pminReopenedBound = '2026-08-01 00:00:00';
$inBoundAt = '2026-07-31 23:00:00'; // inside pmin, outside an earlier cutoff
$atBoundAt = '2026-08-01 00:00:00'; // exactly on the bound -> lives in pmax

$oldAt = '2026-07-01 00:00:00';             // inside pmin
$newAt = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'); // outside pmin
if ($newAt < $pminBound) {
    fwrite(STDERR, "FAIL pmin_reclaim: now is still inside pmin; pick a bound in the past\n");
    exit(1);
}
$cutoff = '2026-07-15 00:00:00';            // inside pmin -> split branch
$lateCutoff = '2026-08-01 00:00:00';        // at/past the pmin bound -> truncate
$evenLater = '2026-09-01 00:00:00';

$pdo->exec("DROP TABLE IF EXISTS `{$spike}`");
$pdo->exec(
    "CREATE TABLE `{$spike}` (
         id BIGINT NOT NULL AUTO_INCREMENT,
         server_id INT NOT NULL,
         recorded_at DATETIME NOT NULL,
         PRIMARY KEY (id, recorded_at)
     ) PARTITION BY RANGE COLUMNS(recorded_at) (
         PARTITION pmin VALUES LESS THAN ('{$pminBound}'),
         PARTITION pmax VALUES LESS THAN MAXVALUE
     )"
);

$insertSpike = static function (string $recordedAt) use ($pdo, $spike): int {
    $stmt = $pdo->prepare("INSERT INTO `{$spike}` (server_id, recorded_at) VALUES (:s, :r)");
    $stmt->execute([':s' => 1, ':r' => $recordedAt]);
    return (int) $pdo->lastInsertId();
};

$inPmin = static function (int $id) use ($pdo, $spike): bool {
    $stmt = $pdo->prepare("SELECT 1 FROM `{$spike}` PARTITION (pmin) WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    return $stmt->fetchColumn() !== false;
};

$pminDescription = static function () use ($pdo, $spike): ?string {
    $row = db_one(
        'SELECT PARTITION_DESCRIPTION AS d FROM information_schema.PARTITIONS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND PARTITION_NAME = \'pmin\'',
        [':t' => $spike]
    );
    return $row === null ? null : trim(trim((string) $row['d']), "'");
};

// Guard the premise of findings 3/4: the fixture must start as the real
// date-only shape, otherwise the split branch would not exercise the reopen.
expect($pminDescription() === $pminBound, 'disposable fixture starts with a date-only pmin bound');

$pdo->prepare('INSERT INTO servers (name, active) VALUES (:n, 1)')->execute([':n' => $serverName]);
$sid = (int) $pdo->lastInsertId();

$setPointer = static function (?int $metricId, ?string $recordedAt) use ($pdo, $sid): void {
    $pdo->prepare('UPDATE servers SET latest_metric_id = :m, latest_metric_recorded_at = :r WHERE id = :id')
        ->execute([':m' => $metricId, ':r' => $recordedAt, ':id' => $sid]);
};
$setWatermark = static function (string $value) use ($pdo): void {
    $pdo->prepare(
        'INSERT INTO rollup_state (bucket_seconds, last_recorded_at) VALUES (300, :c)
         ON DUPLICATE KEY UPDATE last_recorded_at = VALUES(last_recorded_at)'
    )->execute([':c' => $value]);
};

try {
    // rollup_state is global: start from an empty watermark.
    $pdo->exec('DELETE FROM rollup_state');

    $oldId = $insertSpike($oldAt);
    $newId = $insertSpike($newAt);
    expect($inPmin($oldId), 'old sample lands in pmin');
    expect(!$inPmin($newId), 'new sample lands outside pmin');

    $setPointer($newId, $newAt);

    // 1. No rollup has ever run -> nothing is safe to reclaim.
    expect($reclaim($spike, $cutoff) === false, 'empty rollup watermark blocks reclaim');
    expect($inPmin($oldId), 'old sample survives when the watermark is missing');

    // 2. Watermark older than every pmin row -> nothing is known to be rolled
    // up, so there is nothing to reclaim even though pmin holds rows below the
    // cutoff. (A watermark merely older than the cutoff lowers the effective
    // cutoff instead of blocking; see case 6b.)
    $setWatermark('2026-06-01 00:00:00');
    expect($reclaim($spike, $cutoff) === false, 'watermark older than every pmin row reclaims nothing');
    expect($inPmin($oldId), 'old sample survives when nothing is below the watermark');

    // 2b. Only the 300s level gates raw metrics: an up-to-date 3600 row must
    // not widen the 300s clamp.
    $pdo->prepare('INSERT INTO rollup_state (bucket_seconds, last_recorded_at) VALUES (3600, :c)')
        ->execute([':c' => $cutoff]);
    expect($reclaim($spike, $cutoff) === false, '3600 watermark alone does not unlock reclaim');

    $setWatermark($cutoff);

    // 3. A server still displays a sample from inside pmin -> keep it.
    $setPointer($oldId, $oldAt);
    expect($reclaim($spike, $cutoff) === false, 'a displayed pmin sample blocks reclaim');
    expect($inPmin($oldId), 'displayed old sample survives the reclaim attempt');

    // 3b. Malformed cutoffs are refused, never silently truncated.
    $setPointer($newId, $newAt);
    expect($reclaim($spike, '2026-07-15') === false, 'date-only cutoff is refused');
    expect($reclaim($spike, '2026-07-15 00:00:00 garbage') === false, 'trailing garbage cutoff is refused');
    expect($inPmin($oldId), 'old sample survives a malformed cutoff');

    // 4. Split branch on the date-only bound: reopen + REORGANIZE + DROP.
    // A row just inside the bound survives the split; a row exactly on the
    // bound belongs to pmax in both shapes (proves the reopen is equivalent).
    $inBoundId = $insertSpike($inBoundAt);
    $atBoundId = $insertSpike($atBoundAt);
    expect($inPmin($inBoundId), 'sample inside the date-only bound starts in pmin');
    expect(!$inPmin($atBoundId), 'sample exactly on the bound starts in pmax');

    expect($reclaim($spike, $cutoff) === true, 'rollup watermark and a newer pointer allow reclaim');
    expect(!$inPmin($oldId), 'old sample below the cutoff was reclaimed');
    $newStill = db_one("SELECT 1 AS x FROM `{$spike}` WHERE id = :id", [':id' => $newId]);
    expect($newStill !== null, 'new sample above the cutoff was kept');
    expect($inPmin($inBoundId), 'sample near the bound kept its partition (reopen is value-equivalent)');
    expect(!$inPmin($atBoundId), 'sample on the bound still lives in pmax (reopen is value-equivalent)');
    expect(
        $pminDescription() === $pminReopenedBound,
        'date-only pmin bound reopened equivalently and kept as the container'
    );

    $lateId = $insertSpike($oldAt);
    expect($inPmin($lateId), 'a late sample still lands in the reopened pmin container');
    $pdo->prepare("DELETE FROM `{$spike}` WHERE id = :id")->execute([':id' => $lateId]);

    expect($reclaim($spike, $cutoff) === false, 'second reclaim is a no-op');

    // 5. Truncate branch: cutoff at/past the (now datetime) pmin bound.
    $moreOld = $insertSpike($inBoundAt);
    expect($inPmin($moreOld), 'in-bound sample landed in pmin');
    $setWatermark($evenLater);
    expect($reclaim($spike, $lateCutoff) === true, 'cutoff past pmin truncates it');
    expect(!$inPmin($moreOld), 'truncate cleared pmin');
    expect($pminDescription() !== null, 'pmin still defined after truncate');
    $pdo->prepare("DELETE FROM `{$spike}` WHERE id = :id")->execute([':id' => $moreOld]);

    // 6. Never partitioned -> no DDL, whatever the cutoff.
    expect($reclaim('servers', $lateCutoff) === false, 'unpartitioned table is refused');

    // 6b. Shipped cron timing: rollup at 02:00 records `now -
    // metrics_raw_hours` and cleanup at 03:00 computes `now -
    // metrics_raw_hours`, so the 300s watermark is always exactly one hour
    // older than the metrics cutoff. The reclaim must clamp to the watermark
    // (the old row below it is already in metrics_history) instead of
    // refusing forever.
    $timingId = $insertSpike($oldAt);
    expect($inPmin($timingId), 'shipped-timing old sample landed in pmin');
    $setWatermark(date('Y-m-d H:i:s', strtotime($cutoff . ' - 1 hour')));
    expect($reclaim($spike, $cutoff) === true, 'watermark one hour behind the cutoff still reclaims');
    expect(!$inPmin($timingId), 'shipped-timing sample below the watermark was reclaimed');

    // 6c. A run that died between REORGANIZE and DROP leaves `pmin_reclaim`
    // behind. The retry must drop the leftover (a second REORGANIZE would
    // collide on the name) and still reclaim.
    $setWatermark($cutoff);
    $leftoverId = $insertSpike($oldAt);
    $pdo->exec(
        "ALTER TABLE `{$spike}` REORGANIZE PARTITION pmin INTO (
            PARTITION pmin_reclaim VALUES LESS THAN ('2026-07-14'),
            PARTITION pmin VALUES LESS THAN ('{$pminReopenedBound}')
        )"
    );
    expect(!$inPmin($leftoverId), 'failed-run leftover sample sits in the scratch partition');
    $pendingId = $insertSpike('2026-07-14 12:00:00');
    expect($inPmin($pendingId), 'retry sample landed in pmin next to the leftover');
    expect($reclaim($spike, $cutoff) === true, 'leftover scratch partition from a failed run is recovered');
    expect(
        db_one("SELECT 1 AS x FROM `{$spike}` WHERE id IN (:a, :b)", [':a' => $leftoverId, ':b' => $pendingId]) === null,
        'both the leftover and the retried old samples were reclaimed'
    );
    expect(
        db_one(
            "SELECT 1 AS x FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND PARTITION_NAME = 'pmin_reclaim'",
            [':t' => $spike]
        ) === null,
        'no scratch partition remains after the retry'
    );

    // 7. Production entry point stays pinned to `metrics`: same gates, and a
    // real reclaim on it is refused here because the 300s watermark is empty.
    $pdo->exec('DELETE FROM rollup_state');
    expect(RetentionService::reclaimPminPartition($lateCutoff) === false, 'public reclaim refuses without a watermark');
} finally {
    // expect() exits on failure, which skips this block entirely. That is why
    // stale `p1_5_*` tables from failed runs are swept before each run below.
    $pdo->exec('DELETE FROM rollup_state');
    $pdo->exec("DROP TABLE IF EXISTS `{$spike}`");
    $pdo->prepare('DELETE FROM servers WHERE id = :id')->execute([':id' => $sid]);
}

echo "ALL PASS pmin_reclaim\n";