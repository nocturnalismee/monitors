<?php
declare(strict_types=1);

use App\Services\AlertService;

require_once __DIR__ . '/support/assert.php';
require_once __DIR__ . '/support/db.php';

/**
 * Prove nobody holds $lockName: an independent connection must win GET_LOCK
 * with a zero timeout. A leaked session lock would make this return 0.
 */
function expect_lock_free(PDO $conn, string $lockName, string $message): void
{
    $stmt = $conn->prepare('SELECT GET_LOCK(:name, 0) AS acquired');
    $stmt->execute([':name' => $lockName]);
    $row = $stmt->fetch();
    $acquired = is_array($row) ? (int) ($row['acquired'] ?? 0) : 0;
    expect($acquired === 1, $message);
    $release = $conn->prepare('SELECT RELEASE_LOCK(:name) AS released');
    $release->execute([':name' => $lockName]);
    $release->fetch();
}

$pdo = test_db();

$name = 'p1-3-' . bin2hex(random_bytes(4));
$sid = 0;
$alertType = 'test_type';
$lockName = '';
$otherType = 'test_type_other';
$otherLockName = '';

// Connection A is deliberately separate from the global db() connection used
// by AlertService::create(), so it models a second worker in a different
// request/process holding the advisory lock.
$connA = test_db_connection();
$connProbe = test_db_connection();
$lockHeld = false;

try {
    $pdo->prepare('INSERT INTO servers (name, active) VALUES (:n, 1)')->execute([':n' => $name]);
    $sid = (int) $pdo->lastInsertId();
    $lockName = AlertService::alertLockName($sid, $alertType);
    $otherLockName = AlertService::alertLockName($sid, $otherType);

    expect(strlen($lockName) <= 64, 'advisory lock name fits GET_LOCK limit');
    expect($lockName === 'alert:' . substr(hash('sha256', $sid . ':' . $alertType), 0, 40), 'lock name is alert: + 40 hex chars');

    // A holds the lock: create() must give up without writing an alert.
    $acquired = $connA->prepare('SELECT GET_LOCK(:name, 2) AS acquired');
    $acquired->execute([':name' => $lockName]);
    $row = $acquired->fetch();
    $lockHeld = (int) ($row['acquired'] ?? 0) === 1;
    expect($lockHeld, 'connection A acquired the advisory lock');

    expect(AlertService::create($sid, $alertType, 'warning', 'lock held', 'm') === null, 'create returns null while another connection holds the lock');
    $count = db_one('SELECT COUNT(*) AS c FROM alert_logs WHERE server_id = :id AND alert_type = :t', [':id' => $sid, ':t' => $alertType]);
    expect((int) ($count['c'] ?? -1) === 0, 'lock contention does not create an alert');

    // Release A: the next create wins and returns the inserted alert id.
    $released = $connA->prepare('SELECT RELEASE_LOCK(:name) AS released');
    $released->execute([':name' => $lockName]);
    $released->fetch();
    $lockHeld = false;

    expect_lock_free($connProbe, $lockName, 'lock is free after a lock-timeout return');

    $alertId = AlertService::create($sid, $alertType, 'warning', 'lock free', 'm');
    expect(is_int($alertId) && $alertId > 0, 'create returns an int alert id once the lock is free');

    $row = db_one('SELECT id, server_id, alert_type FROM alert_logs WHERE id = :id', [':id' => $alertId]);
    expect($row !== null, 'returned id points at a real alert_logs row');
    expect((int) ($row['server_id'] ?? 0) === $sid, 'alert row belongs to the test server');

    // The lock must be gone once create() returns: a leaked GET_LOCK makes
    // every later alert for this slot silently vanish until the session ends.
    expect_lock_free($connProbe, $lockName, 'lock is released after a successful create');

    // The first alert is now inside the cooldown window, so a second create
    // must be suppressed instead of duplicating the alert.
    expect(AlertService::create($sid, $alertType, 'warning', 'lock free 2', 'm') === null, 'immediate second create is suppressed by cooldown');
    $count = db_one('SELECT COUNT(*) AS c FROM alert_logs WHERE server_id = :id AND alert_type = :t', [':id' => $sid, ':t' => $alertType]);
    expect((int) ($count['c'] ?? -1) === 1, 'cooldown keeps exactly one alert row');

    // The cooldown return happens while create() holds the lock; it must still
    // be released on that path.
    expect_lock_free($connProbe, $lockName, 'lock is released after a cooldown return');

    // Nested transaction: create() must refuse, never touch the caller's
    // transaction, and leave it usable.
    $pdo->beginTransaction();
    try {
        expect(AlertService::create($sid, $otherType, 'warning', 'nested', 'm') === null, 'create refuses inside an active transaction');
        expect($pdo->inTransaction() === true, 'caller transaction is still active after the refused create');
        $inTx = db_one('SELECT 1 AS one');
        expect((int) ($inTx['one'] ?? 0) === 1, 'caller transaction remains usable');
        $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    expect($pdo->inTransaction() === false, 'caller rolled back cleanly');
    $count = db_one('SELECT COUNT(*) AS c FROM alert_logs WHERE server_id = :id AND alert_type = :t', [':id' => $sid, ':t' => $otherType]);
    expect((int) ($count['c'] ?? -1) === 0, 'refused nested create wrote no alert');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($lockHeld) {
        try {
            $connA->prepare('SELECT RELEASE_LOCK(:name)')->execute([':name' => $lockName])->fetch();
        } catch (Throwable) {
            // Connection teardown releases the lock anyway.
        }
    }
    if ($sid > 0) {
        db_exec('DELETE FROM alert_delivery_queue WHERE alert_id IN (SELECT id FROM alert_logs WHERE server_id = :id)', [':id' => $sid]);
        db_exec('DELETE FROM alert_logs WHERE server_id = :id', [':id' => $sid]);
        db_exec('DELETE FROM servers WHERE id = :id', [':id' => $sid]);
    }
}

echo "alert_cooldown_lock_test passed\n";