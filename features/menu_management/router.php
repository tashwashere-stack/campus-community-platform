<?php
/**
 * features/menu_management/router.php
 * -----------------------------------
 * Seller Menu Management & Daily Food Listings (CampusBites).
 * Only APPROVED sellers: the 'seller' role AND an Approved seller_profile.
 *
 *   GET  /menu                                my menu items + daily listings, with the add forms
 *   POST /menu                                add a menu item (+ allergen tags)
 *   GET  /menu/{item_id}/edit                 edit form for one of MY items (404 otherwise)
 *   POST /menu/{item_id}/edit                 save it (+ replace allergen tags)
 *   POST /menu/{item_id}/delete               delete it (refused while it has listings)
 *   POST /menu/listings                       publish a daily listing of one of my items
 *   POST /menu/listings/{listing_id}/edit     update price, stock, pickup point, cut-off
 *   POST /menu/listings/{listing_id}/delete   delete it (refused once it has orders)
 *   POST /menu/{item_id}/photos/{image_id}/delete   remove one photo of my dish
 *   GET  /menu/photos/{image_id}              a dish photo (signed in; approved sellers' dishes only)
 *
 * Photos: up to MenuPhotos::MAX_PER_ITEM per dish, sent as photos[] with
 * the add and edit forms. All are checked before any is stored; stored
 * files are deleted again if the database save fails.
 *
 * Every POST runs check_csrf() first, then the seller guard, then
 * validation, then the SQL inside transaction(), then flash() + redirect().
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';
require_once __DIR__ . '/photos.php';

const MENU_MAX_NAME = 100;          // menu_item.item_name is VARCHAR(100)
const MENU_MAX_DESCRIPTION = 1000;
const MENU_MAX_QUANTITY = 100000;

/**
 * The seller guard for every route: the 'seller' role (403 otherwise) AND an
 * Approved seller_profile, re-checked in SQL (403 otherwise).
 * Returns [$user, $seller].
 */
function menu_require_seller(): array
{
    $user = require_role('seller');
    $seller = transaction(fn (PDO $db) => MenuQueries::findApprovedSeller($db, $user['user_id']));
    if ($seller === null) {
        throw new RoleRequired('seller');
    }
    return [$user, $seller];
}

/** A whole positive number from a form field, or null. */
function menu_id(string $value): ?int
{
    return preg_match('/^[1-9]\d{0,8}$/', $value) ? (int) $value : null;
}

function menu_empty_item_form(): array
{
    return ['item_name' => '', 'category_id' => '', 'description' => '', 'allergen_ids' => []];
}

function menu_empty_listing_form(): array
{
    return ['item_id' => '', 'pickup_id' => '', 'listing_date' => date('Y-m-d'),
            'unit_price' => '', 'available_quantity' => '', 'order_cutoff_time' => ''];
}

/** Load everything list.php shows and render it. */
function menu_render_list(array $seller, array $itemForm, array $listingForm, int $status = 200): void
{
    $data = transaction(fn (PDO $db) => [
        'items'         => MenuQueries::listItems($db, $seller['seller_id']),
        'listings'      => MenuQueries::listListings($db, $seller['seller_id']),
        'categories'    => MenuQueries::listCategories($db),
        'allergens'     => MenuQueries::listAllergens($db),
        'pickup_points' => MenuQueries::listPickupPoints($db),
    ]);
    render('menu_management/list', $data + ['item_form' => $itemForm, 'listing_form' => $listingForm,
                                               'max_photos' => MenuPhotos::MAX_PER_ITEM], $status);
}

function menu_render_edit(array $item, array $form, int $status = 200): void
{
    [$categories, $allergens, $photos] = transaction(fn (PDO $db) => [
        MenuQueries::listCategories($db),
        MenuQueries::listAllergens($db),
        MenuQueries::listPhotos($db, $item['item_id']),
    ]);
    render('menu_management/edit', [
        'item' => $item, 'form' => $form, 'categories' => $categories, 'allergens' => $allergens,
        'photos' => $photos, 'max_photos' => MenuPhotos::MAX_PER_ITEM,
    ], $status);
}

