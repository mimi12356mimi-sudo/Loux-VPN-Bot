<?php
declare(strict_types=1);
ini_set('display_errors', '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$root = dirname(__DIR__);
chdir($root);
$host = getenv('LOUX_TEST_DB_HOST') ?: '127.0.0.1';
$db = getenv('LOUX_TEST_DB_NAME') ?: 'loux_factory_ci';
$user = getenv('LOUX_TEST_DB_USER') ?: 'root';
$pass = getenv('LOUX_TEST_DB_PASS') ?: 'root';
$adminId = '123456789';
$configPath = $root . '/config.php';
$sourceDb = substr(preg_replace('/[^A-Za-z0-9_]/', '', $db), 0, 48) . '_source';
$originalConfig = is_file($configPath) ? file_get_contents($configPath) : null;

$pdo = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$db}`");

$config = "<?php\n"
    . '$request_exec_timeout = null;' . "\n"
    . '$dbhost = ' . var_export($host, true) . ';' . "\n"
    . '$dbname = ' . var_export($db, true) . ';' . "\n"
    . '$usernamedb = ' . var_export($user, true) . ';' . "\n"
    . '$passworddb = ' . var_export($pass, true) . ';' . "\n"
    . '$APIKEY = ' . var_export('ci-test-token-never-used', true) . ';' . "\n"
    . '$adminnumber = ' . var_export($adminId, true) . ';' . "\n"
    . '$domainhosts = ' . var_export('ci.invalid', true) . ';' . "\n"
    . '$usernamebot = ' . var_export('ci_test_bot', true) . ';' . "\n"
    . '$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];' . "\n"
    . '$pdo = new PDO("mysql:host=$dbhost;dbname=$dbname;charset=utf8mb4", $usernamedb, $passworddb, $options);' . "\n"
    . '$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");' . "\n";

try {
    if (file_put_contents($configPath, $config, LOCK_EX) === false) {
        throw new RuntimeException('Unable to write temporary CI config.php');
    }

    $command = [PHP_BINARY, $root . '/panel/factory_child_init.php'];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) throw new RuntimeException('Unable to launch child schema initializer');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0 || !str_contains((string) $stdout, 'LOUX_CHILD_INIT_OK')) {
        throw new RuntimeException("Child schema initialization failed (exit {$exit}): " . trim((string) $stderr . ' ' . (string) $stdout));
    }

    $expectedTables = require $root . '/db/tables.php';
    $actualTables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $pdo->quote($db))->fetchAll(PDO::FETCH_COLUMN);
    $missing = array_values(array_diff($expectedTables, $actualTables));
    if ($missing) throw new RuntimeException('Missing tables after child init: ' . implode(', ', $missing));

    $userColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = " . $pdo->quote($db) . " AND TABLE_NAME = 'user'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('test_limit_override', $userColumns, true)) {
        throw new RuntimeException('Per-user lifetime test quota override column was not created.');
    }

    $supportColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = " . $pdo->quote($db) . " AND TABLE_NAME = 'support_message'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['source_payload', 'reply_payload', 'media_group_id'] as $requiredSupportColumn) {
        if (!in_array($requiredSupportColumn, $supportColumns, true)) {
            throw new RuntimeException("Support media schema is missing {$requiredSupportColumn}");
        }
    }

    $adminCount = (int) $pdo->query('SELECT COUNT(*) FROM admin')->fetchColumn();
    if ($adminCount !== 1) throw new RuntimeException("Expected one seeded owner admin; got {$adminCount}");

    $secret = $pdo->query("SELECT value FROM config WHERE scope='setting' AND name='webhook_secret'")->fetchColumn();
    if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/', $secret)) {
        throw new RuntimeException('Child webhook secret was not persisted correctly');
    }

    foreach (require $root . '/db/indexes.php' as $index) {
        [$table, $name] = $index;
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $stmt->execute([$db, $table, $name]);
        if ((int) $stmt->fetchColumn() < 1) throw new RuntimeException("Missing expected index {$table}.{$name}");
    }

    // Exercise the same recursive text catalog and Premium-button helpers used by the bot.
    require_once $root . '/function.php';
    require_once $root . '/botapi.php';
    require_once $root . '/panel/factory_customizations.php';

    require_once $root . '/panel/manual_store_lib.php';

    $createStoreTestUser = static function (string $id, int $balance, ?string $botType) use ($pdo): void {
        $insert = $pdo->prepare('INSERT INTO user
            (id, limit_usertest, roll_Status, username, Processing_value, Processing_value_one, Processing_value_tow,
             Processing_value_four, step, number, Balance, User_Status, pagenumber, message_count, last_message_time,
             agent, affiliatescount, affiliates, namecustom, number_username, register, verify, cardpayment, bottype)
            VALUES (?, 1, 0, ?, \'0\', \'0\', \'0\', \'0\', \'none\', \'none\', ?, \'Active\', 1, \'0\', \'0\',
                    \'f\', \'0\', \'0\', \'none\', \'100\', ?, \'1\', \'1\', ?)');
        $insert->execute([$id, 'ci_' . $id, $balance, (string) time(), $botType]);
    };

    $mainStoreToken = 'ci-main-store-token';
    $mainStoreUser = '9876543210';
    $createStoreTestUser($mainStoreUser, 10000, null);
    $categoryInsert = $pdo->prepare('INSERT INTO manual_store_categories (bot_token, title) VALUES (?, ?)');
    $categoryInsert->execute([$mainStoreToken, 'CI Store']);
    $mainCategoryId = (int) $pdo->lastInsertId();

    $productInsert = $pdo->prepare('INSERT INTO manual_store_products (bot_token, category_id, title, description, price, currency, delivery_mode) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $productInsert->execute([$mainStoreToken, $mainCategoryId, 'Single item', 'CI one-time stock', 1500, 'TOMAN', 'single']);
    $singleProductId = (int) $pdo->lastInsertId();
    $stockInsert = $pdo->prepare('INSERT INTO manual_store_inventory (bot_token, product_id, delivery_type, payload) VALUES (?, ?, ?, ?)');
    $stockInsert->execute([$mainStoreToken, $singleProductId, 'text', 'ci-single-stock']);

    $singlePurchase = yazid_manual_store_purchase($pdo, $mainStoreToken, $mainStoreUser, $singleProductId, 910001, true);
    if (!empty($singlePurchase['duplicate']) || (int) $pdo->query("SELECT Balance FROM user WHERE id = '{$mainStoreUser}'")->fetchColumn() !== 8500) {
        throw new RuntimeException('Manual storefront SQL wallet debit or single-stock reservation failed.');
    }
    $pendingDuplicate = yazid_manual_store_purchase($pdo, $mainStoreToken, $mainStoreUser, $singleProductId, 910009, true);
    if (empty($pendingDuplicate['duplicate']) || (int) $pendingDuplicate['order_id'] !== (int) $singlePurchase['order_id']
        || (int) $pdo->query("SELECT Balance FROM user WHERE id = '{$mainStoreUser}'")->fetchColumn() !== 8500) {
        throw new RuntimeException('A pending storefront order was charged twice.');
    }
    $singleDelivered = yazid_manual_store_finish_purchase($pdo, $mainStoreToken, (int) $singlePurchase['order_id'], static fn(array $order): array => ['ok' => true]);
    if (empty($singleDelivered['ok'])
        || (string) $pdo->query("SELECT status FROM manual_store_orders WHERE id = " . (int) $singlePurchase['order_id'])->fetchColumn() !== 'delivered'
        || (string) $pdo->query("SELECT status FROM manual_store_inventory WHERE product_id = {$singleProductId}")->fetchColumn() !== 'sold') {
        throw new RuntimeException('Manual storefront delivery did not finalize and consume single-use stock.');
    }
    $duplicatePurchase = yazid_manual_store_purchase($pdo, $mainStoreToken, $mainStoreUser, $singleProductId, 910001, true);
    if (empty($duplicatePurchase['duplicate']) || (int) $pdo->query("SELECT Balance FROM user WHERE id = '{$mainStoreUser}'")->fetchColumn() !== 8500) {
        throw new RuntimeException('Manual storefront duplicate Telegram update was charged twice.');
    }
    try {
        yazid_manual_store_purchase($pdo, $mainStoreToken, $mainStoreUser, $singleProductId, 910002, true);
        throw new RuntimeException('Manual storefront sold a single-use inventory item twice.');
    } catch (RuntimeException $expectedOutOfStock) {
        if (!str_contains($expectedOutOfStock->getMessage(), 'موجودی')) throw $expectedOutOfStock;
    }

    $productInsert->execute([$mainStoreToken, $mainCategoryId, 'Refund item', 'CI refund stock', 500, 'TOMAN', 'single']);
    $refundProductId = (int) $pdo->lastInsertId();
    $stockInsert->execute([$mainStoreToken, $refundProductId, 'text', 'ci-refund-stock']);
    $refundPurchase = yazid_manual_store_purchase($pdo, $mainStoreToken, $mainStoreUser, $refundProductId, 910003, true);
    $refundResult = yazid_manual_store_finish_purchase($pdo, $mainStoreToken, (int) $refundPurchase['order_id'], static fn(array $order): array => ['ok' => false]);
    if (!empty($refundResult['ok'])
        || (int) $pdo->query("SELECT Balance FROM user WHERE id = '{$mainStoreUser}'")->fetchColumn() !== 8500
        || (string) $pdo->query("SELECT status FROM manual_store_orders WHERE id = " . (int) $refundPurchase['order_id'])->fetchColumn() !== 'refunded'
        || (string) $pdo->query("SELECT status FROM manual_store_inventory WHERE product_id = {$refundProductId}")->fetchColumn() !== 'available') {
        throw new RuntimeException('Manual storefront delivery failure did not refund wallet and release stock.');
    }


    require_once $root . '/panel/reseller_test_access.php';
    $pdo->prepare('UPDATE user SET register = ? WHERE id = ?')->execute([(string) (time() - 3600), $mainStoreUser]);
    $testInvoiceInsert = $pdo->prepare('INSERT INTO invoice
        (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, is_test, notifctions)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)');
    $testInvoiceInsert->execute([$mainStoreUser, 'ci-test-main-' . bin2hex(random_bytes(3)), 'ci_test_main', time() - 600, 'CI', 'Renamed test product', '0', '1', '1', 'active', '{}']);
    $mainPolicySettings = ['test_access_mode' => 'all', 'test_limit_per_user' => 2];
    $mainPolicy = yazid_reseller_test_access($pdo, $pdo->query("SELECT * FROM user WHERE id = '{$mainStoreUser}'")->fetch(PDO::FETCH_ASSOC), $mainPolicySettings, 'ci-main-store-token', 1, 'سرویس تست', true);
    if (empty($mainPolicy['allowed']) || (int) $mainPolicy['used'] !== 1 || (int) $mainPolicy['remaining'] !== 1) {
        throw new RuntimeException('Main bot lifetime test history was not counted using the stable test marker.');
    }
    $mainPolicySettings['test_access_mode'] = 'no_history';
    $mainPolicySettings['test_access_cohort_cutoff_at'] = (string) (time() - 300);
    $mainNoHistory = yazid_reseller_test_access($pdo, $pdo->query("SELECT * FROM user WHERE id = '{$mainStoreUser}'")->fetch(PDO::FETCH_ASSOC), $mainPolicySettings, 'ci-main-store-token', 1, 'سرویس تست', true);
    $mainPolicySettings['test_access_mode'] = 'has_history';
    $mainHasHistory = yazid_reseller_test_access($pdo, $pdo->query("SELECT * FROM user WHERE id = '{$mainStoreUser}'")->fetch(PDO::FETCH_ASSOC), $mainPolicySettings, 'ci-main-store-token', 1, 'سرویس تست', true);
    if (!empty($mainNoHistory['allowed']) || empty($mainHasHistory['allowed'])) {
        throw new RuntimeException('Main bot no-history and has-history test cohorts are incorrect.');
    }
    $mainPolicySettings['test_access_mode'] = 'new';
    $mainPolicySettings['test_access_activated_at'] = (string) time();
    $mainNewOnly = yazid_reseller_test_access($pdo, $pdo->query("SELECT * FROM user WHERE id = '{$mainStoreUser}'")->fetch(PDO::FETCH_ASSOC), $mainPolicySettings, 'ci-main-store-token', 1, 'سرویس تست', true);
    $mainPolicySettings['test_access_mode'] = 'disabled';
    $mainDisabled = yazid_reseller_test_access($pdo, $pdo->query("SELECT * FROM user WHERE id = '{$mainStoreUser}'")->fetch(PDO::FETCH_ASSOC), $mainPolicySettings, 'ci-main-store-token', 1, 'سرویس تست', true);
    if (!empty($mainNewOnly['allowed']) || !empty($mainDisabled['allowed'])) {
        throw new RuntimeException('Main bot new-only or disabled test access mode was not enforced.');
    }
    $pdo->prepare('UPDATE user SET test_limit_override = 0 WHERE id = ?')->execute([$mainStoreUser]);
    $mainPolicySettings['test_access_mode'] = 'all';
    $mainOverride = yazid_reseller_test_access($pdo, $pdo->query("SELECT * FROM user WHERE id = '{$mainStoreUser}'")->fetch(PDO::FETCH_ASSOC), $mainPolicySettings, 'ci-main-store-token', 1, 'سرویس تست', true);
    if (!empty($mainOverride['allowed'])) throw new RuntimeException('Per-user test quota override was ignored.');
    $pdo->prepare('UPDATE user SET test_limit_override = NULL WHERE id = ?')->execute([$mainStoreUser]);


    $productInsert->execute([$mainStoreToken, $mainCategoryId, 'Stale delivery retry', 'CI stale delivery', 250, 'TOMAN', 'single']);
    $staleProductId = (int) $pdo->lastInsertId();
    $stockInsert->execute([$mainStoreToken, $staleProductId, 'text', 'ci-stale-stock']);
    $stalePurchase = yazid_manual_store_purchase($pdo, $mainStoreToken, $mainStoreUser, $staleProductId, 910007, true);
    $pdo->prepare("UPDATE manual_store_orders SET status = 'delivering', delivery_started_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 300 SECOND) WHERE id = ?")
        ->execute([(int) $stalePurchase['order_id']]);
    $staleRetry = yazid_manual_store_finish_purchase($pdo, $mainStoreToken, (int) $stalePurchase['order_id'], static fn(array $order): array => ['ok' => true]);
    if (empty($staleRetry['ok']) || (string) $pdo->query("SELECT status FROM manual_store_orders WHERE id = " . (int) $stalePurchase['order_id'])->fetchColumn() !== 'delivered') {
        throw new RuntimeException('Stale storefront delivery could not be safely retried.');
    }

    $resellerStoreToken = 'ci-reseller-store-token';
    $resellerStoreUser = '9876543211';
    $createStoreTestUser($resellerStoreUser, 0, $resellerStoreToken);
    $pdo->prepare('INSERT INTO invoice
        (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, is_test, bottype, notifctions)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)')->execute([
            $resellerStoreUser, 'ci-test-reseller-' . bin2hex(random_bytes(3)), 'ci_test_reseller', time() - 600,
            'CI', 'سرویس تست', '0', '1', '1', 'active', $resellerStoreToken, '{}'
        ]);
    $resellerUserRow = $pdo->query("SELECT * FROM user WHERE id = '{$resellerStoreUser}'")->fetch(PDO::FETCH_ASSOC);
    $resellerPolicy = yazid_reseller_test_access($pdo, $resellerUserRow, ['test_access_mode' => 'all', 'test_limit_per_user' => 2], $resellerStoreToken, 1);
    $wrongTenantPolicy = yazid_reseller_test_access($pdo, $resellerUserRow, ['test_access_mode' => 'all', 'test_limit_per_user' => 2], 'wrong-token', 1);
    if (empty($resellerPolicy['allowed']) || (int) $resellerPolicy['used'] !== 1 || (int) $wrongTenantPolicy['used'] !== 0) {
        throw new RuntimeException('Reseller test quota history is not isolated by bot token.');
    }

    $dataRoot = $root . '/data';
    $walletDir = $dataRoot . '/' . $resellerStoreUser;
    if (!is_dir($dataRoot) && !mkdir($dataRoot, 0775, true) && !is_dir($dataRoot)) throw new RuntimeException('Unable to create CI wallet data directory.');
    if (!mkdir($walletDir, 0775, true) && !is_dir($walletDir)) throw new RuntimeException('Unable to create CI reseller wallet directory.');
    $walletPath = $walletDir . '/' . $resellerStoreUser . '.json';
    file_put_contents($walletPath, json_encode(['Balance' => 5000]), LOCK_EX);
    $categoryInsert->execute([$resellerStoreToken, 'Reseller CI Store']);
    $resellerCategoryId = (int) $pdo->lastInsertId();
    $sharedInsert = $pdo->prepare('INSERT INTO manual_store_products (bot_token, category_id, title, description, price, currency, delivery_mode, shared_delivery_type, shared_payload) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $sharedInsert->execute([$resellerStoreToken, $resellerCategoryId, 'Shared RIAL item', 'CI shared delivery', 10000, 'RIAL', 'shared', 'text', 'ci-shared-payload']);
    $sharedProductId = (int) $pdo->lastInsertId();

    $jsonPurchase = yazid_manual_store_purchase($pdo, $resellerStoreToken, $resellerStoreUser, $sharedProductId, 910004);
    $walletData = json_decode((string) file_get_contents($walletPath), true);
    if ((int) ($walletData['Balance'] ?? -1) !== 4000) {
        throw new RuntimeException('Reseller storefront did not debit the correct Toman equivalent for a RIAL product.');
    }
    $jsonRefund = yazid_manual_store_finish_purchase($pdo, $resellerStoreToken, (int) $jsonPurchase['order_id'], static fn(array $order): array => ['ok' => false]);
    $walletData = json_decode((string) file_get_contents($walletPath), true);
    if (!empty($jsonRefund['ok']) || (int) ($walletData['Balance'] ?? -1) !== 5000) {
        throw new RuntimeException('Reseller JSON wallet refund did not restore the exact Toman debit.');
    }
    $sharedFirst = yazid_manual_store_purchase($pdo, $resellerStoreToken, $resellerStoreUser, $sharedProductId, 910005);
    $sharedFirstDone = yazid_manual_store_finish_purchase($pdo, $resellerStoreToken, (int) $sharedFirst['order_id'], static fn(array $order): array => ['ok' => true]);
    $sharedSecond = yazid_manual_store_purchase($pdo, $resellerStoreToken, $resellerStoreUser, $sharedProductId, 910006);
    $sharedSecondDone = yazid_manual_store_finish_purchase($pdo, $resellerStoreToken, (int) $sharedSecond['order_id'], static fn(array $order): array => ['ok' => true]);
    $walletData = json_decode((string) file_get_contents($walletPath), true);
    if (empty($sharedFirstDone['ok']) || empty($sharedSecondDone['ok']) || (int) ($walletData['Balance'] ?? -1) !== 3000) {
        throw new RuntimeException('Shared reseller storefront product could not be sold repeatedly.');
    }
    if (yazid_manual_store_categories($pdo, 'wrong-tenant') !== []) {
        throw new RuntimeException('Manual storefront category query leaked another tenant\'s products.');
    }
    @unlink($walletPath);
    @rmdir($walletDir);
    @rmdir($dataRoot);
    echo "MANUAL_STOREFRONT_TRANSACTION_INTEGRATION_OK\\n";


    // Legacy web-editor files must migrate into the shared DB map, then reset cleanly.
    $legacyDir = $root . '/lang/override';
    $legacyFile = $legacyDir . '/fa.php';
    $legacyDirCreated = !is_dir($legacyDir);
    if ($legacyDirCreated && !mkdir($legacyDir, 0775, true) && !is_dir($legacyDir)) {
        throw new RuntimeException('Unable to create temporary legacy override directory');
    }
    $legacyOriginal = is_file($legacyFile) ? file_get_contents($legacyFile) : null;
    try {
        file_put_contents($legacyFile, "<?php\nreturn ['users' => ['text_start' => 'Legacy migrated text']];\n", LOCK_EX);
        config_set('setting', 'text_edit', null);
        config_set('setting', 'text_edit_legacy_migrated_fa', null);
        $legacyCatalog = yazid_bottext_catalog('fa');
        if (($legacyCatalog['users.text_start'] ?? '') !== 'Legacy migrated text') {
            throw new RuntimeException('Legacy file override was not migrated into the shared bot text map');
        }
        $migratedMap = json_decode((string) config_get('setting', 'text_edit', ''), true);
        if (($migratedMap['fa']['users']['text_start'] ?? '') !== 'Legacy migrated text') {
            throw new RuntimeException('Migrated legacy text was not persisted in the database');
        }
        yazid_bottext_path_write($migratedMap['fa'], ['users', 'text_start'], null, true);
        if (empty($migratedMap['fa'])) unset($migratedMap['fa']);
        config_set('setting', 'text_edit', empty($migratedMap) ? null : json_encode($migratedMap, JSON_UNESCAPED_UNICODE));
        $resetTexts = require $root . '/lang/fa.php';
        bottext_apply_overrides($resetTexts, 'fa');
        $defaultStart = require $root . '/lang/fa.php';
        if (($resetTexts['users']['text_start'] ?? null) !== ($defaultStart['users']['text_start'] ?? null)) {
            throw new RuntimeException('Reset-to-default was still overridden by the legacy file');
        }
    } finally {
        if ($legacyOriginal === null) @unlink($legacyFile);
        else file_put_contents($legacyFile, $legacyOriginal, LOCK_EX);
        if ($legacyDirCreated) @rmdir($legacyDir);
    }

    // Verify the owner-managed global premium emoji mapping is applied to HTML messages.
    config_set('setting', 'premium_emoji_map', json_encode([[
        'emoji' => '✨',
        'id' => '1234567890123456789',
    ]], JSON_UNESCAPED_UNICODE));
    $mappedPremiumText = yazid_apply_global_premium_emoji_map([
        'parse_mode' => 'HTML',
        'text' => 'خرید ✨ انجام شد',
    ]);
    if (($mappedPremiumText['text'] ?? '') !== 'خرید <tg-emoji emoji-id="1234567890123456789">✨</tg-emoji> انجام شد') {
        throw new RuntimeException('Global premium emoji mapping was not applied to HTML bot messages');
    }
    $buttonMapMarkup = json_encode(['inline_keyboard' => [[['text' => '✨ خرید سرویس', 'callback_data' => 'ci-premium-map']]]], JSON_UNESCAPED_UNICODE);
    $mappedButtonPayload = yazid_apply_global_premium_emoji_map([
        'parse_mode' => 'HTML',
        'reply_markup' => $buttonMapMarkup,
    ]);
    $mappedButtonMarkup = json_decode((string) ($mappedButtonPayload['reply_markup'] ?? ''), true);
    $mappedButton = $mappedButtonMarkup['inline_keyboard'][0][0] ?? [];
    if (($mappedButton['icon_custom_emoji_id'] ?? '') !== '1234567890123456789'
        || ($mappedButton['text'] ?? '') !== 'خرید سرویس'
        || !payloadHasCustomEmoji($mappedButtonPayload)) {
        throw new RuntimeException('Global premium emoji map was not applied to keyboard button labels');
    }
    $buttonFallback = json_decode(stripCustomEmojiFromMarkup($mappedButtonPayload['reply_markup']), true);
    if (isset($buttonFallback['inline_keyboard'][0][0]['icon_custom_emoji_id'])) {
        throw new RuntimeException('Global premium button icon was not removed for Telegram fallback');
    }

    $plainPremiumText = yazid_apply_global_premium_emoji_map([
        'text' => 'خرید ✨ انجام شد',
    ]);
    if (($plainPremiumText['text'] ?? '') !== 'خرید ✨ انجام شد') {
        throw new RuntimeException('Global premium emoji mapping must not corrupt non-HTML messages');
    }
    config_set('setting', 'premium_emoji_map', null);

    $entityText = '🚀⭐ test';
    $entityHtml = yazid_telegram_text_entities_to_html($entityText, [[
        'type' => 'custom_emoji',
        'offset' => 2,
        'length' => 1,
        'custom_emoji_id' => '1234567890123456789',
    ]]);
    $expectedEntityHtml = '🚀<tg-emoji emoji-id="1234567890123456789">⭐</tg-emoji> test';
    if ($entityHtml !== $expectedEntityHtml) {
        throw new RuntimeException('Telegram UTF-16 custom-emoji entity conversion failed');
    }

    $emojiCacheToken = 'yazid-premium-icon-cache-test';
    customEmojiBlocked($emojiCacheToken, true);
    if (!customEmojiBlocked($emojiCacheToken)) {
        throw new RuntimeException('Premium emoji blocked state was not cached');
    }
    customEmojiBlocked($emojiCacheToken, false, true);
    if (customEmojiBlocked($emojiCacheToken)) {
        throw new RuntimeException('Premium emoji retry did not clear the cached block');
    }

    $catalog = yazid_bottext_catalog('fa');
    if (count($catalog) < 100) {
        throw new RuntimeException('Bot text catalog is unexpectedly small; full language catalogue was not loaded');
    }
    if (!isset($catalog['users.text_start']) || !isset($catalog['keyboard.buySubscription'])
        || !isset($catalog['bottext.premium_icons_home_text']) || !isset($catalog['bottext.factory_back_button'])) {
        throw new RuntimeException('Active customer/admin Telegram text keys are missing from the bot editor catalogue');
    }
    foreach (['bottext.factory_button', 'bottext.factory_message', 'bottext.factory_open_button', 'bottext.premium_icons_button', 'bottext.premium_icons_page_title'] as $retiredKey) {
        if (isset($catalog[$retiredKey])) {
            throw new RuntimeException('Retired bot text key leaked into the editor catalogue: ' . $retiredKey);
        }
    }
    foreach (array_keys($catalog) as $catalogKey) {
        if (str_starts_with($catalogKey, 'panel.') || str_starts_with($catalogKey, 'bottext.items.')) {
            throw new RuntimeException('Web-only UI metadata leaked into the Telegram bot text catalogue');
        }
    }

    $nested = [];
    yazid_bottext_path_write($nested, ['Admin', 'nested', 'deepText'], 'Nested text');
    if (($nested['Admin']['nested']['deepText'] ?? null) !== 'Nested text') {
        throw new RuntimeException('Nested bot text override could not be written');
    }
    yazid_bottext_path_write($nested, ['Admin', 'nested', 'deepText'], null, true);
    if (isset($nested['Admin'])) {
        throw new RuntimeException('Nested bot text override could not be reset cleanly');
    }

    $baseText = ['Admin' => ['nested' => ['deepText' => 'Default']]];
    $emojiLabels = [];
    yazid_bottext_apply_tree($baseText, ['Admin' => ['nested' => ['deepText' => '<tg-emoji emoji-id="1234567890123456789">⭐</tg-emoji> Updated']]], $emojiLabels);
    if (($baseText['Admin']['nested']['deepText'] ?? '') === 'Default') {
        throw new RuntimeException('Recursive text overrides were not applied');
    }

    $markup = json_encode([
        'inline_keyboard' => [[
            ['text' => '<tg-emoji emoji-id="1234567890123456789">⭐</tg-emoji> Buy', 'callback_data' => 'ci-inline']
        ]],
        'keyboard' => [[
            ['text' => '<tg-emoji emoji-id="1234567890123456789">⭐</tg-emoji> Contact', 'request_contact' => true]
        ]]
    ], JSON_UNESCAPED_UNICODE);
    $styled = json_decode(applyCustomEmojiToMarkup($markup), true);
    $inlineButton = $styled['inline_keyboard'][0][0] ?? [];
    $replyButton = $styled['keyboard'][0][0] ?? [];
    foreach ([$inlineButton, $replyButton] as $button) {
        if (($button['icon_custom_emoji_id'] ?? '') !== '1234567890123456789') {
            throw new RuntimeException('Premium custom emoji was not converted to a supported button icon');
        }
    }
    if (($inlineButton['text'] ?? '') !== 'Buy' || ($replyButton['text'] ?? '') !== 'Contact') {
        throw new RuntimeException('Premium custom emoji markup was not removed from button labels');
    }
    $fallback = json_decode(stripCustomEmojiFromMarkup($markup), true);
    if (isset($fallback['inline_keyboard'][0][0]['icon_custom_emoji_id']) || isset($fallback['keyboard'][0][0]['icon_custom_emoji_id'])) {
        throw new RuntimeException('Plain-text button fallback retained a Premium-only icon field');
    }

    // Saved icon settings must apply to buttons that do not contain inline <tg-emoji> markup.
    $mappedIdentity = yazidButtonIdentity(['text' => 'Mapped icon button', 'callback_data' => 'ci-mapped-icon'], 'inline');
    config_set('setting', 'button_icons', json_encode([$mappedIdentity => '1234567890123456789'], JSON_UNESCAPED_UNICODE));
    $mappedMarkup = json_encode(['inline_keyboard' => [[['text' => 'Mapped icon button', 'callback_data' => 'ci-mapped-icon']]]], JSON_UNESCAPED_UNICODE);
    if (!payloadHasCustomEmoji(['reply_markup' => $mappedMarkup])) {
        throw new RuntimeException('Saved button icon was not detected as a Premium payload');
    }
    $mappedStyled = json_decode(applyCustomEmojiToMarkup($mappedMarkup), true);
    if (($mappedStyled['inline_keyboard'][0][0]['icon_custom_emoji_id'] ?? '') !== '1234567890123456789') {
        throw new RuntimeException('Saved Premium button icon was not applied');
    }
    $mappedFallback = json_decode(stripCustomEmojiFromMarkup($mappedMarkup), true);
    if (isset($mappedFallback['inline_keyboard'][0][0]['icon_custom_emoji_id'])) {
        throw new RuntimeException('Saved Premium button icon fallback retained a Premium-only field');
    }
    config_set('setting', 'button_icons', null);

    $inlineStyleId = yazidButtonIdentity(['text' => 'Buy', 'callback_data' => 'buy'], 'inline');
    $replyStyleId = yazidButtonIdentity(['text' => '🛍 خرید پنل نمایندگی'], 'reply');
    $internalStyleId = yazidButtonIdentity(['text' => 'Internal action', 'callback_data' => 'ci-internal'], 'inline');
    config_set('setting', 'button_styles', json_encode([
        $inlineStyleId => 'success',
        $replyStyleId => 'danger',
        $internalStyleId => 'danger',
    ], JSON_UNESCAPED_UNICODE));
    $styleMarkup = json_encode([
        'inline_keyboard' => [[
            ['text' => 'Buy', 'callback_data' => 'buy'],
            ['text' => 'Internal action', 'callback_data' => 'ci-internal'],
        ]],
        'keyboard' => [[['text' => '🛍 خرید پنل نمایندگی']]],
    ], JSON_UNESCAPED_UNICODE);
    $styledMarkup = json_decode(applyDefaultButtonStyleToMarkup($styleMarkup), true);
    if (($styledMarkup['inline_keyboard'][0][0]['style'] ?? '') !== 'success'
        || ($styledMarkup['keyboard'][0][0]['style'] ?? '') !== 'danger'
        || ($styledMarkup['inline_keyboard'][0][1]['style'] ?? '') !== 'primary') {
        throw new RuntimeException('Saved colors must apply to main-menu buttons while internal buttons stay primary');
    }
    $catalog = json_decode((string) config_get('setting', 'button_catalog', '{}'), true);
    if (!isset($catalog[$inlineStyleId], $catalog[$replyStyleId], $catalog[$internalStyleId])) {
        throw new RuntimeException('Dynamic button catalog did not discover inline, reply and internal buttons');
    }

    // The standalone registry must accept only its exact per-bot DB/folder layout.
    require_once $root . '/panel/factory_bot_admin_lib.php';
    [$safeBotId, $safeFolder, $safeDb, $safeType] = yazid_factory_admin_validate_row([
        'bot_id' => '987654321', 'admin_id' => $adminId, 'bot_username' => 'factory_test_bot',
        'folder' => 'bots/y987654321', 'db_name' => 'yazid_bot_987654321',
    ]);
    if ($safeBotId !== '987654321' || $safeFolder !== 'bots/y987654321'
        || $safeDb !== 'yazid_bot_987654321' || $safeType !== 'standalone') {
        throw new RuntimeException('Standalone factory registry validation failed');
    }
    [, , , $legacyRuntimeType] = yazid_factory_admin_validate_row([
        'bot_id' => '987654321', 'admin_id' => $adminId, 'bot_username' => 'factory_test_bot',
        'folder' => 'vpnbot/' . $adminId . 'factory_test_bot', 'db_name' => 'reseller_987654321',
    ]);
    if ($legacyRuntimeType !== 'reseller') {
        throw new RuntimeException('Reseller runtime was not distinguished from standalone factory bots');
    }

    // Factory children inherit only the main bot's presentation settings.
    // Customer records, invoices and wallet data are never part of this copy.
    $pdo->exec("DROP DATABASE IF EXISTS `{$sourceDb}`");
    $pdo->exec("CREATE DATABASE `{$sourceDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $sourcePdo = new PDO("mysql:host={$host};dbname={$sourceDb};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $sourcePdo->exec("CREATE TABLE config (
        scope VARCHAR(20) NOT NULL,
        name VARCHAR(191) NOT NULL,
        value MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
        PRIMARY KEY (scope, name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $presentation = [
        'text_edit' => '{"fa":{"users":{"text_start":"YAZID custom welcome"}}}',
        'button_icons' => '{"callback:plans":"1234567890123456789"}',
        'button_styles' => '{"callback:plans":"success"}',
        'button_catalog' => '{"callback:plans":{"text":"Plans","keyboard":"inline","seen_at":1}}',
        'premium_emoji_map' => '[{"emoji":"✨","id":"1234567890123456789"}]',
        'panel_appearance' => '{"accent":"#8B5CF6","bg":"#080D1C"}',
    ];
    $sourceInsert = $sourcePdo->prepare("INSERT INTO config (scope,name,value) VALUES ('setting',?,?)");
    foreach ($presentation as $name => $value) $sourceInsert->execute([$name, $value]);
    $copiedCount = yazid_factory_copy_customizations($sourcePdo, $pdo);
    if ($copiedCount !== count($presentation)) {
        throw new RuntimeException("Expected " . count($presentation) . " copied customization rows; got {$copiedCount}");
    }
    $targetSettings = $pdo->query("SELECT name,value FROM config WHERE scope='setting' AND name IN ('text_edit','button_icons','button_styles','button_catalog','premium_emoji_map','panel_appearance')")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($presentation as $name => $value) {
        if (($targetSettings[$name] ?? null) !== $value) {
            throw new RuntimeException("Factory child customization sync failed for {$name}");
        }
    }
    $sourcePdo = null;
    $pdo->exec("DROP DATABASE IF EXISTS `{$sourceDb}`");

    echo "BOT_TEXT_EDITOR_INTEGRATION_OK\n";
    echo "BOT_TEXT_CATALOG_ITEMS=" . count($catalog) . "\n";
    echo "RECURSIVE_TEXT_OVERRIDES_OK\n";
    echo "INLINE_PREMIUM_EMOJI_OK\n";
    echo "FACTORY_CHILD_SCHEMA_INTEGRATION_OK\n";
    echo "TABLES=" . count($expectedTables) . "\n";
    echo "INDEXES=" . count(require $root . '/db/indexes.php') . "\n";
    echo "OWNER_SEED_OK\nWEBHOOK_SECRET_OK\n";
} finally {
    if ($originalConfig === null) @unlink($configPath);
    else file_put_contents($configPath, $originalConfig, LOCK_EX);
    $pdo->exec("DROP DATABASE IF EXISTS `{$sourceDb}`");
    $pdo->exec("DROP DATABASE IF EXISTS `{$db}`");
}
