<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';

use App\Controllers\Api\PushDiskController;
use App\Http\Request;
use App\Services\PushAuthService;

function assert_disk_order(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

function memory_stream(string $contents)
{
    $fp = fopen('php://memory', 'wb+');
    if ($fp === false) {
        throw new RuntimeException('Failed to open php://memory');
    }
    fwrite($fp, $contents);
    rewind($fp);
    return $fp;
}

// --- 1. readBody() returns the exact body for a small php://memory stream. ---
$small = '{"disk_health":[{"disk_key":"sda"}]}';
$fp = memory_stream($small);
try {
    $body = PushAuthService::readBody($fp, 1024);
} finally {
    fclose($fp);
}
assert_disk_order($body === $small, 'readBody must return the exact stream contents');

// readBody() must never return more than maxBytes: a body exactly at the cap
// is accepted in full, one byte over it is rejected instead of truncated.
$exact = str_repeat('a', 64);
$fp = memory_stream($exact);
try {
    $readExact = PushAuthService::readBody($fp, 64);
} finally {
    fclose($fp);
}
assert_disk_order($readExact === $exact, 'readBody must return a body of exactly maxBytes');
assert_disk_order(strlen($readExact) === 64, 'readBody must never return more than maxBytes');

// The maxBytes argument is clamped: a non-positive cap still reads at most
// one byte and rejects anything larger.
$fp = memory_stream('ab');
try {
    $clampedFailed = false;
    try {
        PushAuthService::readBody($fp, 0);
    } catch (RuntimeException $e) {
        $clampedFailed = true;
        assert_disk_order($e->getCode() === 413, 'clamped cap overflow must be 413');
    }
    assert_disk_order($clampedFailed, 'readBody must clamp a non-positive maxBytes to 1');
} finally {
    fclose($fp);
}

// --- 2. A stream larger than maxBytes throws 413 "Payload too large". ---
// php://memory carries no Content-Length, which mirrors a chunked request.
foreach ([2048, 65] as $size) {
    $fp = memory_stream(str_repeat('x', $size));
    try {
        $thrown = null;
        try {
            PushAuthService::readBody($fp, 64);
        } catch (RuntimeException $e) {
            $thrown = $e;
        }
        assert_disk_order($thrown instanceof RuntimeException, 'oversized stream must throw RuntimeException (size ' . $size . ')');
        assert_disk_order($thrown->getCode() === 413, 'oversized stream must use code 413 (size ' . $size . ')');
        assert_disk_order($thrown->getMessage() === 'Payload too large', 'oversized stream message must be "Payload too large"');
    } finally {
        fclose($fp);
    }
}

// --- 3. End-to-end ordering: tokenless push-disk must fail auth (403) ---
// even when the database is unreachable. Before the fix the controller probed
// disk_health_* tables first and answered 503, leaking table/DB state.
if (!function_exists('proc_open')) {
    throw new RuntimeException('proc_open is required for the auth-ordering test');
}

$baseDir = dirname(__DIR__);
$script = sys_get_temp_dir() . '/push_disk_auth_order_' . bin2hex(random_bytes(6)) . '.php';
$childCode = <<<'PHP'
<?php
declare(strict_types=1);

require_once getenv('MONITORS_TEST_BASE_DIR') . '/config/bootstrap.php';

$request = new App\Http\Request(
    'POST',
    '/api/push-disk',
    [],
    [],
    ['content-type' => 'application/json']
);

(new App\Controllers\Api\PushDiskController())->index($request);
PHP;

$parentEnv = getenv();
$childEnv = array_merge($parentEnv, [
    'MONITORS_TEST_BASE_DIR' => $baseDir,
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '1',
    'APP_ENV' => 'development',
]);

try {
    $written = file_put_contents($script, $childCode);
    assert_disk_order($written !== false, 'failed to write temporary child script');

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([PHP_BINARY, $script], $descriptors, $pipes, $baseDir, $childEnv);
    assert_disk_order(is_resource($process), 'failed to start child PHP process');

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    $detail = "\n--- stdout ---\n" . $stdout . "\n--- stderr ---\n" . $stderr . "\n--- exit " . $exitCode . ' ---';
    assert_disk_order(str_contains($stdout, 'Invalid token'), 'tokenless push-disk must fail auth with Invalid token' . $detail);
    assert_disk_order(
        !str_contains($stdout, 'Disk health tables are not ready'),
        'tokenless push-disk must not reveal table readiness (503)' . $detail
    );
    assert_disk_order(
        !str_contains($stdout, 'Database unavailable'),
        'tokenless push-disk must not reveal database availability (503)' . $detail
    );
} finally {
    if (is_file($script)) {
        @unlink($script);
    }
}

echo "push_disk_auth_order_test passed\n";
