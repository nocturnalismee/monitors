<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/bootstrap.php';

function test_db_guard(): void
{
    $name = DB_NAME;
    $override = getenv('MONITORS_TEST_DB_NAME');
    $expected = is_string($override) && $override !== '' ? $override : 'monitors_test';
    if ($name !== $expected) {
        fwrite(STDERR, "REFUSE: DB_NAME={$name} is not a test database\n");
        exit(1);
    }
}

function test_db(): PDO
{
    try {
        $pdo = db();
        $pdo->query('SELECT 1');
    } catch (Throwable $e) {
        echo "SKIP database test: {$e->getMessage()}\n";
        exit(0);
    }

    test_db_guard();

    return $pdo;
}

function test_db_connection(): PDO
{
    test_db_guard();

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
