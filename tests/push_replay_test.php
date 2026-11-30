<?php
declare(strict_types=1);

use App\Services\PushAuthService;
use App\Services\RetentionService;

require_once __DIR__ . '/../config/bootstrap.php';

function assert_push_replay(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

// push_replay has no foreign key on server_id, so high ids are safe and
// cannot collide with real servers.
$serverId = 999999;
$otherServerId = 999998;
$pdo = db();

$sigA = hash('sha256', 'push-replay-a-' . bin2hex(random_bytes(8)));
$sigB = hash('sha256', 'push-replay-b-' . bin2hex(random_bytes(8)));
$sigExpired = hash('sha256', 'push-replay-expired-' . bin2hex(random_bytes(8)));
$sigFresh = hash('sha256', 'push-replay-fresh-' . bin2hex(random_bytes(8)));

try {
    // 1. First use of a signature is registered.
    assert_push_replay(
        PushAuthService::registerReplay($serverId, $sigA) === true,
        'first use of a signature is accepted'
    );

    // 2. Replaying the same signature is rejected.
    assert_push_replay(
        PushAuthService::registerReplay($serverId, $sigA) === false,
        'replaying the same signature is rejected'
    );

    // 3. A different signature is accepted.
    assert_push_replay(
        PushAuthService::registerReplay($serverId, $sigB) === true,
        'a different signature is accepted'
    );

    // 4. The same signature is independent per server: the primary key is
    //    (server_id, signature_hash), so another server may use it.
    assert_push_replay(
        PushAuthService::registerReplay($otherServerId, $sigA) === true,
        'the same signature is accepted for a different server_id'
    );

    // 5. Cleanup removes expired rows and keeps unexpired ones.
    $pdo->prepare(
        'INSERT INTO push_replay (server_id, signature_hash, expires_at)
         VALUES (:s, :h, NOW() - INTERVAL 2 HOUR)'
    )->execute([':s' => $serverId, ':h' => $sigExpired]);
    $pdo->prepare(
        'INSERT INTO push_replay (server_id, signature_hash, expires_at)
         VALUES (:s, :h, NOW() + INTERVAL 2 MINUTE)'
    )->execute([':s' => $serverId, ':h' => $sigFresh]);

    $deleted = RetentionService::purge_push_replay(1);

    assert_push_replay($deleted >= 1, 'cleanup deletes at least the expired replay row');
    assert_push_replay(
        db_one(
            'SELECT 1 AS ok FROM push_replay WHERE server_id = :s AND signature_hash = :h',
            [':s' => $serverId, ':h' => $sigExpired]
        ) === null,
        'expired replay row is purged'
    );
    assert_push_replay(
        db_one(
            'SELECT 1 AS ok FROM push_replay WHERE server_id = :s AND signature_hash = :h',
            [':s' => $serverId, ':h' => $sigFresh]
        ) !== null,
        'unexpired replay row survives cleanup'
    );
} finally {
    // A cleanup failure (e.g. missing table during a red run) must not mask
    // the original assertion failure.
    try {
        $pdo->prepare('DELETE FROM push_replay WHERE server_id IN (:s1, :s2)')
            ->execute([':s1' => $serverId, ':s2' => $otherServerId]);
    } catch (Throwable) {
        // Ignore: the assertions above are the source of truth.
    }
}

echo "push_replay_test passed\n";
