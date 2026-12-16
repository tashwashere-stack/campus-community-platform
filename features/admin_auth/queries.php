<?php
/**
 * features/admin_auth/queries.php
 * -------------------------------
 * Raw SQL that verifies roles in HAS_ROLE + ROLE, plus the numbers shown on
 * the admin portal. All values go in as ? parameters.
 */

declare(strict_types=1);

final class AdminQueries
{
    /**
     * True if this user holds this role (e.g. 'admin').
     *
     * EXISTS (...) stops at the first matching row and returns 1 or 0.
     * The JOIN turns HAS_ROLE's role_id into ROLE's readable role_name, so the
     * check is written with the role NAME and never depends on a hard-coded id.
     */
    public static function userHasRole(PDO $db, int $userId, string $roleName): bool
    {
        $sql = "
            SELECT EXISTS (
                SELECT 1
                FROM has_role hr
                JOIN role r ON r.role_id = hr.role_id
                WHERE hr.user_id  = ?
                  AND r.role_name = ?
            ) AS has_role
        ";
        return (bool) run($db, $sql, [$userId, $roleName])->fetchColumn();
    }

    /**
     * Headline numbers for the admin portal, in ONE query.
     * Each (SELECT COUNT(*) ...) is a scalar sub-query that returns one number.
     */
    public static function getPortalCounts(PDO $db): array
    {
        $sql = "
            SELECT
                (SELECT COUNT(*) FROM users)                                 AS total_users,
                (SELECT COUNT(*) FROM seller_profile
                  WHERE approval_status = 'Pending')                         AS pending_sellers,
                (SELECT COUNT(*) FROM seller_profile
                  WHERE approval_status = 'Approved')                        AS approved_sellers,
                (SELECT COUNT(*) FROM campus_area)                           AS campus_areas
        ";
        return run($db, $sql)->fetch();
    }

    /**
     * How many users hold each role.
     *
     * LEFT JOIN from ROLE so a role with nobody in it still appears with 0.
     * COUNT(hr.user_id) counts only real matches (it ignores the NULLs that
     * the LEFT JOIN creates for an empty role).
     */
    public static function countUsersPerRole(PDO $db): array
    {
        $sql = "
            SELECT r.role_name, COUNT(hr.user_id) AS total
            FROM role r
            LEFT JOIN has_role hr ON hr.role_id = r.role_id
            GROUP BY r.role_id, r.role_name
            ORDER BY r.role_name
        ";
        return run($db, $sql)->fetchAll();
    }

    /** Everyone who currently has the 'admin' role (shown on the portal). */
    public static function listAdmins(PDO $db): array
    {
        $sql = "
            SELECT u.user_id, u.full_name, u.email
            FROM users u
            JOIN has_role hr ON hr.user_id = u.user_id
            JOIN role r      ON r.role_id  = hr.role_id
            WHERE r.role_name = 'admin'
            ORDER BY u.full_name
        ";
        return run($db, $sql)->fetchAll();
    }
}
