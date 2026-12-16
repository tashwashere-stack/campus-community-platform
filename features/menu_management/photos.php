<?php
/**
 * features/menu_management/photos.php
 * -----------------------------------
 * Dish photo files (no SQL here): checking uploads, storing and serving.
 *
 * Files live OUTSIDE public/ in var/uploads/menu/ (folder 0700, files 0600),
 * named bin2hex(random_bytes(16)) + .jpg/.png/.webp. Only that filename is
 * stored in menu_item_image.image_path. They are served by
 * GET /menu/photos/{image_id}, never directly by the web server.
 *
 * CAMPUS_MENU_UPLOAD_DIR (environment) points elsewhere; the tests use it.
 */

declare(strict_types=1);

final class MenuPhotos
{
    public const MAX_PER_ITEM = 3;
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
        $dir = getenv('CAMPUS_MENU_UPLOAD_DIR');
        if (!is_string($dir) || $dir === '') {
            $dir = BASE_DIR . '/var/uploads/menu';
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /**
     * Check the photos[] files of this request WITHOUT writing anything.
     * Returns [$files, $error]: $files = [['tmp' => ..., 'ext' => ...], ...].
     * Empty picker slots are skipped; any other problem rejects them all.
     */
    public static function checkUploads(int $maxFiles): array
    {
        $upload = $_FILES['photos'] ?? null;
        if ($upload === null) {
            return [[], null];
        }
        if (!is_array($upload['name'] ?? null) || !is_array($upload['error'] ?? null)) {
            return [[], 'Please attach photos with the photo picker.'];
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $files = [];
        foreach ($upload['error'] as $i => $error) {
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;  // an empty picker slot
            }
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                return [[], 'Each photo must be 5 MB or smaller.'];
            }
            if ($error !== UPLOAD_ERR_OK) {
                return [[], 'A photo failed to upload. Please try again.'];
            }
            $tmp = $upload['tmp_name'][$i] ?? '';
            if (!is_string($tmp) || !is_uploaded_file($tmp)) {
                return [[], 'A photo failed to upload. Please try again.'];
            }
            if (($upload['size'][$i] ?? 0) > self::MAX_BYTES) {
                return [[], 'Each photo must be 5 MB or smaller.'];
            }
            // The REAL type from the file's bytes, not its name or the browser's claim.
            $type = finfo_file($finfo, $tmp);
            if (!isset(self::TYPES[$type])) {
                return [[], 'Photos must be JPEG, PNG or WebP images.'];
            }
            $files[] = ['tmp' => $tmp, 'ext' => self::TYPES[$type]];
        }
        if (count($files) > $maxFiles) {
            return [[], $maxFiles === 0
                ? 'This dish already has ' . self::MAX_PER_ITEM . ' photos. Remove one first.'
                : 'A dish can have at most ' . self::MAX_PER_ITEM . " photos (you can add {$maxFiles} more)."];
        }
        return [$files, null];
    }

    /**
     * Move checked uploads into the folder (0600). Returns the new filenames.
     * On failure the ones already moved are deleted and an exception thrown.
     */
    public static function store(array $files): array
    {
        $stored = [];
        foreach ($files as $file) {
            $name = bin2hex(random_bytes(16)) . '.' . $file['ext'];
            if (!move_uploaded_file($file['tmp'], self::dir() . '/' . $name)) {
                self::remove($stored);
                throw new RuntimeException('Could not store an uploaded photo.');
            }
            chmod(self::dir() . '/' . $name, 0600);
            $stored[] = $name;
        }
        return $stored;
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

    /** Delete stored photos by filename (undoing a failed save, or after a delete). */
    public static function remove(array $filenames): void
    {
        foreach ($filenames as $name) {
            if (is_string($name) && preg_match(self::NAME_PATTERN, $name)) {
                @unlink(self::dir() . '/' . $name);
            }
        }
    }
}
