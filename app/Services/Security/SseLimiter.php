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
    private const MIN_SLOTS = 1;
    private const MAX_USER_SLOTS = 16;
    private const MAX_GLOBAL_SLOTS = 200;

    /**
     * Try to reserve a per-user and a global stream slot.
     *
     * @return callable|null Idempotent release closure, or null when a cap is hit
     *                       (or the lock directory is unusable).
     */
    public static function acquire(int $userId, int $maxPerUser = 2, int $maxGlobal = 20): ?callable
    {
        if ($userId <= 0) {
            return null;
        }

        $maxPerUser = max(self::MIN_SLOTS, min(self::MAX_USER_SLOTS, $maxPerUser));
        $maxGlobal = max(self::MIN_SLOTS, min(self::MAX_GLOBAL_SLOTS, $maxGlobal));

        $dir = self::directory();
        if ($dir === null) {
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
