<?php
declare(strict_types=1);

/**
 * P1-6: the latest-metric join must let the optimizer resolve the current
 * metric with a constant primary-key lookup instead of a `ref` lookup, so
 * partition selection for `metrics` happens at execution time (with the
 * server's recorded_at known) rather than probing every partition.
 *
 * NOTE ON EXPLAIN'S `partitions` COLUMN: it is deliberately NOT asserted.
 * Partition pruning cannot use a value that lives in another table at
 * optimization time, so EXPLAIN still lists pmin (and pmax) for both the old
 * and the new join. The measurable gain is the plan shape:
 *   old: m -> type=ref,  key=PRIMARY, key_len=8  (id only, all partitions)
 *   new: m -> type=const,key=PRIMARY, key_len=13 (id + recorded_at,
 *        a const PK lookup with runtime partition selection)
 */

require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

$pdo = test_db();

/**
 * @param array<int, array<string, mixed>> $plan
 * @return array<string, mixed>|null
 */
function explain_metric_row(array $plan): ?array
{
    foreach ($plan as $row) {
        if (strtolower((string) ($row['table'] ?? '')) === 'm') {
            return $row;
        }
    }
    return null;
}

$name = 'p1-6-' . bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO servers (name, active) VALUES (:n, 1)')->execute([':n' => $name]);
$sid = (int) $pdo->lastInsertId();

try {
    // One metric in pmin (recorded_at < '2026-08-01'), one in pmax (NOW()).
    $pdo->prepare(
        "INSERT INTO metrics (server_id, recorded_at) VALUES (:old, '2026-07-01 00:00:00'), (:new, NOW())"
    )->execute([':old' => $sid, ':new' => $sid]);

    // Point the server at the newest metric (the pointer columns from Task 1).
    $pdo->prepare(
        'UPDATE servers s
            SET latest_metric_id = (SELECT MAX(id) FROM metrics WHERE server_id = :id1),
                latest_metric_recorded_at = (SELECT MAX(recorded_at) FROM metrics WHERE server_id = :id2)
          WHERE s.id = :id3'
    )->execute([':id1' => $sid, ':id2' => $sid, ':id3' => $sid]);

    $pointer = db_one(
        'SELECT latest_metric_id, latest_metric_recorded_at FROM servers WHERE id = :id',
        [':id' => $sid]
    );
    expect($pointer !== null && $pointer['latest_metric_id'] !== null, 'server has a latest metric pointer');
    expect($pointer['latest_metric_recorded_at'] !== null, 'server has latest_metric_recorded_at');

    // The WHERE literal (validated int) keeps `s` a const access, which is what
    // makes the metric side resolvable to a constant PK lookup.
    expect(is_int($sid) && $sid > 0, 'server id is a validated integer literal');

    $select = 'EXPLAIN SELECT s.id, s.name, m.cpu_load FROM servers s %s WHERE s.id = %d';
    $oldJoin = ' LEFT JOIN metrics m ON m.id = s.latest_metric_id';
    $newJoin = ' LEFT JOIN metrics m ON m.id = s.latest_metric_id AND m.recorded_at = s.latest_metric_recorded_at';

    $oldPlan = $pdo->query(sprintf($select, $oldJoin, $sid))->fetchAll();
    $oldRow = explain_metric_row($oldPlan);
    expect($oldRow !== null, 'old join plan contains the m row');
    expect(strtolower((string) $oldRow['type']) === 'ref', 'old join: m access is ref');
    expect((int) $oldRow['key_len'] === 8, 'old join: m key_len is 8 (id only)');

    $newPlan = $pdo->query(sprintf($select, $newJoin, $sid))->fetchAll();
    $newRow = explain_metric_row($newPlan);
    expect($newRow !== null, 'new join plan contains the m row');
    expect(strtolower((string) $newRow['type']) === 'const', 'new join: m access is const');
    expect(strtolower((string) $newRow['key']) === 'primary', 'new join: m key is PRIMARY');
    expect((int) $newRow['key_len'] === 13, 'new join: m key_len is 13 (id + recorded_at)');

    // The join returned by the repository must be the const-friendlier form.
    $join = latest_metric_join_sql();
    expect(
        str_contains($join, 'm.recorded_at = s.latest_metric_recorded_at'),
        'latest_metric_join_sql includes recorded_at when both pointer columns exist'
    );

    $repoPlan = $pdo->query(sprintf($select, latest_metric_join_sql(), $sid))->fetchAll();
    $repoRow = explain_metric_row($repoPlan);
    expect($repoRow !== null, 'repository join plan contains the m row');
    expect(strtolower((string) $repoRow['type']) === 'const', 'repository join: m access is const');
    expect((int) $repoRow['key_len'] === 13, 'repository join: m key_len is 13');
} finally {
    $pdo->prepare('DELETE FROM metrics WHERE server_id = :id')->execute([':id' => $sid]);
    $pdo->prepare('DELETE FROM servers WHERE id = :id')->execute([':id' => $sid]);
}