/** Flash every error, plus a note that chosen photos must be picked again. */
function menu_flash_errors(array $errors): void
{
    foreach ($errors as $message) {
        flash($message, 'error');
    }
    if (!empty($_FILES['photos']['name']) && array_filter((array) $_FILES['photos']['name'])) {
        flash('For your security, photos are not kept after an error. Please choose them again.', 'info');
    }
}

/**
 * Store checked photo files, then run $save inside transaction() with the
 * new filenames. If anything fails, the stored files are deleted again.
 */
function menu_save_with_photos(array $files, callable $save): void
{
    $stored = MenuPhotos::store($files);
    try {
        transaction(fn (PDO $db) => $save($db, $stored));
    } catch (Throwable $error) {
        MenuPhotos::remove($stored);
        throw $error;
    }
}

/**
 * Read + validate the menu item fields. Returns [$form, $errors]:
 * $form keeps what was typed (allergen_ids as ints) for re-rendering.
 */
function menu_read_item_form(): array
{
    $form = [
        'item_name'   => trim(input($_POST, 'item_name')),
        'category_id' => input($_POST, 'category_id'),
        'description' => trim(input($_POST, 'description')),
        'allergen_ids' => [],
    ];
    $errors = [];

    if ($form['item_name'] === '' || mb_strlen($form['item_name']) > MENU_MAX_NAME) {
        $errors[] = 'Please enter a dish name (at most ' . MENU_MAX_NAME . ' characters).';
    }
    if (mb_strlen($form['description']) > MENU_MAX_DESCRIPTION) {
        $errors[] = 'The description can be at most ' . MENU_MAX_DESCRIPTION . ' characters.';
    }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $form['item_name'] . $form['description'])) {
        $errors[] = 'Please remove control characters from the text.';
    }

    // allergen_ids[] is an ARRAY field, so it is read from $_POST directly
    // (input() only returns strings). No box ticked = no field at all.
    $submitted = $_POST['allergen_ids'] ?? [];
    $allergenOk = is_array($submitted);
    if ($allergenOk) {
        foreach ($submitted as $value) {
            $id = is_string($value) ? menu_id($value) : null;
            if ($id === null) {
                $allergenOk = false;
                break;
            }
            $form['allergen_ids'][$id] = $id;  // keyed: duplicates collapse
        }
        $form['allergen_ids'] = array_values($form['allergen_ids']);
    }

    // Existence checks: the category, and every allergen id.
    $categoryId = menu_id($form['category_id']);
    [$categoryOk, $knownAllergens] = transaction(fn (PDO $db) => [
        $categoryId !== null && MenuQueries::categoryExists($db, $categoryId),
        $allergenOk ? MenuQueries::countExistingAllergens($db, $form['allergen_ids']) : 0,
    ]);
    if (!$categoryOk) {
        $errors[] = 'Please choose a category from the list.';
    }
    if (!$allergenOk || $knownAllergens !== count($form['allergen_ids'])) {
        $errors[] = 'Please choose allergens from the list.';
        $form['allergen_ids'] = [];
    }
    return [$form, $errors];
}

/** Validate a price, a stock count and a cut-off time (shared by create and edit). */
function menu_check_listing_values(string $price, string $quantity, string $cutoff, array &$errors): void
{
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $price)) {
        $errors[] = 'Price must be a number of 0 or more, such as 120 or 49.50.';
    }
    if (!preg_match('/^\d{1,6}$/', $quantity) || (int) $quantity > MENU_MAX_QUANTITY) {
        $errors[] = 'Quantity must be a whole number from 0 to ' . number_format(MENU_MAX_QUANTITY) . '.';
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $cutoff)) {
        $errors[] = 'Cut-off time must be a time of day such as 14:30.';
    }
}

