<?php
/**
 * features/login/auth.php
 * -----------------------
 * Sign-in logic shared by /login and /admin/login:
 *   * Auth::authenticate()  password check with rate limiting (login_attempt)
 *   * Auth::landingPage()   where to go after signing in
 *   * Auth::demoAccounts()  the DEMO_MODE hint on the sign-in pages
 */

declare(strict_types=1);

require_once __DIR__ . '/passwords.php';

/** Too many recent failed sign-ins for this email or this IP address. */
final class LoginThrottled extends Exception
{
}

final class Auth
{
    // Login rate limits (checked in SQL against the login_attempt table).
    public const LOCKOUT_MINUTES = 15;
    public const MAX_FAILURES_PER_EMAIL = 5;   // wrong passwords for one account
    public const MAX_FAILURES_PER_IP = 20;     // wrong passwords from one address, any account

    // Demo-account hint: the TEST accounts created by db/schema.sql. OFF by
    // default: publishing passwords on a public page lets anyone sign in as
    // admin. Turn it on for a class demo with DEMO_MODE=1. Also shown only
    // when the accounts really exist in the database.
    public const DEMO_ACCOUNTS = [
        ['email' => 'admin@campus.edu',   'password' => 'admin123',   'label' => 'Admin'],
        ['email' => 'student@campus.edu', 'password' => 'student123', 'label' => 'Student'],
        ['email' => 'rahim@campus.edu',   'password' => 'seller123',  'label' => 'Student, pending seller'],
        ['email' => 'karim@campus.edu',   'password' => 'seller123',  'label' => 'Approved seller'],
    ];

    /** Demo accounts to list on a sign-in page (empty unless DEMO_MODE=1). */
    public static function demoAccounts(bool $onlyAdmin = false): array
    {
        if (!config('demo_mode')) {
            return [];
        }
        $candidates = array_values(array_filter(
            self::DEMO_ACCOUNTS,
            fn (array $a): bool => !$onlyAdmin || $a['label'] === 'Admin'
        ));
        try {
            $existing = transaction(fn (PDO $db) => LoginQueries::findExistingEmails(
                $db, array_column($candidates, 'email')));
        } catch (PDOException) {
            return [];
        }
        return array_values(array_filter($candidates, fn (array $a): bool => in_array($a['email'], $existing, true)));
    }

    /**
     * The visitor's IP address, used by the per-IP limit.
     * (The automated tests may set it with a header, but ONLY on the private
     * test server they start themselves with CAMPUS_TEST_MODE=1.)
     */
    public static function clientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        if (config('test_mode') && $ip === '127.0.0.1' && isset($_SERVER['HTTP_X_TEST_CLIENT_IP'])) {
            $ip = (string) $_SERVER['HTTP_X_TEST_CLIENT_IP'];
        }
        return substr($ip, 0, 45);  // login_attempt.ip_address is VARCHAR(45)
    }

    /**
     * The user (with a 'roles' list) if email + password are correct, else
     * null. Throws LoginThrottled after too many recent failures, and
     * PDOException if the database is unreachable.
     *
     * Order matters:
     *   1. Check the limits FIRST, before bcrypt runs, so a flood of guesses
     *      can neither keep guessing nor keep the server busy hashing.
     *   2. Look up the user and check the password with bcrypt. bcrypt runs
     *      even when the email does not exist, and callers show ONE message
     *      for both cases, so the form never reveals which emails exist.
     *   3. Record the attempt (success or failure) in login_attempt.
     * The limits treat unknown emails exactly like real ones, so a lockout
     * reveals nothing either.
     */
    public static function authenticate(string $email, string $password, string $ipAddress): ?array
    {
        $emailKey = mb_substr($email, 0, 255);  // login_attempt.email is VARCHAR(255)

        $user = transaction(function (PDO $db) use ($emailKey, $ipAddress, $email): ?array {
            $emailFailures = LoginQueries::countRecentFailuresForEmail($db, $emailKey, self::LOCKOUT_MINUTES);
            $ipFailures = LoginQueries::countRecentFailuresForIp($db, $ipAddress, self::LOCKOUT_MINUTES);
            if ($emailFailures >= self::MAX_FAILURES_PER_EMAIL || $ipFailures >= self::MAX_FAILURES_PER_IP) {
                throw new LoginThrottled();
            }
            return LoginQueries::findUserWithRolesByEmail($db, $email);
        });

        $passwordOk = Passwords::verify($password, $user['password'] ?? null);

        transaction(fn (PDO $db) => LoginQueries::recordLoginAttempt($db, $emailKey, $ipAddress, $passwordOk));
        return $passwordOk ? $user : null;
    }

    /**
     * Role-aware redirect after signing in:
     *   1. back to the page they originally asked for (?next=...), if safe
     *   2. admins  -> the admin portal
     *   3. everyone else -> the homepage
     */
    public static function landingPage(array $user, ?string $nextUrl): string
    {
        if ($nextUrl !== null) {
            return $nextUrl;
        }
        return in_array('admin', $user['roles'], true) ? '/admin' : '/';
    }

    public static function throttledMessage(): string
    {
        return 'Too many failed sign-in attempts. Please wait ' . self::LOCKOUT_MINUTES
             . ' minutes and try again.';
    }
}
