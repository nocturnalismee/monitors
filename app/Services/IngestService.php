<?php
declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Metric ingest: persistence of one push sample.
 *
 * Owns the metric INSERT, the latest-metric pointer update, and the
 * X-Sample-Id dedup row in a single transaction. Callers (PushController)
 * keep their validation/clamping and post-commit service-sample work; they
 * must not open a transaction around recordSample().
 */
final class IngestService
{
    /** Sample ids are opaque agent tokens: no slashes, no dots-only names. */
    private const SAMPLE_ID_PATTERN = '/^[A-Za-z0-9._:-]{8,64}$/';

    private const ALLOWED_PANEL_PROFILES = [
        'cpanel', 'cpanel_mail', 'cpanel_email', 'plesk', 'directadmin',
        'cyberpanel', 'aapanel', 'generic',
    ];

    private const ALLOWED_MTA = ['postfix', 'exim', 'qmail', 'none'];

    /**
     * Persist one sample.
     *
     * $metricValues keys: server_id, uptime, ram_total, ram_used, hdd_total,
     * hdd_used, cpu_load, network_in_bps, network_out_bps, mail_mta,
     * mail_queue_total, panel_profile, ingest_lag_ms. Values are sanitized
     * here again even when the caller already clamped them.
     *
     * @param array<string, mixed> $metricValues
     * @return array{metric_id:int, duplicate:bool, recorded_at:string}
     * @throws InvalidArgumentException when $sampleId is present but malformed
     */
    public static function recordSample(int $serverId, array $metricValues, ?string $sampleId): array
    {
        $sampleId = self::normalizeSampleId($sampleId);

        $recordedAt = date('Y-m-d H:i:s');
        $values = self::sanitize($serverId, $metricValues);
        $columns = self::metricColumns($values);
        $params = [];
        foreach ($columns as $col) {
            $params[':' . $col] = $values[$col];
        }
        $params[':recorded_at'] = $recordedAt;
        $columns[] = 'recorded_at';

        $pdo = db();
        if ($pdo->inTransaction()) {
            // A caller-owned transaction would make this sample's dedup row
            // and metric commit/roll back with unrelated work.
            throw new LogicException('recordSample() must own the transaction');
        }
        $pdo->beginTransaction();
        try {
            if ($sampleId !== null) {
                // Same transaction as the metric INSERT: if the metric write
                // fails, the dedup row rolls back and the agent retry lands.
                $claimed = db_exec_count(
                    'INSERT IGNORE INTO ingest_dedup (server_id, sample_id, received_at)
                     VALUES (:server_id, :sample_id, :received_at)',
                    [
                        ':server_id' => $serverId,
                        ':sample_id' => $sampleId,
                        ':received_at' => $recordedAt,
                    ]
                );
                if ($claimed === 0) {
                    $pdo->rollBack();
                    return [
                        'metric_id' => 0,
                        'duplicate' => true,
                        'recorded_at' => $recordedAt,
                    ];
                }
            }

            $placeholders = array_map(static fn(string $col): string => ':' . $col, $columns);
            db_exec(
                'INSERT INTO metrics (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')',
                $params
            );
            $metricId = (int) $pdo->lastInsertId();

            // Pointer inside the same transaction: a stored sample with a stale
            // pointer breaks every latest-metric JOIN until the next push.
            if ($metricId > 0) {
                ServerStateService::touchLatestMetric($serverId, $metricId, $recordedAt);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'metric_id' => $metricId,
            'duplicate' => false,
            'recorded_at' => $recordedAt,
        ];
    }

    private static function normalizeSampleId(?string $sampleId): ?string
    {
        if ($sampleId === null) {
            return null;
        }
        $sampleId = trim($sampleId);
        if ($sampleId === '') {
            return null;
        }
        if (preg_match(self::SAMPLE_ID_PATTERN, $sampleId) !== 1) {
            throw new InvalidArgumentException('Invalid sample_id format');
        }
        return $sampleId;
    }

    /**
     * @param array<string, mixed> $metricValues
     * @return array<string, mixed>
     */
    private static function sanitize(int $serverId, array $metricValues): array
    {
        $panelProfile = strtolower(trim((string) ($metricValues['panel_profile'] ?? 'generic')));
        if (!in_array($panelProfile, self::ALLOWED_PANEL_PROFILES, true)) {
            $panelProfile = 'generic';
        }
        if ($panelProfile === 'cpanel_email') {
            $panelProfile = 'cpanel_mail';
        }

        $mailMta = strtolower(trim((string) ($metricValues['mail_mta'] ?? 'none')));
        if (!in_array($mailMta, self::ALLOWED_MTA, true)) {
            $mailMta = 'none';
        }

        $ingestLagMs = $metricValues['ingest_lag_ms'] ?? null;
        $ingestLagMs = $ingestLagMs === null ? null : max(0, (int) $ingestLagMs);

        return [
            'server_id' => $serverId,
            'uptime' => max(0, (int) ($metricValues['uptime'] ?? 0)),
            'ram_total' => max(0, (int) ($metricValues['ram_total'] ?? 0)),
            'ram_used' => max(0, (int) ($metricValues['ram_used'] ?? 0)),
            'hdd_total' => max(0, (int) ($metricValues['hdd_total'] ?? 0)),
            'hdd_used' => max(0, (int) ($metricValues['hdd_used'] ?? 0)),
            'cpu_load' => (float) ($metricValues['cpu_load'] ?? 0.0),
            'network_in_bps' => max(0, (int) ($metricValues['network_in_bps'] ?? 0)),
            'network_out_bps' => max(0, (int) ($metricValues['network_out_bps'] ?? 0)),
            'mail_mta' => $mailMta,
            'mail_queue_total' => max(0, (int) ($metricValues['mail_queue_total'] ?? 0)),
            'panel_profile' => $panelProfile,
            'ingest_lag_ms' => $ingestLagMs,
        ];
    }

    /**
     * Base columns always exist; optional ones are only included when the
     * deployed schema has them (older installs).
     *
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private static function metricColumns(array $values): array
    {
        $columns = ['server_id', 'uptime', 'ram_total', 'ram_used', 'hdd_total', 'hdd_used', 'cpu_load'];
        foreach (['network_in_bps', 'network_out_bps', 'mail_mta', 'mail_queue_total', 'panel_profile', 'ingest_lag_ms'] as $col) {
            if (db_column_exists('metrics', $col)) {
                $columns[] = $col;
            }
        }
        return $columns;
    }
}