// ---------------------------------------------------------------------------
// Menu page
// ---------------------------------------------------------------------------
$router->get('/menu', function (): void {
    [, $seller] = menu_require_seller();
    menu_render_list($seller, menu_empty_item_form(), menu_empty_listing_form());
});

// ---------------------------------------------------------------------------
// Menu items
// ---------------------------------------------------------------------------
$router->post('/menu', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();
    [$form, $errors] = menu_read_item_form();
    [$photos, $photoError] = MenuPhotos::checkUploads(MenuPhotos::MAX_PER_ITEM);
    if ($photoError !== null) {
        $errors[] = $photoError;
    }

    if ($errors) {
        menu_flash_errors($errors);
        menu_render_list($seller, $form, menu_empty_listing_form(), 400);
        return;
    }

    try {
        // The item, its allergen tags and its photos are saved together or not at all.
        menu_save_with_photos($photos, function (PDO $db, array $stored) use ($seller, $form): void {
            $itemId = MenuQueries::createItem($db, $seller['seller_id'], (int) $form['category_id'],
                                              $form['item_name'], $form['description'] !== '' ? $form['description'] : null);
            MenuQueries::replaceItemAllergens($db, $itemId, $form['allergen_ids']);
            foreach ($stored as $filename) {
                MenuQueries::addPhoto($db, $itemId, $filename);
            }
        });
    } catch (PDOException | RuntimeException) {
        flash('Could not save the menu item. Please try again.', 'error');
        redirect('/menu');
        return;
    }

    flash("Menu item \"{$form['item_name']}\" added.", 'success');
    redirect('/menu');
});

$router->get('/menu/{item_id}/edit', function (array $params): void {
    [, $seller] = menu_require_seller();
    $item = transaction(fn (PDO $db) => MenuQueries::findItem($db, $params['item_id'], $seller['seller_id']));
    if ($item === null) {
        throw new HttpError(404);  // not found, or another seller's item
    }
    $form = ['item_name' => $item['item_name'], 'category_id' => (string) $item['category_id'],
             'description' => $item['description'] ?? '', 'allergen_ids' => $item['allergen_ids']];
    menu_render_edit($item, $form);
});

$router->post('/menu/{item_id}/edit', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();
    $item = transaction(fn (PDO $db) => MenuQueries::findItem($db, $params['item_id'], $seller['seller_id']));
    if ($item === null) {
        throw new HttpError(404);
    }

    [$form, $errors] = menu_read_item_form();
    $room = MenuPhotos::MAX_PER_ITEM - transaction(fn (PDO $db) => MenuQueries::countPhotos($db, $item['item_id']));
    [$photos, $photoError] = MenuPhotos::checkUploads(max(0, $room));
    if ($photoError !== null) {
        $errors[] = $photoError;
    }
    if ($errors) {
        menu_flash_errors($errors);
        menu_render_edit($item, $form, 400);
        return;
    }

    try {
        menu_save_with_photos($photos, function (PDO $db, array $stored) use ($seller, $item, $form): void {
            // Re-check ownership inside the transaction before touching FILTERS.
            if (MenuQueries::findItem($db, $item['item_id'], $seller['seller_id']) === null) {
                throw new HttpError(404);
            }
            MenuQueries::updateItem($db, $item['item_id'], $seller['seller_id'], (int) $form['category_id'],
                                    $form['item_name'], $form['description'] !== '' ? $form['description'] : null);
            MenuQueries::replaceItemAllergens($db, $item['item_id'], $form['allergen_ids']);
            foreach ($stored as $filename) {
                MenuQueries::addPhoto($db, $item['item_id'], $filename);
            }
            // Two tabs saving at once could both pass the earlier count; re-check.
            if (MenuQueries::countPhotos($db, $item['item_id']) > MenuPhotos::MAX_PER_ITEM) {
                throw new RuntimeException('Too many photos.');
            }
        });
    } catch (PDOException | RuntimeException) {
        flash('Could not save the menu item. Please try again.', 'error');
        redirect('/menu');
        return;
    }

    flash("Menu item \"{$form['item_name']}\" updated.", 'success');
    redirect('/menu');
});

