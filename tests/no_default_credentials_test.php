<?php
declare(strict_types=1);

/**
 * P1-14: no default credentials may survive in the repo, and the web installer
 * must require an explicit admin username plus a password of at least 12
 * characters (with confirmation) before it writes anything.
 *
 * Framework-free: the first failed assertion throws and the process exits 1.
 */

require_once __DIR__ . '/../config/bootstrap.php';

function assert_no_default_credentials(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

/**
 * @return list<string> Files under $root (file or directory), skipping noisy trees.
 */
function collect_scannable_files(string $root): array
{
    $skipDirs = ['backup', '.git', 'vendor', 'node_modules'];

    if (!file_exists($root)) {
        return [];
    }

    if (is_file($root)) {
        return [$root];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        foreach ($skipDirs as $skipDir) {
            if (preg_match('#[/\\\\]' . preg_quote($skipDir, '#') . '[/\\\\]#', $path) === 1) {
                continue 2;
            }
        }
        $files[] = $path;
    }

    return $files;
}

// ---------------------------------------------------------------------------
// 1. No documented or hardcoded default password anywhere in the shipped tree.
//    The needle is assembled at runtime so this test file never matches itself.
// ---------------------------------------------------------------------------
$defaultPassword = 'admin' . '123';
$scanRoots = [
    MONITORS_BASE_DIR . '/README.md',
    MONITORS_BASE_DIR . '/public',
    MONITORS_BASE_DIR . '/app',
    MONITORS_BASE_DIR . '/tests',
];

$offenders = [];
foreach ($scanRoots as $root) {
    foreach (collect_scannable_files($root) as $file) {
        $contents = file_get_contents($file);
        if ($contents === false) {
            continue;
        }
        if (str_contains($contents, $defaultPassword)) {
            $offenders[] = str_replace(MONITORS_BASE_DIR . '/', '', $file);
        }
    }
}
assert_no_default_credentials(
    $offenders === [],
    'default password "' . $defaultPassword . '" must not appear in: ' . implode(', ', $offenders)
);

// ---------------------------------------------------------------------------
// 2. The installer exposes its credential validator even though the test guard
//    returns before any output, session, or DB work happens.
// ---------------------------------------------------------------------------
$installerPath = MONITORS_BASE_DIR . '/public/install.php';
$installerSource = file_get_contents($installerPath);
assert_no_default_credentials($installerSource !== false, 'public/install.php must be readable');
$installerSource = (string) $installerSource;

define('MONITORS_INSTALL_TEST_MODE', true);
require $installerPath;

assert_no_default_credentials(
    function_exists('validateAdminCredentials'),
    'installer must expose validateAdminCredentials() for testing'
);

// ---------------------------------------------------------------------------
// 3. Validation rules: username 3-50 chars of [A-Za-z0-9._-], password >= 12,
//    and the confirmation must match exactly.
// ---------------------------------------------------------------------------
$validPassword = str_repeat('Zx9', 5); // 15 characters
$validErrors = validateAdminCredentials('admin_user', $validPassword, $validPassword);
assert_no_default_credentials($validErrors === [], 'valid credentials must return no errors, got: ' . implode(' | ', $validErrors));

$shortErrors = validateAdminCredentials('admin_user', 'shortpass', 'shortpass');
assert_no_default_credentials($shortErrors !== [], 'password shorter than 12 characters must be rejected');

$mismatchErrors = validateAdminCredentials('admin_user', $validPassword, $validPassword . 'x');
assert_no_default_credentials($mismatchErrors !== [], 'mismatched confirmation must be rejected');

$shortNameErrors = validateAdminCredentials('ab', $validPassword, $validPassword);
assert_no_default_credentials($shortNameErrors !== [], 'username shorter than 3 characters must be rejected');

$badCharsErrors = validateAdminCredentials('bad user', $validPassword, $validPassword);
assert_no_default_credentials($badCharsErrors !== [], 'username with spaces must be rejected');

$longNameErrors = validateAdminCredentials(str_repeat('a', 51), $validPassword, $validPassword);
assert_no_default_credentials($longNameErrors !== [], 'username longer than 50 characters must be rejected');

$paddedErrors = validateAdminCredentials('  admin_user  ', $validPassword, $validPassword);
assert_no_default_credentials($paddedErrors === [], 'surrounding whitespace in the username must be trimmed, got: ' . implode(' | ', $paddedErrors));

// ---------------------------------------------------------------------------
// 4. Static guarantees about the installer form and the seeding SQL.
// ---------------------------------------------------------------------------
assert_no_default_credentials(
    str_contains($installerSource, 'admin_confirm_password'),
    'installer must post an admin_confirm_password field'
);
assert_no_default_credentials(
    str_contains($installerSource, 'admin_username'),
    'installer must post an admin_username field'
);
assert_no_default_credentials(
    str_contains($installerSource, 'minlength="12"'),
    'installer password fields must advertise minlength="12"'
);
assert_no_default_credentials(
    str_contains($installerSource, 'pattern="[A-Za-z0-9._-]{3,50}"'),
    'installer username field must advertise the allowed character pattern'
);
assert_no_default_credentials(
    preg_match('/validateAdminCredentials\(\s*\$data\[.admin_username.\]/', $installerSource) === 1,
    'the installer POST flow must call validateAdminCredentials($data[...admin_username...])'
);
assert_no_default_credentials(
    preg_match("/VALUES\\s*\\(\\s*'admin'/i", $installerSource) !== 1,
    'installer must not insert a hardcoded admin username'
);
assert_no_default_credentials(
    preg_match("/WHERE\\s+username\\s*=\\s*'admin'/i", $installerSource) !== 1,
    'installer must not update a hardcoded admin username'
);
assert_no_default_credentials(
    str_contains($installerSource, 'INSERT INTO app_settings (setting_key, setting_value)'),
    'installer must insert default app_settings rows'
);
assert_no_default_credentials(
    str_contains($installerSource, 'ON DUPLICATE KEY UPDATE setting_key = setting_key'),
    'installer must ignore only duplicate app_settings keys'
);
assert_no_default_credentials(
    preg_match('/ON DUPLICATE KEY UPDATE[^;]*VALUES\\s*\\(/i', $installerSource) !== 1,
    'installer must not use the deprecated VALUES() form in ON DUPLICATE KEY UPDATE'
);
assert_no_default_credentials(
    str_contains($installerSource, "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && !\$installed)"),
    'installer POST writes must stay blocked once the instance is installed'
);
assert_no_default_credentials(
    str_contains($installerSource, 'already installed') || str_contains($installerSource, 'already configured'),
    'installer must show an already-installed message'
);
assert_no_default_credentials(
    str_contains($installerSource, 'SELECT COUNT(*) FROM users'),
    'installer must probe existing users before allowing a fresh install'
);
assert_no_default_credentials(
    preg_match('/function isAlreadyInstalled\(\).*?installerConfigArtifactsExist\(MONITORS_BASE_DIR\)/s', $installerSource) === 1,
    'isAlreadyInstalled() must use installerConfigArtifactsExist(MONITORS_BASE_DIR)'
);

// The target connection (host/name/user from the form) must be probed for
// existing users BEFORE the schema import and before APP_KEY generation.
$targetGuardPos = strpos($installerSource, 'targetDatabaseHasUsers($pdo)');
$schemaImportPos = strpos($installerSource, 'executeSqlFile($pdo, $schemaPath)');
$appKeyPos = strpos($installerSource, "'APP_KEY' => bin2hex(random_bytes(32))");
assert_no_default_credentials(
    $targetGuardPos !== false && $schemaImportPos !== false && $appKeyPos !== false,
    'installer must contain the target-DB users guard, the schema import, and APP_KEY generation'
);
assert_no_default_credentials(
    $targetGuardPos < $schemaImportPos && $targetGuardPos < $appKeyPos,
    'the target-DB users guard must run before executeSqlFile() and before APP_KEY generation'
);

// Exactly one admin provisioning path (no duplicate insert in the seed helper).
assert_no_default_credentials(
    substr_count($installerSource, 'INSERT INTO users') === 1,
    'installer must have exactly one admin provisioning INSERT INTO users'
);
assert_no_default_credentials(
    str_contains($installerSource, 'DELETE FROM users WHERE username = :username'),
    'installer must compensating-delete the admin row created by a failed attempt'
);

// ---------------------------------------------------------------------------
// 5. Review focus: a leftover config/local.php.bak means "already installed".
//    Exercised through the pure helper against a throwaway temp directory, so a
//    real config/local.php.bak is never created, read, or deleted.
// ---------------------------------------------------------------------------
$tempBase = sys_get_temp_dir() . '/monitors_install_artifacts_' . bin2hex(random_bytes(6));
$tempConfigDir = $tempBase . '/config';
assert_no_default_credentials(
    mkdir($tempConfigDir, 0700, true),
    'test must create a temporary config directory'
);
try {
    assert_no_default_credentials(
        installerConfigArtifactsExist($tempBase) === false,
        'a base dir with neither local.php nor local.php.bak must report not installed'
    );

    assert_no_default_credentials(
        file_put_contents($tempConfigDir . '/local.php.bak', "<?php\nreturn ['DB_NAME' => 'monitors'];\n") !== false,
        'test must be able to create a temporary config/local.php.bak'
    );
    assert_no_default_credentials(
        installerConfigArtifactsExist($tempBase) === true,
        'a local.php.bak must report the instance as already installed'
    );

    assert_no_default_credentials(@unlink($tempConfigDir . '/local.php.bak'), 'test must remove its temporary .bak');
    assert_no_default_credentials(
        installerConfigArtifactsExist($tempBase) === false,
        'removing the .bak must report not installed again'
    );

    assert_no_default_credentials(
        file_put_contents($tempConfigDir . '/local.php', "<?php\nreturn ['DB_NAME' => 'monitors'];\n") !== false,
        'test must be able to create a temporary config/local.php'
    );
    assert_no_default_credentials(
        installerConfigArtifactsExist($tempBase) === true,
        'a local.php must report the instance as already installed'
    );
} finally {
    @unlink($tempConfigDir . '/local.php');
    @unlink($tempConfigDir . '/local.php.bak');
    @rmdir($tempConfigDir);
    @rmdir($tempBase);
}

echo "no_default_credentials_test passed\n";
