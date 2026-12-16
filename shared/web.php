<?php
/**
 * shared/web.php
 * --------------
 * Small helpers every feature uses:
 *
 *   e()              escape text for HTML (use it for EVERY value in a template)
 *   render()         show a page inside templates/layout.php
 *   flash()          queue a one-time message ("Application submitted")
 *   redirect()       send the browser to another page after a POST
 *   current_user()   who is signed in (user_id in the server-side session)
 *   safe_next()      validate a "?next=" URL so it stays on this site
 *   require_login()  stop the request if nobody is signed in
 *   require_role()   stop the request if the user lacks a role (e.g. 'seller')
 *   csrf_token()     the per-session anti-forgery token put in every form
 *   check_csrf()     reject a POST whose form token does not match the session
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Exceptions that public/index.php turns into redirects / error pages
// ---------------------------------------------------------------------------

/** A page needs a signed-in user. $loginUrl: "/login", or "/admin/login" for admin pages. */
final class LoginRequired extends Exception
{
    public function __construct(public readonly string $loginUrl = '/login')
    {
        parent::__construct('Login required');
    }
}

/** The signed-in user does not have the needed role. */
final class RoleRequired extends Exception
{
    public function __construct(public readonly string $roleName)
    {
        parent::__construct("Role required: {$roleName}");
    }
}

/** A POST arrived without the right csrf_token (see check_csrf). */
final class CsrfError extends Exception
{
}

/** 404 Not Found / 405 Method Not Allowed. */
final class HttpError extends Exception
{
    public function __construct(public readonly int $status, public readonly array $allow = [])
    {
        parent::__construct("HTTP {$status}");
    }
}

// How long a sign-in lasts.
const SESSION_SECONDS = 8 * 60 * 60;

// ---------------------------------------------------------------------------
// Output helpers
// ---------------------------------------------------------------------------

/** HTML-escape a value. Templates print user data ONLY through e(). */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A string from $_GET / $_POST, or '' (a field sent as an array, e.g. next[]=x, is ignored). */
function input(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    return is_string($value) ? $value : '';
}

/** Format a MySQL DATETIME string, e.g. '2026-12-16 14:05:00' -> '16 Dec 2026'. */
function format_date(?string $value, string $format = 'd M Y'): string
{
    return $value ? (new DateTimeImmutable($value))->format($format) : '';
}

/** "1 pickup point" / "3 pickup points". */
function plural(int $count, string $word): string
{
    return $count . ' ' . $word . ($count === 1 ? '' : 's');
}

/** Headers that tell the browser to be strict with this site. */
function send_security_headers(): void
{
    header_remove('X-Powered-By');
    // Only load scripts, styles and images from this site; no inline scripts.
    header("Content-Security-Policy: default-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Frame-Options: DENY');                 // no framing (clickjacking)
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

// ---------------------------------------------------------------------------
// Sessions
//
// PHP keeps the session data ON THE SERVER (a file in var/sessions); the
// browser's "campus_session" cookie holds only a random session id. So:
//   * the user cannot edit what is in their session (e.g. their user_id),
//   * logging out deletes the server-side data, so a copied cookie stops
//     working at once,
//   * use_strict_mode refuses session ids the server never issued.
// ---------------------------------------------------------------------------
function start_app_session(): void
{
    ini_set('session.use_strict_mode', '1');      // ignore made-up session ids
    ini_set('session.use_only_cookies', '1');     // never accept ?PHPSESSID= in URLs
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string) SESSION_SECONDS);

    $dir = config('session_dir');
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);                  // readable only by the app's user
    }
    session_save_path($dir);
    session_name('campus_session');
    session_set_cookie_params([
        'lifetime' => SESSION_SECONDS,
        'path'     => '/',
        'secure'   => config('https_only'),
        'httponly' => true,      // JavaScript cannot read the cookie
        'samesite' => 'Lax',     // not sent with cross-site form POSTs
    ]);
    session_start();
}

/**
 * Sign the user in. session_regenerate_id(true) gives them a brand-new
 * session id and deletes the old one, so a session id planted before login
 * (session fixation) is useless. Only the user_id and the sign-in time are
 * stored: roles are re-read from HAS_ROLE on every request.
 */
function login_session(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION = ['user_id' => $userId, 'login_at' => time()];
    reset_current_user();
}

/** Sign out: wipe the data and delete the old server-side session. */
function logout_session(): void
{
    $_SESSION = [];
    session_regenerate_id(true);  // old id is deleted; a copy of the cookie no longer works
    reset_current_user();
}

// ---------------------------------------------------------------------------
// Flash messages (kept in the session until shown once)
// ---------------------------------------------------------------------------

/** $category is one of: info, success, error (used as a CSS class). */
function flash(string $text, string $category = 'info'): void
{
    $_SESSION['flashes'][] = ['text' => $text, 'category' => $category];
}

function pop_flashes(): array
{
    $messages = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return $messages;
}

/**
 * 303 "See Other" makes the browser follow up with a GET, so refreshing the
 * next page will not re-submit the form. Only ever called with URLs built by
 * this app or checked by safe_next().
 */
function redirect(string $url): void
{
    http_response_code(303);
    header('Location: ' . $url);
}

