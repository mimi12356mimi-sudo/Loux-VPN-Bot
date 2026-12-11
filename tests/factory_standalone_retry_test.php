<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/factory_bot_admin_lib.php';
require_once dirname(__DIR__) . '/panel/factory_standalone_lib.php';

function factory_test_encrypt_token(string $token, string $apiKey): string {
    $iv = random_bytes(12);
    $tag = '';
    $key = hash('sha256', $apiKey . '|YAZID-BOT-FACTORY-V1', true);
    $cipher = openssl_encrypt($token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if (!is_string($cipher)) throw new RuntimeException('Test token encryption failed.');
    return base64_encode($iv . $tag . $cipher);
}
function factory_test_expect_failure(callable $callback, string $label): void {
    try { $callback(); }
    catch (RuntimeException $error) { return; }
    throw new RuntimeException($label . ' was not rejected.');
}

$apiKey = 'test-suite-api-key-which-is-long-enough';
$token = '123456:abcdefghijklmnopqrstuvwxyz_ABC-123';
$botId = '123456789';
$customerId = '987654321';
$username = 'yazid_retry_test_bot';
$root = sys_get_temp_dir() . '/yazid-factory-retry-' . bin2hex(random_bytes(6));
$bots = $root . '/bots';
$target = $bots . '/y' . $botId;
if (!mkdir($target, 0700, true)) throw new RuntimeException('Could not create fixture runtime.');
file_put_contents($target . '/config.php', "<?php\n");
file_put_contents($target . '/index.php', "<?php\n");

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("ATTACH DATABASE ':memory:' AS yazidbot");
$pdo->exec("CREATE TABLE yazidbot.yazid_bot_instances (
    id INTEGER PRIMARY KEY, bot_id INTEGER, bot_username TEXT, admin_id INTEGER,
    db_name TEXT, folder TEXT, token_cipher TEXT, webhook_secret TEXT, status TEXT
)");
$insert = $pdo->prepare("INSERT INTO yazidbot.yazid_bot_instances
    (id, bot_id, bot_username, admin_id, db_name, folder, token_cipher, webhook_secret, status)
    VALUES (1, ?, ?, ?, ?, ?, ?, ?, 'active')");
$insert->execute([
    (int) $botId, $username, $customerId, 'yazid_bot_' . $botId,
    'bots/y' . $botId, factory_test_encrypt_token($token, $apiKey), str_repeat('a', 64),
]);

$result = yazid_factory_standalone_existing_result(
    $pdo, $botId, $username, $token, $customerId, $apiKey, $root
);
if (!is_array($result) || empty($result['reconciled']) || $result['status'] !== 'active'
    || $result['bot_id'] !== $botId || $result['instance_id'] !== 1) {
    throw new RuntimeException('A completed same-owner provision was not safely reconciled.');
}

factory_test_expect_failure(
    fn() => yazid_factory_standalone_existing_result(
        $pdo, $botId, $username, $token, '987654322', $apiKey, $root
    ),
    'cross-customer retry'
);
factory_test_expect_failure(
    fn() => yazid_factory_standalone_existing_result(
        $pdo, $botId, $username, $token . 'wrong', $customerId, $apiKey, $root
    ),
    'wrong-token retry'
);

unlink($target . '/index.php');
unlink($target . '/config.php');
rmdir($target);
factory_test_expect_failure(
    fn() => yazid_factory_standalone_existing_result(
        $pdo, $botId, $username, $token, $customerId, $apiKey, $root
    ),
    'incomplete runtime retry'
);

@rmdir($bots);
@rmdir($root);
echo "FACTORY_STANDALONE_PROVISION_RETRY_OK\n";
