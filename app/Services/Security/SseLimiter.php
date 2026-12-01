<?php
declare(strict_types=1);

namespace App\Services\Security;

/**
 * Caps concurrent Server-Sent Events streams.
 *
 * Each open stream holds two flock() slots: one of `$maxPerUser` per-user slots
 * and one of `$maxGlobal` global slots. Lock files are tiny and reused between
 * connections, so they are never unlinked (same reasoning as worker locks: an
 * unlink while a peer still holds the descriptor silently breaks mutual
 * exclusion).
 */
final class SseLimiter
{
    public const FAILURE_FULL = 'full';
    public const FAILURE_UNAVAILABLE = 'unavailable';

    /**
     * A dashboard tab holds two streams (/api/stream + /api/events), and every
     * admin page holds one (/api/events). Four slots allow one dashboard tab
     * plus a reload overlap or a second admin tab before the cap kicks in.
     */
    public const DEFAULT_USER_SLOTS = 4;
    public const DEFAULT_GLOBAL_SLOTS = 20;

    private const MIN_SLOTS = 1;
    private const MAX_USER_SLOTS = 16;
    private const MAX_GLOBAL_SLOTS = 200;

    /** Why the most recent acquire() returned null, if it did. */
    private static ?string $lastFailure = null;

    public static function lastFailure(): ?string
    {
        return self::$lastFailure;
    }

    /**
     * Try to reserve a per-user and a global stream slot.
     *
     * @return callable|null Idempotent release closure, or null when a cap is hit
     *                       (or the lock directory is unusable).
     */
    public static function acquire(int $userId, int $maxPerUser = self::DEFAULT_USER_SLOTS, int $maxGlobal = self::DEFAULT_GLOBAL_SLOTS): ?callable
    {
        self::$lastFailure = null;

        if ($userId <= 0) {
            return null;
        }

        $maxPerUser = max(self::MIN_SLOTS, min(self::MAX_USER_SLOTS, $maxPerUser));
        $maxGlobal = max(self::MIN_SLOTS, min(self::MAX_GLOBAL_SLOTS, $maxGlobal));

        $dir = self::directory();
        if ($dir === null) {
            // Capacity is unknown, not exhausted: callers must not tell the
            // client to retry in 30s as if a slot would free up.
            error_log('SSE limiter directory unavailable');
            self::$lastFailure = self::FAILURE_UNAVAILABLE;
            return null;
        }

        $userHandle = null;
        for ($slot = 1; $slot <= $maxPerUser; $slot++) {
            $userHandle = self::tryLock($dir . '/user-' . $userId . '-' . $slot . '.lock');
            if ($userHandle !== null) {
                break;
            }
        }
        if ($userHandle === null) {
            self::$lastFailure = self::FAILURE_FULL;
            return null;
        }

        $globalHandle = null;
        for ($slot = 1; $slot <= $maxGlobal; $slot++) {
            $globalHandle = self::tryLock($dir . '/global-' . $slot . '.lock');
            if ($globalHandle !== null) {
                break;
            }
        }
        if ($globalHandle === null) {
            self::releaseHandle($userHandle);
            self::$lastFailure = self::FAILURE_FULL;
            return null;
        }

        $released = false;
        return static function () use ($userHandle, $globalHandle, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            self::releaseHandle($userHandle);
            self::releaseHandle($globalHandle);
        };
    }

    private static function directory(): ?string
    {
        $dir = MONITORS_BASE_DIR . '/storage/rate-limit/sse';
        if (is_link($dir)) {
            return null;
        }
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
                return null;
            }
            @chmod($dir, 0750);
        }
        if (is_link($dir) || !is_dir($dir) || !is_writable($dir)) {
            return null;
        }
        return $dir;
    }

    /**
     * @return resource|null
     */
    private static function tryLock(string $path)
    {
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return null;
        }
        @chmod($path, 0640);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /**
     * @param resource $handle
     */
    private static function releaseHandle($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