/**
 * Accept a "?next=" URL only if it points inside this site (e.g. "/seller/apply").
 * Anything like "https://evil.example" or "//evil.example" is ignored, so the
 * login form can't be used to bounce users to another website.
 */
function safe_next(?string $url): ?string
{
    if ($url !== null && $url !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//')
        && !str_contains($url, '\\') && !preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return $url;
    }
    return null;
}

// ---------------------------------------------------------------------------
// Current user
// ---------------------------------------------------------------------------

/** Forget the cached user (after signing in or out). */
function reset_current_user(): void
{
    $GLOBALS['__current_user_loaded'] = false;
}

/**
 * The signed-in user as an array with a 'roles' list, or null.
 *
 * Looked up in SQL on every request, so a deleted account is signed out and
 * a role granted or removed by an admin takes effect on the very next page.
 * A session older than SESSION_SECONDS counts as signed out.
 */
function current_user(): ?array
{
    if (!empty($GLOBALS['__current_user_loaded'])) {
        return $GLOBALS['__current_user'];
    }

    $user = null;
    $userId = $_SESSION['user_id'] ?? null;
    $loginAt = $_SESSION['login_at'] ?? 0;

    if (is_int($userId)) {
        if (time() - $loginAt < SESSION_SECONDS) {
            $user = transaction(function (PDO $db) use ($userId): ?array {
                $row = LoginQueries::findUserById($db, $userId);
                if ($row !== null) {
                    $row['roles'] = LoginQueries::getUserRoles($db, $userId);
                }
                return $row;
            });
        }
        if ($user === null) {  // expired or deleted: sign out quietly
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }

    $GLOBALS['__current_user'] = $user;
    $GLOBALS['__current_user_loaded'] = true;
    return $user;
}

function require_login(string $loginUrl = '/login'): array
{
    $user = current_user();
    if ($user === null) {
        throw new LoginRequired($loginUrl);
    }
    return $user;
}

/**
 * General role check using the roles loaded by current_user().
 * Admin pages use the stricter require_admin() in features/admin_auth/guards.php.
 */
function require_role(string $roleName): array
{
    $user = require_login();
    if (!in_array($roleName, $user['roles'], true)) {
        throw new RoleRequired($roleName);
    }
    return $user;
}

// ---------------------------------------------------------------------------
// CSRF (Cross-Site Request Forgery) protection
//
// The danger: another website could contain a hidden form that POSTs to
// /admin/sellers/3/approve. If an admin visits that site while signed in
// here, their browser might send our session cookie along with it.
//
// The defence ("synchronizer token"):
//   1. Each session gets a random secret token, stored server-side.
//   2. render() puts that token into every page, and each <form method="post">
//      sends it back in a hidden field named csrf_token.
//   3. Every state-changing POST route calls check_csrf() FIRST. Another
//      website cannot read our pages, so it cannot know the token, and its
//      forged form is refused before any SQL runs.
// ---------------------------------------------------------------------------

/** This session's CSRF token, created if missing. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));  // 256 bits of randomness
    }
    return $_SESSION['csrf_token'];
}

/**
 * Throw CsrfError unless the form's token equals the session's token.
 * hash_equals() takes the same time however many characters match, so an
 * attacker cannot guess the token one character at a time.
 */
function check_csrf(): void
{
    $expected = $_SESSION['csrf_token'] ?? '';
    $submitted = input($_POST, 'csrf_token');
    if (!is_string($expected) || $expected === '' || $submitted === ''
        || !hash_equals($expected, $submitted)) {
        throw new CsrfError();
    }
}

// ---------------------------------------------------------------------------
// Rendering
// ---------------------------------------------------------------------------

/**
 * Find a template by name. Like the folders of a Jinja2 loader:
 *   "layout", "forbidden"   -> templates/<name>.php
 *   "login/login"           -> features/login/login.php
 */
function template_path(string $name): string
{
    if (!preg_match('#^[a-z_]+(/[a-z_]+)?$#', $name)) {
        throw new InvalidArgumentException("Bad template name: {$name}");
    }
    foreach ([BASE_DIR . '/templates', BASE_DIR . '/features'] as $dir) {
        $file = "{$dir}/{$name}.php";
        if (is_file($file)) {
            return $file;
        }
    }
    throw new InvalidArgumentException("Template not found: {$name}");
}

/**
 * Run a template with $vars as local variables and return its HTML.
 * A page template may set $title; the layout uses it for <title>.
 */
function render_template(string $name, array $vars): array
{
    return (static function (string $__file, array $__vars): array {
        extract($__vars, EXTR_SKIP);
        $title = 'Campus Community Platform';
        ob_start();
        try {
            require $__file;
        } catch (Throwable $error) {
            ob_end_clean();
            throw $error;
        }
        return ['html' => ob_get_clean(), 'title' => $title];
    })(template_path($name), $vars);
}

/**
 * Render a page inside templates/layout.php, always passing $user, pending
 * $messages, and the $csrf_token that every POST form must include.
 */
function render(string $name, array $vars = [], int $status = 200): void
{
    $vars['user'] = current_user();
    $vars['messages'] = pop_flashes();
    $vars['csrf_token'] = csrf_token();

    $page = render_template($name, $vars);
    $layout = render_template('layout', $vars + ['content' => $page['html'], 'page_title' => $page['title']]);

    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo $layout['html'];
}