$router->post('/menu/{item_id}/delete', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();

    try {
        [$message, $files] = transaction(function (PDO $db) use ($params, $seller): array {
            $item = MenuQueries::findItem($db, $params['item_id'], $seller['seller_id']);
            if ($item === null) {
                throw new HttpError(404);
            }
            // Deleting an item would CASCADE to its daily listings; refuse instead.
            if (MenuQueries::countListingsForItem($db, $item['item_id']) > 0) {
                return [["\"{$item['item_name']}\" has daily listings. Delete those first, then the menu item.", 'error'], []];
            }
            // Read the photo filenames first: the CASCADE removes their rows.
            $files = MenuQueries::listPhotoFiles($db, $item['item_id']);
            MenuQueries::deleteItem($db, $item['item_id'], $seller['seller_id']);
            return [["Menu item \"{$item['item_name']}\" deleted.", 'success'], $files];
        });
        MenuPhotos::remove($files);  // only after the commit
    } catch (PDOException) {
        $message = ['This menu item is still in use and cannot be deleted.', 'error'];
    }

    flash(...$message);
    redirect('/menu');
});

// ---------------------------------------------------------------------------
// Daily listings
// ---------------------------------------------------------------------------
$router->post('/menu/listings', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();

    $form = [];
    foreach (['item_id', 'pickup_id', 'listing_date', 'unit_price', 'available_quantity', 'order_cutoff_time'] as $key) {
        $form[$key] = trim(input($_POST, $key));
    }
    $errors = [];

    // The item must be one of MY items; the pickup point must exist.
    $itemId = menu_id($form['item_id']);
    $pickupId = menu_id($form['pickup_id']);
    [$ownItem, $pickupOk] = transaction(fn (PDO $db) => [
        $itemId !== null ? MenuQueries::findItem($db, $itemId, $seller['seller_id']) : null,
        $pickupId !== null && MenuQueries::pickupExists($db, $pickupId),
    ]);
    if ($ownItem === null) {
        $errors[] = 'Please choose one of your menu items.';
    }
    if (!$pickupOk) {
        $errors[] = 'Please choose a pickup point from the list.';
    }

    // Date: YYYY-MM-DD, a real calendar day, today or later.
    $dateOk = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $form['listing_date'], $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1]);
    if (!$dateOk) {
        $errors[] = 'Listing date must be a date such as ' . date('Y-m-d') . '.';
    } elseif ($form['listing_date'] < date('Y-m-d')) {
        $errors[] = 'Listing date cannot be in the past.';
    }
    menu_check_listing_values($form['unit_price'], $form['available_quantity'], $form['order_cutoff_time'], $errors);

    // The cut-off moment (date + time) must still be ahead.
    if (!$errors && new DateTimeImmutable("{$form['listing_date']} {$form['order_cutoff_time']}") <= new DateTimeImmutable()) {
        $errors[] = 'That cut-off time has already passed. Choose a later time or date.';
    }

    if ($errors) {
        foreach ($errors as $message) {
            flash($message, 'error');
        }
        menu_render_list($seller, menu_empty_item_form(), $form, 400);
        return;
    }

    try {
        $listingId = transaction(fn (PDO $db) => MenuQueries::createListing(
            $db, $seller['seller_id'], $itemId, $pickupId, $form['listing_date'],
            $form['unit_price'], (int) $form['available_quantity'], $form['order_cutoff_time']));
    } catch (PDOException) {
        $listingId = null;
    }

    if ($listingId === null) {
        flash('Could not publish the listing. Please try again.', 'error');
    } else {
        flash("Listing for \"{$ownItem['item_name']}\" published.", 'success');
    }
    redirect('/menu');
});

