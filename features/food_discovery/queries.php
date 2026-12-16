<?php
/**
 * features/food_discovery/queries.php
 * -----------------------------------
 * Raw SQL for browsing CampusBites food: DAILY_LISTING joined with
 * MENU_ITEM, FOOD_CATEGORY, SELLER_PROFILE, USERS, PICKUP_POINT and
 * CAMPUS_AREA; allergen tags from FILTERS + ALLERGEN; and each user's own
 * allergies in HAS_ALLERGY.
 *
 * A listing is OPEN (shown on /food) when all three hold:
 *   * its seller's application is 'Approved',
 *   * available_quantity > 0,
 *   * its cut-off is still ahead: TIMESTAMP(listing_date, order_cutoff_time)
 *     > NOW(). order_cutoff_time is a TIME, so it is joined to listing_date
 *     to make the full moment before comparing it with NOW().
 *
 * Every value goes in as a ? parameter. listOpenListings() adds optional
 * WHERE lines, but each line is fixed SQL text; only ? values change.
 */

declare(strict_types=1);

final class FoodDiscoveryQueries
{
    /**
     * The columns and joins shared by the list and the detail page.
     *
     * Allergen names: a scalar sub-query GROUP_CONCATs the item's allergens
     * from FILTERS + ALLERGEN into one text value ('Dairy,Eggs'), split in PHP.
     * matches_my_allergies: EXISTS is 1 when any of the item's allergens is
     * also in the user's HAS_ALLERGY rows (user id 0 = nobody, always 0).
     * first_photo_id: the dish's oldest photo in MENU_ITEM_IMAGE (null = none).
     */
    private const LISTING_SELECT = "
        SELECT dl.listing_id, dl.listing_date, dl.order_cutoff_time,
               TIMESTAMP(dl.listing_date, dl.order_cutoff_time) AS cutoff_at,
               dl.unit_price, dl.available_quantity,
               mi.item_id, mi.item_name, mi.description,
               fc.category_id, fc.category_name,
               sp.seller_id, sp.description AS seller_description, u.full_name AS seller_name,
               pp.pickup_id, pp.location_name, pp.description AS pickup_description,
               ca.area_id, ca.area_name,
               (SELECT GROUP_CONCAT(a.allergen_name ORDER BY a.allergen_name SEPARATOR ',')
                FROM filters f
                JOIN allergen a ON a.allergen_id = f.allergen_id
                WHERE f.item_id = mi.item_id) AS allergens,
               EXISTS (SELECT 1
                       FROM filters f
                       JOIN has_allergy ha ON ha.allergen_id = f.allergen_id
                       WHERE f.item_id = mi.item_id
                         AND ha.user_id = ?) AS matches_my_allergies,
               (SELECT MIN(img.image_id) FROM menu_item_image img WHERE img.item_id = mi.item_id) AS first_photo_id,
               (dl.available_quantity > 0
                AND TIMESTAMP(dl.listing_date, dl.order_cutoff_time) > NOW()) AS is_open
        FROM daily_listing dl
        JOIN menu_item mi      ON mi.item_id     = dl.item_id
        JOIN food_category fc  ON fc.category_id = mi.category_id
        JOIN seller_profile sp ON sp.seller_id   = mi.seller_id
        JOIN users u           ON u.user_id      = sp.user_id
        JOIN pickup_point pp   ON pp.pickup_id   = dl.pickup_id
        JOIN campus_area ca    ON ca.area_id     = pp.area_id
        WHERE sp.approval_status = 'Approved'
    ";

    /**
     * Open listings, soonest cut-off first, narrowed by any combination of:
     *   keyword (part of item_name), category_id, seller_id, pickup_id,
     *   area_id (of the pickup point), min_price / max_price (unit_price),
     *   hide_allergens (drop dishes with ANY of the user's allergens).
     *
     * $filters holds already-validated values (null = not filtering).
     * Each active filter appends one fixed "AND ... ?" line and its value.
     */
    public static function listOpenListings(PDO $db, array $filters, ?int $userId): array
    {
        $sql = self::LISTING_SELECT . "
              AND dl.available_quantity > 0
              AND TIMESTAMP(dl.listing_date, dl.order_cutoff_time) > NOW()
        ";
        $params = [$userId ?? 0];

        // LIKE with the keyword in the middle. % and _ typed by the visitor
        // are escaped so they match literally (backslash is LIKE's escape).
        if ($filters['keyword'] !== null) {
            $sql .= " AND mi.item_name LIKE CONCAT('%', ?, '%')";
            $params[] = addcslashes($filters['keyword'], '%_\\');
        }
        if ($filters['category_id'] !== null) {
            $sql .= " AND mi.category_id = ?";
            $params[] = $filters['category_id'];
        }
        if ($filters['seller_id'] !== null) {
            $sql .= " AND sp.seller_id = ?";
            $params[] = $filters['seller_id'];
        }
        if ($filters['pickup_id'] !== null) {
            $sql .= " AND dl.pickup_id = ?";
            $params[] = $filters['pickup_id'];
        }
        if ($filters['area_id'] !== null) {
            $sql .= " AND pp.area_id = ?";
            $params[] = $filters['area_id'];
        }
        if ($filters['min_price'] !== null) {
            $sql .= " AND dl.unit_price >= ?";
            $params[] = $filters['min_price'];
        }
        if ($filters['max_price'] !== null) {
            $sql .= " AND dl.unit_price <= ?";
            $params[] = $filters['max_price'];
        }
        // Allergen-safe browsing: keep a dish only if NO allergen tag of it
        // (FILTERS) is one of this user's allergies (HAS_ALLERGY).
        if ($filters['hide_allergens'] && $userId !== null) {
            $sql .= "
              AND NOT EXISTS (SELECT 1
                              FROM filters f
                              JOIN has_allergy ha ON ha.allergen_id = f.allergen_id
                              WHERE f.item_id = mi.item_id
                                AND ha.user_id = ?)";
            $params[] = $userId;
        }

        $sql .= " ORDER BY cutoff_at ASC, mi.item_name ASC";
        return array_map([self::class, 'withAllergenList'], run($db, $sql, $params)->fetchAll());
    }

