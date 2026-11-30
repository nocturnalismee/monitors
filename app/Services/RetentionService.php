<?php
declare(strict_types=1);

namespace App\Services;

use Throwable;

final class RetentionService
{
    public static function retention_allowed_targets(): array
    {
        return [
            'metrics' => 'recorded_at',
            'metrics_history' => 'recorded_at',
            'disk_health_metrics' => 'recorded_at',
            'disk_health_metrics_history' => 'recorded_date',
            'service_metrics' => 'recorded_at',
            'ping_checks' => 'checked_at',
            'alert_logs' => 'created_at',
            'login_attempts' => 'attempted_at',
            'admin_audit_logs' => 'created_at',
        ];
    }

    public static function retention_table_exists(string $table): bool
    {
        $safe = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        if ($safe === '') {
            return false;
        }
        $stmt = db()->query("SHOW TABLES LIKE '{$safe}'");
        return $stmt !== false && $stmt->fetch() !== false;
    }

    public static function retention_cutoff(int $days): string
    {
        $days = max(1, $days);
        $row = db_one("SELECT DATE_FORMAT(DATE_SUB(NOW(), INTERVAL {$days} DAY), '%Y-%m-%d %H:%i:%s') AS cutoff_at");
        return (string) ($row['cutoff_at'] ?? date('Y-m-d H:i:s', strtotime("-{$days} days")));
    }

    public static function retention_batch_delete(string $table, string $column, string $cutoff, int $batchSize = 5000): int
    {
        $allowed = self::retention_allowed_targets();
        if (!isset($allowed[$table]) || $allowed[$table] !== $column) {
            throw new \InvalidArgumentException(
                "retention_batch_delete: disallowed table/column pair: {$table}.{$column}"
            );
        }

        $batchSize = max(1, min(5000, $batchSize));
        $totalDeleted = 0;

        $excludeLatestMetric = $table === 'metrics';

        do {
            $sql = "DELETE FROM `{$table}` WHERE `{$column}` < :cutoff";
            if ($excludeLatestMetric) {
                $sql .= ' AND id NOT IN (SELECT latest_metric_id FROM servers WHERE latest_metric_id IS NOT NULL)';
            }
            $sql .= " LIMIT {$batchSize}";
            $stmt = db()->prepare($sql);
            $stmt->bindValue(':cutoff', $cutoff, \PDO::PARAM_STR);
            $stmt->execute();
            $rowsDeleted = $stmt->rowCount();
            $totalDeleted += $rowsDeleted;

            if ($rowsDeleted > 0) {
                usleep(50000);
            }
        } while ($rowsDeleted >= $batchSize);

        return $totalDeleted;
    }

    public static function metrics_is_partitioned(): bool
    {
        return self::table_is_partitioned('metrics');
    }

