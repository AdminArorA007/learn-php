
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(404);
    exit;
}

/**
 * Zero-Bloat PHP Playground — Configuration Template
 *
 * Copy this file to `config.php` in the same directory (`data/php-playground/config.php`).
 * Never commit `config.php` to version control.
 *
 * Generate a secure password hash from your terminal:
 *   php -r "echo password_hash('YourStrongPasswordHere', PASSWORD_DEFAULT) . PHP_EOL;"
 */

// Path to the SQLite curriculum database
define('PG_DB_PATH', __DIR__ . '/lessons.sqlite');

// Bcrypt or Argon2id hash generated via password_hash().
// Leave empty to keep admin login disabled until configured.
define('PG_ADMIN_PASSWORD_HASH', '');

// Optional: Override auto-detected public URL (useful behind reverse proxies or CDNs).
// Example: 'https://example.com/php/'
// Leave empty to detect scheme, host, and path automatically.
define('PG_BASE_URL', '');
