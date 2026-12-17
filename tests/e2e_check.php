<?php
/**
 * tests/e2e_check.php
 * -------------------
 * End-to-end checks: real HTTP requests to the app (PHP's built-in server),
 * backed by a real MySQL database. Run from the campus_platform_php folder:
 *
 *     php tests/e2e_check.php
 *
 * Your demo database is never touched. The script:
 *   1. creates a throwaway database (campus_platform_e2e) and loads db/schema.sql,
 *   2. starts the app on 127.0.0.1:8765 pointed at it (plus a second copy on
 *      :8766 with DEMO_MODE=1 for the demo-hint check),
 *   3. runs every check, stops the servers, drops the throwaway database,
 *      and exits with code 1 if anything failed.
 *
 * It connects with the MySQL account in config.local.php, which needs
 * permission to create databases named campus_platform* (see README).
 *
 * Every POST sends the page's csrf_token, exactly like a browser submitting a
 * form. A separate group of checks posts WITHOUT it and expects 403.
 */

declare(strict_types=1);

const TEST_DB = 'campus_platform_e2e';
const PORT = 8765;
const DEMO_PORT = 8766;

$baseDir = dirname(__DIR__);
$settings = require $baseDir . '/config.local.php';

$passes = 0;
$fails = [];

function check(string $name, bool $condition): void
{
    global $passes, $fails;
    echo ($condition ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    $condition ? $passes++ : $fails[] = $name;
}

// ---------------------------------------------------------------------------
// Throwaway database
// ---------------------------------------------------------------------------
function server_pdo(array $s, ?string $dbName = null): PDO
{
    $target = $s['db_socket'] ?? '' ? "unix_socket={$s['db_socket']}" : 'host=' . ($s['db_host'] ?? '127.0.0.1') . ';port=' . ($s['db_port'] ?? 3306);
    $dsn = "mysql:{$target};charset=utf8mb4" . ($dbName ? ";dbname={$dbName}" : '');
    return new PDO($dsn, $s['db_user'], $s['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function recreate_test_database(array $s): void
{
    // A database name cannot be a ? parameter; TEST_DB is a fixed constant.
    $pdo = server_pdo($s);
    $pdo->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    $pdo->exec('CREATE DATABASE `' . TEST_DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

function drop_test_database(array $s): void
{
    server_pdo($s)->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
}

// ---------------------------------------------------------------------------
// The app under test
// ---------------------------------------------------------------------------
function start_server(string $baseDir, int $port, array $env, string $logFile)
{
    $process = proc_open(
        // Upload limits as in the README's run command (5 photos x 5 MB).
        [PHP_BINARY, '-d', 'upload_max_filesize=5M', '-d', 'post_max_size=26M',
         '-S', "127.0.0.1:{$port}", '-t', 'public', 'public/index.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
        $pipes, $baseDir, $env + getenv()
    );
    for ($i = 0; $i < 50; $i++) {  // wait up to 5 s for it to listen
        $socket = @fsockopen('127.0.0.1', $port);
        if ($socket) {
            fclose($socket);
            return $process;
        }
        usleep(100_000);
    }
    throw new RuntimeException("Server on port {$port} did not start; see {$logFile}");
}

/** A browser stand-in: keeps its own cookies, like one person's browser. */
final class Client
{
    private CurlHandle $ch;
    private array $headers = [];

    public function __construct(private int $port = PORT, private ?string $ip = null,
                                private ?string $rawCookie = null)
    {
        $this->ch = curl_init();
        if ($rawCookie === null) {
            curl_setopt($this->ch, CURLOPT_COOKIEFILE, '');  // in-memory cookie jar
        }
    }

    public function get(string $path, bool $follow = true): array
    {
        return $this->request('GET', $path, null, $follow);
    }

    /**
     * $files sends multipart/form-data: ['images' => [[path, claimed type, name], ...]]
     * arrives in PHP as $_FILES['images'] (like <input type="file" name="images[]" multiple>).
     */
    public function post(string $path, array $data = [], bool $follow = true, array $files = []): array
    {
        return $this->request('POST', $path, $data, $follow, $files);
    }

    public function request(string $method, string $path, ?array $data, bool $follow, array $files = []): array
    {
        $this->headers = [];
        $extra = [];
        if ($this->ip !== null) {
            $extra[] = "X-Test-Client-IP: {$this->ip}";  // honoured only by the test server
        }
        if ($this->rawCookie !== null) {
            $extra[] = "Cookie: campus_session={$this->rawCookie}";
        }
        curl_setopt_array($this->ch, [
            CURLOPT_URL => "http://127.0.0.1:{$this->port}{$path}",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_HTTPHEADER => $extra,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $this->headers[strtolower(trim($name))][] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($this->ch, CURLOPT_POST, true);
            if ($files) {
                $fields = $data ?? [];  // plain text fields only alongside files
                foreach ($files as $field => $list) {
                    foreach ($list as $i => [$filePath, $type, $name]) {
                        $fields["{$field}[{$i}]"] = new CURLFile($filePath, $type, $name);
                    }
                }
                curl_setopt($this->ch, CURLOPT_POSTFIELDS, $fields);  // array -> multipart
            } else {
                curl_setopt($this->ch, CURLOPT_POSTFIELDS, http_build_query($data ?? []));
            }
        } else {
            curl_setopt($this->ch, CURLOPT_HTTPGET, true);
        }
        $body = (string) curl_exec($this->ch);
        $headers = $this->headers;
        return [
            'status' => curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE),
            'body' => $body,
            'location' => isset($headers['location']) ? end($headers['location']) : '',
            'headers' => $headers,
        ];
    }

    /** The campus_session cookie this browser currently holds. */
    public function sessionId(): ?string
    {
        foreach (curl_getinfo($this->ch, CURLINFO_COOKIELIST) as $line) {
            $fields = explode("\t", $line);
            if (($fields[5] ?? '') === 'campus_session') {
                return $fields[6];
            }
        }
        return null;
    }

    /** Load a page the way a browser would and read this session's CSRF token. */
    public function token(): string
    {
        $page = $this->get('/login');  // signed in -> follows to their landing page
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)">/', $page['body'], $m)) {
            throw new RuntimeException('no csrf-token meta tag on the page');
        }
        return $m[1];
    }

    /** POST a form the way a browser does: with the page's csrf_token included. */
    public function submit(string $path, array $data = [], bool $follow = true, array $files = []): array
    {
        $data += ['csrf_token' => $this->token()];
        return $this->post($path, $data, $follow, $files);
    }
}

function flashes(array $response): array
{
    preg_match_all('/class="flash flash-(\w+)"[^>]*>([^<]+)</', $response['body'], $m, PREG_SET_ORDER);
    return array_map(fn ($x) => [$x[1], html_entity_decode($x[2], ENT_QUOTES)], $m);
}

function has_flash(array $response, string $text): bool
{
    foreach (flashes($response) as [, $message]) {
        if (str_contains($message, $text)) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// The checks
// ---------------------------------------------------------------------------
function run_checks(PDO $db, string $sessionDir, string $uploadDir): void
{
    $one = function (string $sql, array $params = []) use ($db): ?array {
        $statement = $db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    };
    $exec = function (string $sql, array $params = []) use ($db): void {
        $db->prepare($sql)->execute($params);
    };

    // ======================= Homepage, login, admin access, seller flow =====
    echo "\n-- Homepage, login, admin access, seller flow --\n";
    $c = new Client();
    $r = $c->get('/');
    check('home public 200', $r['status'] === 200);
    check('home intro CampusBites+CivicFix', str_contains($r['body'], 'CampusBites') && str_contains($r['body'], 'CivicFix'));
    check('home shows counts (122 campus areas)', str_contains($r['body'], '122 campus areas'));
    check('home logged-out links', str_contains($r['body'], 'href="/login"') && str_contains($r['body'], 'href="/admin/login"'));
    check('home hides admin panel', !str_contains($r['body'], 'Admin portal'));

    $r = (new Client(DEMO_PORT))->get('/login');
    check('login page shows demo hint when DEMO_MODE=1', str_contains($r['body'], 'Demo accounts') && str_contains($r['body'], 'admin123'));

    $r = $c->get('/seller/apply', false);
    check('anon /seller/apply -> /login?next=', $r['location'] === '/login?next=%2Fseller%2Fapply');
    $r = $c->submit('/login', ['email' => 'student@campus.edu', 'password' => 'student123', 'next' => '/seller/apply'], false);
    check('student login honours next', $r['location'] === '/seller/apply');
    $s2 = new Client();
    $r = $s2->submit('/login', ['email' => 'student@campus.edu', 'password' => 'student123', 'next' => '//evil.example'], false);
    check('unsafe next ignored -> /', $r['location'] === '/');

    $r = $c->get('/');
    check('student home welcome + no admin panel',
          str_contains($r['body'], 'Welcome back, Nadia Student') && !str_contains($r['body'], 'href="/admin"'));
    check('student /admin -> 403', $c->get('/admin')['status'] === 403);
    check('student /admin/sellers -> 403', $c->get('/admin/sellers')['status'] === 403);
    $r = $c->submit('/admin/sellers/1/approve', [], false);
    check('student approve -> 403', $r['status'] === 403 && str_contains($r['body'], 'Not allowed'));

    $a = new Client();
    $r = $a->get('/admin/sellers?status=Pending', false);
    check('anon admin page -> /admin/login?next=', $r['location'] === '/admin/login?next=%2Fadmin%2Fsellers%3Fstatus%3DPending');
    $r = $a->submit('/admin/sellers/1/approve', [], false);
    check('anon POST approve -> /admin/login (no next)', $r['location'] === '/admin/login');

    $r = $a->submit('/admin/login', ['email' => 'student@campus.edu', 'password' => 'student123']);
    check('non-admin refused at admin login (403)', $r['status'] === 403 && str_contains($r['body'], 'does not have admin access'));
    $r = $a->get('/me', false);
    check('no session started for non-admin', str_starts_with($r['location'], '/login'));
    $r = $a->submit('/admin/login', ['email' => 'admin@campus.edu', 'password' => 'nope']);
    check('admin wrong password 401', $r['status'] === 401);

    $r = $a->submit('/admin/login', ['email' => 'admin@campus.edu', 'password' => 'admin123',
                                     'next' => '/admin/sellers?status=Pending'], false);
    check('admin login -> next', $r['location'] === '/admin/sellers?status=Pending');
    $r = $a->get('/admin');
    check('admin portal shows counts', $r['status'] === 200 && str_contains($r['body'], 'Pending seller applications')
          && str_contains($r['body'], 'Users per role'));
    check('admin portal role table', (bool) preg_match('#badge">admin</span></td><td>1#', $r['body']));
    $r = $a->get('/');
    check('admin home panel visible', str_contains($r['body'], 'Admin portal')
          && str_contains($r['body'], '1</strong> seller application waiting'));

    $b = new Client();
    $r = $b->submit('/login', ['email' => 'admin@campus.edu', 'password' => 'admin123'], false);
    check('admin via /login -> /admin', $r['location'] === '/admin');

    $r = $a->get('/admin/sellers?status=Pending');
    preg_match('#<td>(\d+)</td>\s*<td>\s*<strong>Rahim#', $r['body'], $m);
    $rahimId = $m[1] ?? '0';
    $r = $a->submit("/admin/sellers/{$rahimId}/approve");
    check('approve works', has_flash($r, 'approved'));
    $rh = new Client();
    $rh->submit('/login', ['email' => 'rahim@campus.edu', 'password' => 'seller123']);
    check('rahim home shows approved seller', str_contains($rh->get('/')['body'], 'You are an approved seller'));

    $exec("DELETE FROM has_role
           WHERE user_id = (SELECT user_id FROM users WHERE email = ?)
             AND role_id = (SELECT role_id FROM role WHERE role_name = 'admin')", ['admin@campus.edu']);
    check('revoked admin -> 403 immediately', $a->get('/admin/sellers')['status'] === 403);
    $exec("INSERT INTO has_role (user_id, role_id)
           SELECT u.user_id, r.role_id FROM users u, role r
           WHERE u.email = ? AND r.role_name = 'admin'", ['admin@campus.edu']);

    $r = $a->submit('/logout', [], false);
    check('logout -> /', $r['location'] === '/');
    check('after logout /me -> login', str_starts_with($a->get('/me', false)['location'], '/login'));
    $r = (new Client())->submit('/register', ['full_name' => 'New Person', 'email' => 'new@campus.edu', 'phone' => '',
                                              'password' => 'password1', 'confirm_password' => 'password1'], false);
    check('register works', $r['location'] === '/');

    // ======================= CSRF protection =============================
    echo "\n-- CSRF: every POST without the session's token is refused (403) --\n";
    $refused = fn (array $r): bool => $r['status'] === 403 && str_contains($r['body'], 'Form expired');

    $adm = new Client();
    $adm->submit('/login', ['email' => 'admin@campus.edu', 'password' => 'admin123']);
    $stu = new Client();
    $stu->submit('/register', ['full_name' => 'Csrf Student', 'email' => 'csrf@campus.edu', 'phone' => '',
                               'password' => 'password1', 'confirm_password' => 'password1']);
    $karimId = $one('SELECT seller_id FROM seller_profile sp JOIN users u USING (user_id) WHERE u.email = ?',
                    ['karim@campus.edu'])['seller_id'];

    $anon = new Client();
    $anon->get('/');
    $r = $anon->post('/login', ['email' => 'admin@campus.edu', 'password' => 'admin123']);
    check('POST /login without token -> 403', $refused($r));
    check('  ...and no session was started', str_starts_with($anon->get('/me', false)['location'], '/login'));
    $r = $anon->post('/login', ['email' => 'admin@campus.edu', 'password' => 'admin123', 'csrf_token' => 'forged-value']);
    check('POST /login with a wrong token -> 403', $refused($r));

    $r = (new Client())->post('/register', ['full_name' => 'Forged', 'email' => 'forged@campus.edu', 'phone' => '',
                                            'password' => 'password1', 'confirm_password' => 'password1']);
    check('POST /register without token -> 403', $refused($r));
    check('  ...and no user was created', $one('SELECT 1 FROM users WHERE email = ?', ['forged@campus.edu']) === null);

    $r = (new Client())->post('/admin/login', ['email' => 'admin@campus.edu', 'password' => 'admin123']);
    check('POST /admin/login without token -> 403', $refused($r));

    $r = $stu->post('/seller/apply', ['description' => 'A forged application that should not save.']);
    check('POST /seller/apply without token -> 403', $refused($r));
    check('  ...and no application was saved',
          $one('SELECT 1 FROM seller_profile sp JOIN users u USING (user_id) WHERE u.email = ?', ['csrf@campus.edu']) === null);

    $r = $adm->post("/admin/sellers/{$karimId}/reject");
    check('POST /admin/sellers/{id}/reject without token -> 403', $refused($r));
    check('  ...and Karim is still Approved',
          $one('SELECT approval_status FROM seller_profile WHERE seller_id = ?', [$karimId])['approval_status'] === 'Approved');

    $stu->submit('/seller/apply', ['description' => 'Fresh fruit juice and smoothies near the library.']);
    $stuApp = $one('SELECT sp.seller_id FROM seller_profile sp JOIN users u USING (user_id) WHERE u.email = ?', ['csrf@campus.edu']);
    check('seller/apply WITH token saves the application', $stuApp !== null);
    $stuAppId = $stuApp['seller_id'] ?? 0;
    $r = $adm->post("/admin/sellers/{$stuAppId}/approve");
    check('POST /admin/sellers/{id}/approve without token -> 403', $refused($r));
    check('  ...and the application is still Pending',
          $one('SELECT approval_status FROM seller_profile WHERE seller_id = ?', [$stuAppId])['approval_status'] === 'Pending');

    $r = $adm->post('/logout');
    check('POST /logout without token -> 403', $refused($r));
    check('  ...and the admin is still signed in', $adm->get('/admin')['status'] === 200);

    $r = $adm->submit("/admin/sellers/{$stuAppId}/approve");
    check('approve WITH token still works', has_flash($r, 'approved'));

    // ======================= Sessions and headers ===========================
    echo "\n-- Sessions, cookies and headers --\n";
    check('demo passwords hidden on /login by default', !str_contains((new Client())->get('/login')['body'], 'admin123'));
    check('demo passwords hidden on /admin/login by default', !str_contains((new Client())->get('/admin/login')['body'], 'admin123'));

    $fresh = new Client();
    $r = $fresh->get('/');
    $setCookie = implode("\n", $r['headers']['set-cookie'] ?? []);
    check('session cookie is HttpOnly', stripos($setCookie, 'httponly') !== false);
    check('session cookie is SameSite=Lax', stripos($setCookie, 'samesite=lax') !== false);
    check('security headers sent (CSP, X-Frame-Options, nosniff)',
          isset($r['headers']['content-security-policy'], $r['headers']['x-frame-options'], $r['headers']['x-content-type-options']));
    check('no X-Powered-By header', !isset($r['headers']['x-powered-by']));

    $before = $fresh->sessionId();
    $fresh->submit('/login', ['email' => 'karim@campus.edu', 'password' => 'seller123']);
    check('login issues a NEW session id (no session fixation)', $before !== null && $fresh->sessionId() !== $before);
    check('the cookie holds only a random id, not the user', !preg_match('/karim|user_id/i', (string) $fresh->sessionId()));

    $r = (new Client(PORT, null, 'madeupsessionid0123456789abcdefgh'))->get('/admin', false);
    check('a made-up session id is not accepted', str_starts_with($r['location'], '/admin/login'));
    check('session folder is private (0700)', (fileperms($sessionDir) & 0777) === 0700);

    $r = (new Client())->get('/config.local.php');
    check('config.local.php cannot be downloaded', $r['status'] === 404 && !str_contains($r['body'], 'db_password'));
    $r = (new Client())->get('/static/../../config.local.php');
    check('  ...not even with /../ in the path', !str_contains($r['body'], 'db_password'));
    $r = (new Client())->get('/no-such-page');
    check('unknown page -> 404', $r['status'] === 404);
    $r = (new Client())->post('/admin');
    check('POST to a GET-only page -> 405', $r['status'] === 405);

    $laptop = new Client();
    $laptop->submit('/login', ['email' => 'karim@campus.edu', 'password' => 'seller123']);
    $phone = new Client();
    $phone->submit('/login', ['email' => 'karim@campus.edu', 'password' => 'seller123']);
    $stolen = $laptop->sessionId();
    $laptop->submit('/logout');
    $r = (new Client(PORT, null, $stolen))->get('/me', false);
    check('cookie copied before logout no longer works', str_starts_with($r['location'], '/login'));
    check('  ...while the same user\'s other device stays signed in', $phone->get('/me', false)['status'] === 200);

    // Make the phone's sign-in 9 hours old by editing its session file.
    $file = $sessionDir . '/sess_' . $phone->sessionId();
    $data = (string) @file_get_contents($file);
    file_put_contents($file, preg_replace('/login_at\|i:\d+;/', 'login_at|i:' . (time() - 9 * 3600) . ';', $data));
    check('a sign-in older than 8 hours is treated as signed out', str_starts_with($phone->get('/me', false)['location'], '/login'));

    // ======================= Input handling ================================
    echo "\n-- Input handling: injection, escaping, validation --\n";
    $r = (new Client())->submit('/login', ['email' => "' OR '1'='1' -- ", 'password' => "' OR '1'='1"]);
    check("SQL injection in the login form -> plain 'incorrect' (401)", $r['status'] === 401);
    $x = new Client();
    $x->submit('/register', ['full_name' => '<script>alert(1)</script>', 'email' => 'xss@campus.edu', 'phone' => '',
                             'password' => 'password1', 'confirm_password' => 'password1']);
    $body = $x->get('/')['body'];
    check('HTML in a name is shown as text, not run', str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;')
          && !str_contains($body, '<script>alert(1)'));
    $r = (new Client())->submit('/register', ['full_name' => 'Long Phone', 'email' => 'phone@campus.edu',
                                              'phone' => str_repeat('1', 40), 'password' => 'password1', 'confirm_password' => 'password1']);
    check('too-long phone -> clear 400 error (not a database error)', $r['status'] === 400 && has_flash($r, 'at most 20'));
    $r = (new Client())->submit('/register', ['full_name' => 'Dup', 'email' => 'student@campus.edu', 'phone' => '',
                                              'password' => 'password1', 'confirm_password' => 'password1']);
    check('register with a taken email -> 409', $r['status'] === 409);
    $r = (new Client())->get('/login?next[]=x');
    check('a form field sent as an array does not crash the page', $r['status'] === 200);

    // ======================= Rate limiting =================================
    echo "\n-- Rate limiting (each scenario from its own client IP) --\n";
    $tryLogin = fn (Client $cl, string $email, string $password, string $url = '/login'): array
        => $cl->submit($url, ['email' => $email, 'password' => $password], false);

    $atk = new Client(PORT, '10.0.0.1');
    $codes = [];
    for ($i = 0; $i < 5; $i++) {
        $codes[] = $tryLogin($atk, 'karim@campus.edu', "wrong{$i}")['status'];
    }
    check('5 wrong passwords for one account -> 401 each', $codes === [401, 401, 401, 401, 401]);
    $r = $tryLogin($atk, 'karim@campus.edu', 'wrong5');
    check("6th attempt -> 429 'Too many failed sign-in attempts'",
          $r['status'] === 429 && str_contains($r['body'], 'Too many failed sign-in attempts'));
    check('  ...even the RIGHT password is refused while locked', $tryLogin($atk, 'karim@campus.edu', 'seller123')['status'] === 429);
    check('  ...and /admin/login is locked for that account too',
          $tryLogin(new Client(PORT, '10.0.0.9'), 'karim@campus.edu', 'seller123', '/admin/login')['status'] === 429);
    $csrf = $atk->token();  // fetch the token first so only the locked POST is timed
    $started = microtime(true);
    $atk->post('/login', ['email' => 'karim@campus.edu', 'password' => 'wrong6', 'csrf_token' => $csrf], false);
    check('  ...and a locked attempt skips bcrypt (answers in under 100 ms)', microtime(true) - $started < 0.1);
    check('other accounts from the same IP still work', $tryLogin($atk, 'student@campus.edu', 'student123')['status'] === 303);

    $ghost = new Client(PORT, '10.0.0.2');
    for ($i = 0; $i < 5; $i++) {
        $tryLogin($ghost, 'nobody@nowhere.edu', "x{$i}");
    }
    $r = $tryLogin($ghost, 'nobody@nowhere.edu', 'x5');
    check('an unknown email locks the same way (no account enumeration)',
          $r['status'] === 429 && str_contains($r['body'], 'Too many failed sign-in attempts'));

    $exec('UPDATE login_attempt SET attempted_at = attempted_at - INTERVAL 16 MINUTE WHERE email = ?', ['karim@campus.edu']);
    check('lock lifts after 15 minutes', $tryLogin(new Client(PORT, '10.0.0.3'), 'karim@campus.edu', 'seller123')['status'] === 303);

    $spray = new Client(PORT, '10.0.0.4');
    for ($i = 0; $i < 20; $i++) {  // password spraying: 1 guess each on 20 different emails
        $tryLogin($spray, "user{$i}@campus.edu", 'Password1');
    }
    check('20 failures from one IP across many accounts -> that IP is blocked (429)',
          $tryLogin($spray, 'student@campus.edu', 'student123')['status'] === 429);
    check('  ...while the same account from another IP still works',
          $tryLogin(new Client(PORT, '10.0.0.5'), 'student@campus.edu', 'student123')['status'] === 303);

    // ======================= CivicFix ======================================
    echo "\n-- CivicFix: issue reports, photo uploads, feed --\n";
    // First column of the first row of a lookup query, as a string.
    $id = fn (string $sql, array $params) => (string) array_values($one($sql, $params))[0];
    $fixtures = dirname($uploadDir) . '/fixtures';
    @mkdir($fixtures, 0700, true);
    // A tiny valid PNG (no GD), written to a fixture file.
    $png = function (string $name, int $w = 4, int $h = 3) use ($fixtures): string {
        $chunk = fn (string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
        $raw = str_repeat("\x00" . str_repeat("\x20\x80\xc0", $w), $h);
        file_put_contents("{$fixtures}/{$name}", "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
                                              . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', ''));
        return "{$fixtures}/{$name}";
    };
    $storedFiles = fn (): int => count(glob("{$uploadDir}/*") ?: []);
    $issueCount = fn (): int => (int) $one('SELECT COUNT(*) AS n FROM issue_report')['n'];
    $issueCatId = fn (string $name) => $id('SELECT category_id FROM issue_category WHERE category_name = ?', [$name]);
    $areaIdOf = fn (string $name) => $id('SELECT area_id FROM campus_area WHERE area_name = ?', [$name]);
    $report = fn (array $override = []): array => $override + [
        'title' => 'Leaking tap in the cafeteria', 'description' => 'The tap by the counter drips all day.',
        'category_id' => $issueCatId('Plumbing'), 'area_id' => $areaIdOf('Main Building / Floor 6 / Cafeteria'),
    ];
    $issueIdFrom = fn (array $r): ?int => preg_match('#^/civicfix/(\d+)$#', $r['location'], $m) ? (int) $m[1] : null;
    $nothingWritten = function (int $issuesBefore, int $filesBefore) use ($issueCount, $storedFiles): bool {
        return $issueCount() === $issuesBefore && $storedFiles() === $filesBefore;
    };

    $anon = new Client();
    check('signed out: /civicfix -> sign-in', $anon->get('/civicfix', false)['location'] === '/login?next=%2Fcivicfix');
    check('signed out: /civicfix/new -> sign-in', str_starts_with($anon->get('/civicfix/new', false)['location'], '/login'));

    $nadia = new Client();
    $nadia->submit('/login', ['email' => 'student@campus.edu', 'password' => 'student123']);
    $rahim = new Client();
    $rahim->submit('/login', ['email' => 'rahim@campus.edu', 'password' => 'seller123']);

    $r = $nadia->get('/civicfix');
    check('feed loads with "+ Report an issue" and the My reports toggle',
          $r['status'] === 200 && str_contains($r['body'], '+ Report an issue') && str_contains($r['body'], 'href="/civicfix?mine=1"'));
    check('nav shows a CivicFix link when signed in', str_contains($r['body'], '<a href="/civicfix">CivicFix</a>'));
    $r = $nadia->get('/civicfix/new');
    check('report form is multipart', $r['status'] === 200 && str_contains($r['body'], 'enctype="multipart/form-data"'));

    // Report without photos.
    $r = $nadia->submit('/civicfix/new', $report(['title' => 'Dripping tap, no photos']), false);
    $plainId = $issueIdFrom($r);
    check('report with no photos -> 303 to /civicfix/{id}', $r['status'] === 303 && $plainId !== null);
    $row = $one('SELECT ir.status, u.email, (SELECT COUNT(*) FROM issue_image ii WHERE ii.issue_id = ir.issue_id) AS photos
                 FROM issue_report ir JOIN users u USING (user_id) WHERE ir.issue_id = ?', [$plainId ?? 0]);
    check("  ...row has the initial status 'Open', the reporter, no photos",
          $row !== null && $row['status'] === 'Open' && $row['email'] === 'student@campus.edu' && (int) $row['photos'] === 0);
    $r = $nadia->get("/civicfix/{$plainId}");
    check('  ...detail page: title, status, empty photo state, timeline placeholder',
          $r['status'] === 200 && str_contains($r['body'], '<h1>Dripping tap, no photos</h1>') && str_contains($r['body'], '>Open</span>')
          && str_contains($r['body'], 'No photos were attached') && str_contains($r['body'], 'Status timeline and resolution updates will appear here.')
          && has_flash($r, 'Issue reported'));

    // Report with two photos.
    $filesBefore = $storedFiles();
    $a = $png('a.png');
    $r = $nadia->submit('/civicfix/new', $report(['title' => 'Dripping tap, with photos']), false,
                        ['images' => [[$a, 'image/png', 'a.png'], [$png('b.png', 6, 5), 'image/png', 'b.png']]]);
    $photoId = $issueIdFrom($r);
    $images = $db->prepare('SELECT image_id, image_path FROM issue_image WHERE issue_id = ? ORDER BY image_id');
    $images->execute([$photoId ?? 0]);
    $images = $images->fetchAll();
    check('report with 2 PNGs -> 303, 2 issue_image rows, 2 files stored',
          $photoId !== null && count($images) === 2 && $storedFiles() === $filesBefore + 2);
    check('  ...only random names are stored (32 hex + .png)',
          count(array_filter($images, fn ($i) => preg_match('/^[a-f0-9]{32}\.png$/', $i['image_path']))) === 2);
    check('  ...stored files are private (0600)',
          (fileperms("{$uploadDir}/{$images[0]['image_path']}") & 0777) === 0600 && (fileperms($uploadDir) & 0777) === 0700);
    $firstImage = $images[0]['image_id'] ?? 0;
    $r = $nadia->get("/civicfix/images/{$firstImage}");
    check('image URL -> 200, image/png, nosniff, Content-Length, exact bytes',
          $r['status'] === 200 && ($r['headers']['content-type'][0] ?? '') === 'image/png'
          && ($r['headers']['x-content-type-options'][0] ?? '') === 'nosniff'
          && ($r['headers']['content-length'][0] ?? '') === (string) filesize($a) && $r['body'] === file_get_contents($a));
    check('  ...the detail page shows both photos',
          substr_count($nadia->get("/civicfix/{$photoId}")['body'], '<img src="/civicfix/images/') === 2);
    check('signed out: the image URL -> sign-in', str_starts_with($anon->get("/civicfix/images/{$firstImage}", false)['location'], '/login'));

    // Rejected uploads: nothing is written.
    $text = "{$fixtures}/notes.png";
    file_put_contents($text, "this is plain text, not an image\n");
    [$issuesBefore, $filesBefore] = [$issueCount(), $storedFiles()];
    $r = $nadia->submit('/civicfix/new', $report(['title' => 'Kept title']), false, ['images' => [[$text, 'image/png', 'photo.png']]]);
    check('a text file named .png -> 400 "JPEG, PNG or WebP"', $r['status'] === 400 && has_flash($r, 'JPEG, PNG or WebP'));
    check('  ...no row and no file left behind', $nothingWritten($issuesBefore, $filesBefore));
    check('  ...the typed title is kept in the form', str_contains($r['body'], 'value="Kept title"'));
    $r = $nadia->submit('/civicfix/new', $report(), false, ['images' => [[$png('ok.png'), 'image/png', 'ok.png'], [$text, 'image/png', 'bad.png']]]);
    check('1 good + 1 bad photo -> 400, the good one is not stored either', $r['status'] === 400 && $nothingWritten($issuesBefore, $filesBefore));
    $six = array_map(fn ($n) => [$png("six{$n}.png"), 'image/png', "six{$n}.png"], range(1, 6));
    $r = $nadia->submit('/civicfix/new', $report(), false, ['images' => $six]);
    check('6 photos -> 400 "at most 5", nothing written', $r['status'] === 400 && has_flash($r, 'at most 5') && $nothingWritten($issuesBefore, $filesBefore));
    $big = "{$fixtures}/big.png";
    file_put_contents($big, file_get_contents($png('head.png')) . str_repeat("\0", 5 * 1024 * 1024));
    $r = $nadia->submit('/civicfix/new', $report(), false, ['images' => [[$big, 'image/png', 'big.png']]]);
    check('a photo over 5 MB -> 400, nothing written', $r['status'] === 400 && has_flash($r, '5 MB or smaller') && $nothingWritten($issuesBefore, $filesBefore));
    $r = $nadia->submit('/civicfix/new', $report(['title' => '', 'description' => 'Kept description']), false);
    check('missing title -> 400, description kept', $r['status'] === 400 && has_flash($r, 'give the issue a title') && str_contains($r['body'], 'Kept description'));
    $r = $nadia->submit('/civicfix/new', $report(['category_id' => '9999', 'area_id' => 'abc']), false);
    check('unknown category and bad area -> 400', $r['status'] === 400 && has_flash($r, 'category') && has_flash($r, 'campus area')
          && $nothingWritten($issuesBefore, $filesBefore));
    $r = $nadia->post('/civicfix/new', $report(), true, ['images' => [[$png('csrf.png'), 'image/png', 'csrf.png']]]);
    check('POST without CSRF token -> 403, nothing written', $refused($r) && $nothingWritten($issuesBefore, $filesBefore));

    // Feed filters.
    $r = $rahim->submit('/civicfix/new', $report(['title' => 'Library lights flicker <b>badly</b>', 'category_id' => $issueCatId('Electrical'),
                                                 'area_id' => $areaIdOf('Main Building / Floor 8 / Library')]), false);
    $rahimId = $issueIdFrom($r);
    $shown = fn (array $r, string $title): bool => str_contains($r['body'], '>' . htmlspecialchars($title) . '</a></h2>');
    $r = $nadia->get('/civicfix');
    check('All issues shows everyone\'s reports', $shown($r, 'Dripping tap, no photos') && $shown($r, 'Library lights flicker <b>badly</b>'));
    check('  ...titles are escaped', str_contains($r['body'], 'flicker &lt;b&gt;badly&lt;/b&gt;'));
    check('  ...an issue with photos shows a thumbnail', str_contains($r['body'], "<img src=\"/civicfix/images/{$firstImage}\""));
    $r = $nadia->get('/civicfix?mine=1');
    check('mine=1 shows only my reports', $shown($r, 'Dripping tap, no photos') && !$shown($r, 'Library lights flicker <b>badly</b>'));
    $r = $rahim->get('/civicfix?mine=1');
    check('  ...and for another user, only theirs', $shown($r, 'Library lights flicker <b>badly</b>') && !$shown($r, 'Dripping tap, no photos'));
    $r = $nadia->get('/civicfix?category_id=' . $issueCatId('Electrical'));
    check('category_id filters', $shown($r, 'Library lights flicker <b>badly</b>') && !$shown($r, 'Dripping tap, no photos'));
    $r = $nadia->get('/civicfix?area_id=' . $areaIdOf('Main Building / Floor 6 / Cafeteria'));
    check('area_id filters', $shown($r, 'Dripping tap, no photos') && !$shown($r, 'Library lights flicker <b>badly</b>'));
    $r = $nadia->get('/civicfix?status=Resolved');
    check('status filters (no Resolved issues yet)', str_contains($r['body'], 'No issues match these filters'));
    $r = $nadia->get('/civicfix?status=Bogus&category_id=abc&mine=yes');
    check('invalid filter values are ignored (200, everything shown)',
          $r['status'] === 200 && $shown($r, 'Dripping tap, no photos') && $shown($r, 'Library lights flicker <b>badly</b>'));

    // Not found.
    check('unknown issue id -> 404', $nadia->get('/civicfix/999999')['status'] === 404);
    check('unknown image id -> 404', $nadia->get('/civicfix/images/999999')['status'] === 404);
    $exec('UPDATE issue_image SET image_path = ? WHERE image_id = ?', ['../../config.local.php', $firstImage]);
    $r = $nadia->get("/civicfix/images/{$firstImage}");
    check('a stored path that is not a generated name -> 404', $r['status'] === 404 && !str_contains($r['body'], 'db_password'));

    // Admin-only delete. Put the real filename back first (changed above).
    $exec('UPDATE issue_image SET image_path = ? WHERE image_id = ?', [$images[0]['image_path'], $firstImage]);
    $issueRows = fn (int $issue): int => (int) $one('SELECT COUNT(*) AS n FROM issue_report WHERE issue_id = ?', [$issue])['n'];
    $imageRows = fn (int $issue): int => (int) $one('SELECT COUNT(*) AS n FROM issue_image WHERE issue_id = ?', [$issue])['n'];
    $deleteForm = "action=\"/civicfix/{$photoId}/delete\"";

    $r = $anon->submit("/civicfix/{$photoId}/delete", [], false);
    check('admin delete: signed out -> /admin/login, issue kept',
          str_starts_with($r['location'], '/admin/login') && $issueRows($photoId) === 1);
    $r = $nadia->submit("/civicfix/{$photoId}/delete", [], false);
    check('admin delete: the reporter (not admin) -> 403, issue kept', $r['status'] === 403 && $issueRows($photoId) === 1);
    $r = $rahim->submit("/civicfix/{$photoId}/delete", [], false);
    check('admin delete: another student -> 403, issue kept', $r['status'] === 403 && $issueRows($photoId) === 1);
    check('admin delete: non-admins see no Delete button (detail or feed)',
          !str_contains($nadia->get("/civicfix/{$photoId}")['body'], $deleteForm)
          && !str_contains($nadia->get('/civicfix')['body'], $deleteForm));

    $civicAdmin = new Client();
    $civicAdmin->submit('/login', ['email' => 'admin@campus.edu', 'password' => 'admin123']);
    check('admin delete: admin sees the Delete button (detail and feed)',
          str_contains($civicAdmin->get("/civicfix/{$photoId}")['body'], $deleteForm)
          && str_contains($civicAdmin->get('/civicfix')['body'], $deleteForm));
    $r = $civicAdmin->post("/civicfix/{$photoId}/delete", ['csrf_token' => 'forged-value'], false);
    check('admin delete: forged CSRF token -> 403, issue kept', $r['status'] === 403 && $issueRows($photoId) === 1);

    // A status_history row must go with the issue (ON DELETE CASCADE).
    $exec("INSERT INTO status_history (issue_id, changed_by_user_id, old_status, new_status)
           SELECT ?, user_id, 'Open', 'In Progress' FROM users WHERE email = 'admin@campus.edu'", [$photoId]);
    $filesBefore = $storedFiles();
    $r = $civicAdmin->submit("/civicfix/{$photoId}/delete", [], false);
    check('admin delete: admin -> 303 to /civicfix', $r['status'] === 303 && $r['location'] === '/civicfix');
    check('  ...issue, photo rows and history rows are gone', $issueRows($photoId) === 0 && $imageRows($photoId) === 0
          && (int) $one('SELECT COUNT(*) AS n FROM status_history WHERE issue_id = ?', [$photoId])['n'] === 0);
    check('  ...both photo files are deleted from disk', $storedFiles() === $filesBefore - 2
          && !is_file("{$uploadDir}/{$images[0]['image_path']}") && !is_file("{$uploadDir}/{$images[1]['image_path']}"));
    check('  ...a success message is shown', has_flash($civicAdmin->get('/civicfix'), "Issue #{$photoId} was deleted."));
    check('  ...the issue page and its photo URL now 404', $civicAdmin->get("/civicfix/{$photoId}")['status'] === 404
          && $civicAdmin->get("/civicfix/images/{$firstImage}")['status'] === 404);
    check('admin delete: deleting it again -> 404', $civicAdmin->submit("/civicfix/{$photoId}/delete", [], false)['status'] === 404);
    check('admin delete: other issues are untouched', $issueRows($plainId) === 1);

    // ======================= Seller menu management =========================
    echo "\n-- Seller menu: items, allergens, daily listings, ownership --\n";
    $count = fn (string $sql, array $params = []): int => (int) array_values($one($sql, $params))[0];
    $itemCount = fn (): int => $count('SELECT COUNT(*) FROM menu_item');
    $listingCount = fn (): int => $count('SELECT COUNT(*) FROM daily_listing');
    $foodCat = fn (string $name) => $id('SELECT category_id FROM food_category WHERE category_name = ?', [$name]);
    $allergen = fn (string $name) => $id('SELECT allergen_id FROM allergen WHERE allergen_name = ?', [$name]);
    $pickup = fn (string $name) => $id('SELECT pickup_id FROM pickup_point WHERE location_name = ?', [$name]);
    $itemIdOf = fn (string $name) => $id('SELECT item_id FROM menu_item WHERE item_name = ?', [$name]);
    $dhaka = new DateTimeZone('Asia/Dhaka');
    $inTwoDays = (new DateTimeImmutable('now', $dhaka))->modify('+2 days')->format('Y-m-d');
    $twoDaysAgo = (new DateTimeImmutable('now', $dhaka))->modify('-2 days')->format('Y-m-d');
    $listingFields = fn (array $override = []): array => $override + [
        'item_id' => $itemIdOf('Milk Tea'), 'pickup_id' => $pickup('Cafeteria Counter'), 'listing_date' => $inTwoDays,
        'order_cutoff_time' => '18:00', 'unit_price' => '25', 'available_quantity' => '30',
    ];

    // Rahim was approved earlier in this run; put him back to a PENDING
    // application without the seller role, as in the demo data.
    $exec("UPDATE seller_profile SET approval_status = 'Pending'
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'rahim@campus.edu')");
    $exec("DELETE FROM has_role
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'rahim@campus.edu')
             AND role_id = (SELECT role_id FROM role WHERE role_name = 'seller')");

    // --- Access control ---------------------------------------------------
    $anon = new Client();
    check('signed out: GET /menu -> sign-in', $anon->get('/menu', false)['location'] === '/login?next=%2Fmenu');
    [$itemsBefore, $listingsBefore] = [$itemCount(), $listingCount()];
    check('signed out: POST /menu -> sign-in, nothing written',
          str_starts_with($anon->submit('/menu', ['item_name' => 'Anon dish', 'category_id' => $foodCat('Snacks')], false)['location'], '/login')
          && $itemCount() === $itemsBefore);
    $stu = new Client();
    $stu->submit('/login', ['email' => 'student@campus.edu', 'password' => 'student123']);
    check('student: GET /menu -> 403', $stu->get('/menu')['status'] === 403);
    $r = $stu->submit('/menu', ['item_name' => 'Student dish', 'category_id' => $foodCat('Snacks')]);
    check('student: POST /menu -> 403, nothing written', $r['status'] === 403 && $itemCount() === $itemsBefore);
    check('student: no My Menu link', !str_contains($stu->get('/')['body'], 'href="/menu"'));
    $pending = new Client();
    $pending->submit('/login', ['email' => 'rahim@campus.edu', 'password' => 'seller123']);
    check('pending seller (rahim): GET /menu -> 403', $pending->get('/menu')['status'] === 403);
    $r = $pending->submit('/menu', ['item_name' => 'Rahim dish', 'category_id' => $foodCat('Rice Meals')]);
    check('pending seller (rahim): POST /menu -> 403, nothing written', $r['status'] === 403 && $itemCount() === $itemsBefore);
    $exec("INSERT INTO has_role (user_id, role_id)
           SELECT u.user_id, r.role_id FROM users u, role r WHERE u.email = 'rahim@campus.edu' AND r.role_name = 'seller'");
    check('seller ROLE without an Approved application -> still 403', $pending->get('/menu')['status'] === 403);
    $exec("DELETE FROM has_role
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'rahim@campus.edu')
             AND role_id = (SELECT role_id FROM role WHERE role_name = 'seller')");

    // --- Happy path as Karim -----------------------------------------------
    $karim = new Client(PORT, '10.0.1.1');
    $karim->submit('/login', ['email' => 'karim@campus.edu', 'password' => 'seller123']);
    $r = $karim->get('/menu');
    check('karim: GET /menu -> 200 with his seeded items and both forms',
          $r['status'] === 200 && str_contains($r['body'], 'Chicken Biryani') && str_contains($r['body'], 'action="/menu/listings"')
          && str_contains($r['body'], 'name="allergen_ids[]"'));
    check('karim: nav shows My Menu', str_contains($r['body'], '<a href="/menu">My Menu</a>'));

    $r = $karim->submit('/menu', ['item_name' => 'Fuchka Plate', 'category_id' => $foodCat('Snacks'),
                                  'description' => 'Crispy shells with spiced potato and tamarind water.',
                                  'allergen_ids' => [$allergen('Gluten'), $allergen('Peanuts')]], false);
    $fuchka = $one("SELECT mi.item_id, mi.seller_id, u.email FROM menu_item mi
                    JOIN seller_profile sp USING (seller_id) JOIN users u USING (user_id) WHERE mi.item_name = 'Fuchka Plate'");
    check('create item -> 303 /menu; row belongs to karim', $r['location'] === '/menu' && ($fuchka['email'] ?? '') === 'karim@campus.edu');
    $fuchkaId = (int) ($fuchka['item_id'] ?? 0);
    check('  ...with 2 allergen tags in filters', $count('SELECT COUNT(*) FROM filters WHERE item_id = ?', [$fuchkaId]) === 2);
    $r = $karim->get('/menu');
    check('  ...flash + listed with allergen badges', has_flash($r, 'Fuchka Plate') && str_contains($r['body'], '<span class="badge">Peanuts</span>'));
    $r = $karim->get("/menu/{$fuchkaId}/edit");
    check('edit page -> 200 with the stored values', $r['status'] === 200 && str_contains($r['body'], 'value="Fuchka Plate"')
          && substr_count($r['body'], ' checked>') === 2);
    $r = $karim->submit("/menu/{$fuchkaId}/edit", ['item_name' => 'Fuchka Deluxe', 'category_id' => $foodCat('Snacks'),
                                                   'description' => '', 'allergen_ids' => [$allergen('Gluten')]], false);
    $row = $one('SELECT item_name, description FROM menu_item WHERE item_id = ?', [$fuchkaId]);
    check('edit item -> 303; name changed, description cleared', $r['location'] === '/menu' && $row['item_name'] === 'Fuchka Deluxe' && $row['description'] === null);
    check('  ...allergen tags replaced (now 1)', $count('SELECT COUNT(*) FROM filters WHERE item_id = ?', [$fuchkaId]) === 1);

    $r = $karim->submit('/menu/listings', $listingFields(['item_id' => $fuchkaId, 'unit_price' => '45.50', 'available_quantity' => '20']), false);
    $listing = $one('SELECT listing_id, unit_price, available_quantity, listing_date, order_cutoff_time FROM daily_listing WHERE item_id = ?', [$fuchkaId]);
    check('publish listing -> 303; row saved', $r['location'] === '/menu' && $listing !== null && $listing['unit_price'] === '45.50'
          && (int) $listing['available_quantity'] === 20 && $listing['listing_date'] === $inTwoDays && $listing['order_cutoff_time'] === '18:00:00');
    $listingId = (int) ($listing['listing_id'] ?? 0);
    check('  ...shown as Open on /menu', str_contains($karim->get('/menu')['body'], "#{$listingId}</span>"));
    $r = $karim->submit("/menu/listings/{$listingId}/edit", ['unit_price' => '50', 'available_quantity' => '5',
                        'pickup_id' => $pickup('Main Lobby Desk'), 'order_cutoff_time' => '19:30'], false);
    $row = $one('SELECT unit_price, available_quantity, pickup_id, order_cutoff_time FROM daily_listing WHERE listing_id = ?', [$listingId]);
    check('update listing price/stock/pickup/cut-off -> saved', $r['location'] === '/menu' && $row['unit_price'] === '50.00'
          && (int) $row['available_quantity'] === 5 && (string) $row['pickup_id'] === $pickup('Main Lobby Desk') && $row['order_cutoff_time'] === '19:30:00');
    $r = $karim->submit("/menu/{$fuchkaId}/delete");
    check('deleting an item that still has a listing is refused (no cascade)',
          has_flash($r, 'has daily listings') && $count('SELECT COUNT(*) FROM daily_listing WHERE listing_id = ?', [$listingId]) === 1);
    $r = $karim->submit("/menu/listings/{$listingId}/delete");
    check('delete unused listing -> gone', has_flash($r, 'deleted') && $count('SELECT COUNT(*) FROM daily_listing WHERE listing_id = ?', [$listingId]) === 0);
    $r = $karim->submit("/menu/{$fuchkaId}/delete");
    check('delete unused item -> item and its tags gone', has_flash($r, 'deleted')
          && $count('SELECT COUNT(*) FROM menu_item WHERE item_id = ?', [$fuchkaId]) === 0
          && $count('SELECT COUNT(*) FROM filters WHERE item_id = ?', [$fuchkaId]) === 0);

    // A listing with an order line cannot be deleted (order_item RESTRICT).
    $teaListing = (int) $id('SELECT dl.listing_id FROM daily_listing dl JOIN menu_item mi USING (item_id) WHERE mi.item_name = ?', ['Milk Tea']);
    $exec("INSERT INTO food_order (user_id, seller_id)
           SELECT u.user_id, mi.seller_id FROM users u, menu_item mi WHERE u.email = 'student@campus.edu' AND mi.item_name = 'Milk Tea'");
    $exec('INSERT INTO order_item (order_id, listing_id, quantity, unit_price) VALUES (LAST_INSERT_ID(), ?, 1, 20)', [$teaListing]);
    $r = $karim->submit("/menu/listings/{$teaListing}/delete");
    check('a listing with orders -> friendly refusal, still there',
          has_flash($r, 'already has orders') && $count('SELECT COUNT(*) FROM daily_listing WHERE listing_id = ?', [$teaListing]) === 1);

    // --- Validation ------------------------------------------------------------
    $itemsBefore = $itemCount();
    $listingsBefore = $listingCount();
    $r = $karim->submit('/menu/listings', $listingFields(['unit_price' => '-5']));
    check('negative price -> 400, nothing written', $r['status'] === 400 && has_flash($r, 'Price must be') && $listingCount() === $listingsBefore);
    $r = $karim->submit('/menu/listings', $listingFields(['available_quantity' => '-1']));
    check('negative quantity -> 400, nothing written', $r['status'] === 400 && has_flash($r, 'Quantity must be') && $listingCount() === $listingsBefore);
    $r = $karim->submit('/menu/listings', $listingFields(['listing_date' => $twoDaysAgo]));
    check('a date in the past -> 400', $r['status'] === 400 && has_flash($r, 'cannot be in the past'));
    $r = $karim->submit('/menu/listings', $listingFields(['listing_date' => '2026-02-30', 'order_cutoff_time' => '25:00']));
    check('impossible date and time -> 400 with both messages', $r['status'] === 400 && has_flash($r, 'Listing date must be') && has_flash($r, 'Cut-off time must be'));
    $r = $karim->submit('/menu/listings', $listingFields(['pickup_id' => '999999']));
    check('unknown pickup point -> 400', $r['status'] === 400 && has_flash($r, 'pickup point') && $listingCount() === $listingsBefore);
    $r = $karim->submit("/menu/listings/{$teaListing}/edit", ['unit_price' => '-1', 'available_quantity' => '-3',
                        'pickup_id' => $pickup('Cafeteria Counter'), 'order_cutoff_time' => '18:00']);
    check('listing update with negative price/quantity -> 400, unchanged', $r['status'] === 400
          && $one('SELECT unit_price FROM daily_listing WHERE listing_id = ?', [$teaListing])['unit_price'] === '20.00');
    $r = $karim->submit('/menu', ['item_name' => '', 'category_id' => $foodCat('Snacks'), 'description' => 'Kept description']);
    check('missing dish name -> 400, typed description kept', $r['status'] === 400 && str_contains($r['body'], 'Kept description'));
    $r = $karim->submit('/menu', ['item_name' => str_repeat('x', 101), 'category_id' => $foodCat('Snacks')]);
    check('dish name over 100 characters -> 400', $r['status'] === 400 && $itemCount() === $itemsBefore);
    $r = $karim->submit('/menu', ['item_name' => 'Bad tags', 'category_id' => $foodCat('Snacks'), 'allergen_ids' => ['99999']]);
    check('unknown allergen id -> 400, nothing written', $r['status'] === 400 && has_flash($r, 'allergens from the list') && $itemCount() === $itemsBefore);
    $r = $karim->submit('/menu', ['item_name' => 'Bad tags', 'category_id' => $foodCat('Snacks'), 'allergen_ids' => ['1 OR 1=1']]);
    check('non-numeric allergen id -> 400', $r['status'] === 400 && $itemCount() === $itemsBefore);
    $r = $karim->submit('/menu', ['item_name' => 'Bad category', 'category_id' => '999999']);
    check('unknown category -> 400', $r['status'] === 400 && has_flash($r, 'category') && $itemCount() === $itemsBefore);
    $karim->submit('/menu', ['item_name' => '<script>alert(1)</script>', 'category_id' => $foodCat('Snacks')]);
    $body = $karim->get('/menu')['body'];
    check('a dish name with HTML is shown as text', str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($body, '<script>alert(1)'));

    // --- CSRF ----------------------------------------------------------------
    [$itemsBefore, $listingsBefore] = [$itemCount(), $listingCount()];
    $r = $karim->post('/menu', ['item_name' => 'Forged dish', 'category_id' => $foodCat('Snacks')]);
    check('POST /menu without token -> 403, nothing written', $refused($r) && $itemCount() === $itemsBefore);
    $r = $karim->post('/menu/listings', $listingFields());
    check('POST /menu/listings without token -> 403, nothing written', $refused($r) && $listingCount() === $listingsBefore);
    $biryani = $itemIdOf('Chicken Biryani');
    $r = $karim->post("/menu/{$biryani}/delete");
    check('POST delete without token -> 403, item kept', $refused($r) && $count('SELECT COUNT(*) FROM menu_item WHERE item_id = ?', [$biryani]) === 1);

    // --- Ownership (IDOR): another approved seller attacks Karim's rows -------
    $other = new Client(PORT, '10.0.1.2');
    $other->submit('/login', ['email' => 'csrf@campus.edu', 'password' => 'password1']);
    check('other approved seller can open their own /menu', $other->get('/menu')['status'] === 200);
    $r = $other->get('/menu');
    check('  ...and does not see Karim\'s items', !str_contains($r['body'], 'Vegetable Khichuri') && str_contains($r['body'], 'No menu items yet'));
    check('other seller: GET Karim\'s item edit page -> 404', $other->get("/menu/{$biryani}/edit")['status'] === 404);
    $r = $other->submit("/menu/{$biryani}/edit", ['item_name' => 'Hijacked', 'category_id' => $foodCat('Snacks')]);
    check('other seller: POST edit Karim\'s item -> 404, unchanged',
          $r['status'] === 404 && $one('SELECT item_name FROM menu_item WHERE item_id = ?', [$biryani])['item_name'] === 'Chicken Biryani');
    $r = $other->submit("/menu/{$biryani}/delete");
    check('other seller: delete Karim\'s item -> 404, kept', $r['status'] === 404 && $count('SELECT COUNT(*) FROM menu_item WHERE item_id = ?', [$biryani]) === 1);
    $listingsBefore = $listingCount();
    $r = $other->submit('/menu/listings', $listingFields(['item_id' => $biryani]));
    check('other seller: list Karim\'s item -> 400, nothing written', $r['status'] === 400 && has_flash($r, 'one of your menu items') && $listingCount() === $listingsBefore);
    $r = $other->submit("/menu/listings/{$teaListing}/edit", ['unit_price' => '1', 'available_quantity' => '0',
                        'pickup_id' => $pickup('Cafeteria Counter'), 'order_cutoff_time' => '18:00']);
    check('other seller: edit Karim\'s listing -> 404, unchanged', $r['status'] === 404
          && $one('SELECT unit_price FROM daily_listing WHERE listing_id = ?', [$teaListing])['unit_price'] === '20.00');
    $khichuriListing = (int) $id('SELECT dl.listing_id FROM daily_listing dl JOIN menu_item mi USING (item_id) WHERE mi.item_name = ?', ['Vegetable Khichuri']);
    $r = $other->submit("/menu/listings/{$khichuriListing}/delete");
    check('other seller: delete Karim\'s listing -> 404, kept', $r['status'] === 404
          && $count('SELECT COUNT(*) FROM daily_listing WHERE listing_id = ?', [$khichuriListing]) === 1);
    check('unknown item id -> 404', $karim->get('/menu/999999/edit')['status'] === 404);

    // ======================= Browse food (users + sellers) ===================
    echo "\n-- Browse food: every user and seller sees approved sellers' open listings --\n";
    $listed = fn (array $r, string $dish): bool => (bool) preg_match('#<a href="/food/\d+">' . preg_quote($dish, '#') . '</a>#', $r['body']);
    $guest = new Client();
    check('signed out: GET /food -> sign-in', $guest->get('/food', false)['location'] === '/login?next=%2Ffood');
    check('signed out: GET /food/{id} -> sign-in', str_starts_with($guest->get('/food/1', false)['location'], '/login'));
    $home = $guest->get('/')['body'];
    check('signed out: no Browse Food link in the nav or on the homepage', !str_contains($home, 'href="/food"'));
    foreach (['student' => $stu, 'pending seller (rahim)' => $pending, 'approved seller (karim)' => $karim] as $who => $client) {
        $r = $client->get('/food');
        check("{$who}: GET /food -> 200 with open listings", $r['status'] === 200 && $listed($r, 'Chicken Biryani'));
    }
    $r = $stu->get('/food');
    check('student: nav has Browse Food', str_contains($r['body'], '<a href="/food">Browse Food</a>'));
    check('expired and sold-out listings are not shown', !$listed($r, 'Egg Puri') && !$listed($r, 'Rasmalai'));
    check('category filter narrows the list', ($f = $stu->get('/food?category_id=' . $foodCat('Snacks'))) && $listed($f, 'Beef Singara') && !$listed($f, 'Chicken Biryani'));

    // What a seller publishes on /menu appears on /food for everyone.
    $karim->submit('/menu', ['item_name' => 'Mango Lassi', 'category_id' => $foodCat('Beverages'),
                             'description' => 'Chilled yoghurt and mango.', 'allergen_ids' => [$allergen('Dairy')]]);
    $lassi = $itemIdOf('Mango Lassi');
    check('student does not see an item before it is listed', !$listed($stu->get('/food'), 'Mango Lassi'));
    $karim->submit('/menu/listings', $listingFields(['item_id' => $lassi, 'unit_price' => '55', 'available_quantity' => '12']));
    $lassiListing = (int) $id('SELECT listing_id FROM daily_listing WHERE item_id = ?', [$lassi]);
    check('a listing karim publishes on /menu appears on /food for a student', $listed($stu->get('/food'), 'Mango Lassi'));
    check('  ...and for another seller', $listed($other->get('/food'), 'Mango Lassi'));
    $r = $stu->get("/food/{$lassiListing}");
    check('  ...its detail page shows price, seller and allergen', $r['status'] === 200 && str_contains($r['body'], '55')
          && str_contains($r['body'], 'Karim') && str_contains($r['body'], 'Dairy'));
    $stu->submit('/food/allergies', ['allergen_ids' => [$allergen('Dairy')]]);
    check('a student who avoids Dairy can hide it', !$listed($stu->get('/food?hide_allergens=1'), 'Mango Lassi')
          && $listed($stu->get('/food?hide_allergens=1'), 'Vegetable Khichuri'));
    $stu->submit('/food/allergies', []);
    $karim->submit("/menu/listings/{$lassiListing}/edit", ['unit_price' => '55', 'available_quantity' => '0',
                   'pickup_id' => $pickup('Cafeteria Counter'), 'order_cutoff_time' => '18:00']);
    check('setting the quantity to 0 on /menu removes it from /food', !$listed($stu->get('/food'), 'Mango Lassi'));

    // A seller who is no longer approved disappears from /food.
    $exec("UPDATE seller_profile SET approval_status = 'Pending'
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'karim@campus.edu')");
    $r = $stu->get('/food');
    check('an unapproved seller\'s listings are hidden', !$listed($r, 'Chicken Biryani'));
    check('  ...and they cannot open /menu', $karim->get('/menu')['status'] === 403);
    $exec("UPDATE seller_profile SET approval_status = 'Approved'
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'karim@campus.edu')");
    check('re-approved: listings are back', $listed($stu->get('/food'), 'Chicken Biryani'));

    // ======================= Dish photos ======================================
    echo "\n-- Dish photos: sellers add them on /menu, signed-in users see them on /food --\n";
    $menuDir = dirname($uploadDir) . '/menu_uploads';
    $menuFiles = fn (): int => count(glob("{$menuDir}/*") ?: []);
    $photoRows = fn (?int $item = null): int => $item === null
        ? $count('SELECT COUNT(*) FROM menu_item_image')
        : $count('SELECT COUNT(*) FROM menu_item_image WHERE item_id = ?', [$item]);
    // Multipart forms carry array fields as flat "name[i]" keys.
    $dish = fn (string $name, array $extra = []): array => $extra + [
        'item_name' => $name, 'category_id' => $foodCat('Snacks'), 'description' => 'With photos.',
        'allergen_ids[0]' => $allergen('Gluten'),
    ];
    $pngFile = fn (string $n) => [$png($n), 'image/png', $n];

    $r = $karim->submit('/menu', $dish('Chotpoti Bowl'), false,
                        ['photos' => [$pngFile('c1.png'), [$png('c2.png', 6, 5), 'image/png', 'c2.png']]]);
    $chotpoti = (int) $itemIdOf('Chotpoti Bowl');
    check('add a dish with 2 photos -> 303; 2 rows and 2 files (0600)', $r['location'] === '/menu' && $photoRows($chotpoti) === 2
          && $menuFiles() === 2 && (fileperms(glob("{$menuDir}/*")[0]) & 0777) === 0600 && (fileperms($menuDir) & 0777) === 0700);
    check('  ...allergen tag saved with the multipart form', $count('SELECT COUNT(*) FROM filters WHERE item_id = ?', [$chotpoti]) === 1);
    $stored = $one('SELECT image_id, image_path FROM menu_item_image WHERE item_id = ? ORDER BY image_id', [$chotpoti]);
    check('  ...only a random filename is stored', (bool) preg_match('/^[a-f0-9]{32}\.png$/', $stored['image_path']));
    $body = $karim->get('/menu')['body'];
    check('My Menu shows the dish thumbnail', str_contains($body, 'src="/menu/photos/' . $stored['image_id'] . '"'));

    check('signed out: photo URL -> sign-in', str_starts_with($guest->get('/menu/photos/' . $stored['image_id'], false)['location'], '/login'));
    $r = $stu->get('/menu/photos/' . $stored['image_id']);
    check('photo URL (signed in) -> 200, image/png, nosniff, exact bytes', $r['status'] === 200
          && ($r['headers']['content-type'][0] ?? '') === 'image/png' && ($r['headers']['x-content-type-options'][0] ?? '') === 'nosniff'
          && $r['body'] === file_get_contents($png('c1.png')));
    check('unknown photo id -> 404', $stu->get('/menu/photos/999999')['status'] === 404);

    // Listed: the cover photo on /food and the gallery on the dish page.
    $karim->submit('/menu/listings', $listingFields(['item_id' => $chotpoti, 'unit_price' => '40', 'available_quantity' => '8']));
    $chotListing = (int) $id('SELECT listing_id FROM daily_listing WHERE item_id = ?', [$chotpoti]);
    check('Browse Food card shows the dish\'s first photo', str_contains($stu->get('/food')['body'], 'src="/menu/photos/' . $stored['image_id'] . '"'));
    check('dishes without photos say "No photo yet"', str_contains($stu->get('/food')['body'], 'No photo yet'));
    $r = $stu->get("/food/{$chotListing}");
    check('dish page shows both photos', substr_count($r['body'], 'src="/menu/photos/') === 2);

    // Validation: everything is checked before anything is written.
    [$rowsBefore, $filesBefore, $itemsBefore] = [$photoRows(), $menuFiles(), $itemCount()];
    $r = $karim->submit('/menu', $dish('Fake photo dish'), false, ['photos' => [[$text, 'image/png', 'photo.png']]]);
    check('a text file named .png -> 400, no item, row or file', $r['status'] === 400 && has_flash($r, 'JPEG, PNG or WebP')
          && $itemCount() === $itemsBefore && $photoRows() === $rowsBefore && $menuFiles() === $filesBefore);
    check('  ...typed name kept, and told to re-pick photos', str_contains($r['body'], 'value="Fake photo dish"') && has_flash($r, 'not kept'));
    $r = $karim->submit('/menu', $dish('Too many photos'), false,
                        ['photos' => array_map(fn ($i) => $pngFile("m{$i}.png"), range(1, 4))]);
    check('4 photos on a new dish -> 400 "at most 3", nothing written', $r['status'] === 400 && has_flash($r, 'at most 3')
          && $itemCount() === $itemsBefore && $menuFiles() === $filesBefore);
    $r = $karim->submit('/menu', $dish('One bad photo'), false, ['photos' => [$pngFile('ok1.png'), [$text, 'image/png', 'b.png']]]);
    check('one good + one bad photo -> 400, the good one is not stored either', $r['status'] === 400 && $menuFiles() === $filesBefore);
    $r = $karim->post('/menu', $dish('Forged photo dish'), true, ['photos' => [$pngFile('f.png')]]);
    check('no CSRF token with a photo -> 403, nothing written', $refused($r) && $menuFiles() === $filesBefore && $itemCount() === $itemsBefore);

    // Edit: add one more (3 total), then a 4th is refused.
    $editFields = $dish('Chotpoti Bowl');
    $r = $karim->submit("/menu/{$chotpoti}/edit", $editFields, false, ['photos' => [$pngFile('c3.png')]]);
    check('edit adds a 3rd photo', $r['location'] === '/menu' && $photoRows($chotpoti) === 3);
    $r = $karim->get("/menu/{$chotpoti}/edit");
    check('edit page shows 3 photos with Remove buttons, no picker at the limit',
          substr_count($r['body'], 'Remove</button>') === 3 && !str_contains($r['body'], 'name="photos[]"'));
    $r = $karim->submit("/menu/{$chotpoti}/edit", $editFields, false, ['photos' => [$pngFile('c4.png')]]);
    check('a 4th photo -> 400 "Remove one first", still 3', $r['status'] === 400 && has_flash($r, 'Remove one first') && $photoRows($chotpoti) === 3);

    // Ownership: other sellers cannot remove Karim's photos.
    $r = $other->submit("/menu/{$chotpoti}/photos/{$stored['image_id']}/delete");
    check('other seller removing Karim\'s photo -> 404, kept', $r['status'] === 404 && $photoRows($chotpoti) === 3);
    $r = $stu->submit("/menu/{$chotpoti}/photos/{$stored['image_id']}/delete");
    check('a student removing a photo -> 403', $r['status'] === 403 && $photoRows($chotpoti) === 3);
    $filesBefore = $menuFiles();
    $r = $karim->submit("/menu/{$chotpoti}/photos/{$stored['image_id']}/delete");
    check('Karim removes a photo -> row and file gone', has_flash($r, 'Photo removed') && $photoRows($chotpoti) === 2
          && $menuFiles() === $filesBefore - 1 && !is_file("{$menuDir}/{$stored['image_path']}"));
    check('the removed photo\'s URL -> 404', $stu->get('/menu/photos/' . $stored['image_id'])['status'] === 404);

    // Unapproved seller: photos hidden from others, still visible to themself.
    $nextPhoto = (int) $id('SELECT MIN(image_id) FROM menu_item_image WHERE item_id = ?', [$chotpoti]);
    $exec("UPDATE seller_profile SET approval_status = 'Pending'
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'karim@campus.edu')");
    check('unapproved seller\'s photos -> 404 for others', $stu->get("/menu/photos/{$nextPhoto}")['status'] === 404);
    check('  ...but the seller still sees their own', $karim->get("/menu/photos/{$nextPhoto}")['status'] === 200);
    $exec("UPDATE seller_profile SET approval_status = 'Approved'
           WHERE user_id = (SELECT user_id FROM users WHERE email = 'karim@campus.edu')");

    // Deleting the dish removes its photo rows and files.
    $karim->submit("/menu/listings/{$chotListing}/delete");
    $filesBefore = $menuFiles();
    $r = $karim->submit("/menu/{$chotpoti}/delete");
    check('deleting the dish removes its 2 photo rows and files', has_flash($r, 'deleted') && $photoRows($chotpoti) === 0
          && $menuFiles() === $filesBefore - 2);

    // ======================= Schema safety ===============================
    echo "\n-- Schema: order history is protected, CHECK constraints exist --\n";
    $rules = $db->query("
        SELECT table_name AS child, referenced_table_name AS parent, delete_rule
        FROM information_schema.referential_constraints
        WHERE constraint_schema = DATABASE()
          AND table_name IN ('food_order', 'order_item', 'payment')
    ")->fetchAll();
    $rule = function (string $child, string $parent) use ($rules): ?string {
        foreach ($rules as $row) {
            if ($row['child'] === $child && $row['parent'] === $parent) {
                return $row['delete_rule'];
            }
        }
        return null;
    };
    check('food_order.user_id -> users is ON DELETE RESTRICT', $rule('food_order', 'users') === 'RESTRICT');
    check('food_order.seller_id -> seller_profile is ON DELETE RESTRICT', $rule('food_order', 'seller_profile') === 'RESTRICT');
    check('order_item.order_id -> food_order is ON DELETE RESTRICT', $rule('order_item', 'food_order') === 'RESTRICT');
    check('order_item.listing_id -> daily_listing is ON DELETE RESTRICT', $rule('order_item', 'daily_listing') === 'RESTRICT');
    check('payment.order_id -> food_order is ON DELETE RESTRICT', $rule('payment', 'food_order') === 'RESTRICT');

    $clauses = $db->query("
        SELECT tc.table_name, REPLACE(REPLACE(cc.check_clause, '`', ''), ' ', '') AS clause
        FROM information_schema.table_constraints tc
        JOIN information_schema.check_constraints cc
          ON cc.constraint_schema = tc.constraint_schema AND cc.constraint_name = tc.constraint_name
        WHERE tc.constraint_schema = DATABASE() AND tc.constraint_type = 'CHECK'
    ")->fetchAll();
    $hasCheck = fn (string $table, string $clause): bool => in_array(
        [$table, $clause], array_map(fn ($c) => [$c['table_name'], trim($c['clause'], '()')], $clauses), true);
    check('CHECK (available_quantity >= 0) on daily_listing', $hasCheck('daily_listing', 'available_quantity>=0'));
    check('CHECK (unit_price >= 0) on daily_listing', $hasCheck('daily_listing', 'unit_price>=0'));
    check('CHECK (quantity > 0) on order_item', $hasCheck('order_item', 'quantity>0'));

    // Build one real order with a payment, then try to delete its history.
    $db->beginTransaction();
    $sellerId = $one("SELECT sp.seller_id FROM seller_profile sp JOIN users u USING (user_id) WHERE u.email = 'karim@campus.edu'")['seller_id'];
    $exec("INSERT INTO menu_item (seller_id, category_id, item_name)
           SELECT ?, category_id, 'Singara' FROM food_category WHERE category_name = 'Snacks'", [$sellerId]);
    $itemId = (int) $db->lastInsertId();
    $exec("INSERT INTO daily_listing (item_id, pickup_id, listing_date, unit_price, available_quantity, order_cutoff_time)
           SELECT ?, MIN(pickup_id), CURRENT_DATE, 15, 40, '14:00' FROM pickup_point", [$itemId]);
    $listingId = (int) $db->lastInsertId();
    $exec("INSERT INTO food_order (user_id, seller_id)
           SELECT user_id, ? FROM users WHERE email = 'student@campus.edu'", [$sellerId]);
    $orderId = (int) $db->lastInsertId();
    $exec('INSERT INTO order_item (order_id, listing_id, quantity, unit_price) VALUES (?, ?, 2, 15)', [$orderId, $listingId]);
    $exec("INSERT INTO payment (order_id, method_id, amount, payment_status)
           SELECT ?, method_id, 30, 'Paid' FROM payment_method WHERE method_name = 'bKash'", [$orderId]);
    $db->commit();

    // MySQL error codes: 1451 = a foreign key blocks the delete,
    // 3819 (MySQL) / 4025 (MariaDB) = a CHECK constraint failed.
    $blocked = function (string $sql, array $params, array $codes) use ($db): bool {
        try {
            $db->prepare($sql)->execute($params);
        } catch (PDOException $error) {
            return in_array($error->errorInfo[1] ?? null, $codes, true);
        }
        return false;
    };
    $fk = [1451];
    check('deleting the BUYER with orders is refused', $blocked('DELETE FROM users WHERE email = ?', ['student@campus.edu'], $fk));
    check("deleting the SELLER's user account is refused (no cascade through seller_profile)",
          $blocked('DELETE FROM users WHERE email = ?', ['karim@campus.edu'], $fk));
    check('deleting the order itself is refused (items + payment protect it)',
          $blocked('DELETE FROM food_order WHERE order_id = ?', [$orderId], $fk));
    check('deleting the listing referenced by an order line is refused',
          $blocked('DELETE FROM daily_listing WHERE listing_id = ?', [$listingId], $fk));
    check('  ...and the order, its line and its payment all still exist',
          (int) $one('SELECT (SELECT COUNT(*) FROM food_order WHERE order_id = ?)
                           + (SELECT COUNT(*) FROM order_item WHERE order_id = ?)
                           + (SELECT COUNT(*) FROM payment    WHERE order_id = ?) AS n',
                     [$orderId, $orderId, $orderId])['n'] === 3);

    $chk = [3819, 4025];
    check('negative available_quantity is rejected',
          $blocked('UPDATE daily_listing SET available_quantity = -1 WHERE listing_id = ?', [$listingId], $chk));
    check('negative listing unit_price is rejected',
          $blocked('UPDATE daily_listing SET unit_price = -5 WHERE listing_id = ?', [$listingId], $chk));
    check('order_item quantity 0 is rejected',
          $blocked('INSERT INTO order_item (order_id, listing_id, quantity, unit_price) VALUES (?, ?, 0, 15)',
                   [$orderId, $listingId], $chk));
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------
$tmp = sys_get_temp_dir() . '/campus_e2e_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
$sessionDir = "{$tmp}/sessions";
$logFile = "{$tmp}/server.log";
$uploadDir = "{$tmp}/uploads";
$env = ['CAMPUS_DB_NAME' => TEST_DB, 'CAMPUS_SESSION_DIR' => $sessionDir, 'CAMPUS_UPLOAD_DIR' => $uploadDir,
        'CAMPUS_MENU_UPLOAD_DIR' => "{$tmp}/menu_uploads",
        'CAMPUS_TEST_MODE' => '1'];

echo 'Creating throwaway database ' . TEST_DB . " ...\n";
recreate_test_database($settings);
$servers = [];
try {
    // Load the schema into the THROWAWAY database: init_db.php reads
    // CAMPUS_DB_NAME from its environment, which we set explicitly here.
    $init = proc_open([PHP_BINARY, "{$baseDir}/db/init_db.php"], [], $pipes, $baseDir,
                      ['CAMPUS_DB_NAME' => TEST_DB] + getenv());
    if (proc_close($init) !== 0) {
        throw new RuntimeException('init_db.php failed');
    }
    $servers[] = start_server($baseDir, PORT, $env, $logFile);
    $servers[] = start_server($baseDir, DEMO_PORT, $env + ['DEMO_MODE' => '1'], $logFile);
    run_checks(server_pdo($settings, TEST_DB), $sessionDir, $uploadDir);
} finally {
    foreach ($servers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    drop_test_database($settings);
    echo "\nDropped throwaway database " . TEST_DB . ".\n";
    $problems = trim(implode("\n", preg_grep('/(Fatal|Warning|Deprecated|Notice|Error)/', file($logFile) ?: [])));
    if ($problems !== '') {
        echo "\nPHP problems logged by the server:\n{$problems}\n";
        $fails[] = 'server log has PHP errors/warnings';
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}

echo "\n{$passes} passed, " . count($fails) . " failed\n";
foreach ($fails as $name) {
    echo "  FAILED: {$name}\n";
}
exit($fails ? 1 : 0);
