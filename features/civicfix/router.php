<?php
/**
 * features/civicfix/router.php
 * ----------------------------
 * CivicFix issue reporting, multi-photo upload and the issue feed.
 * Every route needs a signed-in user (require_login()); deleting an issue
 * needs an admin (require_admin()).
 *
 *   GET  /civicfix                     issue feed; ?status= &category_id= &area_id= &mine=1
 *   GET  /civicfix/new                 report form
 *   POST /civicfix/new                 save issue_report + issue_image rows, photos to disk
 *   GET  /civicfix/{issue_id}          one issue with its photos
 *   GET  /civicfix/images/{image_id}   stream one stored photo
 *   POST /civicfix/{issue_id}/delete   delete an issue and its photos (admins only)
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';
require_once __DIR__ . '/uploads.php';

const CIVICFIX_MAX_TITLE = 150;          // issue_report.title is VARCHAR(150)
const CIVICFIX_MAX_DESCRIPTION = 2000;

/** A whole positive number from a form/query string, or null. */
function civicfix_id(string $value): ?int
{
    return preg_match('/^[1-9]\d{0,8}$/', $value) ? (int) $value : null;
}

/** Load the form dropdowns and render new.php. */
function civicfix_render_form(array $form, int $status = 200): void
{
    [$categories, $areas] = transaction(fn (PDO $db) => [
        CivicFixQueries::listCategories($db),
        CivicFixQueries::listAreas($db),
    ]);
    render('civicfix/new', [
        'form' => $form, 'categories' => $categories, 'areas' => $areas,
        'max_files' => CivicFixUploads::MAX_FILES,
    ], $status);
}

/**
 * Check every uploaded photo BEFORE anything is written.
 * Returns [$files, $error]: $files = [['tmp' => path, 'ext' => 'png'], ...]
 * or $error = a message for the visitor.
 */
function civicfix_check_uploads(): array
{
    $upload = $_FILES['images'] ?? null;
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
        if (!is_int($error)) {
            return [[], 'Please attach photos with the photo picker.'];
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return [[], 'Each photo must be 5 MB or smaller.'];
        }
        if ($error !== UPLOAD_ERR_OK) {
            return [[], 'A photo failed to upload. Please try again.'];
        }
        $tmp = $upload['tmp_name'][$i] ?? '';
        $size = $upload['size'][$i] ?? 0;
        if (!is_string($tmp) || !is_uploaded_file($tmp)) {
            return [[], 'A photo failed to upload. Please try again.'];
        }
        if ($size > CivicFixUploads::MAX_BYTES) {
            return [[], 'Each photo must be 5 MB or smaller.'];
        }
        // The REAL type from the file's bytes, not its name or the browser's claim.
        $type = finfo_file($finfo, $tmp);
        if (!isset(CivicFixUploads::TYPES[$type])) {
            return [[], 'Photos must be JPEG, PNG or WebP images.'];
        }
        $files[] = ['tmp' => $tmp, 'ext' => CivicFixUploads::TYPES[$type]];
    }
    if (count($files) > CivicFixUploads::MAX_FILES) {
        return [[], 'You can attach at most ' . CivicFixUploads::MAX_FILES . ' photos.'];
    }
    return [$files, null];
}

// ---------------------------------------------------------------------------
// Feed
// ---------------------------------------------------------------------------
$router->get('/civicfix', function (): void {
    $user = require_login();

    // Filters: invalid values are simply ignored.
    $status = input($_GET, 'status');
    $mine = input($_GET, 'mine') === '1';
    $filters = [
        'status'      => in_array($status, CivicFixQueries::STATUSES, true) ? $status : null,
        'category_id' => civicfix_id(input($_GET, 'category_id')),
        'area_id'     => civicfix_id(input($_GET, 'area_id')),
        'user_id'     => $mine ? $user['user_id'] : null,
    ];

    [$issues, $categories, $areas] = transaction(fn (PDO $db) => [
        CivicFixQueries::listIssues($db, $filters),
        CivicFixQueries::listCategories($db),
        CivicFixQueries::listAreas($db),
    ]);

    render('civicfix/feed', [
        'issues' => $issues, 'categories' => $categories, 'areas' => $areas,
        'statuses' => CivicFixQueries::STATUSES, 'filters' => $filters, 'mine' => $mine,
    ]);
});

// ---------------------------------------------------------------------------
// Report an issue
// ---------------------------------------------------------------------------
$router->get('/civicfix/new', function (): void {
    require_login();
    civicfix_render_form(['title' => '', 'description' => '', 'category_id' => '', 'area_id' => '']);
});

