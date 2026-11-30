<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';

use App\Controllers\Api\PublicAlertsController;
use App\Http\Request;
use App\Repositories\Database;
use App\Services\SettingsService;

function assert_public_alerts_redaction(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

const PUBLIC_ALERTS_REDACTED_TEXT = 'Alert detail is hidden in public mode.';

$marker = 'public-alerts-redaction-message-' . bin2hex(random_bytes(4));
$alertId = 0;

try {
    // P1-8: the setting must default to redacting messages when no row exists.
    Database::exec(
        "DELETE FROM app_settings WHERE setting_key = :key",
        [':key' => 'public_alerts_redact_message']
    );
    // Reset the in-process static cache by writing an unrelated key (no public flush API).
    SettingsService::set('branding_favicon_url', SettingsService::get('branding_favicon_url'));

    $all = SettingsService::all();
    assert_public_alerts_redaction(
        ($all['public_alerts_redact_message'] ?? null) === '1',
        "default public_alerts_redact_message must be '1' (got " . var_export($all['public_alerts_redact_message'] ?? null, true) . ')'
    );
    assert_public_alerts_redaction(
        setting_get('public_alerts_redact_message') === '1',
        "setting_get() must report '1' by default"
    );

    // Insert a test alert carrying a recognizable secret message. server_id is
    // NULL so the alert is public regardless of which servers exist.
    Database::exec(
        'INSERT INTO alert_logs (server_id, alert_type, severity, title, message, status, created_at)
         VALUES (NULL, :type, :severity, :title, :message, :status, NOW())',
        [
            ':type' => 'test_redaction',
            ':severity' => 'warning',
            ':title' => 'Redaction probe ' . bin2hex(random_bytes(4)),
            ':message' => $marker,
            ':status' => 'active',
        ]
    );
    $alertId = (int) Database::connection()->lastInsertId();

    // Exercise the real public endpoint so the assertion covers the shipped path.
    $request = new Request('GET', '/api/public-alerts', ['since_id' => (string) ($alertId - 1), 'limit' => '100'], [], []);
    $response = (new PublicAlertsController())->index($request);

    assert_public_alerts_redaction($response->status === 200, 'public alerts endpoint must return 200');
    $rows = json_decode($response->body, true);
    assert_public_alerts_redaction(is_array($rows), 'public alerts endpoint must return a JSON array');

    $found = null;
    foreach ($rows as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $alertId) {
            $found = $row;
            break;
        }
    }
    assert_public_alerts_redaction($found !== null, 'test alert must be present in the public response');
    assert_public_alerts_redaction(
        ($found['message'] ?? null) === PUBLIC_ALERTS_REDACTED_TEXT,
        'public alert message must be the fixed redaction text'
    );
    assert_public_alerts_redaction(
        !str_contains($response->body, $marker),
        'public alert response must not leak the stored message'
    );

    // Opting out keeps the stored message, so the redaction path is genuinely
    // driven by the setting rather than an unconditional rewrite.
    SettingsService::set('public_alerts_redact_message', '0');
    $plain = json_decode((new PublicAlertsController())->index($request)->body, true);
    $plainRow = null;
    foreach ((array) $plain as $row) {
        if (is_array($row) && (int) ($row['id'] ?? 0) === $alertId) {
            $plainRow = $row;
            break;
        }
    }
    assert_public_alerts_redaction($plainRow !== null, 'test alert must be present when redaction is off');
    assert_public_alerts_redaction(
        ($plainRow['message'] ?? null) === $marker,
        'opting out must return the stored message'
    );

    echo "PASS: public alerts redact messages by default\n";
} finally {
    if ($alertId > 0) {
        Database::exec('DELETE FROM alert_logs WHERE id = :id', [':id' => $alertId]);
    }
    // Leave the setting absent again so the default stays in effect on this DB.
    Database::exec(
        "DELETE FROM app_settings WHERE setting_key = :key",
        [':key' => 'public_alerts_redact_message']
    );
}
