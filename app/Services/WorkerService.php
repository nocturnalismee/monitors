<?php
declare(strict_types=1);

namespace App\Services;

final class WorkerService
{
    private static array $lockRegistry = [];

    public static function worker_health_read(string $workerName): array
    {
        $safe = substr(preg_replace('/[^a-zA-Z0-9_-]/', '_', $workerName) ?? 'unknown', 0, 50);
        $row = db_one('SELECT * FROM worker_health WHERE worker_name = :name LIMIT 1', [':name' => $safe]);
        if ($row === null) {
            return [];
        }
        return $row;
    }

    public static function worker_health_write(string $workerName, array $data): void
    {
        $safe = substr(preg_replace('/[^a-zA-Z0-9_-]/', '_', $workerName) ?? 'unknown', 0, 50);
        db_exec(
            'INSERT INTO worker_health (worker_name, last_state, last_started_at, last_success_at, last_failure_at, last_error)
             VALUES (:name, :state, :started, :success, :failure, :err)
             ON DUPLICATE KEY UPDATE
                 last_state = VALUES(last_state),
                 last_started_at = COALESCE(VALUES(last_started_at), last_started_at),
                 last_success_at = COALESCE(VALUES(last_success_at), last_success_at),
                 last_failure_at = COALESCE(VALUES(last_failure_at), last_failure_at),
                 last_error = COALESCE(VALUES(last_error), last_error)',
            [
                ':name' => $safe,
                ':state' => $data['last_state'] ?? 'running',
                ':started' => $data['last_started_at'] ?? null,
                ':success' => $data['last_success_at'] ?? null,
                ':failure' => $data['last_failure_at'] ?? null,
                ':err' => $data['last_error'] ?? null,
            ]
        );
    }

    public static function worker_mark_run_start(string $workerName): void
    {
        $now = date('Y-m-d H:i:s');
        self::worker_health_write($workerName, [
            'last_state' => 'running',
            'last_started_at' => $now,
        ]);
    }

    public static function worker_mark_run_success(string $workerName): void
    {
        $now = date('Y-m-d H:i:s');
        self::worker_health_write($workerName, [
            'last_state' => 'ok',
            'last_success_at' => $now,
            'last_error' => '',
        ]);
    }

    public static function worker_mark_run_failure(string $workerName, string $errorMessage): void
    {
        $now = date('Y-m-d H:i:s');
        self::worker_health_write($workerName, [
            'last_state' => 'error',
            'last_failure_at' => $now,
            'last_error' => mb_substr(trim($errorMessage), 0, 500),
        ]);
    }

    public static function worker_health_status(string $workerName, int $staleSeconds): array
    {
        $staleSeconds = max(30, $staleSeconds);
        $data = self::worker_health_read($workerName);

        $lastSuccessAt = (string) ($data['last_success_at'] ?? '');
        $lastState = (string) ($data['last_state'] ?? 'never');

        $ageSeconds = null;
        if ($lastSuccessAt !== '') {
            $ts = strtotime($lastSuccessAt);
            if ($ts !== false) {
                $ageSeconds = max(0, time() - $ts);
            }
        }

        $health = 'unknown';
        if ($lastState === 'error') {
            $health = 'error';
        } elseif ($ageSeconds !== null && $ageSeconds <= $staleSeconds) {
            $health = 'ok';
        } elseif ($ageSeconds !== null) {
            $health = 'stale';
        }

        return [
            'worker' => $workerName,
            'health' => $health,
            'stale_threshold_seconds' => $staleSeconds,
            'age_seconds' => $ageSeconds,
            'last_state' => $lastState,
            'last_started_at' => $data['last_started_at'] ?? null,
            'last_success_at' => $data['last_success_at'] ?? null,
            'last_failure_at' => $data['last_failure_at'] ?? null,
            'last_error' => $data['last_error'] ?? '',
        ];
    }

    /**
     * Private directory for worker lock files.
     *
     * Defaults to storage/locks so the lock files never live in the shared
     * system temp dir, where any local user could pre-create or replace a
     * path and starve (or hijack) the cron workers. Override with the
     * MONITORS_LOCK_DIR environment variable.
     */
    public static function lockDirectory(): string
    {
        $default = MONITORS_BASE_DIR . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'locks';

        $override = env('MONITORS_LOCK_DIR');
        if ($override === null) {
            return $default;
        }

        $override = trim($override);
        if ($override === '' || $override === '/' || $override === '\\') {
            error_log('Warning: MONITORS_LOCK_DIR is blank or the filesystem root; falling back to ' . $default);
            return $default;
        }

        // A relative override would resolve against the cron process cwd,
        // which is unpredictable (and usually not the app dir). Never return
        // one: fall back to the known-good absolute default instead.
        if (!self::isAbsolutePath($override)) {
            error_log('Warning: MONITORS_LOCK_DIR must be an absolute path, got "' . $override . '"; falling back to ' . $default);
            return $default;
        }

        $normalized = rtrim($override, '/\\');
        if ($normalized === '' || preg_match('/^[A-Za-z]:$/', $normalized) === 1) {
            // "/" and a bare drive ("C:" / "C:\") are the filesystem root.
            error_log('Warning: MONITORS_LOCK_DIR must not be the filesystem root; falling back to ' . $default);
            return $default;
        }

        return $normalized;
    }

