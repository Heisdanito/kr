<?php
declare(strict_types=1);

namespace KBObj;

use PDO;
use PDOException;

/**
 * Thin PDO wrapper (single shared connection).
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $config = require dirname(__DIR__) . '/config/config.php';
        $db = $config['db'];
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            if (($db['connection'] ?? 'mysql') === 'sqlite') {
                self::$pdo = self::bootSqlite($db['sqlite_path'], $options);
            } else {
                $dsn = sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    $db['host'],
                    $db['port'],
                    $db['database'],
                    $db['charset']
                );
                self::$pdo = new PDO($dsn, $db['username'], $db['password'], $options);
            }
        } catch (PDOException $e) {
            Response::json(['error' => 'Database connection failed'], 500);
            // Response::json exits, but keep the analyzer happy.
            throw $e;
        }

        return self::$pdo;
    }

    /** Name of the active PDO driver, e.g. 'mysql' or 'sqlite'. */
    public static function driver(): string
    {
        return self::connection()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * SQL row-lock clause appended to SELECTs that must not be oversold.
     * MySQL supports FOR UPDATE; SQLite serialises writes so it is a no-op.
     */
    public static function forUpdate(): string
    {
        return self::driver() === 'mysql' ? ' FOR UPDATE' : '';
    }

    /** Open (creating + migrating if needed) the SQLite database. */
    private static function bootSqlite(string $path, array $options): PDO
    {
        $fresh = !is_file($path) || filesize($path) === 0;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        $pdo = new PDO('sqlite:' . $path, null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON');

        if ($fresh) {
            $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sqlite.sql');
            if ($schema !== false) {
                $pdo->exec($schema);
            }
        }
        return $pdo;
    }
}
