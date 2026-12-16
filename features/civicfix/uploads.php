<?php
/**
 * features/civicfix/uploads.php
 * -----------------------------
 * Photo storage for CivicFix (no SQL here). Used by router.php and by
 * db/seed_civicfix_demo.php.
 *
 * Files live OUTSIDE public/ in var/uploads/civicfix/ (folder 0700, files
 * 0600), named bin2hex(random_bytes(16)) + .jpg/.png/.webp. Only that
 * filename is stored in issue_image.image_path. They are served by
 * GET /civicfix/images/{image_id}, never directly by the web server.
 *
 * CAMPUS_UPLOAD_DIR (environment) points elsewhere; the tests use it so
 * they never write into the real folder.
 */

declare(strict_types=1);

final class CivicFixUploads
{
    public const MAX_FILES = 5;
    public const MAX_BYTES = 5 * 1024 * 1024;   // 5 MB per photo

    /** Real content type (from finfo) -> file extension. */
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Extension -> Content-Type when serving. */
    public const CONTENT_TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    /** A stored filename: 32 hex characters + one allowed extension. */
    public const NAME_PATTERN = '/^[a-f0-9]{32}\.(jpg|png|webp)$/';

    /** The upload folder, created (0700) if missing. */
    public static function dir(): string
    {
        $dir = getenv('CAMPUS_UPLOAD_DIR');
        if (!is_string($dir) || $dir === '') {
            $dir = BASE_DIR . '/var/uploads/civicfix';
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /** A new random filename with this extension. */
    public static function newName(string $ext): string
    {
        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    /**
     * The full path of a stored photo, or null when the name is not one we
     * create or the path would leave the upload folder.
     */
    public static function pathFor(string $filename): ?string
    {
        if (!preg_match(self::NAME_PATTERN, $filename)) {
            return null;
        }
        $dir = realpath(self::dir());
        $path = realpath(self::dir() . '/' . $filename);
        if ($dir === false || $path === false || !str_starts_with($path, $dir . DIRECTORY_SEPARATOR) || !is_file($path)) {
            return null;
        }
        return $path;
    }

    /** Delete stored photos by filename (used to undo a failed save). */
    public static function remove(array $filenames): void
    {
        foreach ($filenames as $name) {
            if (preg_match(self::NAME_PATTERN, $name)) {
                @unlink(self::dir() . '/' . $name);
            }
        }
    }
}
