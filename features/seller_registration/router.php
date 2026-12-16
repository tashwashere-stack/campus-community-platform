<?php
/**
 * features/seller_registration/router.php
 * ---------------------------------------
 * Seller Registration and Verification (CampusBites feature 1).
 *
 * Applicant (any signed-in user):
 *   GET  /seller/apply                       -> form, or status of my application
 *   POST /seller/apply                       -> submit (or re-submit after rejection)
 *
 * Admin (require_admin() re-checks the 'admin' role in HAS_ROLE + ROLE with
 * SQL on every request; not signed in -> /admin/login, not admin -> 403):
 *   GET  /admin/sellers?status=Pending       -> list applications (filter optional)
 *   POST /admin/sellers/{seller_id}/approve  -> Approved + grant 'seller' role
 *   POST /admin/sellers/{seller_id}/reject   -> Rejected + remove 'seller' role
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';
require_once __DIR__ . '/../admin_auth/guards.php';

const SELLER_STATUSES = ['Pending', 'Approved', 'Rejected'];
const SELLER_MIN_DESCRIPTION = 20;
const SELLER_MAX_DESCRIPTION = 1000;

function seller_apply_page(?array $application, string $description = '', int $status = 200): void
{
    render('seller_registration/apply', [
        'application' => $application, 'description' => $description,
        'min_length' => SELLER_MIN_DESCRIPTION, 'max_length' => SELLER_MAX_DESCRIPTION,
    ], $status);
}

// ---------------------------------------------------------------------------
// Applicant
// ---------------------------------------------------------------------------
$router->get('/seller/apply', function (): void {
    $user = require_login();
    $application = transaction(fn (PDO $db) => SellerQueries::getApplicationByUser($db, $user['user_id']));
    seller_apply_page($application);
});

$router->post('/seller/apply', function (): void {
    check_csrf();  // refuse forged form posts before any SQL
    $user = require_login();
    $description = trim(input($_POST, 'description'));

    // --- Validate -----------------------------------------------------------
    $length = mb_strlen($description);
    if ($length < SELLER_MIN_DESCRIPTION || $length > SELLER_MAX_DESCRIPTION) {
        flash('Please describe what you will sell in ' . SELLER_MIN_DESCRIPTION . '–'
              . SELLER_MAX_DESCRIPTION . ' characters.', 'error');
        $application = transaction(fn (PDO $db) => SellerQueries::getApplicationByUser($db, $user['user_id']));
        seller_apply_page($application, $description, 400);
        return;
    }

    // --- Save ---------------------------------------------------------------
    // The message is only shown AFTER the transaction has committed, so the
    // user never sees "submitted" for something that was rolled back.
    try {
        $message = transaction(function (PDO $db) use ($user, $description): array {
            $existing = SellerQueries::getApplicationByUser($db, $user['user_id']);

            if ($existing === null) {
                // First application -> INSERT a new SELLER_PROFILE row.
                SellerQueries::createApplication($db, $user['user_id'], $description);
                return ['Application submitted. An admin will review it soon.', 'success'];
            }
            if ($existing['approval_status'] === 'Rejected') {
                // Re-apply -> UPDATE the same row back to 'Pending'.
                SellerQueries::resubmitRejectedApplication($db, $user['user_id'], $description);
                return ['Application re-submitted for review.', 'success'];
            }
            // Pending or Approved: a second application is not allowed (1:1).
            return ["You already have a seller application ({$existing['approval_status']}).", 'error'];
        });
    } catch (PDOException $error) {
        // Two submissions at the same instant: UNIQUE(user_id) blocks the second.
        $message = is_duplicate_key($error)
            ? ['You already have a seller application.', 'error']
            : ['Could not save your application. Please try again.', 'error'];
    }

    flash(...$message);
    redirect('/seller/apply');
});

// ---------------------------------------------------------------------------
// Admin review
// ---------------------------------------------------------------------------
$router->get('/admin/sellers', function (): void {
    require_admin();
    $status = input($_GET, 'status');
    $statusFilter = in_array($status, SELLER_STATUSES, true) ? $status : null;

    [$applications, $counts] = transaction(fn (PDO $db) => [
        SellerQueries::listApplications($db, $statusFilter),
        SellerQueries::countByStatus($db),
    ]);

    render('seller_registration/review', [
        'applications' => $applications, 'counts' => $counts,
        'statuses' => SELLER_STATUSES, 'status_filter' => $statusFilter,
    ]);
});

/** Go back to the review page the admin was on (same site only), else /admin/sellers. */
function seller_review_back_url(): string
{
    $referer = parse_url($_SERVER['HTTP_REFERER'] ?? '');
    $sameHost = isset($referer['host'], $_SERVER['HTTP_HOST'])
        && ($referer['host'] . (isset($referer['port']) ? ':' . $referer['port'] : '')) === $_SERVER['HTTP_HOST'];
    $path = $referer['path'] ?? '';
    if ($sameHost && ($path === '/admin/sellers' || $path === '/admin')) {
        return safe_next($path . (isset($referer['query']) ? '?' . $referer['query'] : '')) ?? '/admin/sellers';
    }
    return '/admin/sellers';
}

/**
 * Shared logic for approve / reject. Everything happens in ONE transaction:
 *
 *     START TRANSACTION
 *       SELECT ... FOR UPDATE           -- lock the application row
 *       UPDATE seller_profile SET approval_status = ...
 *       INSERT INTO has_role ... / DELETE FROM has_role ...
 *     COMMIT                            -- or ROLLBACK if anything fails
 *
 * So the status and the role can never get out of sync.
 */
function decide_application(int $sellerId, string $newStatus): void
{
    require_admin();
    $backTo = seller_review_back_url();

    try {
        $message = transaction(function (PDO $db) use ($sellerId, $newStatus): array {
            $application = SellerQueries::lockApplication($db, $sellerId);

            if ($application === null) {
                return ["Application #{$sellerId} does not exist.", 'error'];
            }
            if ($application['approval_status'] === $newStatus) {
                return ["Application #{$sellerId} is already {$newStatus}.", 'info'];
            }
            SellerQueries::setApprovalStatus($db, $sellerId, $newStatus);
            if ($newStatus === 'Approved') {
                SellerQueries::grantSellerRole($db, $application['user_id']);
                return ["Application #{$sellerId} approved; 'seller' role granted.", 'success'];
            }
            SellerQueries::revokeSellerRole($db, $application['user_id']);
            return ["Application #{$sellerId} rejected.", 'success'];
        });
    } catch (PDOException) {
        $message = ['Database error: nothing was changed. Please try again.', 'error'];
    }

    flash(...$message);
    redirect($backTo);
}

$router->post('/admin/sellers/{seller_id}/approve', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    decide_application($params['seller_id'], 'Approved');
});

$router->post('/admin/sellers/{seller_id}/reject', function (array $params): void {
    check_csrf();  // refuse forged form posts before any SQL
    decide_application($params['seller_id'], 'Rejected');
});
