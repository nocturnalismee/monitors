<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Http\Request;
use App\Http\Response;
use App\Services\AuthService;
use App\Services\Security\SseLimiter;
use Throwable;

final class LiveStreamController
{
    public function index(Request $request): Response
    {
        if (strtoupper($request->method) !== 'GET') {
            return Response::json(['error' => 'Method not allowed'], 405)->withHeader('Allow', 'GET');
        }

        $this->streamMetrics($request);
    }

    private function streamMetrics(Request $request): never
    {
        require_login();
        // Capture the user while the session is still readable; session data
        // must be closed before the stream so other requests are not blocked.
        $user = current_user();
        session_write_close();

        if ($user === null) {
            json_response(['error' => 'Unauthorized'], 401);
        }

        $release = SseLimiter::acquire((int) $user['id']);
        if ($release === null) {
            // Unavailable capacity is not something a retry can fix: no
            // Retry-After, and a 503 instead of a "too many streams" 429.
            if (SseLimiter::lastFailure() === SseLimiter::FAILURE_UNAVAILABLE) {
                json_response(['error' => 'Live stream limiter unavailable'], 503);
            }
            header('Retry-After: 30');
            json_response(['error' => 'Too many concurrent live streams'], 429);
        }

        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');

        $serverId = max(0, (int) ($request->query('server_id') ?? 0));
        $sinceId = max(0, (int) ($request->query('since_id') ?? 0));
        // Native EventSource reconnects send Last-Event-ID when the server
        // emits `id:` fields (see below). Honor it so a reconnect resumes
        // from the last delivered row instead of skipping or replaying.
        $lastEventId = max(0, (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? 0));
        $sinceId = max($sinceId, $lastEventId);
        $limit = max(1, min(500, (int) ($request->query('limit') ?? 50)));

        set_time_limit(0);
        ignore_user_abort(true);

        // Snap to MAX only on a genuinely fresh connect (no cursor at all).
        // A reconnect carrying a cursor must replay from it, not skip ahead.
        if ($sinceId === 0) {
            $latest = db_one('SELECT COALESCE(MAX(id), 0) AS latest_id FROM metrics');
            $sinceId = (int) ($latest['latest_id'] ?? 0);
        }

        $redis = redis_client();
        $ringServerIds = [];
        if ($redis) {
            $ringRows = db_all('SELECT id FROM servers WHERE active = 1');
            foreach ($ringRows as $rr) {
                $ringServerIds[] = (int) $rr['id'];
            }
            if ($serverId > 0) {
                $ringServerIds = array_values(array_filter($ringServerIds, static fn (int $sid): bool => $sid === $serverId));
            }
        }

        $baseSql = 'SELECT m.id, m.server_id, m.recorded_at, m.cpu_load, m.ram_used, m.ram_total,
                           m.hdd_used, m.hdd_total, m.network_in_bps, m.network_out_bps,
                           m.mail_queue_total, m.uptime
                    FROM metrics m
                    INNER JOIN servers s ON s.id = m.server_id AND s.active = 1';
        $where = 'WHERE m.id > :since';
        if ($serverId > 0) {
            $where .= ' AND m.server_id = :sid';
        }
        $where .= " ORDER BY m.id ASC LIMIT {$limit}";

        $stmt = db()->prepare($baseSql . ' ' . $where);

        $startTime = time();
        $maxDuration = 45;
        // Per-server watermark for the Redis ring path (falls back to $sinceId).
        $sentMaxByServer = [];

        try {
            while (true) {
                // Long-lived stream: revalidate expiry/UA each cycle. Keep the
                // release inside finally by breaking, never exiting, here.
                if (!AuthService::sessionIsValid()) {
                    echo "event: expired\ndata: {}\n\n";
                    break;
                }

                $emitted = false;

                if ($redis !== null && $ringServerIds !== []) {
                    try {
                        foreach ($ringServerIds as $sid) {
                            // Per-server high-water cursor: only the ring tail is
                            // read each tick instead of rescanning all 200 entries
                            // (O(new) instead of O(ring) per server per second).
                            $sentMax = $sentMaxByServer[$sid] ?? $sinceId;
                            // Tail slice keeps ring order (ascending id), 50 entries
                            // comfortably covers the max push rate (600/min).
                            $items = $redis->lRange(cache_key('ring:' . $sid), -50, -1);
                            if (!$items) {
                                continue;
                            }
                            foreach ($items as $json) {
                                $row = json_decode((string) $json, true);
                                if (!is_array($row) || !isset($row['id'])) {
                                    continue;
                                }
                                $rid = (int) $row['id'];
                                if ($rid <= $sentMax) {
                                    continue;
                                }
                                $sentMax = max($sentMax, $rid);
                                $emitted = true;
                                echo "id: {$rid}\n";
                                echo "event: metric\n";
                                echo 'data: ' . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                            }
                            $sentMaxByServer[$sid] = $sentMax;
                        }
                        // Keep the global cursor in sync so a mid-session Redis
                        // failure makes the DB fallback resume, not replay.
                        foreach ($sentMaxByServer as $sentMax) {
                            $sinceId = max($sinceId, $sentMax);
                        }
                    } catch (Throwable $e) {
                        $redis = null;
                    }
                }

                if ($redis === null) {
                    $stmt->bindValue(':since', $sinceId, \PDO::PARAM_INT);
                    if ($serverId > 0) {
                        $stmt->bindValue(':sid', $serverId, \PDO::PARAM_INT);
                    }
                    $stmt->execute();
                    $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

                    foreach ($rows as $row) {
                        $sinceId = max($sinceId, (int) $row['id']);
                        $emitted = true;
                        echo 'id: ' . (int) $row['id'] . "\n";
                        echo "event: metric\n";
                        echo 'data: ' . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                    }
                }

                if (!$emitted) {
                    echo ": heartbeat\n\n";
                }
                @ob_flush();
                flush();
                if (connection_aborted() || (time() - $startTime) >= $maxDuration) {
                    break;
                }
                sleep(1);
            }
        } finally {
            $release();
        }

        // exit must stay outside try/finally: PHP skips finally on exit.
        exit;
    }
}
