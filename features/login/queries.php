<?php
/**
 * features/login/queries.php
 * --------------------------
 * Raw SQL for the USERS, ROLE and HAS_ROLE tables, plus LOGIN_ATTEMPT
 * (sign-in rate limiting).
 *
 * Every method receives an open connection ($db) from transaction(), so the
 * router decides which queries belong together in one transaction. Values
 * are ALWAYS passed as ? parameters, never pasted into the SQL string, which
 * prevents SQL injection.
 */

declare(strict_types=1);

final class LoginQueries
{
    /**
     * Fetch one user for the login check: their password HASH plus all their
     * role names, in a single query.
     *
     * How it works:
     *   * LEFT JOIN has_role / role: keep the user even if they have no roles.
     *   * GROUP_CONCAT(r.role_name ...): join every matching role name into
     *     one text value, e.g. 'admin,student'. PHP splits it into a list.
     *     GROUP_CONCAT skips the NULL the LEFT JOIN gives a user with no roles.
     *   * GROUP BY u.user_id: one result row per user.
     */
    public static function findUserWithRolesByEmail(PDO $db, string $email): ?array
    {
        $sql = "
            SELECT u.user_id,
                   u.full_name,
                   u.email,
                   u.password,
                   GROUP_CONCAT(r.role_name ORDER BY r.role_name SEPARATOR ',') AS roles
            FROM users u
            LEFT JOIN has_role hr ON hr.user_id = u.user_id
            LEFT JOIN role r      ON r.role_id  = hr.role_id
            WHERE u.email = ?
            GROUP BY u.user_id
        ";
        $row = run($db, $sql, [$email])->fetch();
        if ($row === false) {
            return null;
        }
        $row['roles'] = $row['roles'] === null ? [] : explode(',', $row['roles']);
        return $row;
    }

    /** One user's profile by id (used on every request by current_user()). */
    public static function findUserById(PDO $db, int $userId): ?array
    {
        $sql = "
            SELECT user_id, full_name, email, phone, created_at
            FROM users
            WHERE user_id = ?
        ";
        $row = run($db, $sql, [$userId])->fetch();
        return $row === false ? null : $row;
    }

    /**
     * The user's role names, e.g. ['admin', 'student'].
     *
     * HAS_ROLE only stores (user_id, role_id) pairs, so we JOIN to ROLE to
     * turn each role_id into its readable role_name.
     */
    public static function getUserRoles(PDO $db, int $userId): array
    {
        $sql = "
            SELECT r.role_name
            FROM has_role hr
            JOIN role r ON r.role_id = hr.role_id
            WHERE hr.user_id = ?
            ORDER BY r.role_name
        ";
        return run($db, $sql, [$userId])->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Which of these emails have an account? Used to show the demo-account
     * hint only when the seed users really exist.
     *
     * IN (?, ?, ?): one ? per email, built from the COUNT of emails only, so
     * every email still travels as a separate parameter.
     */
    public static function findExistingEmails(PDO $db, array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($emails), '?'));
        $sql = "SELECT email FROM users WHERE email IN ({$placeholders})";
        return run($db, $sql, array_values($emails))->fetchAll(PDO::FETCH_COLUMN);
    }

    /** True if an account already uses this email (emails are UNIQUE). */
    public static function emailExists(PDO $db, string $email): bool
    {
        return run($db, "SELECT 1 FROM users WHERE email = ?", [$email])->fetch() !== false;
    }

    /**
     * Insert a new USER row and return its generated user_id.
     *
     * $passwordHash is the bcrypt hash; the plain password never reaches SQL.
     * created_at is filled in by the column DEFAULT CURRENT_TIMESTAMP.
     * lastInsertId() returns the AUTO_INCREMENT id MySQL just generated.
     */
    public static function createUser(PDO $db, string $fullName, string $email,
                                      ?string $phone, string $passwordHash): int
    {
        $sql = "
            INSERT INTO users (full_name, email, phone, password)
            VALUES (?, ?, ?, ?)
        ";
        run($db, $sql, [$fullName, $email, $phone, $passwordHash]);
        return (int) $db->lastInsertId();
    }

    /**
     * Give a user a role by its NAME (e.g. 'student').
     *
     * INSERT ... SELECT looks up the role_id from ROLE in the same statement.
     * ON DUPLICATE KEY UPDATE with an unchanged value: if the user already has
     * this role, the (user_id, role_id) primary key would clash, so nothing
     * happens instead of an error.
     */
    public static function assignRole(PDO $db, int $userId, string $roleName): void
    {
        $sql = "
            INSERT INTO has_role (user_id, role_id)
            SELECT ?, r.role_id
            FROM role r
            WHERE r.role_name = ?
            ON DUPLICATE KEY UPDATE user_id = has_role.user_id
        ";
        run($db, $sql, [$userId, $roleName]);
    }

    // -----------------------------------------------------------------------
    // Login rate limiting (table: login_attempt)
    // -----------------------------------------------------------------------

    /**
     * Failed sign-ins for this email in the last $minutes, counting only those
     * AFTER its most recent successful sign-in (a correct password resets it).
     *
     * NOW(6) - INTERVAL ? MINUTE is "that many minutes ago".
     * The sub-query finds the last success; COALESCE(..., '1000-01-01') means
     * "no success yet", so every failure in the window counts.
     */
    public static function countRecentFailuresForEmail(PDO $db, string $email, int $minutes): int
    {
        $sql = "
            SELECT COUNT(*)
            FROM login_attempt
            WHERE email = ?
              AND succeeded = FALSE
              AND attempted_at > NOW(6) - INTERVAL ? MINUTE
              AND attempted_at > COALESCE(
                    (SELECT MAX(attempted_at) FROM login_attempt
                     WHERE email = ? AND succeeded = TRUE),
                    '1000-01-01')
        ";
        return (int) run($db, $sql, [$email, $minutes, $email])->fetchColumn();
    }

    /** Failed sign-ins from this IP address (any email) in the last $minutes. */
    public static function countRecentFailuresForIp(PDO $db, string $ipAddress, int $minutes): int
    {
        $sql = "
            SELECT COUNT(*)
            FROM login_attempt
            WHERE ip_address = ?
              AND succeeded = FALSE
              AND attempted_at > NOW(6) - INTERVAL ? MINUTE
        ";
        return (int) run($db, $sql, [$ipAddress, $minutes])->fetchColumn();
    }

    /** Log one sign-in attempt (attempted_at defaults to now). */
    public static function recordLoginAttempt(PDO $db, string $email, string $ipAddress, bool $succeeded): void
    {
        $sql = "
            INSERT INTO login_attempt (email, ip_address, succeeded)
            VALUES (?, ?, ?)
        ";
        run($db, $sql, [$email, $ipAddress, (int) $succeeded]);
    }
}
