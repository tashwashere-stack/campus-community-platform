<?php
/**
 * public/index.php — the single entry point (front controller).
 *
 * Only the public/ folder is served by the web server, so config.local.php,
 * the SQL and the feature code can never be downloaded.
 *
 * Run it with PHP's built-in server (from the project folder):
 *     php -S 127.0.0.1:8080 -t public public/index.php
 *
 * This file only wires things together. Each feature lives in features/<name>/
 * with its own router.php (URLs), queries.php (raw SQL) and page templates.
 */

declare(strict_types=1);

// With the built-in server, let it send real files under public/ (the CSS
// and JS) directly. realpath() keeps "/../" tricks from leaving public/.
if (PHP_SAPI === 'cli-server') {
    $file = realpath(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if ($file !== false && str_starts_with($file, __DIR__ . '/static/') && is_file($file)) {
        return false;
    }
}

require dirname(__DIR__) . '/shared/bootstrap.php';

send_security_headers();

$router = new Router();

// ---------------------------------------------------------------------------
// Feature routers. To add a feature: copy features/_future_feature_template/,
// rename it, and add one line here.
// ---------------------------------------------------------------------------
require BASE_DIR . '/features/home/router.php';                 // /
require BASE_DIR . '/features/login/router.php';                // /login /logout /register /me
require BASE_DIR . '/features/admin_auth/router.php';           // /admin/login /admin
require BASE_DIR . '/features/seller_registration/router.php';  // /seller/apply /admin/sellers ...
require BASE_DIR . '/features/menu_management/router.php';      // /menu /menu/{item_id}/edit /menu/listings ...
require BASE_DIR . '/features/food_discovery/router.php';       // /food /food/{listing_id} /food/allergies
require BASE_DIR . '/features/civicfix/router.php';             // /civicfix /civicfix/new /civicfix/{issue_id} ...

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

try {
    start_app_session();
    $router->dispatch($method, $path);

} catch (LoginRequired $required) {
    // Send the visitor to the right sign-in page. For a GET page add
    // ?next=<that page>, so after signing in they land where they were going.
    flash('Please sign in to continue.', 'info');
    $url = $required->loginUrl;
    if ($method === 'GET') {
        $url .= '?' . http_build_query(['next' => $_SERVER['REQUEST_URI']]);
    }
    redirect($url);

} catch (RoleRequired $denied) {
    render('forbidden', ['role_name' => $denied->roleName], 403);

} catch (CsrfError) {
    // A POST without the right csrf_token: refused with 403 before any SQL ran.
    render('csrf_error', [], 403);

} catch (HttpError $error) {
    if ($error->allow) {
        header('Allow: ' . implode(', ', $error->allow));
    }
    render('not_found', ['status' => $error->status], $error->status);

} catch (Throwable $error) {
    // Unexpected problem (e.g. MySQL is down): log the details for the
    // developer, show the visitor a plain page without them.
    error_log((string) $error);
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><title>Error</title><h1>Something went wrong</h1>'
       . '<p>Please try again in a moment.</p><p><a href="/">Back to home</a></p>';
}