$router->post('/menu/listings/{listing_id}/edit', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();

    $listing = transaction(fn (PDO $db) => MenuQueries::findListing($db, $params['listing_id'], $seller['seller_id']));
    if ($listing === null) {
        throw new HttpError(404);  // not found, or another seller's listing
    }

    $price = trim(input($_POST, 'unit_price'));
    $quantity = trim(input($_POST, 'available_quantity'));
    $cutoff = trim(input($_POST, 'order_cutoff_time'));
    $pickupId = menu_id(input($_POST, 'pickup_id'));
    $errors = [];
    menu_check_listing_values($price, $quantity, $cutoff, $errors);
    if ($pickupId === null || !transaction(fn (PDO $db) => MenuQueries::pickupExists($db, $pickupId))) {
        $errors[] = 'Please choose a pickup point from the list.';
    }

    if ($errors) {
        foreach ($errors as $message) {
            flash("Listing #{$listing['listing_id']}: {$message}", 'error');
        }
        menu_render_list($seller, menu_empty_item_form(), menu_empty_listing_form(), 400);
        return;
    }

    try {
        transaction(fn (PDO $db) => MenuQueries::updateListing(
            $db, $listing['listing_id'], $seller['seller_id'], $price, (int) $quantity, $pickupId, $cutoff));
    } catch (PDOException) {
        flash('Could not update the listing. Please try again.', 'error');
        redirect('/menu');
        return;
    }

    flash("Listing #{$listing['listing_id']} ({$listing['item_name']}) updated.", 'success');
    redirect('/menu');
});

$router->post('/menu/listings/{listing_id}/delete', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();

    try {
        $message = transaction(function (PDO $db) use ($params, $seller): array {
            $listing = MenuQueries::findListing($db, $params['listing_id'], $seller['seller_id']);
            if ($listing === null) {
                throw new HttpError(404);
            }
            MenuQueries::deleteListing($db, $listing['listing_id'], $seller['seller_id']);
            return ["Listing #{$listing['listing_id']} ({$listing['item_name']}) deleted.", 'success'];
        });
    } catch (PDOException) {
        // order_item -> daily_listing is ON DELETE RESTRICT: orders protect it.
        $message = ['This listing already has orders, so it cannot be deleted. Set its quantity to 0 to stop new orders.', 'error'];
    }

    flash(...$message);
    redirect('/menu');
});

// ---------------------------------------------------------------------------
// Dish photos
// ---------------------------------------------------------------------------
$router->post('/menu/{item_id}/photos/{image_id}/delete', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    [, $seller] = menu_require_seller();

    $filename = transaction(function (PDO $db) use ($params, $seller): string {
        // Only a photo of one of MY dishes (404 for anyone else's).
        $photo = MenuQueries::findOwnPhoto($db, $params['image_id'], $params['item_id'], $seller['seller_id']);
        if ($photo === null) {
            throw new HttpError(404);
        }
        MenuQueries::deletePhoto($db, $photo['image_id']);
        return $photo['image_path'];
    });
    MenuPhotos::remove([$filename]);  // the row is gone; now the file

    flash('Photo removed.', 'success');
    redirect("/menu/{$params['item_id']}/edit");
});

// Public, like /food: a photo of an approved seller's dish (or of my own).
$router->get('/menu/photos/{image_id}', function (array $params): void {
    $user = require_login();  // like /food, photos are for signed-in users
    $photo = transaction(fn (PDO $db) => MenuQueries::findPublicPhoto($db, $params['image_id'], $user['user_id']));

    // Serve only names we generate, and only from inside the upload folder.
    $path = $photo !== null ? MenuPhotos::pathFor($photo['image_path']) : null;
    if ($path === null) {
        throw new HttpError(404);
    }

    $ext = pathinfo($path, PATHINFO_EXTENSION);
    header('Content-Type: ' . MenuPhotos::CONTENT_TYPES[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=3600');
    readfile($path);
    exit;  // nothing else may be added to the image bytes
});
