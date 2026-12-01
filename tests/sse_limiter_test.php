<?php
declare(strict_types=1);

use App\Services\AuthService;
use App\Services\Security\SseLimiter;

require_once __DIR__ . '/../config/bootstrap.php';

/**
 * P1-12: concurrent SSE streams are capped per user and globally through
 * flock() slots, and long-lived streams revalidate the session each cycle.
 *
 * Framework-free throw-based asserts. Setting/session reads hit the DB, so run
 * this from the test container (see the task brief).
 */

function assert_sse(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

if (!class_exists(SseLimiter::class)) {
    throw new RuntimeException('Assertion failed: App\\Services\\Security\\SseLimiter does not exist');
}
if (!method_exists(AuthService::class, 'sessionIsValid')) {
    throw new RuntimeException('Assertion failed: AuthService::sessionIsValid() does not exist');
}

$lockDir = MONITORS_BASE_DIR . '/storage/rate-limit/sse';
$userA = 990001;
$userB = 990002;

/** @var list<callable> $releases */
$releases = [];
$sessionBackup = $_SESSION ?? [];
$uaBackup = $_SERVER['HTTP_USER_AGENT'] ?? null;

try {
    // 1. Two slots for the same user (maxPerUser=2, maxGlobal=20).
    $a1 = SseLimiter::acquire($userA, 2, 20);
    assert_sse(is_callable($a1), 'first acquire for user A must return a release closure');
    $releases[] = $a1;

    $a2 = SseLimiter::acquire($userA, 2, 20);
    assert_sse(is_callable($a2), 'second acquire for user A must return a release closure');
    $releases[] = $a2;

    // 2. Per-user cap reached.
    $a3 = SseLimiter::acquire($userA, 2, 20);
    assert_sse($a3 === null, 'third concurrent acquire for user A must be rejected');
    assert_sse(
        SseLimiter::lastFailure() === SseLimiter::FAILURE_FULL,
        'exhausted per-user slots must report FAILURE_FULL (not unavailable)'
    );

    // 3. Releasing both frees the user slots again.
    $a1();
    $a2();
    $a1(); // release closures must be idempotent
    $a2();

    $a4 = SseLimiter::acquire($userA, 2, 20);
    assert_sse(is_callable($a4), 'acquire after release must succeed again');
    assert_sse(SseLimiter::lastFailure() === null, 'successful acquire clears the failure reason');
    $releases[] = $a4;
    $a4();

    // 4. Global cap: maxGlobal=1 with maxPerUser=1.
    $ga = SseLimiter::acquire($userA, 1, 1);
    assert_sse(is_callable($ga), 'user A must hold the single global slot');
    $releases[] = $ga;

    $gb = SseLimiter::acquire($userB, 1, 1);
    assert_sse($gb === null, 'user B must be rejected while the global cap is reached');
    assert_sse(
        SseLimiter::lastFailure() === SseLimiter::FAILURE_FULL,
        'exhausted global slots must report FAILURE_FULL (not unavailable)'
    );

    $ga();
    $gb = SseLimiter::acquire($userB, 1, 1);
    assert_sse(is_callable($gb), 'user B must acquire the global slot after user A released it');
    $releases[] = $gb;
    $gb();

    // 4b. Default per-user cap: a dashboard tab needs two streams, so the
    // default must leave room for a reload overlap or a second admin tab.
    $defaultReleases = [];
    for ($i = 1; $i <= SseLimiter::DEFAULT_USER_SLOTS; $i++) {
        $slot = SseLimiter::acquire($userA);
        assert_sse(is_callable($slot), 'default per-user cap must allow slot ' . $i);
        assert_sse(SseLimiter::lastFailure() === null, 'successful default acquire clears the failure reason');
        $defaultReleases[] = $slot;
    }

    $overflow = SseLimiter::acquire($userA);
    assert_sse($overflow === null, 'default per-user cap must reject the slot after DEFAULT_USER_SLOTS');
    assert_sse(
        SseLimiter::lastFailure() === SseLimiter::FAILURE_FULL,
        'default cap exhaustion must report FAILURE_FULL'
    );

    foreach ($defaultReleases as $slot) {
        $slot();
    }

    $reacquired = SseLimiter::acquire($userA);
    assert_sse(is_callable($reacquired), 'default slots must be reusable after release');
    $reacquired();

    // Session revalidation helpers.
    $idleMinutes = max(5, (int) setting_get('session_idle_timeout_minutes'));
    $absoluteMinutes = max(15, (int) setting_get('session_absolute_timeout_minutes'));
    $now = time();
    $agent = 'SseLimiterTest/1.0';

    // 5. Fresh session with matching User-Agent.
    $_SESSION = [
        'user_id' => $userA,
        'login_at' => $now,
        'last_activity_at' => $now,
        'user_agent' => $agent,
    ];
    $_SERVER['HTTP_USER_AGENT'] = $agent;
    assert_sse(AuthService::sessionIsValid(), 'fresh session with matching UA must be valid');

    // 6. Idle timeout exceeded.
    $_SESSION['login_at'] = $now - 60;
    $_SESSION['last_activity_at'] = $now - ($idleMinutes * 60) - 60;
    assert_sse(!AuthService::sessionIsValid(), 'session idle past the idle timeout must be invalid');

    // 7. Absolute timeout exceeded (activity is fresh).
    $_SESSION['login_at'] = $now - ($absoluteMinutes * 60) - 60;
    $_SESSION['last_activity_at'] = $now;
    assert_sse(!AuthService::sessionIsValid(), 'session older than the absolute timeout must be invalid');

    // 8. User-Agent change.
    $_SESSION['login_at'] = $now;
    $_SESSION['last_activity_at'] = $now;
    $_SESSION['user_agent'] = $agent;
    $_SERVER['HTTP_USER_AGENT'] = 'SseLimiterTest/2.0';
    assert_sse(!AuthService::sessionIsValid(), 'changed User-Agent must invalidate the session');

    // 9. Missing / zero login_at.
    $_SESSION = ['user_id' => $userA];
    $_SERVER['HTTP_USER_AGENT'] = $agent;
    assert_sse(!AuthService::sessionIsValid(), 'missing login_at must be invalid');

    $_SESSION['login_at'] = 0;
    assert_sse(!AuthService::sessionIsValid(), 'login_at = 0 must be invalid');
} finally {
    foreach ($releases as $release) {
        $release();
    }
    $_SESSION = $sessionBackup;
    if ($uaBackup === null) {
        unset($_SERVER['HTTP_USER_AGENT']);
    } else {
        $_SERVER['HTTP_USER_AGENT'] = $uaBackup;
    }
    if (is_dir($lockDir)) {
        foreach (glob($lockDir . '/user-9900*-*.lock') ?: [] as $lockFile) {
            @unlink($lockFile);
        }
    }
}

echo "sse_limiter_test passed\n";
