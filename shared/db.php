<?php
/**
 * shared/db.php
 * -------------
 * One PDO connection to MySQL per request, plus a transaction() helper.
 *
 * Rules used across the project:
 *   * Every query is a PREPARED STATEMENT with ? placeholders; values are
 *     passed to execute() separately and never glued into the SQL text,
 *     which is what prevents SQL injection.
 *   * ATTR_EMULATE_PREPARES = false makes MySQL itself prepare the
 *     statement (real server-side placeholders, not PHP string escaping).
 *   * No ORM and no query builder: each feature's queries.php holds plain SQL.
 */

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    // Connect through the local socket when one is configured, else TCP.
    $dsn = config('db_socket') !== ''
        ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', config('db_socket'), config('db_name'))
        : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                  config('db_host'), config('db_port'), config('db_name'));

    $pdo = new PDO($dsn, config('db_user'), config('db_password'), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,  // SQL errors throw PDOException
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,        // rows come back as ['column' => value]
        PDO::ATTR_EMULATE_PREPARES   => false,                   // real server-side prepared statements
    ]);

    // Make MySQL's NOW() and DEFAULT CURRENT_TIMESTAMP use the app's time
    // zone, e.g. '+06:00' for Asia/Dhaka, so stored times match PHP's clock.
    $offset = (new DateTimeImmutable('now', new DateTimeZone(config('timezone'))))->format('P');
    $pdo->prepare('SET time_zone = ?')->execute([$offset]);

    return $pdo;
}

/**
 * Run $work inside ONE transaction:
 *
 *     START TRANSACTION
 *       ... every query $work runs ...
 *     COMMIT                 -- or ROLLBACK if anything throws
 *
 * $work receives the PDO connection; whatever it returns is returned here.
 */
function transaction(callable $work): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $work($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/** Prepare + execute in one call: run($db, 'SELECT ... WHERE id = ?', [$id]). */
function run(PDO $db, string $sql, array $params = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement;
}

/** True when a PDOException is MySQL error 1062 "Duplicate entry" (a UNIQUE clash). */
function is_duplicate_key(PDOException $error): bool
{
    return ($error->errorInfo[1] ?? null) === 1062;
}
