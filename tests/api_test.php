<?php
declare(strict_types=1);

/**
 * Dependency-free end-to-end API test.
 *
 * Boots a PHP built-in server against a throwaway SQLite database, exercises
 * the full flow (auth, products, sales, reports) and asserts the responses.
 *
 *   php tests/api_test.php
 *
 * Exit code 0 = all passed, 1 = a failure.
 */

$root = dirname(__DIR__);
$host = '127.0.0.1';
$port = 8091;
$base = "http://$host:$port";
$sqlite = $root . '/database/_test_run.sqlite';
$envFile = $root . '/.env.test';

@unlink($sqlite);
file_put_contents($envFile, "DB_CONNECTION=sqlite\nDB_SQLITE_PATH=$sqlite\n");

// The app reads .env, so point it at our test config by temporarily swapping.
$realEnv = $root . '/.env';
$backup = null;
if (is_file($realEnv)) {
    $backup = $realEnv . '.bak';
    rename($realEnv, $backup);
}
copy($envFile, $realEnv);

// Boot the server.
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$cmd = sprintf(
    'php -S %s:%d -t %s %s',
    $host,
    $port,
    escapeshellarg($root . '/public'),
    escapeshellarg($root . '/public/index.php')
);
$proc = proc_open($cmd, $descriptors, $pipes, $root);
usleep(1_500_000); // give it a moment to start

$tests = 0;
$failed = 0;
$token = null;

function req(string $method, string $path, ?array $body = null, ?string $token = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = "Authorization: Bearer $token";
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => $body === null ? null : json_encode($body),
    ]);
    $out = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode((string) $out, true)];
}

function check(string $label, bool $ok): void
{
    global $tests, $failed;
    $tests++;
    if ($ok) {
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
    }
}

try {
    // Register
    $r = req('POST', '/api/register', ['name' => 'Kojo', 'email' => 'k@shop.test', 'password' => 'secret123', 'role' => 'admin']);
    check('register returns 201 + token', $r['status'] === 201 && !empty($r['json']['token']));
    $token = $r['json']['token'] ?? null;

    // Duplicate email
    $r = req('POST', '/api/register', ['name' => 'X', 'email' => 'k@shop.test', 'password' => 'secret123']);
    check('duplicate email rejected (409)', $r['status'] === 409);

    // Weak password
    $r = req('POST', '/api/register', ['name' => 'X', 'email' => 'y@shop.test', 'password' => 'short']);
    check('weak password rejected (422)', $r['status'] === 422);

    // Auth guard
    $r = req('GET', '/api/products');
    check('products require auth (401)', $r['status'] === 401);

    // Add products
    $r = req('POST', '/api/products', ['sku' => 'A1', 'name' => 'Coke', 'price' => 5.00, 'stock' => 100], $token);
    check('add product Coke (201)', $r['status'] === 201);
    $coke = $r['json']['product']['id'] ?? 0;

    $r = req('POST', '/api/products', ['sku' => 'A2', 'name' => 'Bread', 'price' => 8.50, 'stock' => 40], $token);
    $bread = $r['json']['product']['id'] ?? 0;
    check('add product Bread (201)', $r['status'] === 201);

    // Duplicate SKU
    $r = req('POST', '/api/products', ['sku' => 'A1', 'name' => 'Dup', 'price' => 1, 'stock' => 1], $token);
    check('duplicate SKU rejected (409)', $r['status'] === 409);

    // Sale
    $r = req('POST', '/api/sales', ['items' => [['product_id' => $coke, 'quantity' => 3], ['product_id' => $bread, 'quantity' => 2]]], $token);
    check('sale created (201)', $r['status'] === 201);
    check('sale total = 32.00', abs(($r['json']['sale']['total_amount'] ?? 0) - 32.0) < 0.001);
    check('sale has 2 line items', count($r['json']['sale']['items'] ?? []) === 2);

    // Stock decremented
    $r = req('GET', "/api/products/$coke", null, $token);
    check('Coke stock decremented to 97', ($r['json']['product']['stock'] ?? -1) === 97);

    // Oversell
    $r = req('POST', '/api/sales', ['items' => [['product_id' => $bread, 'quantity' => 999]]], $token);
    check('oversell blocked (409)', $r['status'] === 409);

    // Reports
    $r = req('GET', '/api/reports/summary', null, $token);
    check('summary revenue = 32.00', abs(($r['json']['summary']['total_revenue'] ?? 0) - 32.0) < 0.001);
    check('summary counts 1 sale', ($r['json']['summary']['total_sales'] ?? 0) === 1);

    $r = req('GET', '/api/reports/best-sellers', null, $token);
    check('best-seller is Coke (3 units)', ($r['json']['best_sellers'][0]['units_sold'] ?? 0) === 3);

    $r = req('GET', '/api/reports/low-stock?threshold=50', null, $token);
    $lowNames = array_column($r['json']['low_stock'] ?? [], 'name');
    check('low-stock (<=50) includes Bread', in_array('Bread', $lowNames, true));

    // Account requires auth (logged-out sees no balance)
    $r = req('GET', '/api/account');
    check('account requires auth (401)', $r['status'] === 401);

    // Account shows zero balance before buying
    $r = req('GET', '/api/account', null, $token);
    check('account starts at 0 coins', ($r['json']['account']['coin_balance'] ?? -1) === 0);

    // Buy 5 coins of Coke (price 5.00 -> amount 25.00)
    $r = req('POST', '/api/buy', ['product_id' => $coke, 'quantity' => 5], $token);
    check('buy returns 201', $r['status'] === 201);
    check('buy amount = 25.00', abs(($r['json']['purchase']['amount'] ?? 0) - 25.0) < 0.001);
    check('coin balance now 5', ($r['json']['coin_balance'] ?? -1) === 5);

    // Buy more; balance accumulates
    $r = req('POST', '/api/buy', ['product_id' => $coke, 'quantity' => 2], $token);
    check('coin balance accumulates to 7', ($r['json']['coin_balance'] ?? -1) === 7);

    // Buy beyond stock is blocked
    $r = req('POST', '/api/buy', ['product_id' => $coke, 'quantity' => 99999], $token);
    check('buy beyond stock blocked (409)', $r['status'] === 409);

    // Account reflects purchases + spend
    $r = req('GET', '/api/account', null, $token);
    check('account balance is 7', ($r['json']['account']['coin_balance'] ?? -1) === 7);
    check('account lists purchases', count($r['json']['account']['purchases'] ?? []) >= 2);

    // Bad login
    $r = req('POST', '/api/login', ['email' => 'k@shop.test', 'password' => 'nope']);
    check('bad login rejected (401)', $r['status'] === 401);

    // Good login
    $r = req('POST', '/api/login', ['email' => 'k@shop.test', 'password' => 'secret123']);
    check('login returns token', $r['status'] === 200 && !empty($r['json']['token']));
} finally {
    // Tear down the server.
    if (isset($proc) && is_resource($proc)) {
        $status = proc_get_status($proc);
        if ($status['running']) {
            // Kill the child php process (Windows + POSIX).
            if (stripos(PHP_OS, 'WIN') === 0) {
                exec('taskkill /F /T /PID ' . $status['pid'] . ' 2>NUL');
            } else {
                proc_terminate($proc);
            }
        }
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        proc_close($proc);
    }

    // Restore environment.
    @unlink($realEnv);
    if ($backup !== null) {
        rename($backup, $realEnv);
    }
    @unlink($envFile);
    @unlink($sqlite);
}

echo "\n" . ($failed === 0 ? "ALL PASSED" : "$failed FAILED") . " ($tests checks)\n";
exit($failed === 0 ? 0 : 1);
