<?php
/**
 * features/menu_management/queries.php
 * ------------------------------------
 * Raw SQL for an approved seller's own MENU_ITEM rows (with their allergen
 * tags in FILTERS) and their DAILY_LISTING rows.
 *
 * Ownership: every read or write of an item or a listing is scoped to the
 * seller in SQL ("... AND seller_id = ?"), so one seller can never see or
 * change another seller's rows, even by typing another id into a URL.
 *
 * Every value goes in as a ? parameter. The only SQL built from pieces is
 * the IN (?, ?, ?) list in countExistingAllergens(): one ? per id.
 */

declare(strict_types=1);

final class MenuQueries
{
    // -----------------------------------------------------------------------
    // The seller and the form options
    // -----------------------------------------------------------------------

    /**
     * The user's seller profile, only if it is Approved (null otherwise).
     * The seller ROLE alone is not enough: this checks the application too.
     */
    public static function findApprovedSeller(PDO $db, int $userId): ?array
    {
        $sql = "
            SELECT seller_id, description, approval_status
            FROM seller_profile
            WHERE user_id = ?
              AND approval_status = 'Approved'
        ";
        $row = run($db, $sql, [$userId])->fetch();
        return $row === false ? null : $row;
    }

    /** Every food category, alphabetical (the category dropdown). */
    public static function listCategories(PDO $db): array
    {
        return run($db, "SELECT category_id, category_name FROM food_category ORDER BY category_name")->fetchAll();
    }

    /** Every allergen, alphabetical (the allergen checkboxes). */
    public static function listAllergens(PDO $db): array
    {
        return run($db, "SELECT allergen_id, allergen_name FROM allergen ORDER BY allergen_name")->fetchAll();
    }

    /** Every pickup point with the campus area it sits in (JOIN campus_area). */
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

    /** True if this food category exists. */
    public static function categoryExists(PDO $db, int $categoryId): bool
    {
        return run($db, "SELECT 1 FROM food_category WHERE category_id = ?", [$categoryId])->fetch() !== false;
    }

    /** True if this pickup point exists. */
    public static function pickupExists(PDO $db, int $pickupId): bool
    {
        return run($db, "SELECT 1 FROM pickup_point WHERE pickup_id = ?", [$pickupId])->fetch() !== false;
    }