    /**
     * Table name is never caller-supplied in production; callers pass a
     * constant. Still keep it safe: only [A-Za-z0-9_] is interpolated.
     */
    private static function table_is_partitioned(string $table): bool
    {
        $safe = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        if ($safe === '' || $safe !== $table) {
            return false;
        }
        try {
            $row = db_one(
                "SELECT PARTITION_METHOD AS pmethod
                 FROM information_schema.PARTITIONS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$safe}'
                 LIMIT 1"
            );
            $method = $row['pmethod'] ?? $row['PMETHOD'] ?? '';
            return $method !== '';
        } catch (Throwable) {
            return false;
        }
    }

    public static function metrics_partitions(): array
    {
        $rows = db_all(
            "SELECT PARTITION_NAME AS pname, PARTITION_DESCRIPTION AS pdesc
             FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'metrics'
               AND PARTITION_NAME IS NOT NULL
               AND PARTITION_NAME NOT IN ('pmin', 'pmax')"
        );
        $out = [];
        foreach ($rows as $row) {
            $name = (string) ($row['pname'] ?? $row['PNAME'] ?? '');
            if ($name === '') {
                continue;
            }
            $desc = trim((string) ($row['pdesc'] ?? $row['PDESC'] ?? ''));
            $desc = trim($desc, "'");
            if (preg_match('/^\d{8}$/', $desc)) {
                $desc = date('Y-m-d', strtotime($desc));
            }
            $out[$name] = $desc;
        }
        return $out;
    }

    /**
     * Reclaim raw metrics older than $cutoff that sit in the catch-all `pmin`
     * partition. `pmin` cannot simply be dropped: it holds every row below its
     * upper bound and must stay as a container for late samples.
     *
     * Returns true only when an actual reclaim happened. Refuses when:
     * - `metrics` is not partitioned or has no `pmin`;
     * - $cutoff is not a valid 'Y-m-d H:i:s' timestamp;
     * - the 300s rollup watermark is missing (nothing is known to be rolled
     *   up yet);
     * - any server displays a metric older than $cutoff;
     * - pmin holds no row below the effective cutoff (nothing to reclaim, no
     *   DDL).
     *
     * The effective cutoff is clamped to the 300s waterfall: raw rows below the
     * watermark are guaranteed to exist in metrics_history, rows between the
     * watermark and $cutoff are not yet rolled up and must survive. Clamping
     * (rather than refusing on `watermark < cutoff`) is required because the
     * documented cron order makes the watermark exactly one hour older than
     * the cleanup cutoff: rollup at 02:00 records `now - metrics_raw_hours`,
     * cleanup at 03:00 computes `now - metrics_raw_hours`.
     *
     * Partition DDL is the exact, verified shape from the Task 6 spike: a
     * date-only pmin bound (fresh install: < '2026-08-01') is reopened as
     * '2026-08-01 00:00:00' — RANGE COLUMNS compares a DATETIME row against a
     * DATE literal by value, so the same rows stay in pmin — and a cutoff
     * inside pmin splits on the cutoff DATE, which keeps pmin distinct from
     * the scratch partition.
     */
    public static function reclaimPminPartition(string $cutoff): bool
    {
        return self::reclaimPminForTable('metrics', $cutoff);
    }

    /**
     * Table-parameterized body of reclaimPminPartition(). Production calls it
     * with 'metrics' only; it exists so tests can drive a disposable table
     * without rewriting the shared `metrics` fixture. The table name is not
     * caller-controlled in production and is validated before any DDL.
     */
    private static function reclaimPminForTable(string $table, string $cutoff): bool
    {
        $safeTable = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        if ($safeTable === '' || $safeTable !== $table) {
            return false;
        }

        // Strict parse, never substr(): malformed input must not silently
        // turn into a truncated (and therefore earlier) cutoff.
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $cutoff);
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $cutoff) {
            return false;
        }
        $cutoffLiteral = $parsed->format('Y-m-d H:i:s');

        if (!self::table_is_partitioned($safeTable)) {
            return false;
        }

        $pminRow = db_one(
            "SELECT PARTITION_DESCRIPTION AS pdesc
             FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$safeTable}'
               AND PARTITION_NAME = 'pmin'"
        );
        if ($pminRow === null) {
            return false;
        }
        $upperBound = trim(trim((string) ($pminRow['pdesc'] ?? $pminRow['PDESC'] ?? '')), "'");
        if (
            preg_match('/^(\d{4}-\d{2}-\d{2})( \d{2}:\d{2}:\d{2})?$/', $upperBound, $m) !== 1
            || \DateTimeImmutable::createFromFormat('Y-m-d', $m[1]) === false
        ) {
            return false;
        }
        $hasTime = isset($m[2]) && $m[2] !== '';
        // RANGE COLUMNS compares a DATETIME row against a DATE literal by
        // value, so < 'YYYY-MM-DD' already means < 'YYYY-MM-DD 00:00:00'
        // (probed on MariaDB 12.3). The reopen to midnight is therefore
        // exactly equivalent and only makes the split below expressible.
        $reopenedBound = $hasTime
            ? $m[1] . $m[2]
            : $m[1] . ' 00:00:00';

        // Only the 300s level covers raw metrics. 3600/86400 cutoffs are older
        // by design and would otherwise block reclaim indefinitely.
        $watermarkRow = db_one(
            'SELECT last_recorded_at AS w FROM rollup_state WHERE bucket_seconds = 300'
        );
        $watermark = $watermarkRow['w'] ?? null;
        if ($watermark === null) {
            return false;
        }

        // Never reclaim past what the 300s rollup has covered. With the shipped
        // cron order the watermark is one hour behind the cleanup cutoff, so
        // clamping keeps P1-5 alive; rows newer than the watermark stay raw
        // (they are not in metrics_history yet). A malformed watermark must not
        // widen the window, so it falls back to the caller's cutoff.
        $effectiveCutoff = $cutoffLiteral;
        $watermarkLiteral = (string) $watermark;
        if ($watermarkLiteral < $cutoffLiteral) {
            $parsedWatermark = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $watermarkLiteral);
            if (
                $parsedWatermark !== false
                && $parsedWatermark->format('Y-m-d H:i:s') === $watermarkLiteral
            ) {
                $effectiveCutoff = $watermarkLiteral;
            }
        }

        // Splits land on the effective cutoff date so pmin and the scratch
        // partition can never share a calendar day (MySQL would call them
        // overlapping).
        $effectiveParsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $effectiveCutoff);
        $cutoffDate = $effectiveParsed !== false
            ? $effectiveParsed->format('Y-m-d')
            : substr($effectiveCutoff, 0, 10);

        // MIN, not MAX: a single server still displaying an older metric must
        // keep its row. latest_metric_recorded_at is authoritative because
        // ServerStateService::touchLatestMetric() writes it in the same UPDATE
        // as latest_metric_id (Task 1); joining servers -> metrics by id would
        // defeat partition pruning, hence the timestamp-only check here.
        $pointerRow = db_one(
            'SELECT MIN(latest_metric_recorded_at) AS m
             FROM servers
             WHERE latest_metric_recorded_at IS NOT NULL'
        );
        $pointerMin = $pointerRow['m'] ?? null;
        if ($pointerMin !== null && (string) $pointerMin < $cutoffLiteral) {
            return false;
        }

        // Nothing below the effective cutoff in pmin -> no DDL, not a reclaim.
        // Also stops repeated REORGANIZE/DROP cycles on an already-swept pmin.
        $oldRow = db_one(
            "SELECT 1 AS x FROM `{$safeTable}` PARTITION (pmin) WHERE recorded_at < :cutoff LIMIT 1",
            [':cutoff' => $effectiveCutoff]
        );
        if ($oldRow === null) {
            return false;
        }

        if ($reopenedBound <= $effectiveCutoff) {
            // Every row in pmin is older than the cutoff. TRUNCATE keeps the
            // partition definition so late/backfilled samples still land.
            db_exec("ALTER TABLE `{$safeTable}` TRUNCATE PARTITION pmin");
            return true;
        }

        // A previous run may have died between REORGANIZE and DROP, leaving the
        // scratch partition behind (the same name would make REORGANIZE fail).
        // Drop it first so retries are idempotent.
        $leftoverRow = db_one(
            "SELECT 1 AS x
             FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$safeTable}'
               AND PARTITION_NAME = 'pmin_reclaim'"
        );
        if ($leftoverRow !== null) {
            db_exec("ALTER TABLE `{$safeTable}` DROP PARTITION pmin_reclaim");
        }

        // The cutoff falls inside pmin: split it off and drop only the old half.
        // For a date-only bound the reopen is what makes the split
        // expressible; a datetime bound is reused as-is.
        db_exec(
            "ALTER TABLE `{$safeTable}` REORGANIZE PARTITION pmin INTO (
                PARTITION pmin_reclaim VALUES LESS THAN ('{$cutoffDate}'),
                PARTITION pmin VALUES LESS THAN ('{$reopenedBound}')
            )"
        );
        db_exec("ALTER TABLE `{$safeTable}` DROP PARTITION pmin_reclaim");
        return true;
    }

    public static function retention_drop_metrics_partitions(string $cutoff): int
    {
        $cutoffDate = substr($cutoff, 0, 10);
        $keepRow = db_one(
            'SELECT DATE(MAX(recorded_at)) AS d
             FROM metrics
             WHERE id IN (SELECT latest_metric_id FROM servers WHERE latest_metric_id IS NOT NULL)'
        );
        $keepUntil = $keepRow['d'] ?? null;

        $dropped = 0;
        foreach (self::metrics_partitions() as $name => $bound) {
            $safeName = preg_replace('/[^a-zA-Z0-9_]/', '', $name);
            if ($safeName === '' || $bound === '') {
                continue;
            }
            if ($keepUntil !== null && $bound > $keepUntil) {
                continue;
            }
            if ($bound > $cutoffDate) {
                continue;
            }
            db_exec("ALTER TABLE metrics DROP PARTITION {$safeName}");
            $dropped++;
        }
        return $dropped;
    }

    public static function metrics_history_bucket_delete(int $bucketSeconds, string $cutoff, int $batchSize = 5000): int
    {
        if (!in_array($bucketSeconds, [300, 3600, 86400], true)) {
            throw new \InvalidArgumentException(
                "metrics_history_bucket_delete: invalid bucket_seconds: {$bucketSeconds}"
            );
        }
        $batchSize = max(1, min(5000, $batchSize));
        $totalDeleted = 0;

        do {
            $stmt = db()->prepare(
                "DELETE FROM `metrics_history`
                 WHERE `bucket_seconds` = :bs AND `recorded_at` < :cutoff
                 LIMIT {$batchSize}"
            );
            $stmt->bindValue(':bs', $bucketSeconds, \PDO::PARAM_INT);
            $stmt->bindValue(':cutoff', $cutoff, \PDO::PARAM_STR);
            $stmt->execute();
            $rowsDeleted = $stmt->rowCount();
            $totalDeleted += $rowsDeleted;

            if ($rowsDeleted > 0) {
                usleep(50000);
            }
        } while ($rowsDeleted >= $batchSize);

        return $totalDeleted;
    }

    public static function purge_ip_reputation_checks(string $cutoff, int $batchSize = 5000): int
    {
        if (!self::retention_table_exists('ip_reputation_checks')) {
            return 0;
        }
        $batchSize = max(1, min(5000, $batchSize));
        $totalDeleted = 0;

        do {
            $stmt = db()->prepare(
                "DELETE FROM `ip_reputation_checks`
                  WHERE `checked_at` < :cutoff
                  LIMIT {$batchSize}"
            );
            $stmt->bindValue(':cutoff', $cutoff, \PDO::PARAM_STR);
            $stmt->execute();
            $rowsDeleted = $stmt->rowCount();
            $totalDeleted += $rowsDeleted;

            if ($rowsDeleted > 0) {
                usleep(50000);
            }
        } while ($rowsDeleted >= $batchSize);

        return $totalDeleted;
    }

    /**
     * Drop X-Sample-Id dedup rows. Two days is far longer than any agent
     * retry window, so an in-flight retry is never re-accepted.
     */
    public static function purge_ingest_dedup(int $keepDays = 2, int $batchSize = 5000): int
    {
        if (!self::retention_table_exists('ingest_dedup')) {
            return 0;
        }
        $batchSize = max(1, min(5000, $batchSize));
        $keepDays = max(1, $keepDays);
        $totalDeleted = 0;

        do {
            $stmt = db()->prepare(
                'DELETE FROM `ingest_dedup`
                  WHERE `received_at` < NOW() - INTERVAL :days DAY
                  LIMIT ' . $batchSize
            );
            $stmt->bindValue(':days', $keepDays, \PDO::PARAM_INT);
            $stmt->execute();
            $rowsDeleted = $stmt->rowCount();
            $totalDeleted += $rowsDeleted;

            if ($rowsDeleted > 0) {
                usleep(50000);
            }
        } while ($rowsDeleted >= $batchSize);

        return $totalDeleted;
    }

    /**
     * Drop replay-protection signatures whose window has long passed.
     * Signatures live for 120 seconds; an hour of slack keeps clock skew
     * from rejecting a request whose row was already cleaned up.
     */
    public static function purge_push_replay(int $keepHours = 1, int $batchSize = 5000): int
    {
        if (!self::retention_table_exists('push_replay')) {
            return 0;
        }
        $batchSize = max(1, min(5000, $batchSize));
        $keepHours = max(1, $keepHours);
        $totalDeleted = 0;

        do {
            $stmt = db()->prepare(
                'DELETE FROM `push_replay`
                  WHERE `expires_at` < NOW() - INTERVAL :hours HOUR
                  LIMIT ' . $batchSize
            );
            $stmt->bindValue(':hours', $keepHours, \PDO::PARAM_INT);
            $stmt->execute();
            $rowsDeleted = $stmt->rowCount();
            $totalDeleted += $rowsDeleted;

            if ($rowsDeleted > 0) {
                usleep(50000);
            }
        } while ($rowsDeleted >= $batchSize);

        return $totalDeleted;
    }

    public static function purge_dead_delivery_queue(string $cutoff, int $batchSize = 5000): int
    {
        if (!self::retention_table_exists('alert_delivery_queue')) {
            return 0;
        }
        $batchSize = max(1, min(5000, $batchSize));
        $totalDeleted = 0;

        do {
            $stmt = db()->prepare(
                "DELETE FROM `alert_delivery_queue`
                  WHERE `delivered_at` IS NULL AND `attempts` >= 5 AND `available_at` < :cutoff
                  LIMIT {$batchSize}"
            );
            $stmt->bindValue(':cutoff', $cutoff, \PDO::PARAM_STR);
            $stmt->execute();
            $rowsDeleted = $stmt->rowCount();
            $totalDeleted += $rowsDeleted;

            if ($rowsDeleted > 0) {
                usleep(50000);
            }
        } while ($rowsDeleted >= $batchSize);

        return $totalDeleted;
    }

    /**
     * @return array{rows:int,files:int}
     */
    public static function purge_export_jobs(string $cutoff, int $batchSize = 500): array
    {
        $purged = ['rows' => 0, 'files' => 0];
        if (!self::retention_table_exists('export_jobs')) {
            return $purged;
        }
        $batchSize = max(1, min(500, $batchSize));
        $exportsDir = defined('MONITORS_BASE_DIR') ? realpath(MONITORS_BASE_DIR . '/storage/exports') : false;

        do {
            $rows = db_all(
                "SELECT `id`, `file_path` FROM `export_jobs`
                  WHERE `status` IN ('completed', 'failed', 'expired') AND `created_at` < :cutoff
                  ORDER BY `id` ASC
                  LIMIT {$batchSize}",
                [':cutoff' => $cutoff]
            );
            if ($rows === []) {
                break;
            }
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = (int) ($row['id'] ?? 0);
                $path = (string) ($row['file_path'] ?? '');
                if ($path !== '' && $exportsDir !== false) {
                    $real = realpath($path);
                    if (is_string($real) && str_starts_with($real, $exportsDir . DIRECTORY_SEPARATOR) && is_file($real)) {
                        if (@unlink($real)) {
                            $purged['files']++;
                        }
                    }
                }
            }
            $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
            if ($ids === []) {
                break;
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = db()->prepare("DELETE FROM `export_jobs` WHERE `id` IN ({$placeholders})");
            foreach ($ids as $i => $id) {
                $stmt->bindValue($i + 1, $id, \PDO::PARAM_INT);
            }
            $stmt->execute();
            $purged['rows'] += $stmt->rowCount();
            usleep(50000);
        } while (count($rows) >= $batchSize);

        return $purged;
    }

    public static function run_core_retention_cleanup(int $days): array
    {
        $days = max(1, $days);
        $cutoff = self::retention_cutoff($days);

        $metricsRawHours = max(1, (int) setting_get('metrics_raw_hours'));
        $metricsCutoff = date('Y-m-d H:i:s', time() - $metricsRawHours * 3600);

        monitors_log_info(
            "Starting core retention cleanup: {$days} days, cutoff={$cutoff}, metrics_raw_cutoff={$metricsCutoff}",
            'retention'
        );

        $serviceMetrics = self::retention_batch_delete('service_metrics', 'recorded_at', $cutoff);

        $metrics = 0;
        $metricsPminReclaimed = false;
        if (self::metrics_is_partitioned()) {
            // Reclaim pmin only when rollup has covered the cutoff; a refusal
            // must not stop the daily partition drop below.
            try {
                $metricsPminReclaimed = self::reclaimPminPartition($metricsCutoff);
            } catch (Throwable $e) {
                // Partition DDL can fail (lock wait, crash between REORGANIZE
                // and DROP, ...). A reclaim failure must never suppress the
                // partition drop below.
                monitors_log_error('pmin reclaim failed: ' . $e->getMessage(), 'retention');
                $metricsPminReclaimed = false;
            }
            $metrics = self::retention_drop_metrics_partitions($metricsCutoff);
        } else {
            $metrics = self::retention_batch_delete('metrics', 'recorded_at', $metricsCutoff);
        }

        $metricsHistory = 0;
        if (self::retention_table_exists('metrics_history')) {
            $historyDays300 = max(1, (int) setting_get('metrics_5m_days'));
            $historyDays3600 = max(1, (int) setting_get('metrics_1h_days'));
            $historyDays86400 = max(1, (int) setting_get('metrics_1d_days'));
            $historyCutoff = self::retention_cutoff($historyDays86400);
            $metricsHistory += self::metrics_history_bucket_delete(300, self::retention_cutoff($historyDays300));
            $metricsHistory += self::metrics_history_bucket_delete(3600, self::retention_cutoff($historyDays3600));
            $metricsHistory += self::metrics_history_bucket_delete(86400, $historyCutoff);
        } else {
            $historyCutoff = self::retention_cutoff($days * 3);
        }

        $pingChecks = 0;
        if (self::retention_table_exists('ping_checks')) {
            $pingChecks = self::retention_batch_delete('ping_checks', 'checked_at', $cutoff);
        }

        $alerts = self::retention_batch_delete('alert_logs', 'created_at', $cutoff);
        $attempts = self::retention_batch_delete('login_attempts', 'attempted_at', $cutoff);
        $audits = self::retention_batch_delete('admin_audit_logs', 'created_at', $cutoff);

        // Unbounded auxiliary tables: export jobs (terminal states + files),
        // per-check IP reputation history, and exhausted delivery-queue rows.
        $exportPurge = self::purge_export_jobs($cutoff);
        $ipRepChecks = self::purge_ip_reputation_checks($cutoff);
        $deadQueue = self::purge_dead_delivery_queue($cutoff);
        $ingestDedup = self::purge_ingest_dedup();
        $purgeReplay = self::purge_push_replay();

        $result = [
            'cutoff_at' => $cutoff,
            'metrics_cutoff_at' => $metricsCutoff,
            'history_cutoff_at' => $historyCutoff,
            'service_metrics_deleted' => $serviceMetrics,
            'metrics_deleted' => $metrics,
            'metrics_pmin_reclaimed' => $metricsPminReclaimed,
            'metrics_history_deleted' => $metricsHistory,
            'ping_checks_deleted' => $pingChecks,
            'alerts_deleted' => $alerts,
            'attempts_deleted' => $attempts,
            'audits_deleted' => $audits,
            'export_jobs_deleted' => $exportPurge['rows'],
            'export_files_deleted' => $exportPurge['files'],
            'ip_rep_checks_deleted' => $ipRepChecks,
            'dead_queue_deleted' => $deadQueue,
            'ingest_dedup_deleted' => $ingestDedup,
            'push_replay_deleted' => $purgeReplay,
        ];

        monitors_log_info('Core retention cleanup complete', 'retention', $result);

        return $result;
    }

    public static function run_disk_retention_cleanup(int $days): array
    {
        $days = max(1, $days);
        $cutoff = self::retention_cutoff($days);
        $historyCutoffDate = substr(self::retention_cutoff($days * 3), 0, 10);

        monitors_log_info("Starting disk retention cleanup: {$days} days, cutoff={$cutoff}", 'retention');

        $diskMetrics = 0;
        $diskHistory = 0;

        if (self::retention_table_exists('disk_health_metrics')) {
            $diskMetrics = self::retention_batch_delete('disk_health_metrics', 'recorded_at', $cutoff);
        }
        if (self::retention_table_exists('disk_health_metrics_history')) {
            $diskHistory = self::retention_batch_delete('disk_health_metrics_history', 'recorded_date', $historyCutoffDate);
        }

        $result = [
            'cutoff_at' => $cutoff,
            'history_cutoff_at' => $historyCutoffDate,
            'disk_metrics_deleted' => $diskMetrics,
            'disk_history_deleted' => $diskHistory,
        ];

        monitors_log_info('Disk retention cleanup complete', 'retention', $result);

        return $result;
    }
}
