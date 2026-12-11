<?php
declare(strict_types=1);

/** Encrypted, customer-scoped backup/restore for standalone Factory bots. */
const YAZID_FACTORY_BACKUP_DIR = '/var/lib/yazid-factory/backups';
const YAZID_FACTORY_BACKUP_MAX_BYTES = 33554432;

function yazid_factory_backup_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_factory_backups (
        id CHAR(32) NOT NULL PRIMARY KEY,
        bot_id BIGINT NOT NULL,
        admin_id BIGINT NOT NULL,
        file_name VARCHAR(96) NOT NULL UNIQUE,
        sha256 CHAR(64) NOT NULL,
        file_size BIGINT UNSIGNED NOT NULL,
        file_blob LONGBLOB NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_factory_backup_owner (admin_id, bot_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $column = $pdo->query("SHOW COLUMNS FROM yazid_factory_backups LIKE 'file_blob'")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($column)) $pdo->exec('ALTER TABLE yazid_factory_backups ADD COLUMN file_blob LONGBLOB NULL AFTER file_size');
}

function yazid_factory_backup_storage(): string
{
    $dir = YAZID_FACTORY_BACKUP_DIR;
    if (is_link($dir) || !is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('فضای بکاپ امن نصب یا قابل نوشتن نیست؛ نصب‌کننده Suite را دوباره اجرا کن.');
    }
    $real = realpath($dir);
    if ($real !== $dir) throw new RuntimeException('مسیر فضای بکاپ معتبر نیست.');
    return $dir;
}

function yazid_factory_backup_key(string $apiKey): string
{
    if ($apiKey === '') throw new RuntimeException('کلید رمزنگاری اصلی YAZID تنظیم نشده است.');
    return hash('sha256', $apiKey . '|YAZID-FACTORY-BACKUP-V1', true);
}

function yazid_factory_backup_encrypt(string $plain, string $apiKey): string
{
    $nonce = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', yazid_factory_backup_key($apiKey), OPENSSL_RAW_DATA, $nonce, $tag, 'YAZID-BACKUP-V1');
    if (!is_string($cipher)) throw new RuntimeException('رمزنگاری فایل بکاپ ناموفق بود.');
    return "YAZIDBKP1" . $nonce . $tag . $cipher;
}

function yazid_factory_backup_decrypt(string $blob, string $apiKey): string
{
    if (strlen($blob) < 37 || substr($blob, 0, 9) !== 'YAZIDBKP1') {
        throw new RuntimeException('ساختار فایل بکاپ معتبر نیست.');
    }
    $plain = openssl_decrypt(substr($blob, 37), 'aes-256-gcm', yazid_factory_backup_key($apiKey),
        OPENSSL_RAW_DATA, substr($blob, 9, 12), substr($blob, 21, 16), 'YAZID-BACKUP-V1');
    if (!is_string($plain)) throw new RuntimeException('اعتبار رمزنگاری بکاپ تأیید نشد.');
    return $plain;
}

function yazid_factory_backup_run(array $command, ?string $cwd = null): string
{
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) throw new RuntimeException('اجرای ابزار بکاپ ناموفق بود.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        error_log('YAZID backup command failed: ' . mb_substr((string) $stderr, 0, 500));
        throw new RuntimeException('عملیات آرشیو بکاپ ناموفق بود.');
    }
    return (string) $stdout;
}

function yazid_factory_backup_copy_runtime(string $source, string $target): void
{
    if (is_link($source) || !is_dir($source) || !mkdir($target, 0700, true)) {
        throw new RuntimeException('ساخت پوشه موقت بکاپ ناموفق بود.');
    }
    $totalBytes = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        if ($item->isLink()) throw new RuntimeException('وجود symbolic link در runtime اجازه بکاپ امن نمی‌دهد.');
        $relative = substr($path, strlen($source) + 1);
        if ($relative === '' || str_contains($relative, "\0")) throw new RuntimeException('مسیر فایل runtime نامعتبر است.');
        $dest = $target . '/' . $relative;
        if ($item->isDir()) {
            if (!is_dir($dest) && !mkdir($dest, 0700, true)) throw new RuntimeException('کپی پوشه runtime ناموفق بود.');
        } elseif ($item->isFile()) {
            $fileBytes = filesize($path);
            $totalBytes += is_int($fileBytes) ? $fileBytes : 0;
            if ($totalBytes > YAZID_FACTORY_BACKUP_MAX_BYTES
                || !is_int($fileBytes) || $fileBytes > YAZID_FACTORY_BACKUP_MAX_BYTES
                || (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0700, true))) {
                throw new RuntimeException('حجم یا مسیر فایل runtime برای بکاپ معتبر نیست.');
            }
            if (!copy($path, $dest)) throw new RuntimeException('کپی فایل runtime ناموفق بود.');
        }
    }
}

function yazid_factory_backup_remove_tree(string $path): void
{
    if (!is_dir($path) || is_link($path)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink() || $item->isFile()) @unlink($item->getPathname());
        elseif ($item->isDir()) @rmdir($item->getPathname());
    }
    @rmdir($path);
}

