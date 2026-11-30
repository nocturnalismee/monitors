<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Http\Request;
use App\Http\Response;
use Throwable;

final class PushDiskController
{
    private const DISK_ALLOWED_STATUS = ['ok', 'warning', 'critical', 'unknown'];
    private const DISK_ALLOWED_TYPES = ['ssd', 'hdd', 'nvme', 'unknown'];
    private const DISK_ALLOWED_SOURCES = ['hdsentinel', 'smartctl'];

    public function index(Request $request): Response
    {
        if (strtoupper($request->method) !== 'POST') {
            header('Allow: POST');
            json_response(['error' => 'Method not allowed'], 405);
        }

        $contentType = strtolower(trim((string) ($request->header('Content-Type') ?? '')));
        if (!str_starts_with($contentType, 'application/json')) {
            json_response(['error' => 'Content-Type must be application/json'], 415);
        }

        // Keep ingest fast-fail to avoid wasting DB resources on oversized payloads.
        $maxBodyBytes = self::diskSettingInt('disk_push_max_body_bytes', 1048576);
        $contentLength = $request->header('Content-Length') !== null
            ? max(0, (int) $request->header('Content-Length'))
            : 0;
        if ($contentLength > $maxBodyBytes) {
            json_response(['error' => 'Payload too large'], 413);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(15);
        }

        // Shared ingest auth: token lookup, IP allowlist, per-server rate
        // limit, body caps, and HMAC-SHA256 request signing.
        $auth = \App\Services\PushAuthService::authenticate($request, [
            'max_body_bytes' => $maxBodyBytes,
            'rate_key' => 'push_disk_api',
            'rate_max' => 120,
            'signature_required' => self::diskSettingGet('agent_push_signature_required', '1') === '1',
        ]);

        // Table readiness is only probed after authentication succeeds so an
        // unauthenticated request can never learn table/DB state.
        if (!self::dbTableExists('disk_health_states') || !self::dbTableExists('disk_health_metrics')) {
            json_response(['error' => 'Disk health tables are not ready'], 503);
        }

        $server = $auth['server'];
        $serverId = $auth['server_id'];
        $payload = $auth['data'];

        $items = $payload['disk_health'] ?? $payload['disks'] ?? null;
        if (!is_array($items)) {
            json_response(['error' => 'disk_health array is required'], 400);
        }
        $maxItems = self::diskSettingInt('disk_push_max_items', 64);
        if (count($items) > $maxItems) {
            json_response([
                'error' => 'Too many disk_health items',
                'max_items' => $maxItems,
            ], 422);
        }

        $accepted = 0;
        $rejected = 0;
        $nowExpr = 'NOW()';
        $pdo = db();

        try {
            $pdo->beginTransaction();

            foreach ($items as $item) {
                if (!is_array($item)) {
                    $rejected++;
                    continue;
                }

                $normalized = self::diskNormalizeItem($item);
                if ($normalized === null) {
                    $rejected++;
                    continue;
                }

                db_exec(
                    'INSERT INTO disk_health_metrics (
                        server_id, disk_key, device_name, model, serial,
                        health_status, health_score, temperature_c, power_on_time, total_written_bytes,
                        source_tool, raw_summary, recorded_at
                     ) VALUES (
                        :server_id, :disk_key, :device_name, :model, :serial,
                        :health_status, :health_score, :temperature_c, :power_on_time, :total_written_bytes,
                        :source_tool, :raw_summary, ' . $nowExpr . '
                     )',
                    [
                        ':server_id' => $serverId,
                        ':disk_key' => $normalized['disk_key'],
                        ':device_name' => $normalized['device_name'],
                        ':model' => $normalized['model'],
                        ':serial' => $normalized['serial'],
                        ':health_status' => $normalized['health_status'],
                        ':health_score' => $normalized['health_score'],
                        ':temperature_c' => $normalized['temperature_c'],
                        ':power_on_time' => $normalized['power_on_time'],
                        ':total_written_bytes' => $normalized['total_written_bytes'],
                        ':source_tool' => $normalized['source_tool'],
                        ':raw_summary' => $normalized['raw_summary'],
                    ]
                );

                db_exec(
                    'INSERT INTO disk_health_states (
                        server_id, disk_key, device_name, model, serial, firmware, disk_type, capacity_bytes,
                        health_status, health_score, temperature_c, power_on_time,
                        reallocated_sectors, pending_sectors, uncorrectable_sectors, wearout_pct, total_written_bytes,
                        source_tool, last_error, last_change_at, updated_at
                     ) VALUES (
                        :server_id, :disk_key, :device_name, :model, :serial, :firmware, :disk_type, :capacity_bytes,
                        :health_status, :health_score, :temperature_c, :power_on_time,
                        :reallocated_sectors, :pending_sectors, :uncorrectable_sectors, :wearout_pct, :total_written_bytes,
                        :source_tool, :last_error, ' . $nowExpr . ', ' . $nowExpr . '
                     )
                     ON DUPLICATE KEY UPDATE
                        device_name = VALUES(device_name),
                        model = VALUES(model),
                        serial = VALUES(serial),
                        firmware = VALUES(firmware),
                        disk_type = VALUES(disk_type),
                        capacity_bytes = VALUES(capacity_bytes),
                        health_score = VALUES(health_score),
                        temperature_c = VALUES(temperature_c),
                        power_on_time = VALUES(power_on_time),
                        reallocated_sectors = VALUES(reallocated_sectors),
                        pending_sectors = VALUES(pending_sectors),
                        uncorrectable_sectors = VALUES(uncorrectable_sectors),
                        wearout_pct = VALUES(wearout_pct),
                        total_written_bytes = VALUES(total_written_bytes),
                        source_tool = VALUES(source_tool),
                        last_error = VALUES(last_error),
                        last_change_at = IF(health_status <> VALUES(health_status), ' . $nowExpr . ', last_change_at),
                        health_status = VALUES(health_status),
                        updated_at = ' . $nowExpr,
                    [
                        ':server_id' => $serverId,
                        ':disk_key' => $normalized['disk_key'],
                        ':device_name' => $normalized['device_name'],
                        ':model' => $normalized['model'],
                        ':serial' => $normalized['serial'],
                        ':firmware' => $normalized['firmware'],
                        ':disk_type' => $normalized['disk_type'],
                        ':capacity_bytes' => $normalized['capacity_bytes'],
                        ':health_status' => $normalized['health_status'],
                        ':health_score' => $normalized['health_score'],
                        ':temperature_c' => $normalized['temperature_c'],
                        ':power_on_time' => $normalized['power_on_time'],
                        ':reallocated_sectors' => $normalized['reallocated_sectors'],
                        ':pending_sectors' => $normalized['pending_sectors'],
                        ':uncorrectable_sectors' => $normalized['uncorrectable_sectors'],
                        ':wearout_pct' => $normalized['wearout_pct'],
                        ':total_written_bytes' => $normalized['total_written_bytes'],
                        ':source_tool' => $normalized['source_tool'],
                        ':last_error' => $normalized['last_error'],
                    ]
                );

                $accepted++;
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('push-disk.php write failed server_id=' . $serverId . ' error=' . $e->getMessage());
            json_response(['error' => 'Failed to save disk health data'], 500);
        }

