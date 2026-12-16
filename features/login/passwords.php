<?php
/**
 * features/login/passwords.php
 * ----------------------------
 * Password hashing with bcrypt (PHP's built-in password_hash / password_verify).
 * We only ever store and compare HASHES: the plain-text password is never
 * written to the database or a log.
 */

declare(strict_types=1);

final class Passwords
{
    // bcrypt only looks at the first 72 bytes of a password, so we reject
    // longer ones instead of silently ignoring the extra characters.
    public const MAX_BYTES = 72;

    // Work factor: 2^12 rounds (same cost as the seeded demo hashes).
    private const COST = 12;

    // A real bcrypt hash of a random string nobody knows. When someone logs
    // in with an email that does not exist we still run one bcrypt check
    // against this, so the response takes the same time either way.
    private const DUMMY_HASH = '$2y$12$g1N8VU3h0ceim3aQM7EEkutNQcmHcqJI9kzb2/4PBjIzctM0c.pF2';

    /** A salted bcrypt hash such as '$2y$12$...'. */
    public static function hash(string $plainPassword): string
    {
        return password_hash($plainPassword, PASSWORD_BCRYPT, ['cost' => self::COST]);
    }

    /** Check a login attempt against the stored hash (constant-time compare). */
    public static function verify(string $plainPassword, ?string $storedHash): bool
    {
        if (strlen($plainPassword) > self::MAX_BYTES) {
            return false;
        }
        $matches = password_verify($plainPassword, $storedHash ?? self::DUMMY_HASH);
        return $matches && $storedHash !== null;
    }
}
