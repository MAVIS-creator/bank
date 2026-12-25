<?php

declare(strict_types=1);

/**
 * CampusCart Database Installer / Resetter (CLI only)
 * Usage: php database/install.php [--no-seed]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/src/Core/Env.php';
$config = require dirname(__DIR__) . '/config/config.php';

$db = $config['db'];
$noSeed = in_array('--no-seed', $argv, true);

try {
    $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', $db['host'], $db['port'], $db['charset']);
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $db['name']);
    if ($dbName === '') {
        throw new RuntimeException('Invalid database name in configuration.');
    }

    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `{$dbName}`");

    $runSqlFile = static function (PDO $pdo, string $path, string $targetDb): void {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException("Unable to read SQL file: {$path}");
        }
        // Rewrite default database name to configured database name
        $sql = preg_replace('/CREATE DATABASE IF NOT EXISTS `campuscart`.*?;/is', '', $sql) ?? $sql;
        $sql = preg_replace('/USE\s+`campuscart`\s*;/i', "USE `{$targetDb}`;", $sql) ?? $sql;

        // Strip single-line comments and split on statement boundaries
        $lines = preg_split('/\R/', $sql) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*--/', $line)) {
                continue;
            }
            $clean[] = $line;
        }
        $statements = array_filter(
            array_map('trim', explode(";\n", implode("\n", $clean))),
            static fn(string $s): bool => $s !== '' && $s !== ';'
        );

        foreach ($statements as $statement) {
            $statement = rtrim($statement, "; \t\n\r");
            if ($statement === '') {
                continue;
            }
            $pdo->exec($statement);
        }
    };

    echo "Applying schema to `{$dbName}`...\n";
    $runSqlFile($pdo, __DIR__ . '/schema.sql', $dbName);
    echo "Schema applied successfully.\n";

    if (!$noSeed) {
        echo "Seeding sample products and classroom test accounts...\n";
        $runSqlFile($pdo, __DIR__ . '/seed.sql', $dbName);
        echo "Seed data applied successfully.\n";
    }

    echo "\nCampusCart database ready!\n";
    echo "Demo accounts:\n";
    echo "  Admin:      admin@campuscart.test / Admin1234!\n";
    echo "  Customer 1: student@example.test  / Student1234! (Acct: 2026000002, PIN: 1234)\n";
    echo "  Customer 2: ada@example.test      / Student1234! (Acct: 2026000003, PIN: 1234)\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Installation failed: " . $e->getMessage() . "\n");
    exit(1);
}
