<?php
/**
 * features/admin_auth/guards.php
 * ------------------------------
 * The admin role guard. Every admin-only route starts with:
 *
 *     $admin = require_admin();
 *
 * What it does:
 *   1. No one signed in       -> redirect to /admin/login?next=<this page>
 *   2. Signed in, NOT admin   -> 403 "Not allowed" page
 *   3. Signed in AND admin    -> returns the user array, route continues
 *
 * Step 2/3 runs a fresh SQL check against HAS_ROLE + ROLE on every request
 * (AdminQueries::userHasRole). So if an admin's role is removed in the
 * database, their very next click is refused, even though they are still
 * signed in.
 */

declare(strict_types=1);

require_once __DIR__ . '/queries.php';

function require_admin(): array
{
    $user = require_login('/admin/login');

    $isAdmin = transaction(fn (PDO $db) => AdminQueries::userHasRole($db, $user['user_id'], 'admin'));

    if (!$isAdmin) {
        throw new RoleRequired('admin');
    }
    return $user;
}
