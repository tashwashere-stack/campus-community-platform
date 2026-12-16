<?php
/**
 * shared/config.php
 * -----------------
 * Settings come from config.local.php (one per machine, git-ignored, 0600),
 * and a few can be overridden with environment variables:
 *
 *   CAMPUS_DB_NAME      use another database (the tests use campus_platform_e2e)
 *   CAMPUS_SESSION_DIR  where PHP keeps session files (default var/sessions)
 *   DEMO_MODE=1         list the demo accounts on the sign-in pages
 *   HTTPS_ONLY=1        send the session cookie over HTTPS only
 */

declare(strict_types=1);

function config(string $key): mixed
{
    static $settings = null;

    if ($settings === null) {
        $file = BASE_DIR . '/config.local.php';
        if (!is_file($file)) {
            throw new RuntimeException(
                'Missing config.local.php: copy config.example.php to config.local.php '
                . 'and fill in your MySQL details.'
            );
        }
        $settings = require $file;

        $defaults = [
            'db_host'     => '127.0.0.1',
            'db_port'     => 3306,
            'db_socket'   => '',
            'timezone'    => 'Asia/Dhaka',
            'session_dir' => BASE_DIR . '/var/sessions',
        ];
        $settings += $defaults;

        // Environment overrides (strings; empty means "not set").
        $overrides = [
            'db_name'     => getenv('CAMPUS_DB_NAME'),
            'session_dir' => getenv('CAMPUS_SESSION_DIR'),
        ];
        foreach ($overrides as $name => $value) {
            if (is_string($value) && $value !== '') {
                $settings[$name] = $value;
            }
        }
        $settings['demo_mode']  = getenv('DEMO_MODE') === '1';
        $settings['https_only'] = getenv('HTTPS_ONLY') === '1';
        // Test-only switch, set by tests/e2e_check.php on its own server.
        $settings['test_mode']  = getenv('CAMPUS_TEST_MODE') === '1';
    }

    if (!array_key_exists($key, $settings)) {
        throw new InvalidArgumentException("Unknown setting: {$key}");
    }
    return $settings[$key];
}
