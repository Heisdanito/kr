<?php
declare(strict_types=1);

namespace KBObj;

use PDO;

/**
 * Authentication: issuing/validating bearer tokens and resolving the
 * currently authenticated user.
 */
final class Auth
{
    /**
     * Create a new opaque bearer token for a user. Returns the RAW token
     * (only shown once); only its sha256 hash is stored.
     */
    public static function issueToken(int $userId): string
    {
        $config = require dirname(__DIR__) . '/config/config.php';
        $ttl = $config['auth']['token_ttl'];

        $raw = bin2hex(random_bytes(32));
        $hash = hash('sha256', $raw);
        $expiresAt = date('Y-m-d H:i:s', time() + $ttl);

        $stmt = Database::connection()->prepare(
            'INSERT INTO api_tokens (user_id, token_hash, expires_at)
             VALUES (:user_id, :token_hash, :expires_at)'
        );
        $stmt->execute([
            ':user_id'    => $userId,
            ':token_hash' => $hash,
            ':expires_at' => $expiresAt,
        ]);

        return $raw;
    }

    /**
     * Resolve the authenticated user from the Authorization header.
     * Halts the request with 401 if the token is missing/invalid/expired.
     *
     * @return array{id:int,name:string,email:string,role:string}
     */
    public static function requireUser(): array
    {
        $header = self::bearerToken();
        if ($header === null) {
            Response::error('Missing bearer token', 401);
        }

        $hash = hash('sha256', $header);
        $stmt = Database::connection()->prepare(
            'SELECT u.id, u.name, u.email, u.role, u.coin_balance
               FROM api_tokens t
               JOIN users u ON u.id = t.user_id
              WHERE t.token_hash = :hash
                AND t.expires_at > CURRENT_TIMESTAMP
              LIMIT 1'
        );
        $stmt->execute([':hash' => $hash]);
        $user = $stmt->fetch();

        if (!$user) {
            Response::error('Invalid or expired token', 401);
        }

        $user['id'] = (int) $user['id'];
        $user['coin_balance'] = (int) $user['coin_balance'];
        return $user;
    }

    public static function logout(): void
    {
        $token = self::bearerToken();
        if ($token === null) {
            return;
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM api_tokens WHERE token_hash = :hash'
        );
        $stmt->execute([':hash' => hash('sha256', $token)]);
    }

    private static function bearerToken(): ?string
    {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $auth = $headers['Authorization'] ?? $headers['authorization']
            ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');

        if (is_string($auth) && preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
            return $m[1];
        }
        return null;
    }
}