    private static function isAbsolutePath(string $path): bool
    {
        // POSIX absolute, or a Windows drive path ("C:\..." / "C:/...").
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    public static function worker_lock_path(string $lockName): string
    {
        // Strip path separators (and anything else outside the safe set) so a
        // lock name can never traverse out of lockDirectory().
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '-', $lockName);
        if ($safeName === null || $safeName === '') {
            $safeName = 'worker';
        }

        // Sanitization is lossy: "a/b" and "a:b" both become "a-b". Append a
        // short hash of the original name so distinct names cannot collapse
        // onto the same lock file. Already-safe names (all current workers)
        // keep their exact filename.
        if ($safeName !== $lockName) {
            $safeName .= '-' . substr(sha1($lockName), 0, 8);
        }

        return self::lockDirectory() . DIRECTORY_SEPARATOR . $safeName . '.lock';
    }

    public static function &worker_lock_registry(): array
    {
        return self::$lockRegistry;
    }

    public static function worker_remember_lock_path(mixed $lockFp, string $path): void
    {
        self::$lockRegistry[(int) $lockFp] = $path;
    }

    public static function worker_lock_path_for_fp(mixed $lockFp): ?string
    {
        return self::$lockRegistry[(int) $lockFp] ?? null;
    }

    public static function worker_forget_lock_path(mixed $lockFp): void
    {
        unset(self::$lockRegistry[(int) $lockFp]);
    }

    /**
     * Acquire an exclusive, non-blocking lock for a worker.
     *
     * Returns the lock file pointer on success and null when the lock is held
     * by another process or the lock path cannot be used safely.
     *
     * @param int $staleSeconds Ignored; kept for call-site compatibility.
     * @return resource|null
     */
    public static function worker_acquire_lock(string $lockName, int $staleSeconds = 300): mixed
    {
        $lockDir = self::lockDirectory();

        // Never chmod through a symlinked directory: an operator-provided path
        // that is a link could otherwise redirect the chmod at an arbitrary
        // target. Refuse it outright.
        if (is_link($lockDir)) {
            fwrite(STDERR, "worker lock dir is a symlink, refusing to use it: {$lockDir}\n");
            return null;
        }

        if (!is_dir($lockDir)) {
            $created = @mkdir($lockDir, 0750, true);
            if (!$created && !is_dir($lockDir)) {
                fwrite(STDERR, "worker lock dir not creatable: {$lockDir}\n");
                return null;
            }
            // Only tighten a directory we just created. An operator-provided
            // directory keeps whatever mode its owner chose.
            if ($created) {
                @chmod($lockDir, 0750);
            }
        }

        $lockFile = self::worker_lock_path($lockName);

        // Refuse to follow a pre-created symlink or any non-regular file: a
        // local attacker could otherwise make us chmod/touch an arbitrary
        // target. Check before opening so the target is never touched.
        if (is_link($lockFile)) {
            return null;
        }
        $stat = @lstat($lockFile);
        $fileExisted = $stat !== false;
        if ($fileExisted && (($stat['mode'] & 0170000) !== 0100000)) {
            return null;
        }

        // Never remove a stale-looking lock file here. On Unix, unlinking a
        // file does not release an existing flock; it only allows a second
        // process to create a new inode and acquire a separate lock while the
        // original worker is still running. flock() releases automatically
        // when the owning process exits, so the file itself needs no cleanup.
        $lockFp = @fopen($lockFile, 'c');
        if ($lockFp === false) {
            // Distinguish a foreign-owned lock file from genuine contention:
            // the former silently starves cron, so make it visible.
            if (is_file($lockFile) && !is_writable($lockFile)) {
                fwrite(STDERR, "worker lock not writable (owned by another user?): {$lockFile}\n");
            }
            return null;
        }

        // TOCTOU hardening: the path may have been swapped for a different
        // file between lstat() and fopen(). Compare the inode of the handle we
        // actually opened with the one we vetted.
        if ($fileExisted) {
            $openedStat = @fstat($lockFp);
            if (
                $openedStat === false
                || $openedStat['ino'] !== $stat['ino']
                || $openedStat['dev'] !== $stat['dev']
            ) {
                fclose($lockFp);
                return null;
            }
        }

        if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
            fclose($lockFp);
            return null;
        }
        // Lock files carry no data (0 bytes). Keep them readable by the app
        // group only; the private 0750 directory already keeps other local
        // users out.
        @chmod($lockFile, 0640);
        @touch($lockFile);
        self::worker_remember_lock_path($lockFp, $lockFile);
        return $lockFp;
    }

    public static function worker_heartbeat_lock(mixed $lockFp): void
    {
        if ($lockFp === null || $lockFp === false) {
            return;
        }
        $path = self::worker_lock_path_for_fp($lockFp);
        if ($path !== null) {
            @touch($path);
        }
    }

    public static function worker_release_lock(mixed $lockFp): void
    {
        if ($lockFp !== null && $lockFp !== false && is_resource($lockFp)) {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
        self::worker_forget_lock_path($lockFp);
    }
}
