<?php
declare(strict_types=1);

namespace KBObj\Controllers;

use KBObj\Auth;
use KBObj\Database;
use KBObj\Response;
use PDOException;

final class ProductController
{
    /** GET /api/products */
    public function index(): never
    {
        Auth::requireUser();

        $search = trim((string) ($_GET['search'] ?? ''));
        $sql = 'SELECT id, sku, name, description, price, stock, is_active, created_at, updated_at
                  FROM products';
        $params = [];
        if ($search !== '') {
            $sql .= ' WHERE name LIKE :s OR sku LIKE :s';
            $params[':s'] = '%' . $search . '%';
        }
        $sql .= ' ORDER BY name ASC';

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        Response::json(['products' => array_map([$this, 'cast'], $stmt->fetchAll())]);
    }

    /** GET /api/products/{id} */
    public function show(int $id): never
    {
        Auth::requireUser();
        $product = $this->find($id);
        if ($product === null) {
            Response::error('Product not found', 404);
        }
        Response::json(['product' => $this->cast($product)]);
    }

    /** POST /api/products */
    public function store(): never
    {
        Auth::requireUser();
        $body = Response::body();

        $sku = trim((string) ($body['sku'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));
        $description = isset($body['description']) ? trim((string) $body['description']) : null;
        $price = $body['price'] ?? null;
        $stock = $body['stock'] ?? 0;

        if ($sku === '' || $name === '') {
            Response::error('sku and name are required', 422);
        }
        if (!is_numeric($price) || (float) $price < 0) {
            Response::error('price must be a non-negative number', 422);
        }
        if (!is_numeric($stock) || (int) $stock < 0) {
            Response::error('stock must be a non-negative integer', 422);
        }

        $stmt = Database::connection()->prepare(
            'INSERT INTO products (sku, name, description, price, stock)
             VALUES (:sku, :name, :description, :price, :stock)'
        );
        try {
            $stmt->execute([
                ':sku'         => $sku,
                ':name'        => $name,
                ':description' => $description,
                ':price'       => number_format((float) $price, 2, '.', ''),
                ':stock'       => (int) $stock,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                Response::error('A product with this SKU already exists', 409);
            }
            throw $e;
        }

        $id = (int) Database::connection()->lastInsertId();
        Response::json(['message' => 'Product created', 'product' => $this->cast($this->find($id))], 201);
    }

    /** PUT /api/products/{id} */
    public function update(int $id): never
    {
        Auth::requireUser();
        $existing = $this->find($id);
        if ($existing === null) {
            Response::error('Product not found', 404);
        }

        $body = Response::body();
        $fields = [];
        $params = [':id' => $id];

        foreach (['sku', 'name', 'description'] as $key) {
            if (array_key_exists($key, $body)) {
                $fields[] = "$key = :$key";
                $params[":$key"] = $body[$key] === null ? null : trim((string) $body[$key]);
            }
        }
        if (array_key_exists('price', $body)) {
            if (!is_numeric($body['price']) || (float) $body['price'] < 0) {
                Response::error('price must be a non-negative number', 422);
            }
            $fields[] = 'price = :price';
            $params[':price'] = number_format((float) $body['price'], 2, '.', '');
        }
        if (array_key_exists('stock', $body)) {
            if (!is_numeric($body['stock']) || (int) $body['stock'] < 0) {
                Response::error('stock must be a non-negative integer', 422);
            }
            $fields[] = 'stock = :stock';
            $params[':stock'] = (int) $body['stock'];
        }
        if (array_key_exists('is_active', $body)) {
            $fields[] = 'is_active = :is_active';
            $params[':is_active'] = (int) (bool) $body['is_active'];
        }

        if ($fields === []) {
            Response::error('No updatable fields supplied', 422);
        }

        $stmt = Database::connection()->prepare(
            'UPDATE products SET ' . implode(', ', $fields) . ' WHERE id = :id'
        );
        try {
            $stmt->execute($params);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                Response::error('A product with this SKU already exists', 409);
            }
            throw $e;
        }

        Response::json(['message' => 'Product updated', 'product' => $this->cast($this->find($id))]);
    }

    /** DELETE /api/products/{id} */
    public function destroy(int $id): never
    {
        Auth::requireUser();
        if ($this->find($id) === null) {
            Response::error('Product not found', 404);
        }
        $stmt = Database::connection()->prepare('DELETE FROM products WHERE id = :id');
        $stmt->execute([':id' => $id]);
        Response::json(['message' => 'Product deleted']);
    }

    private function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function cast(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'sku'         => $row['sku'],
            'name'        => $row['name'],
            'description' => $row['description'],
            'price'       => (float) $row['price'],
            'stock'       => (int) $row['stock'],
            'is_active'   => (bool) $row['is_active'],
            'created_at'  => $row['created_at'] ?? null,
            'updated_at'  => $row['updated_at'] ?? null,
        ];
    }
}
