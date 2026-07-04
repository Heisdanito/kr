<?php
declare(strict_types=1);

/**
 * Application configuration.
 *
 * Values are read from environment variables so nothing secret is committed.
 * Copy .env.example to .env and adjust, or set real environment variables.
 */

// Minimal .env loader (no external dependency).
$envFile = dirname(__DIR__) . '/.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
        $key = trim($key);
        $value = trim($value, " \t\"'");
        if ($key !== '' && getenv($key) === false) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
        }
    }
}

// Guarded: config.php is included from several places in one request.
if (!function_exists('env')) {
    function env(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        return $value === false ? $default : $value;
    }
}

return [
    'db' => [
        // 'mysql' (production) or 'sqlite' (zero-config local dev/testing)
        'connection' => env('DB_CONNECTION', 'mysql'),
        'host'       => env('DB_HOST', '127.0.0.1'),
        'port'       => (int) env('DB_PORT', '3306'),
        'database'   => env('DB_NAME', 'kb_obj'),
        'username'   => env('DB_USER', 'root'),
        'password'   => env('DB_PASS', ''),
        'charset'    => 'utf8mb4',
        // Path used only when connection = sqlite.
        'sqlite_path' => env('DB_SQLITE_PATH', dirname(__DIR__) . '/database/kb_obj.sqlite'),
    ],
    'auth' => [
        // How long a login token stays valid (seconds). Default: 7 days.
        'token_ttl' => (int) env('TOKEN_TTL', (string) (7 * 24 * 3600)),
    ],
];
