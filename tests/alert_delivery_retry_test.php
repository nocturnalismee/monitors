<?php
declare(strict_types=1);

use App\Console\Workers\AlertDeliveryWorker;

require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

$pdo = test_db();

$name = 'p1-2-' . bin2hex(random_bytes(4));
$pdo->prepare('INSERT INTO alert_logs (alert_type, severity, title, message) VALUES (:t, :s, :ti, :m)')
    ->execute([':t' => 'test', ':s' => 'info', ':ti' => $name, ':m' => 'retry bound test']);
$alertId = (int) $pdo->lastInsertId();

$pdo->prepare('INSERT INTO alert_delivery_queue (alert_id, channel, attempts) VALUES (:aid, :ch, 0)')
    ->execute([':aid' => $alertId, ':ch' => 'email']);
$queueId = (int) $pdo->lastInsertId();

function queue_row(int $id): array
{
    $row = db_one('SELECT attempts, failed_at, available_at, delivered_at, last_error FROM alert_delivery_queue WHERE id = :id', [':id' => $id]);
    if ($row === null) {
        throw new RuntimeException('queue row missing: ' . $id);
    }
    return $row;
}

try {
    // Backoff schedule is pure and exact: 60, 300, 900, 3600 seconds.
    expect(AlertDeliveryWorker::nextDelaySeconds(1) === 60, 'nextDelaySeconds(1) = 60');
    expect(AlertDeliveryWorker::nextDelaySeconds(2) === 300, 'nextDelaySeconds(2) = 300');
    expect(AlertDeliveryWorker::nextDelaySeconds(3) === 900, 'nextDelaySeconds(3) = 900');
    expect(AlertDeliveryWorker::nextDelaySeconds(4) === 3600, 'nextDelaySeconds(4) = 3600');
    expect(AlertDeliveryWorker::nextDelaySeconds(0) === 60 && AlertDeliveryWorker::nextDelaySeconds(9) === 3600, 'nextDelaySeconds clamps out-of-range attempts');

    // Claim leases the row: a second worker holding the same stale candidate
    // list must lose, or both workers send the same alert.
    expect(AlertDeliveryWorker::claim($queueId) === true, 'first claim takes the lease');
    $row = queue_row($queueId);
    expect((int) $row['attempts'] === 1, 'first claim increments attempts to 1');
    expect(AlertDeliveryWorker::claim($queueId) === false, 'second immediate claim loses on the lease');
    $row = queue_row($queueId);
    expect((int) $row['attempts'] === 1, 'losing claim does not increment attempts');
    expect($row['available_at'] > date('Y-m-d H:i:s'), 'claim leases available_at into the future');

    // Re-arm to the past: the row becomes claimable again and the count moves
    // by exactly one, which is the ceiling for a single successful claim.
    db_exec('UPDATE alert_delivery_queue SET available_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = :id', [':id' => $queueId]);
    expect(AlertDeliveryWorker::claim($queueId) === true, 'claim succeeds after available_at is re-armed');
    $row = queue_row($queueId);
    expect((int) $row['attempts'] === 2, 're-armed claim increments attempts by exactly one');

    // Reset to the brief's starting state for the five-cycle failure run.
    db_exec('UPDATE alert_delivery_queue SET attempts = 0, failed_at = NULL, delivered_at = NULL, available_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = :id', [':id' => $queueId]);

    for ($i = 1; $i <= 5; $i++) {
        // Only claim() increments attempts, so `attempts=0` is claimable.
        expect(AlertDeliveryWorker::claim($queueId) === true, "claim succeeds on attempt {$i}");
        $row = queue_row($queueId);
        expect((int) $row['attempts'] === $i, "claim increments attempts to {$i}");
        expect($row['delivered_at'] === null, "claim leaves row undelivered on attempt {$i}");
        expect($row['failed_at'] === null, "claim leaves row un-failed on attempt {$i}");

        AlertDeliveryWorker::markFailed($queueId, 'smtp down');
        $row = queue_row($queueId);
        expect((int) $row['attempts'] === $i, "markFailed does not increment attempts on attempt {$i}");
        expect($row['last_error'] === 'smtp down', "markFailed records last_error on attempt {$i}");

        if ($i < 5) {
            expect($row['failed_at'] === null, "markFailed only schedules retry before attempt 5 ({$i})");
            // Re-arm the row so the next claim is possible within the test.
            db_exec('UPDATE alert_delivery_queue SET available_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = :id', [':id' => $queueId]);
        } else {
            expect($row['failed_at'] !== null, 'markFailed sets failed_at after the fifth failure');
        }
    }

    // Terminal row: neither claim nor markDelivered may touch it.
    expect(AlertDeliveryWorker::claim($queueId) === false, 'claim refuses a row after 5 attempts');
    AlertDeliveryWorker::markDelivered($queueId);
    $row = queue_row($queueId);
    expect($row['delivered_at'] === null, 'markDelivered ignores a row that already failed');
    expect($row['failed_at'] !== null, 'failed_at stays set after markDelivered on a failed row');
    expect((int) $row['attempts'] === 5, 'attempts stay at 5 after terminal operations');

    echo "alert_delivery_retry_test passed\n";
} finally {
    $pdo->prepare('DELETE FROM alert_delivery_queue WHERE alert_id = :aid')->execute([':aid' => $alertId]);
    $pdo->prepare('DELETE FROM alert_logs WHERE id = :id')->execute([':id' => $alertId]);
}
