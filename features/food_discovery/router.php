<?php
/**
 * features/food_discovery/router.php
 * ----------------------------------
 * Food Discovery, Multi-Filtering & Allergen-Safe Browsing (CampusBites).
 *
 *   GET  /food                  open listings + filter form (anyone)
 *                               ?keyword= &category_id= &seller_id= &pickup_id=
 *                               &area_id= &min_price= &max_price= &hide_allergens=1
 *   GET  /food/{listing_id}     one listing in full (anyone; 404 if unknown)
 *   POST /food/allergies        save my allergies to HAS_ALLERGY (signed in)
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';

const FOOD_MAX_KEYWORD = 100;   // menu_item.item_name is VARCHAR(100)

/**
 * Read and validate the filter fields from the query string.
 * Returns [$filters, $form, $errors]:
 *   $filters  typed values for the SQL (null = not filtering on it)
 *   $form     the raw text, to refill the form
 *   $errors   messages for invalid fields (those fields are ignored)
 */
function food_read_filters(): array
{
    $form = [];
    foreach (['keyword', 'category_id', 'seller_id', 'pickup_id', 'area_id', 'min_price', 'max_price'] as $key) {
        $form[$key] = trim(input($_GET, $key));
    }
    $form['hide_allergens'] = input($_GET, 'hide_allergens') === '1';

    $filters = ['keyword' => null, 'category_id' => null, 'seller_id' => null, 'pickup_id' => null,
                'area_id' => null, 'min_price' => null, 'max_price' => null,
                'hide_allergens' => $form['hide_allergens']];
    $errors = [];

    if ($form['keyword'] !== '') {
        if (mb_strlen($form['keyword']) > FOOD_MAX_KEYWORD || preg_match('/[\x00-\x1F\x7F]/', $form['keyword'])) {
            $errors[] = 'Search words must be at most ' . FOOD_MAX_KEYWORD . ' characters.';
        } else {
            $filters['keyword'] = $form['keyword'];
        }
    }

    // Dropdown ids: whole positive numbers only.
    $labels = ['category_id' => 'category', 'seller_id' => 'seller', 'pickup_id' => 'pickup point', 'area_id' => 'campus area'];
    foreach ($labels as $key => $label) {
        if ($form[$key] === '') {
            continue;
        }
        if (preg_match('/^[1-9]\d{0,8}$/', $form[$key])) {
            $filters[$key] = (int) $form[$key];
        } else {
            $errors[] = "Please choose a {$label} from the list.";
        }
    }

    // Prices: e.g. 50 or 49.50 (DECIMAL(10, 2) in the schema).
    foreach (['min_price' => 'Minimum price', 'max_price' => 'Maximum price'] as $key => $label) {
        if ($form[$key] === '') {
            continue;
        }
        if (preg_match('/^\d{1,8}(\.\d{1,2})?$/', $form[$key])) {
            $filters[$key] = $form[$key];
        } else {
            $errors[] = "{$label} must be a number such as 50 or 49.50.";
        }
    }
    if ($filters['min_price'] !== null && $filters['max_price'] !== null
        && (float) $filters['min_price'] > (float) $filters['max_price']) {
        $errors[] = 'Minimum price cannot be more than the maximum price.';
        $filters['min_price'] = $filters['max_price'] = null;
    }

    return [$filters, $form, $errors];
}

/** Load everything browse.php needs and render it. */
function food_render_browse(array $filters, array $form, int $status = 200): void
{
    $user = current_user();
    $userId = $user['user_id'] ?? null;

    $data = transaction(fn (PDO $db) => [
        'listings'        => FoodDiscoveryQueries::listOpenListings($db, $filters, $userId),
        'categories'      => FoodDiscoveryQueries::listCategories($db),
        'sellers'         => FoodDiscoveryQueries::listApprovedSellers($db),
        'pickup_points'   => FoodDiscoveryQueries::listPickupPoints($db),
        'areas'           => FoodDiscoveryQueries::listPickupAreas($db),
        'allergens'       => FoodDiscoveryQueries::listAllergens($db),
        'my_allergen_ids' => $userId !== null ? FoodDiscoveryQueries::getUserAllergenIds($db, $userId) : [],
    ]);

    render('food_discovery/browse', $data + ['form' => $form], $status);
}

/** The filter values with nothing set (used after a failed allergy save). */
function food_no_filters(): array
{
    return [
        ['keyword' => null, 'category_id' => null, 'seller_id' => null, 'pickup_id' => null,
         'area_id' => null, 'min_price' => null, 'max_price' => null, 'hide_allergens' => false],
        ['keyword' => '', 'category_id' => '', 'seller_id' => '', 'pickup_id' => '',
         'area_id' => '', 'min_price' => '', 'max_price' => '', 'hide_allergens' => false],
    ];
}

// ---------------------------------------------------------------------------
// Browse
// ---------------------------------------------------------------------------
$router->get('/food', function (): void {
    [$filters, $form, $errors] = food_read_filters();

    foreach ($errors as $message) {
        flash($message, 'error');
    }
    if ($filters['hide_allergens'] && current_user() === null) {
        flash('Sign in and save your allergies to hide dishes that contain them.', 'info');
    }

    // Invalid fields were ignored; the page still shows the other results.
    food_render_browse($filters, $form, $errors ? 400 : 200);
});

// ---------------------------------------------------------------------------
// One listing
// ---------------------------------------------------------------------------
$router->get('/food/{listing_id}', function (array $params): void {
    $user = current_user();
    $listing = transaction(fn (PDO $db) => FoodDiscoveryQueries::findListing(
        $db, $params['listing_id'], $user['user_id'] ?? null));

    if ($listing === null) {
        throw new HttpError(404);
    }
    $listing['photo_ids'] = transaction(fn (PDO $db) => FoodDiscoveryQueries::listPhotoIds($db, $listing['item_id']));
    render('food_discovery/detail', ['listing' => $listing]);
});

// ---------------------------------------------------------------------------
// Save my allergies
// ---------------------------------------------------------------------------
$router->post('/food/allergies', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    $user = require_login();

    // allergen_ids[] arrives as a list of strings; no box ticked = no field.
    $submitted = $_POST['allergen_ids'] ?? [];
    $valid = is_array($submitted);
    $chosen = [];
    if ($valid) {
        foreach ($submitted as $value) {
            if (!is_string($value) || !preg_match('/^[1-9]\d{0,8}$/', $value)) {
                $valid = false;
                break;
            }
            $chosen[(int) $value] = (int) $value;  // keyed: duplicates collapse
        }
    }

    // Every id must be a real allergen.
    if ($valid && $chosen) {
        $known = array_column(transaction(fn (PDO $db) => FoodDiscoveryQueries::listAllergens($db)), 'allergen_id');
        $valid = array_diff(array_keys($chosen), $known) === [];
    }

    if (!$valid) {
        flash('Please choose allergens from the list.', 'error');
        [$filters, $form] = food_no_filters();
        food_render_browse($filters, $form, 400);
        return;
    }

    try {
        transaction(fn (PDO $db) => FoodDiscoveryQueries::replaceUserAllergies($db, $user['user_id'], array_values($chosen)));
    } catch (PDOException) {
        flash('Could not save your allergies. Please try again.', 'error');
        redirect('/food');
        return;
    }

    flash('Allergy preferences saved.', 'success');
    redirect('/food');
});
