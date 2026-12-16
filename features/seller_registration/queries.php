<?php
/**
 * features/seller_registration/queries.php
 * ----------------------------------------
 * Raw SQL for SELLER_PROFILE (USER 1:1 SELLER_PROFILE) and for granting /
 * revoking the 'seller' role in HAS_ROLE.
 *
 * Approval_Status moves between three values (enforced by a CHECK constraint):
 *     'Pending'  -> 'Approved'  or  'Rejected'
 * A rejected user may re-apply, which UPDATES their single existing row back
 * to 'Pending' (we never insert a second row, so the 1:1 rule always holds).
 */

declare(strict_types=1);

final class SellerQueries
{
    // -----------------------------------------------------------------------
    // Applicant side
    // -----------------------------------------------------------------------

    /** The user's seller application, or null if they never applied. */
    public static function getApplicationByUser(PDO $db, int $userId): ?array
    {
        $sql = "
            SELECT seller_id, user_id, applied_at, approval_status, description
            FROM seller_profile
            WHERE user_id = ?
        ";
        $row = run($db, $sql, [$userId])->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Insert a NEW seller application with status 'Pending'.
     *
     * applied_at is filled by the column DEFAULT CURRENT_TIMESTAMP.
     * The UNIQUE constraint on seller_profile.user_id makes MySQL reject a
     * second application from the same user (error 1062, "Duplicate entry").
     */
    public static function createApplication(PDO $db, int $userId, string $description): int
    {
        $sql = "
            INSERT INTO seller_profile (user_id, description, approval_status)
            VALUES (?, ?, 'Pending')
        ";
        run($db, $sql, [$userId, $description]);
        return (int) $db->lastInsertId();
    }

    /**
     * Re-apply after a rejection: reuse the SAME row, set it back to 'Pending'
     * and record a new application date.
     *
     * The `AND approval_status = 'Rejected'` condition means this only changes
     * rejected applications; for any other status 0 rows change. Returns the
     * number of rows changed (1 or 0).
     */
    public static function resubmitRejectedApplication(PDO $db, int $userId, string $description): int
    {
        $sql = "
            UPDATE seller_profile
            SET description     = ?,
                approval_status = 'Pending',
                applied_at      = NOW()
            WHERE user_id = ?
              AND approval_status = 'Rejected'
        ";
        return run($db, $sql, [$description, $userId])->rowCount();
    }

    // -----------------------------------------------------------------------
    // Admin side
    // -----------------------------------------------------------------------

    /**
     * All applications with the applicant's name and contact details.
     *
     * JOIN users: seller_profile only stores user_id, so we join to USERS to
     * show who applied. Pending applications come first, oldest first, so the
     * admin works through them in order. (approval_status = 'Pending') is 1
     * for pending rows and 0 otherwise, so DESC puts them on top.
     */
    public static function listApplications(PDO $db, ?string $status = null): array
    {
        $baseSql = "
            SELECT sp.seller_id, sp.user_id, sp.applied_at, sp.approval_status,
                   sp.description, u.full_name, u.email, u.phone
            FROM seller_profile sp
            JOIN users u ON u.user_id = sp.user_id
        ";
        $orderSql = "
            ORDER BY (sp.approval_status = 'Pending') DESC, sp.applied_at ASC
        ";
        if ($status !== null) {
            // Only one status, e.g. 'Pending' (still a ? parameter).
            return run($db, $baseSql . " WHERE sp.approval_status = ? " . $orderSql, [$status])->fetchAll();
        }
        return run($db, $baseSql . $orderSql)->fetchAll();
    }

    /** How many applications are in each status, e.g. ['Pending' => 2, ...]. */
    public static function countByStatus(PDO $db): array
    {
        $sql = "
            SELECT approval_status, COUNT(*) AS total
            FROM seller_profile
            GROUP BY approval_status
        ";
        // FETCH_KEY_PAIR turns rows (status, total) into ['Pending' => 2, ...].
        return run($db, $sql)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * Read one application and LOCK its row until the transaction ends.
     *
     * FOR UPDATE stops two admins from approving and rejecting the same
     * application at the same moment: the second one waits for the first.
     */
    public static function lockApplication(PDO $db, int $sellerId): ?array
    {
        $sql = "
            SELECT seller_id, user_id, approval_status
            FROM seller_profile
            WHERE seller_id = ?
            FOR UPDATE
        ";
        $row = run($db, $sql, [$sellerId])->fetch();
        return $row === false ? null : $row;
    }

    /** Change Approval_Status to 'Approved' or 'Rejected'. */
    public static function setApprovalStatus(PDO $db, int $sellerId, string $newStatus): void
    {
        $sql = "
            UPDATE seller_profile
            SET approval_status = ?
            WHERE seller_id = ?
        ";
        run($db, $sql, [$newStatus, $sellerId]);
    }

    /**
     * Add the 'seller' role to the user in HAS_ROLE.
     *
     * INSERT ... SELECT finds the role_id of 'seller' in ROLE.
     * ON DUPLICATE KEY UPDATE (no real change): no error if they somehow
     * already have it.
     */
    public static function grantSellerRole(PDO $db, int $userId): void
    {
        $sql = "
            INSERT INTO has_role (user_id, role_id)
            SELECT ?, r.role_id
            FROM role r
            WHERE r.role_name = 'seller'
            ON DUPLICATE KEY UPDATE user_id = has_role.user_id
        ";
        run($db, $sql, [$userId]);
    }

    /**
     * Remove the 'seller' role (used when an application is rejected,
     * including an admin reversing an earlier approval).
     *
     * The sub-query turns the role name 'seller' into its role_id.
     */
    public static function revokeSellerRole(PDO $db, int $userId): void
    {
        $sql = "
            DELETE FROM has_role
            WHERE user_id = ?
              AND role_id = (SELECT role_id FROM role WHERE role_name = 'seller')
        ";
        run($db, $sql, [$userId]);
    }
}