    /**
     * How many of these allergen ids exist. The router compares it with the
     * number of (distinct) ids sent, so any unknown id is caught.
     * IN (?, ?, ?): one ? per id, built from the COUNT only.
     */
    public static function countExistingAllergens(PDO $db, array $allergenIds): int
    {
        if ($allergenIds === []) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($allergenIds), '?'));
        $sql = "SELECT COUNT(*) FROM allergen WHERE allergen_id IN ({$placeholders})";
        return (int) run($db, $sql, array_values($allergenIds))->fetchColumn();
    }

    // -----------------------------------------------------------------------
    // Menu items
    // -----------------------------------------------------------------------

    /**
     * The seller's menu items with their category, allergen tags and how
     * many daily listings use each one.
     *
     * LEFT JOIN filters / allergen keeps items with no allergens. The two
     * GROUP_CONCATs use the same ORDER BY, so names and ids line up.
     * listing_count (a scalar sub-query) tells the page an item still has
     * listings and cannot be deleted yet.
     */
    public static function listItems(PDO $db, int $sellerId): array
    {
        $sql = "
            SELECT mi.item_id, mi.item_name, mi.description, mi.category_id, fc.category_name,
                   GROUP_CONCAT(a.allergen_name ORDER BY a.allergen_name SEPARATOR ',') AS allergen_names,
                   (SELECT COUNT(*) FROM daily_listing dl WHERE dl.item_id = mi.item_id) AS listing_count,
                   (SELECT MIN(img.image_id) FROM menu_item_image img WHERE img.item_id = mi.item_id) AS first_photo_id,
                   (SELECT COUNT(*) FROM menu_item_image img WHERE img.item_id = mi.item_id) AS photo_count
            FROM menu_item mi
            JOIN food_category fc  ON fc.category_id = mi.category_id
            LEFT JOIN filters f    ON f.item_id      = mi.item_id
            LEFT JOIN allergen a   ON a.allergen_id  = f.allergen_id
            WHERE mi.seller_id = ?
            GROUP BY mi.item_id, mi.item_name, mi.description, mi.category_id, fc.category_name
            ORDER BY mi.item_name
        ";
        $rows = run($db, $sql, [$sellerId])->fetchAll();
        foreach ($rows as &$row) {
            $row['allergens'] = $row['allergen_names'] === null ? [] : explode(',', $row['allergen_names']);
        }
        return $rows;
    }

    /**
     * One menu item, ONLY if it belongs to this seller (item_id AND
     * seller_id), with the ids of its allergen tags. Null when not found or
     * not owned, so the router answers 404 either way.
     */
    public static function findItem(PDO $db, int $itemId, int $sellerId): ?array
    {
        $sql = "
            SELECT item_id, seller_id, category_id, item_name, description
            FROM menu_item
            WHERE item_id = ?
              AND seller_id = ?
        ";
        $item = run($db, $sql, [$itemId, $sellerId])->fetch();
        if ($item === false) {
            return null;
        }
        // Its allergen tags from FILTERS.
        $tags = run($db, "SELECT allergen_id FROM filters WHERE item_id = ? ORDER BY allergen_id", [$itemId]);
        $item['allergen_ids'] = array_map('intval', $tags->fetchAll(PDO::FETCH_COLUMN));
        return $item;
    }

    /** Insert a menu item for this seller and return its new item_id. */
    public static function createItem(PDO $db, int $sellerId, int $categoryId, string $itemName, ?string $description): int
    {
        $sql = "
            INSERT INTO menu_item (seller_id, category_id, item_name, description)
            VALUES (?, ?, ?, ?)
        ";
        run($db, $sql, [$sellerId, $categoryId, $itemName, $description]);
        return (int) $db->lastInsertId();
    }

    /** Update a menu item; the seller_id condition means only the owner's row can change. */
    public static function updateItem(PDO $db, int $itemId, int $sellerId, int $categoryId,
                                      string $itemName, ?string $description): void
    {
        $sql = "
            UPDATE menu_item
            SET category_id = ?, item_name = ?, description = ?
            WHERE item_id = ?
              AND seller_id = ?
        ";
        run($db, $sql, [$categoryId, $itemName, $description, $itemId, $sellerId]);
    }

    /**
     * Replace an item's allergen tags: delete its FILTERS rows, then insert
     * one (item_id, allergen_id) row per chosen allergen. Call inside
     * transaction(), after the ownership check, so both steps commit together.
     */
    public static function replaceItemAllergens(PDO $db, int $itemId, array $allergenIds): void
    {
        run($db, "DELETE FROM filters WHERE item_id = ?", [$itemId]);
        foreach ($allergenIds as $allergenId) {
            run($db, "INSERT INTO filters (item_id, allergen_id) VALUES (?, ?)", [$itemId, $allergenId]);
        }
    }

    /**
     * How many daily listings use this item. daily_listing.item_id is
     * ON DELETE CASCADE in the schema, so deleting a used item would silently
     * delete its listings too; the router refuses while this is above 0.
     */
    public static function countListingsForItem(PDO $db, int $itemId): int
    {
        return (int) run($db, "SELECT COUNT(*) FROM daily_listing WHERE item_id = ?", [$itemId])->fetchColumn();
    }

    /**
     * Delete a menu item owned by this seller (its FILTERS rows go with it
     * through ON DELETE CASCADE). Returns the number of rows deleted (1 or 0).
     */
    public static function deleteItem(PDO $db, int $itemId, int $sellerId): int
    {
        return run($db, "DELETE FROM menu_item WHERE item_id = ? AND seller_id = ?", [$itemId, $sellerId])->rowCount();
    }

    // -----------------------------------------------------------------------
    // Dish photos (menu_item_image)
    // -----------------------------------------------------------------------

    /** An item's photos (id + stored filename), oldest first. */
    public static function listPhotos(PDO $db, int $itemId): array
    {
        $sql = "SELECT image_id, image_path FROM menu_item_image WHERE item_id = ? ORDER BY image_id";
        return run($db, $sql, [$itemId])->fetchAll();
    }

    /** How many photos an item has (to enforce MenuPhotos::MAX_PER_ITEM). */
    public static function countPhotos(PDO $db, int $itemId): int
    {
        return (int) run($db, "SELECT COUNT(*) FROM menu_item_image WHERE item_id = ?", [$itemId])->fetchColumn();
    }

    /** Save one stored photo's filename for an item. */
    public static function addPhoto(PDO $db, int $itemId, string $filename): void
    {
        run($db, "INSERT INTO menu_item_image (item_id, image_path) VALUES (?, ?)", [$itemId, $filename]);
    }

    /**
     * One photo, ONLY if its item belongs to this seller (JOIN menu_item +
     * seller_id), for the "Remove photo" button. Null otherwise.
     */
    public static function findOwnPhoto(PDO $db, int $imageId, int $itemId, int $sellerId): ?array
    {
        $sql = "
            SELECT img.image_id, img.image_path
            FROM menu_item_image img
            JOIN menu_item mi ON mi.item_id = img.item_id
            WHERE img.image_id = ?
              AND img.item_id = ?
              AND mi.seller_id = ?
        ";
        $row = run($db, $sql, [$imageId, $itemId, $sellerId])->fetch();
        return $row === false ? null : $row;
    }

    /** Delete one photo row (after findOwnPhoto() confirmed the owner). */
    public static function deletePhoto(PDO $db, int $imageId): void
    {
        run($db, "DELETE FROM menu_item_image WHERE image_id = ?", [$imageId]);
    }

    /**
     * Every photo filename of an item, read BEFORE the item is deleted, so
     * the files can be removed after the CASCADE deletes the rows.
     */
    public static function listPhotoFiles(PDO $db, int $itemId): array
    {
        return run($db, "SELECT image_path FROM menu_item_image WHERE item_id = ?", [$itemId])->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * A photo for the public image route: only when the dish belongs to an
     * APPROVED seller (the same sellers /food shows), or to the signed-in
     * seller viewing their own menu ($ownerUserId). Null otherwise.
     */
    public static function findPublicPhoto(PDO $db, int $imageId, ?int $ownerUserId): ?array
    {
        $sql = "
            SELECT img.image_path
            FROM menu_item_image img
            JOIN menu_item mi      ON mi.item_id   = img.item_id
            JOIN seller_profile sp ON sp.seller_id = mi.seller_id
            WHERE img.image_id = ?
              AND (sp.approval_status = 'Approved' OR sp.user_id = ?)
        ";
        $row = run($db, $sql, [$imageId, $ownerUserId ?? 0])->fetch();
        return $row === false ? null : $row;
    }

    // -----------------------------------------------------------------------
    // Daily listings
    // -----------------------------------------------------------------------

    /**
     * The seller's daily listings, newest first, with the item, category,
     * pickup point and campus area. is_open = stock left AND the cut-off
     * (listing_date + order_cutoff_time) still ahead.
     */
    public static function listListings(PDO $db, int $sellerId): array
    {
        $sql = "
            SELECT dl.listing_id, dl.item_id, dl.pickup_id, dl.listing_date, dl.unit_price,
                   dl.available_quantity, dl.order_cutoff_time,
                   mi.item_name, fc.category_name, pp.location_name, ca.area_name,
                   (dl.available_quantity > 0
                    AND TIMESTAMP(dl.listing_date, dl.order_cutoff_time) > NOW()) AS is_open
            FROM daily_listing dl
            JOIN menu_item mi     ON mi.item_id     = dl.item_id
            JOIN food_category fc ON fc.category_id = mi.category_id
            JOIN pickup_point pp  ON pp.pickup_id   = dl.pickup_id
            JOIN campus_area ca   ON ca.area_id     = pp.area_id
            WHERE mi.seller_id = ?
            ORDER BY dl.listing_date DESC, dl.order_cutoff_time DESC
        ";
        return run($db, $sql, [$sellerId])->fetchAll();
    }

    /** One listing, ONLY if its menu item belongs to this seller; else null. */
    public static function findListing(PDO $db, int $listingId, int $sellerId): ?array
    {
        $sql = "
            SELECT dl.listing_id, dl.item_id, mi.item_name
            FROM daily_listing dl
            JOIN menu_item mi ON mi.item_id = dl.item_id
            WHERE dl.listing_id = ?
              AND mi.seller_id = ?
        ";
        $row = run($db, $sql, [$listingId, $sellerId])->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Publish a listing. INSERT ... SELECT only produces a row when the item
     * belongs to this seller AND the pickup point exists (the JOIN and WHERE
     * find nothing otherwise), so ownership is enforced by the INSERT itself.
     * Returns the new listing_id, or null when nothing was inserted.
     */
    public static function createListing(PDO $db, int $sellerId, int $itemId, int $pickupId, string $listingDate,
                                         string $unitPrice, int $quantity, string $cutoffTime): ?int
    {
        $sql = "
            INSERT INTO daily_listing (item_id, pickup_id, listing_date, unit_price, available_quantity, order_cutoff_time)
            SELECT mi.item_id, pp.pickup_id, ?, ?, ?, ?
            FROM menu_item mi
            JOIN pickup_point pp ON pp.pickup_id = ?
            WHERE mi.item_id = ?
              AND mi.seller_id = ?
        ";
        $inserted = run($db, $sql, [$listingDate, $unitPrice, $quantity, $cutoffTime, $pickupId, $itemId, $sellerId])->rowCount();
        return $inserted === 1 ? (int) $db->lastInsertId() : null;
    }

    /**
     * Update price, stock, pickup point and cut-off time. The JOIN to
     * menu_item + "mi.seller_id = ?" limits the UPDATE to the owner's listing.
     */
    public static function updateListing(PDO $db, int $listingId, int $sellerId, string $unitPrice,
                                         int $quantity, int $pickupId, string $cutoffTime): void
    {
        $sql = "
            UPDATE daily_listing dl
            JOIN menu_item mi ON mi.item_id = dl.item_id
            SET dl.unit_price = ?, dl.available_quantity = ?, dl.pickup_id = ?, dl.order_cutoff_time = ?
            WHERE dl.listing_id = ?
              AND mi.seller_id = ?
        ";
        run($db, $sql, [$unitPrice, $quantity, $pickupId, $cutoffTime, $listingId, $sellerId]);
    }

    /**
     * Delete a listing owned by this seller. If any order line points at it,
     * order_item's ON DELETE RESTRICT makes MySQL refuse (error 1451), which
     * the router turns into a friendly message. Returns rows deleted (1 or 0).
     */
    public static function deleteListing(PDO $db, int $listingId, int $sellerId): int
    {
        $sql = "
            DELETE dl
            FROM daily_listing dl
            JOIN menu_item mi ON mi.item_id = dl.item_id
            WHERE dl.listing_id = ?
              AND mi.seller_id = ?
        ";
        return run($db, $sql, [$listingId, $sellerId])->rowCount();
    }
}
