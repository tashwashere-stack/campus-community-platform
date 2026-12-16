<?php
/**
 * shared/bootstrap.php
 * --------------------
 * Loads the shared code. Used by public/index.php and db/init_db.php.
 */

declare(strict_types=1);

define('BASE_DIR', dirname(__DIR__));

require BASE_DIR . '/shared/config.php';
require BASE_DIR . '/shared/db.php';
require BASE_DIR . '/shared/web.php';
require BASE_DIR . '/shared/router.php';

// Queries every page needs (current_user() reads USERS / HAS_ROLE / ROLE).
require BASE_DIR . '/features/login/queries.php';

date_default_timezone_set(config('timezone'));
