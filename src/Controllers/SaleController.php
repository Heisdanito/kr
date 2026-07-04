<?php
declare(strict_types=1);

namespace KBObj\Controllers;

use KBObj\Auth;
use KBObj\Database;
use KBObj\Response;
use Throwable;

final class SaleController
{
    /** GET /api/sales */
    public function index(): never
    {
        Auth::requireUser();
        $stmt = Database::connection()->query(
            'SELECT s.id, s.reference, s.total_amount, s.created_at,
                    u.name AS cashier
               FROM sales s
               JOIN users u ON u.id = s.user_id
              ORDER BY s.created_at DESC
              LIMIT 200'
        );
        $sales = array_map(static function (array $r): array {
            return [
                'id'           => (int) $r['id'],
                'reference'    => $r['reference'],
                'total_amount' => (float) $r['total_amount'],
                'cashier'      => $r['cashier'],
                'created_at'   => $r['created_at'],
            ];
        }, $stmt->fetchAll());

        Response::json(['sales' => $sales]);
    }

    /** GET /api/sales/{id} — full receipt with line items */
    public function show(int $id): never
    {
        Auth::requireUser();
        $receipt = $this->receipt($id);
        if ($receipt === null) {
            Response::error('Sale not found', 404);
        }
        Response::json(['sale' => $receipt]);
    }

    /**
     * Build the full receipt (sale + line items) for a sale, or null if it
     * does not exist. Shared by show() and store().
     */
    private function receipt(int $id): ?array
    {
        $db = Database::connection();

        $stmt = $db->prepare(
            'SELECT s.id, s.reference, s.total_amount, s.created_at, u.name AS cashier
               FROM sales s JOIN users u ON u.id = s.user_id
              WHERE s.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $sale = $stmt->fetch();
        if (!$sale) {
            return null;
        }

        $itemsStmt = $db->prepare(
            'SELECT i.product_id, p.name, p.sku, i.quantity, i.unit_price, i.line_total
               FROM sale_items i JOIN products p ON p.id = i.product_id
              WHERE i.sale_id = :id'
        );
        $itemsStmt->execute([':id' => $id]);

        return [
            'id'           => (int) $sale['id'],
            'reference'    => $sale['reference'],
            'total_amount' => (float) $sale['total_amount'],
            'cashier'      => $sale['cashier'],
            'created_at'   => $sale['created_at'],
            'items'        => array_map(static function (array $i): array {
                return [
                    'product_id' => (int) $i['product_id'],
                    'name'       => $i['name'],
                    'sku'        => $i['sku'],
                    'quantity'   => (int) $i['quantity'],
                    'unit_price' => (float) $i['unit_price'],
                    'line_total' => (float) $i['line_total'],
                ];
            }, $itemsStmt->fetchAll()),
        ];
    }

    /**
     * POST /api/sales — record a new sale.
     * Body: { "items": [ { "product_id": 1, "quantity": 2 }, ... ] }
     *
     * Runs in a transaction: validates stock, captures prices, decrements
     * inventory and writes the receipt atomically.
     */
    public function store(): never
    {
        $user = Auth::requireUser();
        $body = Response::body();
        $items = $body['items'] ?? null;

        if (!is_array($items) || $items === []) {
            Response::error('items must be a non-empty array', 422);
        }

        // Aggregate quantities per product (guards against duplicate lines).
        $quantities = [];
        foreach ($items as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0) {
                Response::error('Each item needs a positive product_id and quantity', 422);
            }
            $quantities[$pid] = ($quantities[$pid] ?? 0) + $qty;
        }

        $db = Database::connection();
        try {
            $db->beginTransaction();

            $lines = [];
            $total = 0.0;

            foreach ($quantities as $productId => $qty) {
                // Lock the row so concurrent sales can't oversell (MySQL).
                $stmt = $db->prepare(
                    'SELECT id, name, price, stock, is_active
                       FROM products WHERE id = :id' . Database::forUpdate()
                );
                $stmt->execute([':id' => $productId]);
                $product = $stmt->fetch();

                if (!$product) {
                    throw new SaleException("Product #$productId not found", 404);
                }
                if (!(int) $product['is_active']) {
                    throw new SaleException("Product '{$product['name']}' is not for sale", 422);
                }
                if ((int) $product['stock'] < $qty) {
                    throw new SaleException(
                        "Insufficient stock for '{$product['name']}' (have {$product['stock']}, need $qty)",
                        409
                    );
                }

                $unitPrice = (float) $product['price'];
                $lineTotal = round($unitPrice * $qty, 2);
                $total += $lineTotal;

                $lines[] = [
                    'product_id' => $productId,
                    'quantity'   => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                ];
            }

            $reference = 'KB-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $saleStmt = $db->prepare(
                'INSERT INTO sales (user_id, reference, total_amount)
                 VALUES (:user_id, :reference, :total)'
            );
            $saleStmt->execute([
                ':user_id'   => $user['id'],
                ':reference' => $reference,
                ':total'     => number_format($total, 2, '.', ''),
            ]);
            $saleId = (int) $db->lastInsertId();

            $itemStmt = $db->prepare(
                'INSERT INTO sale_items (sale_id, product_id, quantity, unit_price, line_total)
                 VALUES (:sale_id, :product_id, :quantity, :unit_price, :line_total)'
            );
            $stockStmt = $db->prepare(
                'UPDATE products SET stock = stock - :qty WHERE id = :id'
            );

            foreach ($lines as $line) {
                $itemStmt->execute([
                    ':sale_id'    => $saleId,
                    ':product_id' => $line['product_id'],
                    ':quantity'   => $line['quantity'],
                    ':unit_price' => number_format($line['unit_price'], 2, '.', ''),
                    ':line_total' => number_format($line['line_total'], 2, '.', ''),
                ]);
                $stockStmt->execute([':qty' => $line['quantity'], ':id' => $line['product_id']]);
            }

            $db->commit();
        } catch (SaleException $e) {
            $db->rollBack();
            Response::error($e->getMessage(), $e->getCode() ?: 422);
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        // Return the full receipt with a 201 Created.
        Response::json(['sale' => $this->receipt($saleId)], 201);
    }
}
