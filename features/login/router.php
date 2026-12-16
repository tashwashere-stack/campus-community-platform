<?php
/**
 * features/login/router.php
 * -------------------------
 * Signing in, signing out, signing up, and "my profile".
 *
 *   GET  /login      -> login form (with ?next=/some/page support)
 *   POST /login      -> check email + password, start a session, role-aware redirect
 *   POST /logout     -> end the session
 *   GET  /register   -> sign-up form
 *   POST /register   -> create a USERS row and give it the 'student' role
 *   GET  /me         -> current user's profile and roles
 *
 * The password check, rate limits and redirects live in auth.php (class Auth),
 * shared with the admin sign-in (features/admin_auth/router.php), so both
 * sign-in pages check passwords the same way.
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function login_page(int $status = 200, string $email = '', ?string $nextUrl = null): void
{
    render('login/login', [
        'mode' => 'login', 'form' => ['email' => $email], 'next_url' => $nextUrl,
        'demo_accounts' => Auth::demoAccounts(),
    ], $status);
}

function register_page(int $status = 200, array $form = []): void
{
    render('login/login', ['mode' => 'register', 'form' => $form], $status);
}

// ---------------------------------------------------------------------------
// Login / logout
// ---------------------------------------------------------------------------
$router->get('/login', function (): void {
    $nextUrl = safe_next(input($_GET, 'next'));
    $user = current_user();
    if ($user !== null) {  // already signed in
        redirect(Auth::landingPage($user, $nextUrl));
        return;
    }
    login_page(200, '', $nextUrl);
});

$router->post('/login', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    $email = strtolower(trim(input($_POST, 'email')));  // emails are stored lower-case
    $password = input($_POST, 'password');
    $nextUrl = safe_next(input($_POST, 'next'));

    if ($email === '' || $password === '') {
        flash('Please enter both email and password.', 'error');
        login_page(400, $email, $nextUrl);
        return;
    }

    try {
        $user = Auth::authenticate($email, $password, Auth::clientIp());
    } catch (LoginThrottled) {
        flash(Auth::throttledMessage(), 'error');
        login_page(429, $email, $nextUrl);
        return;
    } catch (PDOException) {
        flash('Could not reach the database. Please try again.', 'error');
        login_page(503, $email, $nextUrl);
        return;
    }

    if ($user === null) {
        flash('Incorrect email or password.', 'error');
        login_page(401, $email, $nextUrl);
        return;
    }

    login_session($user['user_id']);
    flash("Welcome back, {$user['full_name']}!", 'success');
    redirect(Auth::landingPage($user, $nextUrl));
});

$router->post('/logout', function (): void {
    check_csrf();  // refuse forged form posts
    // Delete the server-side session: even if someone copied this cookie,
    // it no longer points at any session data.
    logout_session();
    flash('You have been logged out.', 'info');
    redirect('/');
});

// ---------------------------------------------------------------------------
// Sign up (creates a USER with the default 'student' role)
// ---------------------------------------------------------------------------
$router->get('/register', function (): void {
    if (current_user() !== null) {
        redirect('/');
        return;
    }
    register_page();
});

$router->post('/register', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    $form = [
        'full_name' => trim(input($_POST, 'full_name')),
        'email'     => strtolower(trim(input($_POST, 'email'))),
        'phone'     => trim(input($_POST, 'phone')),
    ];
    $password = input($_POST, 'password');

    // --- Validate input before touching the database -----------------------
    // The length limits match the column sizes in db/schema.sql.
    $errors = [];
    if ($form['full_name'] === '' || mb_strlen($form['full_name']) > 100) {
        $errors[] = 'Full name is required (at most 100 characters).';
    }
    if (mb_strlen($form['email']) > 255 || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (mb_strlen($form['phone']) > 20) {
        $errors[] = 'Phone number must be at most 20 characters.';
    }
    if (mb_strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    }
    if (strlen($password) > Passwords::MAX_BYTES) {
        $errors[] = 'Password must be at most ' . Passwords::MAX_BYTES . ' bytes.';
    }
    if ($password !== input($_POST, 'confirm_password')) {
        $errors[] = 'Passwords do not match.';
    }
    if (preg_match('/[\x00-\x1F\x7F]/', implode('', $form))) {
        $errors[] = 'Please remove control characters from the form.';
    }
    if ($errors) {
        foreach ($errors as $message) {
            flash($message, 'error');
        }
        register_page(400, $form);
        return;
    }

    // --- Insert the user and their role in ONE transaction -------------------
    // If assigning the role failed, the new USER row is rolled back too.
    try {
        $userId = transaction(function (PDO $db) use ($form, $password): ?int {
            if (LoginQueries::emailExists($db, $form['email'])) {
                return null;
            }
            $userId = LoginQueries::createUser($db, $form['full_name'], $form['email'],
                                               $form['phone'] !== '' ? $form['phone'] : null,
                                               Passwords::hash($password));
            LoginQueries::assignRole($db, $userId, 'student');
            return $userId;
        });
    } catch (PDOException $error) {
        if (!is_duplicate_key($error)) {
            flash('Could not create the account. Please try again.', 'error');
            register_page(503, $form);
            return;
        }
        // Two sign-ups with the same email at the same instant: the UNIQUE
        // constraint on users.email catches the second one.
        $userId = null;
    }

    if ($userId === null) {
        flash('An account with that email already exists.', 'error');
        register_page(409, $form);
        return;
    }

    login_session($userId);
    flash('Account created. You are now logged in.', 'success');
    redirect('/');
});

// ---------------------------------------------------------------------------
// Current user
// ---------------------------------------------------------------------------
$router->get('/me', function (): void {
    require_login();  // redirects to /login if not signed in
    render('login/profile');
});
