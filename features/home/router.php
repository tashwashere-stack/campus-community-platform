<?php
/**
 * features/home/router.php
 * ------------------------
 *   GET /  -> the homepage. Open to everyone; what it shows depends on who is
 *             looking:
 *               * signed out -> intro to CampusBites & CivicFix + sign-in links
 *               * signed in  -> the same intro + their seller application status
 *               * admin      -> also the pending seller count + admin portal link
 *
 * @var Router $router  (created in public/index.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';

$router->get('/', function (): void {
    $user = current_user();
    $summary = null;
    $buildings = [];
    $mySellerStatus = null;

    try {
        [$summary, $buildings, $mySellerStatus] = transaction(fn (PDO $db) => [
            HomeQueries::getPlatformSummary($db),
            HomeQueries::listBuildings($db),
            $user !== null ? HomeQueries::getMySellerStatus($db, $user['user_id']) : null,
        ]);
    } catch (PDOException) {
        // The page still renders (without numbers) if the database is down.
        flash('Live numbers are unavailable right now.', 'error');
    }

    render('home/index', [
        'summary' => $summary, 'buildings' => $buildings, 'my_seller_status' => $mySellerStatus,
    ]);
});
