<?php
declare(strict_types=1);

function yazid_backup_dump_pdo(PDO $pdo, string $file): bool
{
    $fh = @fopen($file, 'wb');
    if (!$fh) return false;
    $q = chr(96);
    try {
        fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $table) {
            $name = $q . str_replace($q, $q.$q, (string)$table[0]) . $q;
            $view = isset($table[1]) && strtoupper((string)$table[1]) === 'VIEW';
            $create = $pdo->query('SHOW CREATE ' . ($view ? 'VIEW ' : 'TABLE ') . $name)->fetch(PDO::FETCH_NUM);
            if (!$create || !isset($create[1])) throw new RuntimeException('Cannot read schema for ' . $table[0]);
            fwrite($fh, 'DROP ' . ($view ? 'VIEW' : 'TABLE') . ' IF EXISTS ' . $name . ";\n" . $create[1] . ";\n");
            if ($view) continue;
            $offset = 0;
            do {
                $rows = $pdo->query('SELECT * FROM ' . $name . ' LIMIT 400 OFFSET ' . $offset)->fetchAll(PDO::FETCH_ASSOC);
                if (!$rows) break;
                $cols = array_map(static fn($v) => chr(96) . str_replace(chr(96), chr(96).chr(96), (string)$v) . chr(96), array_keys($rows[0]));
                $values = [];
                foreach ($rows as $row) {
                    $cells = [];
                    foreach ($row as $value) $cells[] = $value === null ? 'NULL' : $pdo->quote((string)$value);
                    $values[] = '(' . implode(',', $cells) . ')';
                }
                fwrite($fh, 'INSERT INTO ' . $name . ' (' . implode(',', $cols) . ") VALUES\n" . implode(",\n", $values) . ";\n");
                $offset += 400;
            } while (count($rows) === 400);
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return is_file($file) && filesize($file) > 20;
    } catch (Throwable $e) {
        fclose($fh); @unlink($file); throw $e;
    }
}

function yazid_backup_pdo_from_config(string $configPath): ?PDO
{
    if (!is_file($configPath) || is_link($configPath)) return null;
    $loader = static function(string $path): ?PDO {
        $pdo = null; $dbhost = $dbname = $usernamedb = $passworddb = null;
        require $path;
        return $pdo instanceof PDO ? $pdo : null;
    };
    return $loader($configPath);
}

function yazid_backup_add_tree(PharData $tar, string $root, string $prefix, array $exclude = []): int
{
    if (!is_dir($root)) return 0;
    $count = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        $relative = substr($path, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1);
        $parts = preg_split('~[\\\\/]~', $relative) ?: [];
        if (array_intersect($parts, $exclude) || $item->isLink() || !$item->isFile()) continue;
        $tar->addFile($path, rtrim($prefix, '/') . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative));
        $count++;
    }
    return $count;
}

function yazid_backup_send_with_token(string $method, array $payload, array $tokens): array
{
    foreach (array_values(array_unique(array_filter($tokens))) as $token) {
        try {
            $result = telegram($method, $payload, $token);
            if (!empty($result['ok'])) return $result;
        } catch (Throwable $e) { error_log('YAZID backup Telegram delivery failed: ' . $e->getMessage()); }
    }
    return ['ok' => false, 'description' => 'No configured Telegram bot could deliver the backup'];
}

