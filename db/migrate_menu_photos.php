<?php
/**
 * db/migrate_menu_photos.php
 * --------------------------
 * Adds the menu_item_image table to an EXISTING database without touching
 * any other table or row (unlike init_db.php, which rebuilds everything).
 * Safe to run more than once: CREATE TABLE IF NOT EXISTS.
 *
 *   php db/migrate_menu_photos.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Run this from the command line: php db/migrate_menu_photos.php\n");
}

require dirname(__DIR__) . '/shared/bootstrap.php';

$db = db();

// Same definition as in db/schema.sql: one row per dish photo, removed
// automatically (ON DELETE CASCADE) when its menu item is deleted.
$db->exec("
    CREATE TABLE IF NOT EXISTS menu_item_image (
        image_id     INT AUTO_INCREMENT PRIMARY KEY,
        item_id      INT NOT NULL,
        image_path   VARCHAR(255) NOT NULL,
        uploaded_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (item_id) REFERENCES menu_item(item_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$name = run($db, "SELECT DATABASE()")->fetchColumn();
echo "menu_item_image is ready in database {$name}.\n";
