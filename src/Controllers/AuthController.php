<?php
declare(strict_types=1);

namespace KBObj\Controllers;

use KBObj\Auth;
use KBObj\Database;
use KBObj\Response;
use PDOException;

final class AuthController
{
    /** POST /api/register */
    public function register(): never
    {
        $body = Response::body();
        $name = trim((string) ($body['name'] ?? ''));
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $role = ($body['role'] ?? 'cashier') === 'admin' ? 'admin' : 'cashier';

        if ($name === '' || $email === '' || $password === '') {
            Response::error('name, email and password are required', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('A valid email is required', 422);
        }
        if (strlen($password) < 8) {
            Response::error('Password must be at least 8 characters', 422);
        }

        $stmt = Database::connection()->prepare(
            'INSERT INTO users (name, email, password_hash, role)
             VALUES (:name, :email, :hash, :role)'
        );
        try {
            $stmt->execute([
                ':name'  => $name,
                ':email' => $email,
                ':hash'  => password_hash($password, PASSWORD_DEFAULT),
                ':role'  => $role,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                Response::error('Email is already registered', 409);
            }
            throw $e;
        }

        $userId = (int) Database::connection()->lastInsertId();
        $token = Auth::issueToken($userId);

        Response::json([
            'message' => 'Account created',
            'user'    => ['id' => $userId, 'name' => $name, 'email' => $email, 'role' => $role],
            'token'   => $token,
        ], 201);
    }

    /** POST /api/login */
    public function login(): never
    {
        $body = Response::body();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || $password === '') {
            Response::error('email and password are required', 422);
        }

        $stmt = Database::connection()->prepare(
            'SELECT id, name, email, password_hash, role
               FROM users WHERE email = :email LIMIT 1'
        );
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            Response::error('Invalid credentials', 401);
        }

        $token = Auth::issueToken((int) $user['id']);

        Response::json([
            'message' => 'Logged in',
            'user'    => [
                'id'    => (int) $user['id'],
                'name'  => $user['name'],
                'email' => $user['email'],
                'role'  => $user['role'],
            ],
            'token'   => $token,
        ]);
    }

    /** GET /api/me */
    public function me(): never
    {
        $user = Auth::requireUser();
        Response::json(['user' => $user]);
    }

    /** POST /api/logout */
    public function logout(): never
    {
        Auth::requireUser();
        Auth::logout();
        Response::json(['message' => 'Logged out']);
    }
}