$router->post('/civicfix/new', function (): void {
    check_csrf();  // refuse forged form posts before any SQL or file write
    $user = require_login();

    $form = [
        'title'       => trim(input($_POST, 'title')),
        'description' => trim(input($_POST, 'description')),
        'category_id' => input($_POST, 'category_id'),
        'area_id'     => input($_POST, 'area_id'),
    ];
    $categoryId = civicfix_id($form['category_id']);
    $areaId = civicfix_id($form['area_id']);

    // --- Validate text fields, then every photo, before writing anything ---
    $errors = [];
    if ($form['title'] === '' || mb_strlen($form['title']) > CIVICFIX_MAX_TITLE) {
        $errors[] = 'Please give the issue a title (at most ' . CIVICFIX_MAX_TITLE . ' characters).';
    }
    if ($form['description'] === '' || mb_strlen($form['description']) > CIVICFIX_MAX_DESCRIPTION) {
        $errors[] = 'Please describe the issue (at most ' . CIVICFIX_MAX_DESCRIPTION . ' characters).';
    }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $form['title'] . $form['description'])) {
        $errors[] = 'Please remove control characters from the text.';
    }
    [$categoryOk, $areaOk] = transaction(fn (PDO $db) => [
        $categoryId !== null && CivicFixQueries::categoryExists($db, $categoryId),
        $areaId !== null && CivicFixQueries::areaExists($db, $areaId),
    ]);
    if (!$categoryOk) {
        $errors[] = 'Please choose a category from the list.';
    }
    if (!$areaOk) {
        $errors[] = 'Please choose a campus area from the list.';
    }
    [$files, $uploadError] = civicfix_check_uploads();
    if ($uploadError !== null) {
        $errors[] = $uploadError;
    }

    if ($errors) {
        foreach ($errors as $message) {
            flash($message, 'error');
        }
        if ($files || isset($_FILES['images'])) {
            flash('For safety, photos are not kept after an error. Please choose them again.', 'info');
        }
        civicfix_render_form($form, 400);
        return;
    }

    // --- Move the photos, then save rows in ONE transaction -----------------
    // If anything fails, every file already moved is deleted again, so no
    // orphan files are left without an issue_image row.
    $dir = CivicFixUploads::dir();
    $stored = [];
    try {
        foreach ($files as $file) {
            $name = CivicFixUploads::newName($file['ext']);
            if (!move_uploaded_file($file['tmp'], "{$dir}/{$name}")) {
                throw new RuntimeException('Could not move an uploaded photo.');
            }
            chmod("{$dir}/{$name}", 0600);
            $stored[] = $name;
        }

        $issueId = transaction(function (PDO $db) use ($user, $areaId, $categoryId, $form, $stored): int {
            $issueId = CivicFixQueries::createIssue($db, $user['user_id'], $areaId, $categoryId,
                                                    $form['title'], $form['description']);
            foreach ($stored as $name) {
                CivicFixQueries::addImage($db, $issueId, $name);
            }
            return $issueId;
        });
    } catch (Throwable $error) {
        CivicFixUploads::remove($stored);
        error_log((string) $error);
        flash('Could not save your report. Please try again.', 'error');
        civicfix_render_form($form, 503);
        return;
    }

    flash('Issue reported. Thank you!', 'success');
    redirect("/civicfix/{$issueId}");
});

// ---------------------------------------------------------------------------
// One issue
// ---------------------------------------------------------------------------
$router->get('/civicfix/{issue_id}', function (array $params): void {
    require_login();
    [$issue, $imageIds] = transaction(fn (PDO $db) => [
        CivicFixQueries::findIssue($db, $params['issue_id']),
        CivicFixQueries::listImageIds($db, $params['issue_id']),
    ]);
    if ($issue === null) {
        throw new HttpError(404);
    }
    render('civicfix/detail', ['issue' => $issue, 'image_ids' => $imageIds]);
});

// ---------------------------------------------------------------------------
// Stream one photo. No layout: send headers + the file's bytes and stop.
// ---------------------------------------------------------------------------
$router->get('/civicfix/images/{image_id}', function (array $params): void {
    require_login();
    $image = transaction(fn (PDO $db) => CivicFixQueries::findImage($db, $params['image_id']));

    // Serve only names we generate, and only from inside the upload folder.
    $path = $image !== null ? CivicFixUploads::pathFor($image['image_path']) : null;
    if ($path === null) {
        throw new HttpError(404);
    }

    $ext = pathinfo($path, PATHINFO_EXTENSION);
    header('Content-Type: ' . CivicFixUploads::CONTENT_TYPES[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;  // nothing else may be added to the image bytes
});

// ---------------------------------------------------------------------------
// Delete an issue (admins only). The rows go in one transaction; the photo
// files are removed only after it commits, so a failed delete loses nothing.
// ---------------------------------------------------------------------------
$router->post('/civicfix/{issue_id}/delete', function (array $params): void {
    check_csrf();      // refuse forged form posts before any SQL
    require_admin();   // fresh role check: signed out -> /admin/login, not admin -> 403

    $files = transaction(fn (PDO $db) => CivicFixQueries::deleteIssue($db, $params['issue_id']));
    if ($files === null) {
        throw new HttpError(404);
    }
    CivicFixUploads::remove($files);

    flash("Issue #{$params['issue_id']} was deleted.", 'success');
    redirect('/civicfix');
});