    /**
     * One listing by id with everything the detail page shows, or null.
     * Closed or sold-out listings are returned too (is_open = 0) so an old
     * link still explains itself; listings of non-approved sellers are not.
     */
    public static function findListing(PDO $db, int $listingId, ?int $userId): ?array
    {
        $sql = self::LISTING_SELECT . " AND dl.listing_id = ?";
        $row = run($db, $sql, [$userId ?? 0, $listingId])->fetch();
        return $row === false ? null : self::withAllergenList($row);
    }

    /** The ids of a dish's photos, oldest first (served by GET /menu/photos/{id}). */
    public static function listPhotoIds(PDO $db, int $itemId): array
    {
        $sql = "SELECT image_id FROM menu_item_image WHERE item_id = ? ORDER BY image_id";
        return array_map('intval', run($db, $sql, [$itemId])->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Turn the GROUP_CONCAT text 'Dairy,Eggs' into ['Dairy', 'Eggs']. */
    private static function withAllergenList(array $row): array
    {
        $row['allergens'] = $row['allergens'] === null ? [] : explode(',', $row['allergens']);
        return $row;
    }

    // -----------------------------------------------------------------------
    // Filter dropdowns
    // -----------------------------------------------------------------------

    /** Every food category, alphabetical. */
    public static function listCategories(PDO $db): array
    {
        $sql = "SELECT category_id, category_name FROM food_category ORDER BY category_name";
        return run($db, $sql)->fetchAll();
    }

    /** Approved sellers (SELLER_PROFILE joined to USERS for the name). */
    public static function listApprovedSellers(PDO $db): array
    {
        $sql = "
            SELECT sp.seller_id, u.full_name
            FROM seller_profile sp
            JOIN users u ON u.user_id = sp.user_id
            WHERE sp.approval_status = 'Approved'
            ORDER BY u.full_name
        ";
        return run($db, $sql)->fetchAll();
    }

    /** Every pickup point with the campus area it sits in. */
    public static function listPickupPoints(PDO $db): array
    {
        $sql = "
            SELECT pp.pickup_id, pp.location_name, ca.area_name
            FROM pickup_point pp
            JOIN campus_area ca ON ca.area_id = pp.area_id
            ORDER BY pp.location_name
        ";
        return run($db, $sql)->fetchAll();
    }

    /**
     * Campus areas that contain at least one pickup point (EXISTS), in
     * walking order. Food is collected only at pickup points, so the other
     * 119 areas could never match and are left out of the dropdown.
     */
    public static function listPickupAreas(PDO $db): array
    {
        $sql = "
            SELECT ca.area_id, ca.area_name
            FROM campus_area ca
            WHERE EXISTS (SELECT 1 FROM pickup_point pp WHERE pp.area_id = ca.area_id)
            ORDER BY ca.area_id
        ";
        return run($db, $sql)->fetchAll();
    }

    /** Every allergen, alphabetical (the allergy checkboxes). */
    public static function listAllergens(PDO $db): array
    {
        $sql = "SELECT allergen_id, allergen_name FROM allergen ORDER BY allergen_name";
        return run($db, $sql)->fetchAll();
    }

    // -----------------------------------------------------------------------
    // The user's allergies (HAS_ALLERGY)
    // -----------------------------------------------------------------------

    /** The allergen ids this user has saved, e.g. [2, 4]. */
    public static function getUserAllergenIds(PDO $db, int $userId): array
    {
        $sql = "SELECT allergen_id FROM has_allergy WHERE user_id = ? ORDER BY allergen_id";
        return array_map('intval', run($db, $sql, [$userId])->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Replace the user's allergies with $allergenIds (already validated).
     * Call inside transaction(): the DELETE and the INSERTs then commit
     * together, so a failure never leaves the list half-saved.
     */
    public static function replaceUserAllergies(PDO $db, int $userId, array $allergenIds): void
    {
        // Remove every saved allergy of this user...
        run($db, "DELETE FROM has_allergy WHERE user_id = ?", [$userId]);

        // ...then add one row per chosen allergen.
        $insert = "INSERT INTO has_allergy (user_id, allergen_id) VALUES (?, ?)";
        foreach ($allergenIds as $allergenId) {
            run($db, $insert, [$userId, $allergenId]);
        }
    }
}
