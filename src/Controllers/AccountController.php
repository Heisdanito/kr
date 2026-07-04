<?php
declare(strict_types=1);

namespace KBObj\Controllers;

use KBObj\Auth;
use KBObj\Database;
use KBObj\Response;
use Throwable;

/**
 * The signed-in user's own account: their coin balance, what they've spent,
 * and buying more coins. All routes require authentication — a logged-out
 * caller gets 401 and therefore no balance is ever exposed.
 */
final class AccountController
{
    /** GET /api/account — the current user's balance and purchase history. */
    public function show(): never
    {
        $user = Auth::requireUser();
        $db = Database::connection();

        $balStmt = $db->prepare('SELECT coin_balance FROM users WHERE id = :id');
        $balStmt->execute([':id' => $user['id']]);
        $coinBalance = (int) $balStmt->fetchColumn();

        $spentStmt = $db->prepare(
            'SELECT COALESCE(SUM(total_amount), 0) AS spent, COUNT(*) AS cnt
               FROM sales WHERE user_id = :id'
        );
        $spentStmt->execute([':id' => $user['id']]);
        $spent = $spentStmt->fetch();

        $histStmt = $db->prepare(
            'SELECT s.reference, s.total_amount, s.created_at, p.name AS coin, i.quantity
               FROM sales s
               JOIN sale_items i ON i.sale_id = s.id
               JOIN products p   ON p.id = i.product_id
              WHERE s.user_id = :id
              ORDER BY s.created_at DESC
              LIMIT 20'
        );
        $histStmt->execute([':id' => $user['id']]);

        Response::json([
            'account' => [
                'user'          => $user,
                'coin_balance'  => $coinBalance,
                'total_spent'   => (float) $spent['spent'],
                'purchase_count'=> (int) $spent['cnt'],
                'purchases'     => array_map(static function (array $r): array {
                    return [
                        'reference' => $r['reference'],
                        'coin'      => $r['coin'],
                        'quantity'  => (int) $r['quantity'],
                        'amount'    => (float) $r['total_amount'],
                        'created_at'=> $r['created_at'],
                    ];
                }, $histStmt->fetchAll()),
            ],
        ]);
    }

    /**
     * POST /api/buy — buy coins.
     * Body: { "product_id": <coin id>, "quantity": <how many> }
     *
     * The cost is the coin's unit price times the quantity. Runs in a
     * transaction: locks the coin, checks stock, records the purchase,
     * decrements stock and credits the buyer's coin balance.
     */
    public function buy(): never
    {
        $user = Auth::requireUser();
        $body = Response::body();

        $coinId = (int) ($body['product_id'] ?? 0);
        $qty = (int) ($body['quantity'] ?? 0);
        if ($coinId <= 0 || $qty <= 0) {
            Response::error('product_id and a positive quantity are required', 422);
        }

        $db = Database::connection();
        try {
            $db->beginTransaction();

            $stmt = $db->prepare(
                'SELECT id, name, price, stock, is_active
                   FROM products WHERE id = :id' . Database::forUpdate()
            );
            $stmt->execute([':id' => $coinId]);
            $coin = $stmt->fetch();

            if (!$coin) {
                throw new SaleException("Coin #$coinId not found", 404);
            }
            if (!(int) $coin['is_active']) {
                throw new SaleException("'{$coin['name']}' is not available to buy", 422);
            }
            if ((int) $coin['stock'] < $qty) {
                throw new SaleException(
                    "Only {$coin['stock']} '{$coin['name']}' left (you asked for $qty)",
                    409
                );
            }

            $unitPrice = (float) $coin['price'];
            $amount = round($unitPrice * $qty, 2);
            $reference = 'KB-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $saleStmt = $db->prepare(
                'INSERT INTO sales (user_id, reference, total_amount)
                 VALUES (:uid, :ref, :total)'
            );
            $saleStmt->execute([
                ':uid'   => $user['id'],
                ':ref'   => $reference,
                ':total' => number_format($amount, 2, '.', ''),
            ]);
            $saleId = (int) $db->lastInsertId();

            $itemStmt = $db->prepare(
                'INSERT INTO sale_items (sale_id, product_id, quantity, unit_price, line_total)
                 VALUES (:sid, :pid, :qty, :unit, :line)'
            );
            $itemStmt->execute([
                ':sid'  => $saleId,
                ':pid'  => $coinId,
                ':qty'  => $qty,
                ':unit' => number_format($unitPrice, 2, '.', ''),
                ':line' => number_format($amount, 2, '.', ''),
            ]);

            $db->prepare('UPDATE products SET stock = stock - :q WHERE id = :id')
               ->execute([':q' => $qty, ':id' => $coinId]);

            $db->prepare('UPDATE users SET coin_balance = coin_balance + :q WHERE id = :id')
               ->execute([':q' => $qty, ':id' => $user['id']]);

            $db->commit();
        } catch (SaleException $e) {
            $db->rollBack();
            Response::error($e->getMessage(), $e->getCode() ?: 422);
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $balStmt = $db->prepare('SELECT coin_balance FROM users WHERE id = :id');
        $balStmt->execute([':id' => $user['id']]);

        Response::json([
            'message'  => 'Purchase successful',
            'purchase' => [
                'reference'  => $reference,
                'coin'       => $coin['name'],
                'quantity'   => $qty,
                'unit_price' => $unitPrice,
                'amount'     => $amount,
            ],
            'coin_balance' => (int) $balStmt->fetchColumn(),
        ], 201);
    }
}
