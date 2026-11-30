<?php
declare(strict_types=1);

use App\Services\WorkerService;

require_once __DIR__ . '/../config/bootstrap.php';

function assert_lock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

$suffix = getmypid() . '-' . bin2hex(random_bytes(4));
$lockName = 'test-lock-' . $suffix;
$symlinkName = 'test-lock-symlink-' . $suffix;
$defaultLockDir = MONITORS_BASE_DIR . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'locks';

// This suite asserts the *default* lock directory, so ignore any
// MONITORS_LOCK_DIR inherited from the operator shell (restored below).
$originalOverride = getenv('MONITORS_LOCK_DIR');
if ($originalOverride !== false) {
    putenv('MONITORS_LOCK_DIR');
}

$acquired = [];
$artifacts = [];

try {
    // 1. Locks must live in the private storage directory, never in the
    //    shared system temp dir where any local user could pre-create a path.
    $lockDir = WorkerService::lockDirectory();
    assert_lock(str_starts_with($lockDir, DIRECTORY_SEPARATOR), 'lockDirectory() must be an absolute path');
    assert_lock(
        $lockDir === $defaultLockDir,
        'lockDirectory() must default to storage/locks, got: ' . $lockDir
    );
    assert_lock(
        str_starts_with($lockDir, MONITORS_BASE_DIR . DIRECTORY_SEPARATOR . 'storage'),
        'lockDirectory() must live under storage/, got: ' . $lockDir
    );

    $tempDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
    assert_lock(
        $lockDir !== $tempDir && !str_starts_with($lockDir, $tempDir . DIRECTORY_SEPARATOR),
        'lockDirectory() must not be inside sys_get_temp_dir(), got: ' . $lockDir
    );

    $lockPath = WorkerService::worker_lock_path($lockName);
    assert_lock(
        dirname($lockPath) === rtrim($lockDir, DIRECTORY_SEPARATOR),
        'lock path must be directly inside lockDirectory(), got: ' . $lockPath
    );
    assert_lock(
        dirname(WorkerService::worker_lock_path('../../etc/passwd')) === rtrim($lockDir, DIRECTORY_SEPARATOR),
        'lock names must be sanitized so they cannot traverse directories'
    );

    // Sanitized names are hashed so distinct originals cannot collide, while
    // already-safe worker names keep their exact filename.
    assert_lock(
        basename(WorkerService::worker_lock_path('alert-check')) === 'alert-check.lock',
        'safe lock names must keep their exact filename'
    );
    assert_lock(
        WorkerService::worker_lock_path('a/b') !== WorkerService::worker_lock_path('a:b'),
        'distinct names that sanitize identically must not share a lock file'
    );

    // 2 + 3. Directory mode 0750, lock file mode 0640.
    $firstLock = WorkerService::worker_acquire_lock($lockName);
    assert_lock($firstLock !== null && $firstLock !== false, 'first acquire must succeed');
    $acquired[] = $firstLock;

    clearstatcache(true, $lockDir);
    $dirMode = fileperms($lockDir) & 0777;
    assert_lock($dirMode === 0750, sprintf('lock directory mode must be 0750, got %04o', $dirMode));

    clearstatcache(true, $lockPath);
    assert_lock(is_file($lockPath), 'lock file must exist after acquire');
    $fileMode = fileperms($lockPath) & 0777;
    assert_lock($fileMode === 0640, sprintf('lock file mode must be 0640, got %04o', $fileMode));

    // 5. A second acquire on the same name must fail while the first is held,
    //    then succeed once the first lock is released.
    $secondLock = WorkerService::worker_acquire_lock($lockName);
    assert_lock(!$secondLock, 'second acquire must be falsy while the lock is held');

    WorkerService::worker_release_lock($firstLock);
    array_pop($acquired);

    $thirdLock = WorkerService::worker_acquire_lock($lockName);
    assert_lock($thirdLock !== null && $thirdLock !== false, 'acquire must succeed after release');
    WorkerService::worker_release_lock($thirdLock);

    // Releasing must not unlink the lock file: the next worker (or a blocked
    // one) relies on the same inode staying in place.
    clearstatcache(true, $lockPath);
    assert_lock(is_file($lockPath), 'lock file must still exist after release (never unlinked)');

    // 6. Real cross-process contention: a child process must observe the lock
    //    held by this process. flock() is per open file description, so a
    //    same-process re-acquire alone cannot prove this.
    if (!function_exists('proc_open')) {
        throw new RuntimeException('proc_open() is unavailable; the cross-process lock test cannot run');
    }

    $childScript = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monitors-lock-child-' . $suffix . '.php';
    $childSource = '<?php' . "\n"
        . 'declare(strict_types=1);' . "\n"
        . 'require ' . var_export(MONITORS_BASE_DIR . '/config/bootstrap.php', true) . ';' . "\n"
        . '$name = (string) ($argv[1] ?? "");' . "\n"
        . '$fp = \App\Services\WorkerService::worker_acquire_lock($name);' . "\n"
        . 'if ($fp === null || $fp === false) {' . "\n"
        . '    echo "blocked";' . "\n"
        . '    exit(0);' . "\n"
        . '}' . "\n"
        . 'echo "acquired";' . "\n"
        . '\App\Services\WorkerService::worker_release_lock($fp);' . "\n";
    assert_lock(
        file_put_contents($childScript, $childSource) !== false,
        'write the cross-process child script'
    );
    $artifacts[] = $childScript;

    $crossName = 'test-lock-xproc-' . $suffix;
    $crossParent = WorkerService::worker_acquire_lock($crossName);
    assert_lock($crossParent !== null && $crossParent !== false, 'parent must acquire the cross-process lock');
    $acquired[] = $crossParent;

    /** @return array{0:string,1:string,2:int} stdout, stderr, exit code */
    $runLockChild = static function (string $script, string $name): array {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open([PHP_BINARY, $script, $name], $descriptors, $pipes, MONITORS_BASE_DIR);
        if (!is_resource($process)) {
            throw new RuntimeException('proc_open() must start the lock child process');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [(string) $stdout, (string) $stderr, (int) $exit];
    };

    [$childStdout, $childStderr, $childExit] = $runLockChild($childScript, $crossName);
    assert_lock(
        trim($childStdout) === 'blocked',
        sprintf(
            'child process must be blocked while the parent holds the lock (stdout=%s stderr=%s exit=%d)',
            var_export($childStdout, true),
            var_export($childStderr, true),
            $childExit
        )
    );

    WorkerService::worker_release_lock($crossParent);
    array_pop($acquired);

    $crossParent = WorkerService::worker_acquire_lock($crossName);
    assert_lock($crossParent !== null && $crossParent !== false, 'parent must reacquire the lock after the blocked child');
    WorkerService::worker_release_lock($crossParent);

    // Same child binary must succeed once nothing holds the lock: proves the
    // "blocked" result above came from flock contention, not a broken child.
    [$childStdout, $childStderr, $childExit] = $runLockChild($childScript, $crossName);
    assert_lock(
        trim($childStdout) === 'acquired',
        sprintf(
            'child process must acquire the lock once the parent released it (stdout=%s stderr=%s exit=%d)',
            var_export($childStdout, true),
            var_export($childStderr, true),
            $childExit
        )
    );

    // 4. A pre-created symlink at the lock path must be rejected without the
    //    symlink target being opened, written, or chmodded.
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0750, true);
    }

    $symlinkTarget = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'monitors-lock-target-' . $suffix;
    assert_lock(file_put_contents($symlinkTarget, 'sentinel') !== false, 'symlink target setup');
    chmod($symlinkTarget, 0644);

    $symlinkLock = WorkerService::worker_lock_path($symlinkName);
    assert_lock(symlink($symlinkTarget, $symlinkLock), 'symlink setup at lock path');
    $artifacts[] = $symlinkLock;
    $artifacts[] = $symlinkTarget;

    $linkLock = WorkerService::worker_acquire_lock($symlinkName);
    assert_lock(!$linkLock, 'acquire must be falsy when the lock path is a symlink');

    clearstatcache(true, $symlinkLock);
    clearstatcache(true, $symlinkTarget);
    assert_lock(is_link($symlinkLock), 'symlinked lock path must be left untouched');
    assert_lock(
        file_get_contents($symlinkTarget) === 'sentinel',
        'symlink target must not be written through the lock path'
    );
    assert_lock(
        (fileperms($symlinkTarget) & 0777) === 0644,
        'symlink target mode must be left untouched'
    );

    // 7. Any other non-regular file (here: a directory) at the lock path must
    //    be refused rather than opened.
    $dirAtPathName = 'test-lock-dir-' . $suffix;
    $dirAtPath = WorkerService::worker_lock_path($dirAtPathName);
    try {
        assert_lock(@mkdir($dirAtPath, 0750), 'directory-at-lock-path setup');
        $dirLock = WorkerService::worker_acquire_lock($dirAtPathName);
        assert_lock(!$dirLock, 'acquire must be falsy when the lock path is not a regular file');
    } finally {
        @rmdir($dirAtPath);
    }

    // 8. An absolute MONITORS_LOCK_DIR override is honored end to end.
    $overrideDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'monitors-lock-override-' . $suffix;
    $overridePath = null;
    putenv('MONITORS_LOCK_DIR=' . $overrideDir);
    try {
        $overrideActualDir = WorkerService::lockDirectory();
        assert_lock(
            $overrideActualDir === $overrideDir,
            'lockDirectory() must honor an absolute MONITORS_LOCK_DIR, got: ' . $overrideActualDir
        );

        $overrideName = 'test-lock-override-' . $suffix;
        $overridePath = WorkerService::worker_lock_path($overrideName);
        assert_lock(
            dirname($overridePath) === $overrideDir,
            'override lock path must live in MONITORS_LOCK_DIR, got: ' . $overridePath
        );

        $overrideLock = WorkerService::worker_acquire_lock($overrideName);
        assert_lock($overrideLock !== null && $overrideLock !== false, 'acquire must work under MONITORS_LOCK_DIR');

        clearstatcache(true, $overrideDir);
        clearstatcache(true, $overridePath);
        assert_lock(is_file($overridePath), 'override lock file must exist after acquire');
        $overrideDirMode = fileperms($overrideDir) & 0777;
        assert_lock(
            $overrideDirMode === 0750,
            sprintf('a directory created by us under MONITORS_LOCK_DIR must be 0750, got %04o', $overrideDirMode)
        );

        WorkerService::worker_release_lock($overrideLock);
        clearstatcache(true, $overridePath);
        assert_lock(is_file($overridePath), 'override lock file must survive release');
    } finally {
        putenv('MONITORS_LOCK_DIR');
        if (is_string($overridePath)) {
            @unlink($overridePath);
        }
        @rmdir($overrideDir);
    }

    // A relative/blank/root override must never be returned as-is.
    foreach (['relative/locks', '/', ''] as $badOverride) {
        putenv('MONITORS_LOCK_DIR=' . $badOverride);
        try {
            $actualDir = WorkerService::lockDirectory();
            assert_lock(
                $actualDir === $defaultLockDir,
                'invalid MONITORS_LOCK_DIR "' . $badOverride . '" must fall back to the default, got: ' . $actualDir
            );
        } finally {
            putenv('MONITORS_LOCK_DIR');
        }
    }
} finally {
    foreach ($acquired as $fp) {
        WorkerService::worker_release_lock($fp);
    }
    foreach ($artifacts as $path) {
        @unlink($path);
    }
    putenv('MONITORS_LOCK_DIR');
    if ($originalOverride !== false) {
        putenv('MONITORS_LOCK_DIR=' . $originalOverride);
    }
}

echo "worker_lock_test passed\n";
