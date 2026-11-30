<?php
declare(strict_types=1);

namespace App\Console\Workers;

final class AlertDeliveryWorker
{
    private const MAX_ATTEMPTS = 5;
    private const CHANNELS = ['email', 'telegram'];
    private const BACKOFF_SECONDS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

    /**
     * Atomic claim: the single worker whose UPDATE wins owns this row. The
     * 10-minute lease prevents a concurrent worker on another host from
     * double-sending while the provider call is in flight. Crash-after-send
     * may still duplicate once the lease expires — providers are at-least-once.
     *
     * `available_at <= NOW()` is what makes the loser a no-op: after the first
     * claim the row is leased into the future, so a second worker that selected
     * the same candidate before the lease landed fails the predicate. Without
     * it the two autocommit statements serialize but both still match, and both
     * workers send.
     */
    public static function claim(int $queueId): bool
    {
        if ($queueId <= 0) {
            return false;
        }

        $claimed = db_exec_count(
            'UPDATE alert_delivery_queue
              SET attempts = attempts + 1,
                  available_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE),
                  last_error = :claimed
              WHERE id = :id
                AND delivered_at IS NULL
                AND failed_at IS NULL
                AND available_at <= NOW()
                AND attempts < :max_attempts',
            [':claimed' => 'claimed by delivery worker', ':id' => $queueId, ':max_attempts' => self::MAX_ATTEMPTS]
        );

        return $claimed > 0;
    }

    public static function markDelivered(int $queueId): void
    {
        if ($queueId <= 0) {
            return;
        }

        db_exec(
            'UPDATE alert_delivery_queue
              SET delivered_at = NOW(), last_error = NULL
              WHERE id = :id
                AND failed_at IS NULL',
            [':id' => $queueId]
        );
    }

    public static function markFailed(int $queueId, string $error): void
    {
        if ($queueId <= 0) {
            return;
        }

        $row = db_one('SELECT attempts FROM alert_delivery_queue WHERE id = :id', [':id' => $queueId]);
        if ($row === null) {
            return;
        }

        $attempts = (int) $row['attempts'];
        $error = mb_substr($error, 0, 500);

        if ($attempts >= self::MAX_ATTEMPTS) {
            db_exec(
                'UPDATE alert_delivery_queue
                  SET failed_at = NOW(), last_error = :error
                  WHERE id = :id',
                [':error' => $error, ':id' => $queueId]
            );
            return;
        }

        // Interval is built from the validated integer, never from raw input.
        $delay = self::nextDelaySeconds($attempts);
        db_exec(
            'UPDATE alert_delivery_queue
              SET available_at = DATE_ADD(NOW(), INTERVAL ' . $delay . ' SECOND),
                  last_error = :error
              WHERE id = :id',
            [':error' => $error, ':id' => $queueId]
        );
    }

    /**
     * Exponential backoff for failed deliveries: 60, 300, 900, 3600 seconds.
     * Attempts outside 1..4 clamp to the ends of the schedule.
     */
    public static function nextDelaySeconds(int $attempts): int
    {
        if ($attempts <= 1) {
            return self::BACKOFF_SECONDS[1];
        }
        if ($attempts >= 4) {
            return self::BACKOFF_SECONDS[4];
        }

        return self::BACKOFF_SECONDS[$attempts];
    }

    public function run(): int
    {
        $workerName = 'alert_delivery';
        $lockFp = worker_acquire_lock('alert-delivery', 300);
        if ($lockFp === null) {
            echo "alert_delivery already running\n";
            return 0;
        }

        worker_mark_run_start($workerName);

        try {
            $rows = db_all(
                'SELECT q.id, q.alert_id, q.channel, q.attempts,
                        a.title, a.message
                 FROM alert_delivery_queue q
                 INNER JOIN alert_logs a ON a.id = q.alert_id
                 WHERE q.delivered_at IS NULL
                   AND q.failed_at IS NULL
                   AND q.available_at <= NOW()
                   AND q.attempts < 5
                 ORDER BY q.id ASC
                 LIMIT 100'
            );

            $settings = settings_get_all();
            $processed = 0;
            $delivered = 0;

            foreach ($rows as $row) {
                worker_heartbeat_lock($lockFp);
                $queueId = (int) ($row['id'] ?? 0);
                $channel = (string) ($row['channel'] ?? '');
                $title = (string) ($row['title'] ?? 'monitors alert');
                $message = (string) ($row['message'] ?? '');
                if ($queueId <= 0 || !in_array($channel, self::CHANNELS, true)) {
                    continue;
                }

                if (!self::claim($queueId)) {
                    continue;
                }

                $ok = $channel === 'email'
                    ? notify_email($title, $message, $settings)
                    : notify_telegram("<b>{$title}</b>\n" . htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), $settings);
                $processed++;

                if ($ok) {
                    $delivered++;
                    self::markDelivered($queueId);
                    $column = $channel === 'email' ? 'sent_email' : 'sent_telegram';
                    db_exec("UPDATE alert_logs SET {$column} = 1 WHERE id = :alert_id", [':alert_id' => (int) $row['alert_id']]);
                } else {
                    self::markFailed($queueId, 'Notification provider returned failure');
                }
            }

            worker_mark_run_success($workerName);
            echo 'alert_delivery completed. processed=' . $processed . ' delivered=' . $delivered . PHP_EOL;
            return 0;
        } catch (\Throwable $e) {
            worker_mark_run_failure($workerName, $e->getMessage());
            fwrite(STDERR, 'alert_delivery failed: ' . $e->getMessage() . PHP_EOL);
            return 1;
        } finally {
            worker_release_lock($lockFp);
        }
    }
}
