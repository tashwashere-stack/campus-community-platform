<?php
/**
 * Copy this file to config.local.php and fill in your MySQL details:
 *
 *     cp config.example.php config.local.php && chmod 600 config.local.php
 *
 * config.local.php is git-ignored, so the password never ends up in git.
 * See README.md ("Set up MySQL") for creating the campus_app account.
 */
return [
    // Connect through the local socket (fastest). Leave '' to use TCP instead.
    'db_socket'   => '/tmp/mysql.sock',
    'db_host'     => '127.0.0.1',   // used when db_socket is ''
    'db_port'     => 3306,

    'db_name'     => 'campus_platform',
    'db_user'     => 'campus_app',
    'db_password' => 'change-me',

    // NOW() in MySQL and the times shown on pages use this zone.
    'timezone'    => 'Asia/Dhaka',
];
