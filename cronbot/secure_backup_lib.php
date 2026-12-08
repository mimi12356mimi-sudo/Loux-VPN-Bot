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
