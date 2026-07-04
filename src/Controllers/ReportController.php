<?php
declare(strict_types=1);

namespace KBObj\Controllers;

use KBObj\Auth;
use KBObj\Database;
use KBObj\Response;

/**
 * Sales reporting: headline figures, best sellers and low-stock alerts.
 * All queries are written to run on both MySQL and SQLite.
 */
final class ReportController
{
    /** GET /api/reports/summary */
    public function summary(): never
    {
        Auth::requireUser();
        $db = Database::connection();

        // Overall totals.
        $overall = $db->query(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS revenue FROM sales'
        )->fetch();

        // Today's totals (day boundaries computed in PHP for portability).
        $start = date('Y-m-d 00:00:00');
        $end = date('Y-m-d 00:00:00', strtotime('+1 day'));
        $todayStmt = $db->prepare(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS revenue
               FROM sales WHERE created_at >= :start AND created_at < :end'
        );
        $todayStmt->execute([':start' => $start, ':end' => $end]);
        $today = $todayStmt->fetch();

        $productCount = (int) $db->query('SELECT COUNT(*) AS c FROM products')->fetch()['c'];

        Response::json([
            'summary' => [
                'total_sales'   => (int) $overall['cnt'],
                'total_revenue' => (float) $overall['revenue'],
                'today' => [
                    'sales'   => (int) $today['cnt'],
                    'revenue' => (float) $today['revenue'],
                ],
                'product_count' => $productCount,
            ],
        ]);
    }

    /** GET /api/reports/best-sellers?limit=10 */
    public function bestSellers(): never
    {
        Auth::requireUser();
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 10)));

        $stmt = Database::connection()->prepare(
            'SELECT p.id, p.name, p.sku,
                    SUM(i.quantity)   AS units_sold,
                    SUM(i.line_total) AS revenue
               FROM sale_items i
               JOIN products p ON p.id = i.product_id
              GROUP BY p.id, p.name, p.sku
              ORDER BY units_sold DESC, revenue DESC
              LIMIT ' . $limit
        );
        $stmt->execute();

        $rows = array_map(static function (array $r): array {
            return [
                'product_id' => (int) $r['id'],
                'name'       => $r['name'],
                'sku'        => $r['sku'],
                'units_sold' => (int) $r['units_sold'],
                'revenue'    => (float) $r['revenue'],
            ];
        }, $stmt->fetchAll());

        Response::json(['best_sellers' => $rows]);
    }

    /** GET /api/reports/low-stock?threshold=10 */
    public function lowStock(): never
    {
        Auth::requireUser();
        $threshold = max(0, (int) ($_GET['threshold'] ?? 10));

        $stmt = Database::connection()->prepare(
            'SELECT id, sku, name, stock
               FROM products
              WHERE stock <= :threshold AND is_active = 1
              ORDER BY stock ASC'
        );
        $stmt->execute([':threshold' => $threshold]);

        $rows = array_map(static function (array $r): array {
            return [
                'product_id' => (int) $r['id'],
                'sku'        => $r['sku'],
                'name'       => $r['name'],
                'stock'      => (int) $r['stock'],
            ];
        }, $stmt->fetchAll());

        Response::json(['threshold' => $threshold, 'low_stock' => $rows]);
    }
}