function yazid_secure_backup_send(string $label = 'YAZID SQL backup', string $reason = 'scheduled midnight SQL backup', array $extraPaths = []): bool
{
    global $pdo, $APIKEY, $setting, $dbname;
    $label = mb_substr(trim($label), 0, 180);
    $reason = mb_substr(trim($reason), 0, 500);
    $root = dirname(__DIR__);
    $settings = isset($setting) && is_array($setting) ? $setting : config_all('setting');
    $chat = (string)($settings['Channel_Report'] ?? '');
    if ($chat === '' || (function_exists('isTelegramChatIdEmpty') && isTelegramChatIdEmpty($chat))) {
        error_log('YAZID SQL backup skipped: backup group is not configured');
        return false;
    }
    if (!$pdo instanceof PDO) {
        error_log('YAZID SQL backup failed: primary database connection is unavailable');
        return false;
    }

    $tmp = sys_get_temp_dir() . '/yazid-sql-backup-' . bin2hex(random_bytes(6));
    if (!@mkdir($tmp, 0700, true)) return false;
    $sqlPath = $tmp . '/YAZID-main-' . date('Ymd-His') . '.sql';
    $ok = false;
    $tokens = [(string)$APIKEY];
    try {
        if (!yazid_backup_dump_pdo($pdo, $sqlPath)) {
            throw new RuntimeException('Primary SQL database dump failed');
        }
        $size = filesize($sqlPath);
        if (!is_int($size) || $size < 20 || $size > 48 * 1024 * 1024) {
            throw new RuntimeException('Primary SQL dump exceeds Telegram delivery limit (48 MiB)');
        }

        // Retain healthy sender fallbacks, but never send a password or encrypted archive.
        try {
            foreach (select('botsaz', 'bot_token', null, null, 'FETCH_COLUMN') ?: [] as $agentToken) {
                $tokens[] = (string)$agentToken;
            }
        } catch (Throwable $ignored) {}
        try {
            $factoryRows = $pdo->query("SELECT token_cipher FROM yazid_bot_instances WHERE status='active'")->fetchAll(PDO::FETCH_COLUMN);
            $factoryKey = hash('sha256', (string)$APIKEY . '|YAZID-BOT-FACTORY-V1', true);
            foreach ($factoryRows as $encoded) {
                $raw = base64_decode((string)$encoded, true);
                if ($raw === false || strlen($raw) < 29) continue;
                $childToken = openssl_decrypt(
                    substr($raw, 28),
                    'aes-256-gcm',
                    $factoryKey,
                    OPENSSL_RAW_DATA,
                    substr($raw, 0, 12),
                    substr($raw, 12, 16)
                );
                if (is_string($childToken) && $childToken !== '') $tokens[] = $childToken;
            }
        } catch (Throwable $ignored) {}

        $topic = config_get('topic', 'backupfile');
        $caption = "🗄 بکاپ SQL دیتابیس اصلی YAZID\n"
            . "📌 عنوان: {$label}\n"
            . "📝 علت: {$reason}\n"
            . "🕒 زمان: " . date('Y-m-d H:i:s') . "\n"
            . "📦 حجم: " . number_format($size / (1024 * 1024), 2) . " MB\n"
            . "فرمت: SQL خام، بدون رمز و بدون فایل فشرده";
        $sent = yazid_backup_send_with_token('sendDocument', [
            'chat_id' => $chat,
            'message_thread_id' => $topic ?: null,
            'document' => new CURLFile($sqlPath),
            'caption' => $caption,
        ], $tokens);
        if (empty($sent['ok'])) {
            throw new RuntimeException('Plain SQL backup could not be delivered to the configured report group');
        }
        $ok = true;
    } catch (Throwable $e) {
        error_log('YAZID plain SQL backup failed: ' . $e->getMessage());
        yazid_backup_send_with_token('sendMessage', [
            'chat_id' => $chat,
            'message_thread_id' => config_get('topic', 'backupfile'),
            'text' => '❌ تهیه بکاپ SQL دیتابیس اصلی ناموفق بود: ' . mb_substr($e->getMessage(), 0, 500),
        ], $tokens);
    } finally {
        if (is_file($sqlPath) && !is_link($sqlPath)) @unlink($sqlPath);
        @rmdir($tmp);
    }
    return $ok;
}


/**
 * Send one plain SQL dump for every active or paused standalone Factory bot.
 * Reseller runtimes share the Suite database and are covered by the main SQL dump.
 * Each standalone dump is produced by the privileged helper using its exact bot_id
 * and admin_id, then deleted from temporary storage immediately after delivery.
 */
