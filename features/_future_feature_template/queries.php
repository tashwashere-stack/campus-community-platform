<?php
/**
 * features/<your_feature>/queries.php
 * -----------------------------------
 * Raw SQL for this feature. Rules used across the project:
 *
 *   1. Each method takes $db (from transaction()) as its first argument, so
 *      the router decides what runs in one transaction.
 *   2. Values ALWAYS go in as ? parameters, never glued into the SQL with
 *      . or "{$var}".
 *   3. Rows come back as arrays, e.g. $row['item_name'].
 *   4. Write a short comment above each query saying what it does.
 *
 * The example uses MENU_ITEM and FOOD_CATEGORY (already created by schema.sql).
 * Rename the class (e.g. MenuQueries) when you copy this folder.
 */

declare(strict_types=1);

final class ExampleQueries
{
    /** All menu items of one seller, with their category name (JOIN). */
    public static function listItemsForSeller(PDO $db, int $sellerId): array
    {
        $sql = "
            SELECT mi.item_id, mi.item_name, mi.description, fc.category_name
            FROM menu_item mi
            JOIN food_category fc ON fc.category_id = mi.category_id
            WHERE mi.seller_id = ?
            ORDER BY mi.item_name
        ";
        return run($db, $sql, [$sellerId])->fetchAll();
    }

    /** The seller_id of a user's seller profile, or null. */
    public static function findSellerId(PDO $db, int $userId): ?int
    {
        $id = run($db, "SELECT seller_id FROM seller_profile WHERE user_id = ?", [$userId])->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Insert one menu item and return its new item_id. */
    public static function createItem(PDO $db, int $sellerId, int $categoryId,
                                      string $itemName, ?string $description): int
    {
        $sql = "
            INSERT INTO menu_item (seller_id, category_id, item_name, description)
            VALUES (?, ?, ?, ?)
        ";
        run($db, $sql, [$sellerId, $categoryId, $itemName, $description]);
        return (int) $db->lastInsertId();
    }
}
