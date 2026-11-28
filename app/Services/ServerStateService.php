<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Server ingest state helpers.
 *
 * The latest_metric_id pointer is the hot path for dashboard JOINs, so it is
 * updated in one statement that only ever moves forward: a delayed or
 * out-of-order push can never make a server point at an older sample.
 */
final class ServerStateService
{
    /**
     * Move the latest-metric pointer forward to $metricId.
     *
     * @return bool true when the pointer was updated, false when the stored
     *              pointer already points at the same or a newer metric.
     */
    public static function touchLatestMetric(int $serverId, int $metricId, string $recordedAt): bool
    {
        return db_exec_count(
            'UPDATE servers
             SET latest_metric_id = :mid,
                 latest_metric_recorded_at = :recorded_at,
                 last_seen_at = GREATEST(COALESCE(last_seen_at, :recorded_at2), :recorded_at3)
             WHERE id = :sid
               AND (latest_metric_id IS NULL OR latest_metric_id < :mid2)',
            [
                ':mid' => $metricId,
                ':recorded_at' => $recordedAt,
                ':recorded_at2' => $recordedAt,
                ':recorded_at3' => $recordedAt,
                ':sid' => $serverId,
                ':mid2' => $metricId,
            ]
        ) > 0;
    }
}
