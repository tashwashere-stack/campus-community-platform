<?php
/**
 * features/<your_feature>/router.php
 * ----------------------------------
 * Starter for a new feature. To use it:
 *
 *   1. Copy this folder:  cp -r features/_future_feature_template features/menu_management
 *   2. Rename the URLs, the class in queries.php and the template names below.
 *   3. Add a page next to this file, e.g. features/menu_management/page.php
 *      (set $title at the top and print every value with e()).
 *   4. Register the router in public/index.php:
 *          require BASE_DIR . '/features/menu_management/router.php';
 *
 * This file is NOT loaded by public/index.php, so it does nothing until step 4.
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';  // <- your folder's queries

$router->get('/example/items', function (): void {
    // 1. Who may see this page? (throws -> redirect / 403 if not allowed)
    $user = require_role('seller');

    // 2. Read data inside a transaction (START TRANSACTION ... COMMIT).
    $items = transaction(function (PDO $db) use ($user): array {
        $sellerId = ExampleQueries::findSellerId($db, $user['user_id']);
        return $sellerId !== null ? ExampleQueries::listItemsForSeller($db, $sellerId) : [];
    });

    // 3. Render a template from this feature's folder.
    render('your_feature/page', ['items' => $items]);
});

$router->post('/example/items', function (): void {
    // Every POST route checks the CSRF token first; the form must contain
    // a hidden input named csrf_token whose value is e($csrf_token)
    // (copy one from features/seller_registration/apply.php).
    check_csrf();  // refuse forged form posts before any SQL
    $user = require_role('seller');

    // Validate first, before touching the database.
    $itemName = trim(input($_POST, 'item_name'));
    $categoryId = (int) input($_POST, 'category_id');
    $description = trim(input($_POST, 'description'));
    if ($itemName === '' || mb_strlen($itemName) > 100) {
        flash('Item name is required (at most 100 characters).', 'error');
        redirect('/example/items');
        return;
    }

    // Write inside a transaction; any PDOException -> ROLLBACK + message.
    try {
        transaction(function (PDO $db) use ($user, $categoryId, $itemName, $description): void {
            $sellerId = ExampleQueries::findSellerId($db, $user['user_id']);
            ExampleQueries::createItem($db, $sellerId, $categoryId, $itemName,
                                       $description !== '' ? $description : null);
        });
        flash('Item added.', 'success');
    } catch (PDOException) {
        flash('Could not save the item. Please try again.', 'error');
    }

    redirect('/example/items');
});