        cache_delete('status:disk_summary:all');
        cache_delete('status:disk_summary:active');
        // Anonymous /api/status?disk_summary=1 writes its own visibility key
        // (P1-7), so drop it explicitly rather than relying on the implicit
        // delete inside invalidate_status_cache() (defense-in-depth only).
        cache_delete('status:disk_summary:public:active');
        invalidate_status_cache($serverId);

        if ($accepted === 0) {
            return Response::json([
                'error' => 'No valid disk_health items accepted',
                'server_id' => $serverId,
                'accepted' => 0,
                'rejected' => $rejected,
            ], 422);
        }

        return Response::json([
            'ok' => true,
            'server_id' => $serverId,
            'accepted' => $accepted,
            'rejected' => $rejected,
        ], 200);
    }

    private static function dbTableExists(string $table): bool
    {
        static $cache = [];
        if (isset($cache[$table])) {
            return $cache[$table];
        }
        try {
            $row = db_one(
                "SELECT 1 FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = :table
                 LIMIT 1",
                [':table' => $table]
            );
            $cache[$table] = ($row !== null);
        } catch (Throwable) {
            $cache[$table] = false;
        }
        return $cache[$table];
    }

    private static function diskSettingGet(string $key, string $fallback = '0'): string
    {
        try {
            return setting_get($key);
        } catch (Throwable) {
            return $fallback;
        }
    }

    private static function diskSettingInt(string $key, int $fallback): int
    {
        $raw = trim(self::diskSettingGet($key, (string) $fallback));
        if ($raw === '' || preg_match('/^-?\d+$/', $raw) !== 1) {
            return $fallback;
        }
        $value = (int) $raw;
        return $value > 0 ? $value : $fallback;
    }

    private static function diskNormalizeEnum(string $value, array $allowed, string $fallback): string
    {
        $normalized = strtolower(trim($value));
        return in_array($normalized, $allowed, true) ? $normalized : $fallback;
    }

    private static function diskNormalizeItem(array $item): ?array
    {
        $diskKey = trim((string) ($item['disk_key'] ?? ''));
        $deviceName = trim((string) ($item['device_name'] ?? ''));
        if ($diskKey === '') {
            $diskKey = $deviceName;
        }
        if ($diskKey === '') {
            return null;
        }

        $model = trim((string) ($item['model'] ?? ''));
        $serial = trim((string) ($item['serial'] ?? ''));
        $firmware = trim((string) ($item['firmware'] ?? ''));
        $lastError = trim((string) ($item['last_error'] ?? ''));
        $rawSummary = trim((string) ($item['raw_summary'] ?? ''));

        $diskType = self::diskNormalizeEnum((string) ($item['disk_type'] ?? 'unknown'), self::DISK_ALLOWED_TYPES, 'unknown');
        $healthStatus = self::diskNormalizeEnum((string) ($item['health_status'] ?? 'unknown'), self::DISK_ALLOWED_STATUS, 'unknown');
        $sourceTool = self::diskNormalizeEnum((string) ($item['source_tool'] ?? 'smartctl'), self::DISK_ALLOWED_SOURCES, 'smartctl');

        $powerOnTimeRaw = $item['power_on_time'] ?? $item['power_on_hours'] ?? null;

        return [
            'disk_key' => $diskKey,
            'device_name' => $deviceName !== '' ? $deviceName : null,
            'model' => $model !== '' ? $model : null,
            'serial' => $serial !== '' ? $serial : null,
            'firmware' => $firmware !== '' ? $firmware : null,
            'disk_type' => $diskType,
            'health_status' => $healthStatus,
            'source_tool' => $sourceTool,
            'last_error' => $lastError !== '' ? $lastError : null,
            'raw_summary' => $rawSummary !== '' ? $rawSummary : null,
            'capacity_bytes' => isset($item['capacity_bytes']) ? max(0, (int) $item['capacity_bytes']) : null,
            'health_score' => isset($item['health_score']) ? max(0.0, min(100.0, (float) $item['health_score'])) : null,
            'temperature_c' => isset($item['temperature_c']) ? (float) $item['temperature_c'] : null,
            // Canonical field is power_on_time (POT); keep payload fallback for legacy agents.
            'power_on_time' => $powerOnTimeRaw !== null ? max(0, (int) $powerOnTimeRaw) : null,
            'reallocated_sectors' => isset($item['reallocated_sectors']) ? max(0, (int) $item['reallocated_sectors']) : null,
            'pending_sectors' => isset($item['pending_sectors']) ? max(0, (int) $item['pending_sectors']) : null,
            'uncorrectable_sectors' => isset($item['uncorrectable_sectors']) ? max(0, (int) $item['uncorrectable_sectors']) : null,
            'wearout_pct' => isset($item['wearout_pct']) ? max(0.0, min(100.0, (float) $item['wearout_pct'])) : null,
            'total_written_bytes' => isset($item['total_written_bytes']) ? max(0, (int) $item['total_written_bytes']) : null,
        ];
    }
}
