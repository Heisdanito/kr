<?php
declare(strict_types=1);

/**
 * Optional demo data seeder.
 *   php database/seed.php
 */

require dirname(__DIR__) . '/src/Response.php';
require dirname(__DIR__) . '/src/Database.php';

use KBObj\Database;

$db = Database::connection();

// Demo admin (idempotent).
$email = 'admin@kb-obj.test';
$stmt = $db->prepare('SELECT id FROM users WHERE email = :e');
$stmt->execute([':e' => $email]);

if (!$stmt->fetch()) {
    $stmt = $db->prepare(
        'INSERT INTO users (name, email, password_hash, role)
         VALUES (:n, :e, :h, "admin")'
    );
    $stmt->execute([
        ':n' => 'Demo Admin',
        ':e' => $email,
        ':h' => password_hash('password123', PASSWORD_DEFAULT),
    ]);
    echo "Created admin: $email / password123\n";
} else {
    echo "Admin already exists: $email\n";
}

// Demo products (idempotent on SKU).
$products = [
    ['SKU-001', 'Coca-Cola 50cl',   5.00, 100],
    ['SKU-002', 'Bottled Water 1L',  3.00, 200],
    ['SKU-003', 'Bread Loaf',        8.50,  40],
    ['SKU-004', 'Milk 1L',          12.00,  60],
];

$exists = $db->prepare('SELECT 1 FROM products WHERE sku = :s');
$insert = $db->prepare(
    'INSERT INTO products (sku, name, price, stock) VALUES (:s, :n, :p, :st)'
);
foreach ($products as [$sku, $name, $price, $stock]) {
    $exists->execute([':s' => $sku]);
    if (!$exists->fetch()) {
        $insert->execute([':s' => $sku, ':n' => $name, ':p' => $price, ':st' => $stock]);
    }
}
echo "Seeded " . count($products) . " products.\n";
echo "Done.\n";
