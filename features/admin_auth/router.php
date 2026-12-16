<?php
/**
 * features/admin_auth/router.php
 * ------------------------------
 * Admin sign-in and the admin portal.
 *
 *   GET  /admin/login   -> dedicated admin sign-in page
 *   POST /admin/login   -> check password, THEN check the 'admin' role in SQL;
 *                          only admins get a session from this form
 *   GET  /admin         -> admin portal (protected by require_admin)
 *
 * The role guard itself lives in guards.php so other features can use it:
 *     require_once BASE_DIR . '/features/admin_auth/guards.php';
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/guards.php';
require_once __DIR__ . '/../login/auth.php';  // Auth::authenticate(), shared with /login

function admin_login_page(int $status = 200, string $email = '', ?string $nextUrl = null): void
{
    render('admin_auth/admin_login', [
        'email' => $email, 'next_url' => $nextUrl,
        'demo_accounts' => Auth::demoAccounts(onlyAdmin: true),
    ], $status);
}

$router->get('/admin/login', function (): void {
    $nextUrl = safe_next(input($_GET, 'next'));
    $user = current_user();
    if ($user !== null && in_array('admin', $user['roles'], true)) {
        redirect($nextUrl ?? '/admin');  // already signed in as admin
        return;
    }
    admin_login_page(200, '', $nextUrl);
});

$router->post('/admin/login', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    $email = strtolower(trim(input($_POST, 'email')));
    $password = input($_POST, 'password');
    $nextUrl = safe_next(input($_POST, 'next'));

    if ($email === '' || $password === '') {
        flash('Please enter both email and password.', 'error');
        admin_login_page(400, $email, $nextUrl);
        return;
    }

    try {
        // Step 1: is the password right? (same check as the normal login)
        $user = Auth::authenticate($email, $password, Auth::clientIp());

        // Step 2: does this user hold the 'admin' role? Checked with its own
        // SQL query on HAS_ROLE + ROLE rather than trusting anything else.
        $isAdmin = $user !== null
            && transaction(fn (PDO $db) => AdminQueries::userHasRole($db, $user['user_id'], 'admin'));
    } catch (LoginThrottled) {
        flash(Auth::throttledMessage(), 'error');
        admin_login_page(429, $email, $nextUrl);
        return;
    } catch (PDOException) {
        flash('Could not reach the database. Please try again.', 'error');
        admin_login_page(503, $email, $nextUrl);
        return;
    }

    if ($user === null) {
        flash('Incorrect email or password.', 'error');
        admin_login_page(401, $email, $nextUrl);
        return;
    }

    if (!$isAdmin) {
        // Correct password but not an admin: do NOT start a session here.
        flash('This account does not have admin access. Use the regular login instead.', 'error');
        admin_login_page(403, $email, $nextUrl);
        return;
    }

    login_session($user['user_id']);
    flash("Signed in to the admin portal as {$user['full_name']}.", 'success');
    redirect($nextUrl ?? '/admin');
});

$router->get('/admin', function (): void {
    require_admin();
    [$counts, $roles, $admins] = transaction(fn (PDO $db) => [
        AdminQueries::getPortalCounts($db),
        AdminQueries::countUsersPerRole($db),
        AdminQueries::listAdmins($db),
    ]);
    render('admin_auth/portal', ['counts' => $counts, 'roles' => $roles, 'admins' => $admins]);
});