function yazid_factory_backup_validate_instance(PDO $pdo, string $botId, string $adminId): array
{
    if (!preg_match('/^[1-9][0-9]{4,14}$/', $botId) || !preg_match('/^[1-9][0-9]{4,19}$/', $adminId)) {
        throw new InvalidArgumentException('شناسه ربات یا مالک معتبر نیست.');
    }
    $stmt = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
    $stmt->execute([(int) $botId, $adminId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
    [$id, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    if ($type !== 'standalone' || !in_array((string) $row['status'], ['active', 'paused'], true)) {
        throw new RuntimeException('بکاپ فقط برای ربات اختصاصی فعال یا متوقف‌شده مجاز است.');
    }
    $root = dirname(__DIR__);
    $target = $root . '/' . $folder;
    $parent = realpath($root . '/bots');
    if ($parent === false || is_link($target) || !is_dir($target) || realpath($target) !== $parent . '/y' . $id) {
        throw new RuntimeException('مسیر runtime ربات امن نیست.');
    }
    return $row;
}

/**
 * Keep the central lifecycle registry aligned with the webhook secret restored
 * from the customer's child database. Resume/restart reads this central value.
 * The instance is paused during restore, so do not enable its webhook here.
 */
function yazid_factory_backup_sync_webhook_secret(PDO $pdo, array $row): string
{
    [$botId, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    if ($type !== 'standalone' || (string) ($row['status'] ?? '') !== 'paused') {
        throw new RuntimeException('همگام‌سازی وب‌هوک فقط برای ربات اختصاصی متوقف‌شده مجاز است.');
    }

    $configPath = dirname(__DIR__) . '/' . $folder . '/config.php';
    $config = ybf_read_child_config($configPath);
    $childPdo = new PDO(
        'mysql:host=' . $config['dbhost'] . ';dbname=' . $config['dbname'] . ';charset=utf8mb4',
        (string) $config['usernamedb'],
        (string) $config['passworddb'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $read = $childPdo->prepare("SELECT value FROM config WHERE scope = 'setting' AND name = 'webhook_secret' LIMIT 1");
    $read->execute();
    $stored = $read->fetchColumn();
    $secret = is_string($stored) ? $stored : '';
    if (!preg_match('/^[a-f0-9]{32,128}$/i', $secret)) {
        // Older SQL exports may predate the child setting. Preserve the
        // already-registered secret instead of allowing the next request to
        // generate a different one behind the lifecycle registry's back.
        $secret = (string) ($row['webhook_secret'] ?? '');
        if (!preg_match('/^[a-f0-9]{32,128}$/i', $secret)) {
            $secret = bin2hex(random_bytes(32));
        }
        if ($stored === false) {
            $saveChild = $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', 'webhook_secret', ?)");
        } else {
            $saveChild = $childPdo->prepare("UPDATE config SET value = ? WHERE scope = 'setting' AND name = 'webhook_secret'");
        }
        $saveChild->execute([$secret]);
    }

    $saveRegistry = $pdo->prepare("UPDATE yazidbot.yazid_bot_instances
        SET webhook_secret = ? WHERE bot_id = ? AND admin_id = ? AND status = 'paused'");
    $saveRegistry->execute([$secret, (int) $botId, (string) $row['admin_id']]);

    $verify = $pdo->prepare("SELECT webhook_secret FROM yazidbot.yazid_bot_instances
        WHERE bot_id = ? AND admin_id = ? AND status = 'paused' LIMIT 1");
    $verify->execute([(int) $botId, (string) $row['admin_id']]);
    $registered = $verify->fetchColumn();
    if (!is_string($registered) || !hash_equals($secret, $registered)) {
        throw new RuntimeException('همگام‌سازی کلید وب‌هوک در Factory ناموفق بود.');
    }

    return $secret;
}

function yazid_factory_backup_create(PDO $pdo, array $row, string $apiKey, bool $forExpiry = false): array
{
    yazid_factory_backup_table($pdo);
    $storage = yazid_factory_backup_storage();
    [$botId, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    if ($type !== 'standalone' || !in_array((string) $row['status'], ['active', 'paused'], true)) {
        throw new RuntimeException('وضعیت ربات اجازه تهیه بکاپ را نمی‌دهد.');
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM yazid_factory_backups WHERE bot_id = ? AND admin_id = ?');
    $count->execute([(int) $botId, (int) $row['admin_id']]);
    if (!$forExpiry && (int) $count->fetchColumn() >= 20) {
        throw new RuntimeException('سقف ۲۰ نسخه پشتیبان برای این ربات پر شده؛ ابتدا نسخه‌های قدیمی را حذف کن.');
    }
    $recent = $pdo->prepare('SELECT COUNT(*) FROM yazid_factory_backups WHERE bot_id = ? AND admin_id = ? AND created_at >= (NOW() - INTERVAL 10 MINUTE)');
    $recent->execute([(int) $botId, (int) $row['admin_id']]);
    if (!$forExpiry && (int) $recent->fetchColumn() > 0) {
        throw new RuntimeException('برای جلوگیری از مصرف بی‌رویه فضا، بین ساخت بکاپ‌ها حداقل ۱۰ دقیقه فاصله بگذار.');
    }
    if (disk_free_space(YAZID_FACTORY_BACKUP_DIR) < 536870912) {
        throw new RuntimeException('فضای خالی سرور برای ساخت بکاپ کمتر از ۵۱۲ مگابایت است.');
    }
    $id = bin2hex(random_bytes(16));
    $work = $storage . '/work-' . $id;
    if (!mkdir($work, 0700)) throw new RuntimeException('ساخت فضای موقت بکاپ ناموفق بود.');
    $dump = $storage . '/dump-' . $botId . '-' . $id . '.sql';
    $finalName = 'backup-' . $botId . '-' . $id . '.ybk';
    $finalPath = $storage . '/' . $finalName;
    try {
        ybf_db_helper(['action' => 'backup_dump', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $id]);
        if (!is_file($dump) || is_link($dump) || filesize($dump) > YAZID_FACTORY_BACKUP_MAX_BYTES) {
            throw new RuntimeException('خروجی دیتابیس بکاپ معتبر نیست یا بیش از حد بزرگ است.');
        }
        if (!copy($dump, $work . '/database.sql')) throw new RuntimeException('کپی دیتابیس در آرشیو ناموفق بود.');
        $root = dirname(__DIR__);
        yazid_factory_backup_copy_runtime($root . '/' . $folder, $work . '/runtime');
        $archive = $work . '/archive.tar.gz';
        yazid_factory_backup_run(['/usr/bin/tar', '-czf', $archive, '-C', $work, 'runtime', 'database.sql']);
        $archiveSize = filesize($archive);
        if (!is_int($archiveSize) || $archiveSize > YAZID_FACTORY_BACKUP_MAX_BYTES) {
            throw new RuntimeException('حجم آرشیو بکاپ از سقف ۲۵۶ مگابایت بیشتر است.');
        }
        $plain = file_get_contents($archive);
        if (!is_string($plain) || strlen($plain) > YAZID_FACTORY_BACKUP_MAX_BYTES) {
            throw new RuntimeException('حجم آرشیو بکاپ از سقف ۲۵۶ مگابایت بیشتر است.');
        }
        $encrypted = yazid_factory_backup_encrypt($plain, $apiKey);
        $hash = hash('sha256', $encrypted);
        $size = strlen($encrypted);
        $insert = $pdo->prepare('INSERT INTO yazid_factory_backups (id, bot_id, admin_id, file_name, sha256, file_size, file_blob) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([$id, (int) $botId, (int) $row['admin_id'], $finalName, $hash, $size, $encrypted]);
        return ['backup_id' => $id, 'bot_id' => $botId, 'file_size' => $size, 'sha256' => $hash, 'created_at' => date(DATE_ATOM)];
    } catch (Throwable $error) {
        if (is_file($finalPath)) @unlink($finalPath);
        throw $error;
    } finally {
        if (is_file($dump)) @unlink($dump);
        yazid_factory_backup_remove_tree($work);
    }
}

function yazid_factory_backup_export_sql(PDO $pdo, array $row): array
{
    [$botId, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    if ($type !== 'standalone' || !in_array((string) $row['status'], ['active', 'paused'], true)) {
        throw new RuntimeException('خروجی SQL فقط برای ربات اختصاصی فعال یا متوقف‌شده مجاز است.');
    }
    $storage = yazid_factory_backup_storage();
    $id = bin2hex(random_bytes(16));
    $dump = $storage . '/dump-' . $botId . '-' . $id . '.sql';
    try {
        ybf_db_helper([
            'action' => 'backup_dump',
            'bot_id' => $botId,
            'admin_id' => (string) $row['admin_id'],
            'backup_id' => $id,
        ]);
        if (is_link($dump) || !is_file($dump)) {
            throw new RuntimeException('فایل SQL دیتابیس ساخته نشد.');
        }
        $size = filesize($dump);
        if (!is_int($size) || $size < 20 || $size > 48 * 1024 * 1024) {
            throw new RuntimeException('حجم فایل SQL برای ارسال تلگرام معتبر نیست (حداکثر ۴۸ مگابایت).');
        }
        $sql = file_get_contents($dump);
        if (!is_string($sql) || strlen($sql) !== $size) {
            throw new RuntimeException('خواندن فایل SQL کامل نشد.');
        }
        return [
            'bot_id' => $botId,
            'file_name' => 'YAZID-' . $botId . '-' . gmdate('Ymd-His') . '.sql',
            'file_size' => $size,
            'sha256' => hash('sha256', $sql),
            'file_base64' => base64_encode($sql),
        ];
    } finally {
        if (is_file($dump) && !is_link($dump)) @unlink($dump);
    }
}

function yazid_factory_backup_list(PDO $pdo, string $botId, string $adminId): array
{
    yazid_factory_backup_table($pdo);
    $stmt = $pdo->prepare('SELECT id, bot_id, file_size, sha256, created_at FROM yazid_factory_backups WHERE bot_id = ? AND admin_id = ? ORDER BY created_at DESC LIMIT 50');
    $stmt->execute([(int) $botId, $adminId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function yazid_factory_backup_download(PDO $pdo, string $botId, string $adminId, string $backupId): array
{
    yazid_factory_backup_table($pdo);
    if (!preg_match('/^[a-f0-9]{32}$/', $backupId)) throw new InvalidArgumentException('شناسه بکاپ معتبر نیست.');
    $stmt = $pdo->prepare('SELECT file_name, sha256, file_blob FROM yazid_factory_backups WHERE id = ? AND bot_id = ? AND admin_id = ? LIMIT 1');
    $stmt->execute([$backupId, (int) $botId, $adminId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || $row['file_name'] !== 'backup-' . $botId . '-' . $backupId . '.ybk') {
        throw new RuntimeException('بکاپ موردنظر پیدا نشد.');
    }
    $blob = is_string($row['file_blob'] ?? null) && $row['file_blob'] !== ''
        ? $row['file_blob']
        : (function () use ($botId, $backupId, $row) {
            $path = yazid_factory_backup_storage() . '/backup-' . $botId . '-' . $backupId . '.ybk';
            if (is_link($path) || !is_file($path)) return false;
            return file_get_contents($path);
        })();
    if (!is_string($blob) || !hash_equals((string) $row['sha256'], hash('sha256', $blob))) {
        throw new RuntimeException('فایل بکاپ در SQL موجود نیست یا هش آن معتبر نیست.');
    }
    return ['backup_id' => $backupId, 'file_name' => (string) $row['file_name'], 'file_size' => strlen($blob), 'file_base64' => base64_encode($blob)];
}

function yazid_factory_backup_read_owner(PDO $childPdo, string $adminId): ?array
{
    // A partially imported/legacy customer database may not contain the admin
    // table at all. Reset can safely recreate it from the centrally verified
    // owner ID, so treat an absent table like an absent owner row.
    $adminTable = $childPdo->query("SHOW TABLES LIKE 'admin'")->fetchColumn();
    if ($adminTable === false) return null;

    $stmt = $childPdo->prepare('SELECT username, password, rule FROM admin WHERE id_admin = ? LIMIT 1');
    $stmt->execute([(int) $adminId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($record) || (string) ($record['rule'] ?? '') !== 'administrator'
        || (string) ($record['password'] ?? '') === '') {
        return null;
    }
    return ['username' => (string) $record['username'], 'password' => (string) $record['password']];
}

/**
 * Restore only the registry owner account after a database import/restore.
 * Other administrator accounts and their credentials are never modified.
 */
function yazid_factory_backup_preserve_owner(PDO $childPdo, string $adminId, ?array $ownerRecord): void
{
    if ($ownerRecord !== null
        && (string) ($ownerRecord['username'] ?? '') !== ''
        && (string) ($ownerRecord['password'] ?? '') !== '') {
        $stmt = $childPdo->prepare(
            "INSERT INTO admin (id_admin, username, password, rule) VALUES (?, ?, ?, 'administrator')
             ON DUPLICATE KEY UPDATE username = VALUES(username), password = VALUES(password), rule = 'administrator'"
        );
        $stmt->execute([(int) $adminId, (string) $ownerRecord['username'], (string) $ownerRecord['password']]);
        return;
    }

    if (yazid_factory_backup_read_owner($childPdo, $adminId) === null) {
        throw new RuntimeException('بکاپ حساب مدیر مالک را ندارد؛ بازیابی برای جلوگیری از قفل‌شدن مالک متوقف شد.');
    }
}

function yazid_factory_backup_restore(PDO $pdo, array $row, string $backupId, string $apiKey): array
{
    yazid_factory_backup_table($pdo);
    if (!preg_match('/^[a-f0-9]{32}$/', $backupId)) throw new InvalidArgumentException('شناسه بکاپ معتبر نیست.');
    [$botId, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    if ($type !== 'standalone' || (string) $row['status'] !== 'paused') {
        throw new RuntimeException('برای بازیابی امن، ربات باید ابتدا متوقف شود.');
    }
    $find = $pdo->prepare('SELECT * FROM yazid_factory_backups WHERE id = ? AND bot_id = ? AND admin_id = ? LIMIT 1');
    $find->execute([$backupId, (int) $botId, (int) $row['admin_id']]);
    $record = $find->fetch(PDO::FETCH_ASSOC);
    if (!is_array($record)) throw new RuntimeException('این بکاپ برای این ربات پیدا نشد.');
    $storage = yazid_factory_backup_storage();
    $file = $storage . '/backup-' . $botId . '-' . $backupId . '.ybk';
    if ((string) $record['file_name'] !== basename($file)) {
        throw new RuntimeException('نام فایل بکاپ معتبر نیست.');
    }
    $blob = is_string($record['file_blob'] ?? null) && $record['file_blob'] !== ''
        ? $record['file_blob']
        : ((!is_link($file) && is_file($file)) ? file_get_contents($file) : false);
    if (!is_string($blob) || !hash_equals((string) $record['sha256'], hash('sha256', $blob))) {
        throw new RuntimeException('هش فایل بکاپ با رکورد امن آن مطابقت ندارد.');
    }
    $archiveBytes = yazid_factory_backup_decrypt($blob, $apiKey);
    $id = bin2hex(random_bytes(16));
    $work = $storage . '/restore-work-' . $id;
    if (!mkdir($work, 0700)) throw new RuntimeException('ساخت فضای موقت بازیابی ناموفق بود.');
    $archive = $work . '/archive.tar.gz';
    $sql = $work . '/database.sql';
    $stage = dirname(__DIR__) . '/bots/.yazid-restore-' . $botId . '-' . $id;
    $target = dirname(__DIR__) . '/' . $folder;
    $old = dirname(__DIR__) . '/bots/.yazid-rollback-' . $botId . '-' . $id;
    $snapshotId = bin2hex(random_bytes(16));
    $snapshotDump = $storage . '/dump-' . $botId . '-' . $snapshotId . '.sql';
    $restoreSql = $storage . '/restore-' . $botId . '-' . $id . '.sql';
    $swapped = false;
    try {
        if (file_put_contents($archive, $archiveBytes, LOCK_EX) !== strlen($archiveBytes)) throw new RuntimeException('نوشتن آرشیو موقت بازیابی ناموفق بود.');
        $entries = preg_split('/\r?\n/', trim(yazid_factory_backup_run(['/usr/bin/tar', '-tzf', $archive]))) ?: [];
        foreach ($entries as $entry) {
            $cleanEntry = rtrim($entry, '/');
            $segments = explode('/', $cleanEntry);
            $safeRuntimePath = str_starts_with($cleanEntry, 'runtime/')
                && !in_array('..', $segments, true) && !in_array('.', $segments, true)
                && !str_contains($cleanEntry, "\\");
            if ($cleanEntry !== 'runtime' && $cleanEntry !== 'database.sql' && !$safeRuntimePath) {
                throw new RuntimeException('آرشیو شامل مسیر غیرمجاز است.');
            }
        }
        yazid_factory_backup_run(['/usr/bin/tar', '--no-same-owner', '--no-same-permissions', '-xzf', $archive, '-C', $work]);
        if (!is_dir($work . '/runtime') || is_link($work . '/runtime') || !is_file($sql) || is_link($sql)
            || !is_file($work . '/runtime/config.php') || is_link($work . '/runtime/config.php')) {
            throw new RuntimeException('محتوای بکاپ ناقص است.');
        }
        // Reject backups created for another bot/customer before touching this runtime.
        if (!is_file($target . '/config.php') || is_link($target . '/config.php')) {
            throw new RuntimeException('فایل تنظیمات ربات مقصد امن نیست.');
        }
        $currentConfig = ybf_read_child_config($target . '/config.php');
        $archiveConfig = ybf_read_child_config($work . '/runtime/config.php');
        foreach (['dbname', 'usernamedb', 'adminnumber', 'factory_parent_dbname', 'usernamebot'] as $ownerField) {
            if ((string) ($archiveConfig[$ownerField] ?? '') !== (string) ($currentConfig[$ownerField] ?? '')) {
                throw new RuntimeException('این فایل بکاپ متعلق به همین ربات و مالک نیست؛ هیچ تغییری اعمال نشد.');
            }
        }
        $currentChildPdo = yazid_factory_open_child_pdo($target . '/config.php');
        $currentOwnerRecord = yazid_factory_backup_read_owner($currentChildPdo, (string) $row['admin_id']);
        $sqlSize = filesize($sql);
        if (!is_int($sqlSize) || $sqlSize > YAZID_FACTORY_BACKUP_MAX_BYTES) {
            throw new RuntimeException('فایل دیتابیس بازیابی بیش از حد بزرگ است.');
        }
        yazid_factory_backup_copy_runtime($work . '/runtime', $stage);
        ybf_db_helper(['action' => 'backup_dump', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $snapshotId]);
        if (!is_file($snapshotDump)) throw new RuntimeException('تهیه نقطه بازگشت دیتابیس ناموفق بود.');
        if (!copy($sql, $restoreSql)) throw new RuntimeException('آماده‌سازی فایل SQL بازیابی ناموفق بود.');
        chmod($restoreSql, 0600);
        ybf_db_helper(['action' => 'backup_restore', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $id]);
        $restoredChildPdo = yazid_factory_open_child_pdo($stage . '/config.php');
        yazid_factory_backup_preserve_owner($restoredChildPdo, (string) $row['admin_id'], $currentOwnerRecord);
        $resetStage = 'runtime_swap';
        if (!rename($target, $old)) throw new RuntimeException('ساخت نقطه بازگشت فایل‌های runtime ناموفق بود.');
        if (!rename($stage, $target)) {
            rename($old, $target);
            throw new RuntimeException('جایگزینی runtime بازیابی‌شده ناموفق بود.');
        }
        $swapped = true;
        yazid_factory_backup_sync_webhook_secret($pdo, $row);
        yazid_factory_backup_remove_tree($old);
        @unlink($snapshotDump);
        return ['backup_id' => $backupId, 'restored' => true, 'bot_id' => $botId];
    } catch (Throwable $error) {
        if (is_file($restoreSql)) @unlink($restoreSql);
        if (is_file($snapshotDump)) {
            $rollbackId = $id;
            $rollbackSql = $storage . '/restore-' . $botId . '-' . $rollbackId . '.sql';
            @copy($snapshotDump, $rollbackSql);
            try { ybf_db_helper(['action' => 'backup_restore', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $rollbackId]); }
            catch (Throwable $rollbackError) { error_log('YAZID backup DB rollback failed: ' . $rollbackError->getMessage()); }
            @unlink($snapshotDump);
        }
        if ($swapped && is_dir($old)) {
            yazid_factory_backup_remove_tree($target);
            @rename($old, $target);
        } elseif (is_dir($old) && !is_dir($target)) {
            @rename($old, $target);
        }
        throw $error;
    } finally {
        @unlink($restoreSql);
        yazid_factory_backup_remove_tree($stage);
        yazid_factory_backup_remove_tree($work);
        // Keep a rollback directory if recovery itself failed; never destroy
        // the only remaining copy of a customer's runtime in a finally block.
    }
}

/**
 * Import a customer-supplied SQL dump into this bot's database with rollback protection.
 */
function yazid_factory_backup_import_file(PDO $pdo, array $row, string $fileName, string $fileBase64): array
{
    [$botId, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    if ($type !== 'standalone' || (string) ($row['status'] ?? '') !== 'paused') {
        throw new RuntimeException('برای ایمپورت امن، همین ربات باید متوقف باشد.');
    }
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,90}\.sql$/i', $fileName)
        || strlen($fileBase64) > 88 * 1024 * 1024) {
        throw new InvalidArgumentException('فقط فایل SQL معتبر با حداکثر حجم ۶۴ مگابایت مجاز است.');
    }
    $sql = base64_decode($fileBase64, true);
    if (!is_string($sql) || strlen($sql) < 20 || strlen($sql) > 64 * 1024 * 1024
        || str_contains($sql, "\0")
        || preg_match('/(?:^|[;\s])(?:USE|CREATE\s+DATABASE|DROP\s+DATABASE|GRANT|REVOKE|CREATE\s+USER|DROP\s+USER)\b/i', $sql)
        || preg_match('/DEFINER\s*=|SQL SECURITY DEFINER/i', $sql)) {
        throw new RuntimeException('فایل SQL معتبر یا ایمن نیست؛ هیچ تغییری اعمال نشد.');
    }
    $storage = yazid_factory_backup_storage();
    $currentConfigPath = dirname(__DIR__) . '/' . $folder . '/config.php';
    if (!is_file($currentConfigPath) || is_link($currentConfigPath)) {
        throw new RuntimeException('فایل تنظیمات ربات برای حفظ حساب مالک امن نیست.');
    }
    $currentChildPdo = yazid_factory_open_child_pdo($currentConfigPath);
    $currentOwnerRecord = yazid_factory_backup_read_owner($currentChildPdo, (string) $row['admin_id']);
    $id = bin2hex(random_bytes(16));
    $snapshotId = bin2hex(random_bytes(16));
    $snapshot = $storage . '/dump-' . $botId . '-' . $snapshotId . '.sql';
    $incoming = $storage . '/restore-' . $botId . '-' . $id . '.sql';
    $rollbackId = bin2hex(random_bytes(16));
    $rollback = $storage . '/restore-' . $botId . '-' . $rollbackId . '.sql';
    $preserveRollback = false;
    try {
        ybf_db_helper(['action' => 'backup_dump', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $snapshotId]);
        if (!is_file($snapshot) || is_link($snapshot) || !copy($snapshot, $rollback)) {
            throw new RuntimeException('ساخت بکاپ اضطراری قبل از ایمپورت ناموفق بود.');
        }
        if (file_put_contents($incoming, $sql, LOCK_EX) !== strlen($sql)) {
            throw new RuntimeException('ذخیره فایل SQL برای بازیابی ناموفق بود.');
        }
        // PHP creates this file as the web-server user; do not call chown with a uid/gid pair.
        if (!chmod($incoming, 0600)) {
            throw new RuntimeException('تنظیم دسترسی امن فایل SQL ناموفق بود.');
        }
        ybf_db_helper(['action' => 'backup_restore', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $id]);
        $restoredChildPdo = yazid_factory_open_child_pdo($currentConfigPath);
        yazid_factory_backup_preserve_owner($restoredChildPdo, (string) $row['admin_id'], $currentOwnerRecord);
        yazid_factory_backup_sync_webhook_secret($pdo, $row);
        return ['bot_id' => $botId, 'imported' => true, 'restored' => true, 'sha256' => hash('sha256', $sql)];
    } catch (Throwable $error) {
        if (is_file($incoming) && !is_link($incoming)) @unlink($incoming);
        if (is_file($rollback) && !is_link($rollback)) {
            try {
                ybf_db_helper(['action' => 'backup_restore', 'bot_id' => $botId, 'admin_id' => (string) $row['admin_id'], 'backup_id' => $rollbackId]);
            } catch (Throwable $rollbackError) {
                error_log('YAZID SQL import rollback failed for bot ' . $botId . ': ' . $rollbackError->getMessage());
                $preserveRollback = true;
                throw new RuntimeException('ایمپورت ناموفق بود و بازگردانی اضطراری هم خطا داد؛ فایل اضطراری روی سرور حفظ شده است.');
            }
        }
        throw $error;
    } finally {
        if (is_file($snapshot) && !is_link($snapshot)) @unlink($snapshot);
        if (!$preserveRollback && is_file($rollback) && !is_link($rollback)) @unlink($rollback);
        if (is_file($incoming) && !is_link($incoming)) @unlink($incoming);
    }
}

function yazid_factory_backup_delete(PDO $pdo, string $botId, string $adminId, string $backupId): void
{
    if (!preg_match('/^[a-f0-9]{32}$/', $backupId)) throw new InvalidArgumentException('شناسه بکاپ معتبر نیست.');
    $stmt = $pdo->prepare('SELECT file_name FROM yazid_factory_backups WHERE id = ? AND bot_id = ? AND admin_id = ? LIMIT 1');
    $stmt->execute([$backupId, (int) $botId, $adminId]);
    $name = $stmt->fetchColumn();
    if (!is_string($name) || $name !== 'backup-' . $botId . '-' . $backupId . '.ybk') {
        throw new RuntimeException('بکاپ موردنظر پیدا نشد.');
    }
    $path = yazid_factory_backup_storage() . '/' . $name;
    if (is_link($path)) throw new RuntimeException('مسیر فایل بکاپ امن نیست.');
    if (is_file($path) && !unlink($path)) throw new RuntimeException('حذف فایل بکاپ قدیمی ناموفق بود.');
    $pdo->prepare('DELETE FROM yazid_factory_backups WHERE id = ? AND bot_id = ? AND admin_id = ?')
        ->execute([$backupId, (int) $botId, $adminId]);
}


/**
 * Reset one paused standalone bot to a clean Suite runtime while preserving
 * its Telegram identity, owner, database account, and Factory registry row.
 * A private SQL snapshot and the old runtime directory are retained until
 * the fresh runtime and registry webhook secret have both been verified.
 */
function yazid_factory_backup_reset(PDO $pdo, array $row, string $apiKey): array
{
    global $dbhost, $dbname, $domainhosts;
    [$botId, $folder, $dbName, $type] = yazid_factory_admin_validate_row($row);
    $adminId = (string) ($row['admin_id'] ?? '');
    if ($type !== 'standalone' || (string) ($row['status'] ?? '') !== 'paused') {
        throw new RuntimeException('برای شروع دوباره امن، ابتدا همین ربات را متوقف کن.');
    }
    if ($folder !== 'bots/y' . $botId || $dbName !== 'yazid_bot_' . $botId
        || !preg_match('/^[1-9][0-9]{4,19}$/', $adminId)) {
        throw new RuntimeException('مشخصات اختصاصی ربات برای ریست امن معتبر نیست.');
    }

    $root = dirname(__DIR__);
    $botsRoot = realpath($root . '/bots');
    $target = $root . '/' . $folder;
    if ($botsRoot === false || is_link($target) || !is_dir($target)
        || realpath($target) !== $botsRoot . '/y' . $botId
        || !is_file($target . '/config.php') || is_link($target . '/config.php')) {
        throw new RuntimeException('مسیر فایل‌های همین ربات امن نیست؛ هیچ تغییری اعمال نشد.');
    }

    $config = ybf_read_child_config($target . '/config.php');
    if ((string) $config['dbname'] !== $dbName
        || (string) $config['usernamedb'] !== 'yzb_' . $botId
        || (string) $config['adminnumber'] !== $adminId
        || (string) $config['factory_parent_dbname'] !== (string) $dbname) {
        throw new RuntimeException('تنظیمات دیتابیس یا مالکیت با رکورد مرکزی یکسان نیست.');
    }

    $childPdo = yazid_factory_open_child_pdo($target . '/config.php');
    $adminRecord = yazid_factory_backup_read_owner($childPdo, $adminId);

    $token = yazid_factory_admin_decrypt_token((string) $row['token_cipher'], $apiKey);
    $identity = ybf_telegram('getMe', [], $token);
    if (empty($identity['ok']) || (string) ($identity['result']['id'] ?? '') !== $botId
        || strcasecmp((string) ($identity['result']['username'] ?? ''), (string) $row['bot_username']) !== 0) {
        throw new RuntimeException('توکن ذخیره‌شده با هویت همین ربات مطابقت ندارد.');
    }

    $id = bin2hex(random_bytes(16));
    $snapshotDump = yazid_factory_backup_storage() . '/dump-' . $botId . '-' . $id . '.sql';
    $restoreSql = yazid_factory_backup_storage() . '/restore-' . $botId . '-' . $id . '.sql';
    $stage = $botsRoot . '/.yazid-reset-stage-' . $botId . '-' . $id;
    $old = $botsRoot . '/.yazid-reset-old-' . $botId . '-' . $id;
    $dbReset = false;
    $swapped = false;
    $preserveSnapshot = false;
    $resetStage = 'backup_snapshot';
    try {
        ybf_db_helper(['action' => 'backup_dump', 'bot_id' => $botId, 'admin_id' => $adminId, 'backup_id' => $id]);
        if (is_link($snapshotDump) || !is_file($snapshotDump)
            || filesize($snapshotDump) < 20 || filesize($snapshotDump) > YAZID_FACTORY_BACKUP_MAX_BYTES) {
            throw new RuntimeException('نقطه بازگشت دیتابیس ساخته نشد؛ ریست انجام نشد.');
        }

        $resetStage = 'stage_runtime';
        ybf_copy_tree($root, $stage);
        ybf_write_config(
            $stage . '/config.php',
            (string) $config['dbhost'],
            $dbName,
            (string) $config['usernamedb'],
            (string) $config['passworddb'],
            $token,
            $adminId,
            (string) $config['domainhosts'],
            (string) $config['usernamebot'],
            (string) $config['factory_parent_dbname']
        );

        // Mark rollback as required before the helper call: DROP may succeed even if CREATE fails.
        $resetStage = 'database_reset';
        $dbReset = true;
        ybf_db_helper(['action' => 'backup_reset', 'bot_id' => $botId, 'admin_id' => $adminId]);

        $resetStage = 'fresh_child_init';
        $command = [ybf_php_cli(), $stage . '/panel/factory_child_init.php'];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $stage);
        if (!is_resource($process)) throw new RuntimeException('اجرای راه‌اندازی دیتابیس تازه ناموفق بود.');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0 || !str_contains((string) $stdout, 'YAZID_CHILD_INIT_OK')) {
            error_log('YAZID factory bot reset init failed: ' . trim((string) $stderr));
            throw new RuntimeException('ساخت دیتابیس خالی ربات کامل نشد.');
        }

        $resetStage = 'owner_recovery';
        $freshPdo = yazid_factory_open_child_pdo($stage . '/config.php');
        $webCredentials = [];
        if ($adminRecord !== null) {
            $preserveAdmin = $freshPdo->prepare("UPDATE admin SET username = ?, password = ?, rule = 'administrator' WHERE id_admin = ?");
            $preserveAdmin->execute([(string) $adminRecord['username'], (string) $adminRecord['password'], (int) $adminId]);
            if ($preserveAdmin->rowCount() !== 1) throw new RuntimeException('حفظ حساب مدیر ربات ناموفق بود.');
        } else {
            // The fresh child initializer seeds the exact owner ID from the
            // centrally verified config; issue a one-time password for recovery.
            $webCredentials = yazid_factory_issue_web_credentials($freshPdo, $adminId);
        }
        $secretStmt = $freshPdo->prepare("SELECT value FROM config WHERE scope = 'setting' AND name = 'webhook_secret' LIMIT 1");
        $secretStmt->execute();
        $newSecret = (string) $secretStmt->fetchColumn();
        if (!preg_match('/^[a-f0-9]{64}$/', $newSecret)) throw new RuntimeException('کلید وب‌هوک ربات تازه معتبر نیست.');

        if (!rename($target, $old)) throw new RuntimeException('ساخت نقطه بازگشت فایل‌های ربات ناموفق بود.');
        if (!rename($stage, $target)) {
            @rename($old, $target);
            throw new RuntimeException('جایگزینی فایل‌های ربات تازه ناموفق بود.');
        }
        $swapped = true;

        $resetStage = 'registry_update';
        $update = $pdo->prepare("UPDATE yazidbot.yazid_bot_instances SET webhook_secret = ? WHERE bot_id = ? AND admin_id = ? AND status = 'paused' AND db_name = ? AND folder = ?");
        $update->execute([$newSecret, (int) $botId, (int) $adminId, $dbName, $folder]);
        if ($update->rowCount() !== 1) throw new RuntimeException('ثبت کلید وب‌هوک جدید در مالکیت همین ربات ناموفق بود.');

        yazid_factory_backup_remove_tree($old);
        @unlink($snapshotDump);
        $result = ['bot_id' => $botId, 'reset' => true, 'status' => 'paused'];
        if ($webCredentials !== []) {
            $result['web_panel_url'] = 'https://' . (string) $domainhosts . '/' . $folder . '/panel/login.php';
            $result += $webCredentials;
        }
        return $result;
    } catch (Throwable $error) {
        error_log('YAZID factory bot reset failed bot=' . $botId . ' stage=' . $resetStage . ': ' . $error->getMessage());
        if ($swapped && is_dir($old) && !is_link($old)) {
            yazid_factory_backup_remove_tree($target);
            @rename($old, $target);
        } elseif (is_dir($old) && !is_dir($target)) {
            @rename($old, $target);
        }
        if ($dbReset && is_file($snapshotDump) && !is_link($snapshotDump)) {
            try {
                if (!copy($snapshotDump, $restoreSql)) throw new RuntimeException('کپی نقطه بازگشت دیتابیس ناموفق بود.');
                chmod($restoreSql, 0600);
                ybf_db_helper(['action' => 'backup_restore', 'bot_id' => $botId, 'admin_id' => $adminId, 'backup_id' => $id]);
            } catch (Throwable $rollbackError) {
                error_log('YAZID factory bot reset database rollback failed bot=' . $botId . ': ' . $rollbackError->getMessage());
                $preserveSnapshot = true;
                throw new RuntimeException('ریست کامل نشد و بازیابی خودکار دیتابیس نیاز به بررسی مدیر سرور دارد. فایل نقطه‌بازگشت حفظ شده است.');
            }
        }
        throw $error;
    } finally {
        if (is_file($restoreSql) && !is_link($restoreSql)) @unlink($restoreSql);
        if (!$preserveSnapshot && is_file($snapshotDump) && !is_link($snapshotDump)) @unlink($snapshotDump);
        yazid_factory_backup_remove_tree($stage);
    }
}
