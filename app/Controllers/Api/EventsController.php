<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Http\Request;
use App\Http\Response;
use App\Services\AuthService;
use App\Services\Security\SseLimiter;

final class EventsController
{
    public function index(Request $request): Response
    {
        require_login();
        $this->streamAlerts($request);
    }

    private function streamAlerts(Request $request): never
    {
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

        $lastId = max(0, (int) ($request->query('since_id') ?? 0));
        // See LiveStreamController: honor native reconnect cursor.
        $lastId = max($lastId, max(0, (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? 0)));
        set_time_limit(65);
        ignore_user_abort(true);

        // Snap to MAX only on a genuinely fresh connect, never on reconnect.
        if ($lastId === 0) {
            $latest = db_one('SELECT COALESCE(MAX(id), 0) AS latest_id FROM alert_logs');
            $lastId = (int) ($latest['latest_id'] ?? 0);
        }

        try {
            for ($cycle = 0; $cycle < 12; $cycle++) {
                // Long-lived stream: revalidate expiry/UA each cycle. Keep the
                // release inside finally by breaking, never exiting, here.
                if (!AuthService::sessionIsValid()) {
                    echo "event: expired\ndata: {}\n\n";
                    break;
                }

                $rows = db_all(
                    'SELECT id, server_id, alert_type, severity, title, message, status, created_at
                     FROM alert_logs WHERE id > :last_id ORDER BY id ASC LIMIT 20',
                    [':last_id' => $lastId]
                );

                foreach ($rows as $row) {
                    $lastId = max($lastId, (int) $row['id']);
                    echo 'id: ' . (int) $row['id'] . "\n";
                    echo "event: alert\n";
                    echo 'data: ' . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                }
                if (!$rows) {
                    echo ": heartbeat\n\n";
                }
                @ob_flush();
                flush();
                if (connection_aborted()) {
                    break;
                }
                sleep(5);
            }
        } finally {
            $release();
        }

        // exit must stay outside try/finally: PHP skips finally on exit.
        exit;
    }
}
