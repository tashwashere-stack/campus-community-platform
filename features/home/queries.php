<?php
/**
 * features/home/queries.php
 * -------------------------
 * Raw SQL for the numbers on the homepage. Read-only; values go in as ?.
 */

declare(strict_types=1);

final class HomeQueries
{
    /**
     * Public numbers about the platform, in ONE query.
     *
     * Each (SELECT COUNT(*) ...) is a scalar sub-query returning one number,
     * so the result is a single row such as
     *     ['campus_areas' => 122, 'approved_sellers' => 1, ...]
     * pending_sellers is fetched here too but only SHOWN to admins.
     */
    public static function getPlatformSummary(PDO $db): array
    {
        $sql = "
            SELECT
                (SELECT COUNT(*) FROM campus_area)                       AS campus_areas,
                (SELECT COUNT(*) FROM pickup_point)                      AS pickup_points,
                (SELECT COUNT(*) FROM seller_profile
                  WHERE approval_status = 'Approved')                    AS approved_sellers,
                (SELECT COUNT(*) FROM food_category)                     AS food_categories,
                (SELECT COUNT(*) FROM issue_category)                    AS issue_categories,
                (SELECT COUNT(*) FROM seller_profile
                  WHERE approval_status = 'Pending')                     AS pending_sellers
        ";
        return run($db, $sql)->fetch();
    }

    /**
     * The signed-in user's seller application status ('Pending', 'Approved',
     * 'Rejected'), or null if they have never applied.
     */
    public static function getMySellerStatus(PDO $db, int $userId): ?string
    {
        $sql = "
            SELECT approval_status
            FROM seller_profile
            WHERE user_id = ?
        ";
        $status = run($db, $sql, [$userId])->fetchColumn();
        return $status === false ? null : $status;
    }

    /**
     * Campus areas grouped by building, e.g.
     *     Main Building  | 116 areas | 2 pickup points
     *     Annex Building |   6 areas | 1 pickup point
     *
     * Area names look like "Main Building / Floor 5 / Zone C", so
     * SUBSTRING_INDEX(area_name, ' / ', 1) takes the text before the first
     * " / ", which is the building name.
     * LEFT JOIN pickup_point keeps areas with no pickup point (counted as 0).
     * COUNT(DISTINCT a.area_id) counts each area once even if it has several
     * pickup points. ORDER BY MIN(area_id) lists buildings in insert order.
     */
    public static function listBuildings(PDO $db): array
    {
        $sql = "
            SELECT SUBSTRING_INDEX(a.area_name, ' / ', 1) AS building,
                   COUNT(DISTINCT a.area_id)              AS areas,
                   COUNT(p.pickup_id)                     AS pickup_points
            FROM campus_area a
            LEFT JOIN pickup_point p ON p.area_id = a.area_id
            GROUP BY building
            ORDER BY MIN(a.area_id)
        ";
        return run($db, $sql)->fetchAll();
    }
}
