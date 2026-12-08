<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$lib = file_get_contents($root . '/panel/manual_store_lib.php');
$runtime = file_get_contents($root . '/panel/manual_store_runtime.php');
$admin = file_get_contents($root . '/panel/manual_store_admin.php');
$tables = file_get_contents($root . '/db/tables.php');
$indexes = file_get_contents($root . '/db/indexes.php');
$resellerWalletWriters = [
    file_get_contents($root . '/vpnbot/Default/func.php'),
    file_get_contents($root . '/vpnbot/Default/admin.php'),
    file_get_contents($root . '/vpnbot/Default/index.php'),
];

$checks = [
    'all manual storefront tables are registered for install/update' =>
        str_contains($tables, "'manual_store_categories'")
        && str_contains($tables, "'manual_store_products'")
        && str_contains($tables, "'manual_store_inventory'")
        && str_contains($tables, "'manual_store_orders'"),
    'all customer and product queries are tenant scoped' =>
        substr_count($lib, 'bot_token = ?') >= 8,
    'purchase locks product, user and stock rows' =>
        str_contains($lib, 'FOR UPDATE')
        && str_contains($lib, "status = 'available'"),
    'wallet debit is conditional and inside the order transaction' =>
        str_contains($lib, 'Balance = Balance - ?')
        && str_contains($lib, 'Balance - ? >= ?')
        && str_contains($lib, '$pdo->beginTransaction()'),
    'reseller wallet uses the per-bot JSON balance with an exclusive lock' =>
        str_contains($lib, "data/' . \$userId . '/' . \$userId . '.json")
        && str_contains($lib, 'flock($walletHandle, LOCK_EX)')
        && str_contains($lib, "? 'sql' : 'json'"),
    'single-use stock is reserved then sold only after delivery' =>
        str_contains($lib, "status = 'reserved'")
        && str_contains($lib, "status = 'sold'"),
    'reseller top-ups, admin balance changes and VPN purchases share the wallet lock' =>
        count(array_filter($resellerWalletWriters, static fn(string $source): bool => str_contains($source, 'yazid_manual_store_update_json_wallet'))) === 3,
    'delivery failure refunds wallet and releases stock' =>
        str_contains($lib, "status = 'refunded'")
        && str_contains($lib, 'Balance = Balance + ?')
        && str_contains($lib, "status = 'available', order_id = NULL"),
    'rial price refunds use the exact toman wallet debit' =>
        str_contains($lib, 'wallet_debit')
        && str_contains($lib, 'ceil($price / 10)')
        && str_contains(file_get_contents($root . '/db/tables/manual_store_orders.php'), 'wallet_debit BIGINT'),
    'duplicate Telegram updates and inventory reuse are constrained' =>
        str_contains($indexes, 'uniq_store_order_update')
        && str_contains($indexes, 'uniq_store_order_inventory'),
    'pending orders cannot be charged twice and stale deliveries can be retried' =>
        str_contains($lib, 'status IN (\'pending\', \'delivering\')')
        && str_contains($lib, 'INTERVAL 120 SECOND')
        && str_contains(file_get_contents($root . '/db/tables/manual_store_orders.php'), 'delivery_started_at TIMESTAMP'),
    'file delivery validates extension, basename and size' =>
        str_contains($lib, 'basename(')
        && str_contains($lib, '(conf|ovpn|txt)')
        && str_contains($lib, '1572864'),
    'admin supports category, product and stock management' =>
        str_contains($admin, 'manual_store_admin_add_category')
        && str_contains($admin, 'manual_store_admin_add_product')
        && str_contains($admin, 'manual_store_admin_stock_product_'),
    'customer menu supports categories, products, purchase and order history' =>
        str_contains($runtime, 'manual_store_category_')
        && str_contains($runtime, 'manual_store_product_')
        && str_contains($runtime, 'manual_store_buy_')
        && str_contains($runtime, 'manual_store_orders'),
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "Manual storefront contract failed: {$name}\n");
        exit(1);
    }
}
echo "YAZID_MANUAL_STOREFRONT_CONTRACT_OK\n";