function yazid_secure_backup_send_factory_sql_exports(): array
{
    global $pdo, $APIKEY, $setting;
    $summary = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
    if (!$pdo instanceof PDO) {
        error_log('YAZID Factory SQL backup skipped: primary database connection unavailable');
        return $summary;
    }

    $settings = isset($setting) && is_array($setting) ? $setting : config_all('setting');
    $chat = (string)($settings['Channel_Report'] ?? '');
    if ($chat === '' || (function_exists('isTelegramChatIdEmpty') && isTelegramChatIdEmpty($chat))) {
        error_log('YAZID Factory SQL backup skipped: report group is not configured');
        return $summary;
    }

    $root = dirname(__DIR__);
    require_once $root . '/panel/factory_telegram_lib.php';
    require_once $root . '/panel/factory_bot_admin_lib.php';
    require_once $root . '/panel/factory_backup_lib.php';

    try {
        $rows = $pdo->query("SELECT * FROM yazid_bot_instances WHERE status IN ('active','paused') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Older Suite installations may not have enabled the Factory registry yet.
        error_log('YAZID Factory SQL backup registry unavailable: ' . $e->getMessage());
        return $summary;
    }

    $tokens = [(string)$APIKEY];
    try {
        foreach (select('botsaz', 'bot_token', null, null, 'FETCH_COLUMN') ?: [] as $agentToken) {
            $tokens[] = (string)$agentToken;
        }
    } catch (Throwable $ignored) {}

    $tmp = sys_get_temp_dir() . '/yazid-factory-nightly-' . bin2hex(random_bytes(6));
    if (!@mkdir($tmp, 0700, true)) {
        error_log('YAZID Factory SQL backup could not create temporary directory');
        $summary['failed'] = count($rows);
        return $summary;
    }

    try {
        foreach ($rows as $row) {
            $botId = (string)($row['bot_id'] ?? '');
            $adminId = (string)($row['admin_id'] ?? '');
            $file = null;
            try {
                [$validatedBotId, , , $runtimeType] = yazid_factory_admin_validate_row($row);
                if ($runtimeType !== 'standalone') {
                    // Reseller bot records/runtime are part of the central Suite database.
                    $summary['skipped']++;
                    continue;
                }
                $export = yazid_factory_backup_export_sql($pdo, $row);
                $sql = base64_decode((string)($export['file_base64'] ?? ''), true);
                if (!is_string($sql) || strlen($sql) < 20 || strlen($sql) > 48 * 1024 * 1024
                    || !hash_equals((string)($export['sha256'] ?? ''), hash('sha256', $sql))) {
                    throw new RuntimeException('Standalone SQL export failed integrity validation.');
                }
                $file = $tmp . '/YAZID-' . $validatedBotId . '-' . date('Ymd-His') . '.sql';
                if (file_put_contents($file, $sql, LOCK_EX) !== strlen($sql)) {
                    throw new RuntimeException('Could not write temporary standalone SQL export.');
                }
                $caption = "🗄 بکاپ SQL ربات اختصاصی YAZID\n"
                    . "🤖 Bot ID: {$validatedBotId}\n"
                    . "👤 مالک: {$adminId}\n"
                    . "🕒 زمان: " . date('Y-m-d H:i:s') . "\n"
                    . "فرمت: SQL خام، بدون رمز و بدون فایل فشرده";
                $sent = yazid_backup_send_with_token('sendDocument', [
                    'chat_id' => $chat,
                    'message_thread_id' => config_get('topic', 'backupfile') ?: null,
                    'document' => new CURLFile($file),
                    'caption' => $caption,
                ], $tokens);
                if (empty($sent['ok'])) throw new RuntimeException('Telegram delivery of standalone SQL backup failed.');
                $summary['sent']++;
            } catch (Throwable $e) {
                $summary['failed']++;
                error_log('YAZID standalone SQL backup failed bot=' . $botId . ': ' . $e->getMessage());
                yazid_backup_send_with_token('sendMessage', [
                    'chat_id' => $chat,
                    'message_thread_id' => config_get('topic', 'backupfile') ?: null,
                    'text' => "❌ بکاپ SQL ربات اختصاصی ناموفق بود\nBot ID: {$botId}\n" . mb_substr($e->getMessage(), 0, 350),
                ], $tokens);
            } finally {
                if (is_string($file) && is_file($file) && !is_link($file)) @unlink($file);
            }
        }
    } finally {
        @rmdir($tmp);
    }

    return $summary;
}
