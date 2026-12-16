<?php
/**
 * db/init_db.php — (re)build the database from db/schema.sql.
 *
 *     php db/init_db.php
 *
 * WARNING: drops and recreates every table, so all data is lost.
 * Uses the database named in config.local.php (or CAMPUS_DB_NAME).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/shared/bootstrap.php';

/**
 * Split schema.sql into single statements: drop whole-line "--" comments,
 * then cut at each ";" that ends a line. (schema.sql keeps every ";" at the
 * end of a line and never inside a string, so this is enough.)
 */
function schema_statements(string $file): array
{
    $lines = array_filter(
        explode("\n", file_get_contents($file)),
        fn (string $line): bool => !str_starts_with(ltrim($line), '--')
    );
    $parts = preg_split('/;\s*(\n|$)/', implode("\n", $lines));
    return array_values(array_filter(array_map('trim', $parts), fn (string $sql): bool => $sql !== ''));
}

$statements = schema_statements(__DIR__ . '/schema.sql');
foreach ($statements as $sql) {
    db()->exec($sql);  // fixed SQL from our own file: no user input involved
}

$tables = (int) db()->query(
    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
)->fetchColumn();
printf("Database %s ready: %d statements run, %d tables.\n", config('db_name'), count($statements), $tables);
