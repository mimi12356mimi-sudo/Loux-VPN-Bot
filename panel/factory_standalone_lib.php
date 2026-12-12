<?php
declare(strict_types=1);

require_once __DIR__ . '/factory_telegram_lib.php';
require_once __DIR__ . '/factory_customizations.php';

/**
 * Reconcile a previously completed provision if the bridge lost its response
 * after the child runtime was committed. This makes retries safe without ever
 * adopting another customer's bot or a reseller runtime.
 */
function yazid_factory_standalone_existing_result(
    PDO $parentPdo,
    string $botId,
    string $username,
    string $token,
    string $customerTelegramId,
    string $apiKey,
    string $root
): ?array {
    $stmt = $parentPdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? LIMIT 1');
    $stmt->execute([(int) $botId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) return null;

    if ((string) ($row['admin_id'] ?? '') !== $customerTelegramId) {
        throw new RuntimeException('این ربات قبلاً به حساب دیگری متصل شده است.');
    }
    if (!function_exists('yazid_factory_admin_validate_row')
        || !function_exists('yazid_factory_admin_decrypt_token')) {
        throw new RuntimeException('امکان بررسی امن نمونه ثبت‌شده وجود ندارد.');
    }
    [$storedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($row);
    if ($runtimeType !== 'standalone' || $storedBotId !== $botId
        || (string) ($row['bot_username'] ?? '') !== $username) {
        throw new RuntimeException('نمونه ثبت‌شده با ربات درخواستی مطابقت ندارد.');
    }

    $storedToken = yazid_factory_admin_decrypt_token((string) ($row['token_cipher'] ?? ''), $apiKey);
    if (!hash_equals($storedToken, $token)) {
        throw new RuntimeException('این شناسه ربات قبلاً با توکن دیگری ثبت شده است.');
    }

    $status = (string) ($row['status'] ?? '');
    if (!in_array($status, ['active', 'paused'], true)) {
        throw new RuntimeException('ساخت قبلی ربات نیمه‌کاره است و به بررسی مدیر نیاز دارد.');
    }

    $expectedParent = realpath($root . '/bots');
    $target = $root . '/' . $folder;
    $expectedTarget = $expectedParent === false ? false : $expectedParent . '/y' . $botId;
    if ($expectedParent === false || is_link($target) || !is_dir($target)
        || realpath($target) !== $expectedTarget
        || !is_file($target . '/config.php') || is_link($target . '/config.php')
        || !is_file($target . '/index.php') || is_link($target . '/index.php')
        || !preg_match('/^[a-f0-9]{64}$/', (string) ($row['webhook_secret'] ?? ''))) {
        throw new RuntimeException('نمونه ثبت‌شده کامل یا امن نیست؛ بازیابی خودکار انجام نشد.');
    }

    return [
        'instance_id' => (int) $row['id'],
        'bot_id' => $botId,
        'username' => $username,
        'customer_telegram_id' => $customerTelegramId,
        'url' => 'https://t.me/' . $username,
        'status' => $status,
        'runtime' => 'standalone',
        'reconciled' => true,
    ];
}

/**
 * Issue a fresh one-time web-panel password for the standalone bot admin.
 * Only the password hash is persisted in the child database.
 */
function yazid_factory_issue_web_credentials(PDO $childPdo, string $adminId): array
{
    if (!preg_match('/^[1-9]\\d{4,19}$/', $adminId)) {
        throw new InvalidArgumentException('شناسه مدیر ربات معتبر نیست.');
    }
    $password = bin2hex(random_bytes(16));
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $update = $childPdo->prepare("UPDATE admin SET username = ?, password = ?, rule = 'administrator' WHERE id_admin = ?");
    $update->execute([$adminId, $hash, (int) $adminId]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('حساب مدیر پنل تحت وب در دیتابیس ربات پیدا نشد؛ ورود ساخته نشد.');
    }
    return ['web_username' => $adminId, 'web_password' => $password];
}

/**
 * Reset an existing web-panel administrator password without changing its
 * username, role, or any other account data.
 */
function yazid_factory_reset_existing_web_credentials(PDO $db, string $adminId): array
{
    if (!preg_match('/^[1-9]\\d{4,19}$/', $adminId)) {
        throw new InvalidArgumentException('شناسه مدیر ربات معتبر نیست.');
    }
    $lookup = $db->prepare("SELECT username, rule FROM admin WHERE id_admin = ? LIMIT 1");
    $lookup->execute([(int) $adminId]);
    $account = $lookup->fetch(PDO::FETCH_ASSOC);
    if (!is_array($account) || (string) ($account['rule'] ?? '') !== 'administrator'
        || trim((string) ($account['username'] ?? '')) === '') {
        throw new RuntimeException('حساب مدیر پنل تحت وب در دیتابیس ربات پیدا نشد یا معتبر نیست؛ هیچ تغییری اعمال نشد.');
    }
    $password = bin2hex(random_bytes(16));
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $update = $db->prepare("UPDATE admin SET username = ?, password = ? WHERE id_admin = ? AND rule = 'administrator'");
    $update->execute([$adminId, $hash, (int) $adminId]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('تغییر رمز مدیر پنل تأیید نشد؛ اطلاعات قبلی دست‌نخورده باقی ماند.');
    }
    return ['web_username' => $adminId, 'web_password' => $password];
}
/**
 * Reset only the standalone bot owner's web-panel password.
 * The child database and administrator row are validated before any write.
 */
function yazid_factory_standalone_reset_web_credentials(PDO $parentPdo, string $botId, string $customerId): array
{
    global $domainhosts;
    if (!preg_match('/^[1-9]\\d{4,14}$/', $botId)
        || !preg_match('/^[1-9]\\d{4,19}$/', $customerId)) {
        throw new InvalidArgumentException('شناسه ربات یا مالک معتبر نیست.');
    }
    $find = $parentPdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
    $find->execute([(int) $botId, (int) $customerId]);
    $instance = $find->fetch(PDO::FETCH_ASSOC);
    if (!is_array($instance)) {
        throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
    }
    [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
    if ($runtimeType !== 'standalone' || $validatedBotId !== $botId
        || !in_array((string) ($instance['status'] ?? ''), ['active', 'paused'], true)
        || $folder !== 'bots/y' . $botId || $dbName !== 'yazid_bot_' . $botId) {
        throw new RuntimeException('این ربات برای تغییر رمز پنل تحت وب در وضعیت مجاز نیست.');
    }
    $botsRoot = realpath(dirname(__DIR__) . '/bots');
    $target = dirname(__DIR__) . '/' . $folder;
    if ($botsRoot === false || is_link($target) || !is_dir($target)
        || realpath($target) !== $botsRoot . '/y' . $botId
        || is_link($target . '/config.php') || !is_file($target . '/config.php')) {
        throw new RuntimeException('مسیر دیتابیس ربات برای تغییر رمز امن نیست.');
    }
    $childPdo = yazid_factory_open_child_pdo($target . '/config.php');
    $owner = $childPdo->prepare("SELECT COUNT(*) FROM admin WHERE id_admin = ? AND rule = 'administrator'");
    $owner->execute([(int) $customerId]);
    if ((int) $owner->fetchColumn() !== 1) {
        throw new RuntimeException('مالک مدیر در دیتابیس اختصاصی ربات تأیید نشد؛ هیچ تغییری اعمال نشد.');
    }
    $credentials = yazid_factory_reset_existing_web_credentials($childPdo, $customerId);
    return [
        'bot_id' => $validatedBotId,
        'web_panel_url' => 'https://' . (string) $domainhosts . '/' . $folder . '/panel/login.php',
    ] + $credentials;
}

/**
 * Provision a customer-owned, standalone YAZID bot.
 *
 * This is deliberately separate from ybf_create(), which provisions reseller
 * bots from vpnbot/Default and enforces reseller-specific limits.
 */
function yazid_factory_standalone_create(PDO $parentPdo, string $token, string $customerTelegramId): array
{
    global $dbhost, $dbname, $domainhosts, $APIKEY;

    if (!preg_match('/^[1-9]\\d{4,19}$/', $customerTelegramId)) {
        throw new InvalidArgumentException('شناسه تلگرام مشتری معتبر نیست.');
    }
    if (!preg_match('/^\\d{5,15}:[A-Za-z0-9_-]{20,}$/', $token)) {
        throw new InvalidArgumentException('فرمت توکن BotFather معتبر نیست.');
    }
    if (!isset($dbhost, $dbname, $domainhosts)
        || !preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $dbname)
        || !filter_var('https://' . (string) $domainhosts, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('تنظیمات اصلی YAZID برای ساخت ربات کامل نیست.');
    }

    $me = ybf_telegram('getMe', [], $token);
    if (empty($me['ok']) || empty($me['result']['id']) || empty($me['result']['username'])) {
        throw new RuntimeException('توکن به تلگرام وصل نشد؛ توکن صحیح BotFather را وارد کن.');
    }
    $botId = (string) $me['result']['id'];
    $username = preg_replace('/[^A-Za-z0-9_]/', '', (string) $me['result']['username']);
    if (!preg_match('/^[1-9]\\d{4,14}$/', $botId) || $username === '') {
        throw new RuntimeException('مشخصات ربات دریافتی از تلگرام معتبر نیست.');
    }

    $root = dirname(__DIR__);
    $existing = yazid_factory_standalone_existing_result(
        $parentPdo, $botId, $username, $token, $customerTelegramId, (string) $APIKEY, $root
    );
    if ($existing !== null) return $existing;

    $folder = 'bots/y' . $botId;
    $target = $root . '/' . $folder;
    if (file_exists($target) || is_link($target)) {
        throw new RuntimeException('پوشه مقصد از قبل وجود دارد؛ برای جلوگیری از حذف اطلاعات متوقف شد.');
    }

    $parentPdo->exec("CREATE TABLE IF NOT EXISTS yazidbot.yazid_bot_instances (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bot_id BIGINT NOT NULL UNIQUE,
        bot_username VARCHAR(191) NOT NULL,
        admin_id BIGINT NOT NULL,
        db_name VARCHAR(64) NOT NULL UNIQUE,
        folder VARCHAR(191) NOT NULL,
        token_cipher MEDIUMTEXT NOT NULL,
        webhook_secret VARCHAR(128) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL DEFAULT 'active',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $duplicate = $parentPdo->prepare('SELECT id FROM yazidbot.yazid_bot_instances WHERE bot_id = ? LIMIT 1');
    $duplicate->execute([$botId]);
    if ($duplicate->fetchColumn()) {
        throw new RuntimeException('این ربات قبلاً در YAZID ثبت شده است.');
    }

    $dbName = 'yazid_bot_' . $botId;
    $dbUser = 'yzb_' . $botId;
    $dbPassword = bin2hex(random_bytes(32));
    $parentPdo->beginTransaction();
    try {
        $insert = $parentPdo->prepare("INSERT INTO yazidbot.yazid_bot_instances
            (bot_id, bot_username, admin_id, db_name, folder, token_cipher, webhook_secret, status)
            VALUES (?, ?, ?, ?, ?, ?, '', 'provisioning')");
        $insert->execute([(int) $botId, $username, $customerTelegramId, $dbName, $folder, ybf_encrypt($token)]);
        $parentPdo->commit();
        $instanceId = (int) $parentPdo->lastInsertId();
    } catch (Throwable $error) {
        if ($parentPdo->inTransaction()) $parentPdo->rollBack();
        throw $error;
    }

    $databaseCreated = false;
    $folderCreated = false;
    try {
        ybf_db_helper(['action' => 'create', 'bot_id' => $botId, 'password' => $dbPassword]);
        $databaseCreated = true;

        ybf_copy_tree($root, $target);
        $folderCreated = true;
        foreach (['index.php', 'function.php', 'botapi.php', 'config.php', 'db/tables.php', 'panel/factory_child_init.php'] as $required) {
            if (!is_file($target . '/' . $required)) {
                if ($required === 'config.php') continue;
                throw new RuntimeException('فایل ضروری نسخه اختصاصی موجود نیست: ' . $required);
            }
        }

        ybf_write_config(
            $target . '/config.php',
            (string) $dbhost,
            $dbName,
            $dbUser,
            $dbPassword,
            $token,
            $customerTelegramId,
            (string) $domainhosts,
            $username,
            (string) $dbname
        );

        $php = ybf_php_cli();
        $command = [$php, $target . '/panel/factory_child_init.php'];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $target);
        if (!is_resource($process)) throw new RuntimeException('اجرای مقداردهی اولیه ربات جدید ناموفق بود.');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !str_contains((string) $stdout, 'YAZID_CHILD_INIT_OK')) {
            error_log('YAZID standalone child init failed: ' . trim((string) $stderr));
            throw new RuntimeException('ساخت جداول ربات اختصاصی ناموفق بود.');
        }

        $childPdo = yazid_factory_open_child_pdo($target . '/config.php');
        // Create an unknown random initial password; credentials are disclosed only
        // after the owner explicitly activates the web panel from their bot.
        yazid_factory_issue_web_credentials($childPdo, $customerTelegramId);
        yazid_factory_copy_customizations($parentPdo, $childPdo);
        $secretStmt = $childPdo->prepare("SELECT value FROM config WHERE scope = 'setting' AND name = 'webhook_secret' LIMIT 1");
        $secretStmt->execute();
        $webhookSecret = (string) $secretStmt->fetchColumn();
        if (!preg_match('/^[a-f0-9]{64}$/', $webhookSecret)) {
            throw new RuntimeException('کلید وب‌هوک ربات اختصاصی معتبر نیست.');
        }

        // Fail closed: a freshly created bot must not receive updates before
        // its first paid subscription. The Factory worker queues resume only
        // after the subscription becomes active.
        $update = $parentPdo->prepare("UPDATE yazidbot.yazid_bot_instances
            SET webhook_secret = ?, status = 'paused' WHERE bot_id = ? AND status = 'provisioning'");
        $update->execute([$webhookSecret, (int) $botId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('ثبت وضعیت نهایی ربات در Factory ناموفق بود.');

        return [
            'instance_id' => $instanceId,
            'bot_id' => $botId,
            'username' => $username,
            'customer_telegram_id' => $customerTelegramId,
            'url' => 'https://t.me/' . $username,
            'web_panel_url' => 'https://' . (string) $domainhosts . '/' . $folder . '/panel/login.php',
            'status' => 'paused',
            'runtime' => 'standalone',
        ];
    } catch (Throwable $error) {
        try {
            $parentPdo->prepare("UPDATE yazidbot.yazid_bot_instances SET status = 'provisioning' WHERE bot_id = ?")
                ->execute([(int) $botId]);
        } catch (Throwable $ignored) {}
        if ($databaseCreated) {
            try { ybf_db_helper(['action' => 'rollback', 'bot_id' => $botId]); }
            catch (Throwable $cleanupError) {
                error_log('YAZID standalone DB rollback failed: ' . $cleanupError->getMessage());
            }
        }
        if ($folderCreated && is_dir($target) && !is_link($target)) ybf_remove_tree($target);
        try { $parentPdo->prepare('DELETE FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND status = ?')
            ->execute([(int) $botId, 'provisioning']); }
        catch (Throwable $ignored) {}
        throw $error;
    }
}
