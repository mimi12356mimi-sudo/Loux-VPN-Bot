<?php
declare(strict_types=1);

/** Private HMAC-authenticated bridge for YAZID BOT FACTORY. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function yazid_bridge_reply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function yazid_bridge_fail(int $status, string $code, string $message): never
{
    yazid_bridge_reply($status, ['ok' => false, 'error' => $code, 'message' => $message]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    yazid_bridge_fail(405, 'method_not_allowed', 'Only POST is supported.');
}
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    yazid_bridge_fail(400, 'https_required', 'The private bridge requires HTTPS.');
}

$secret = (string) getenv('YAZID_FACTORY_BRIDGE_SECRET');
if ($secret === '' && is_readable('/etc/yazid-factory-bridge.secret')) {
    $secret = trim((string) file_get_contents('/etc/yazid-factory-bridge.secret'));
}
if (strlen($secret) < 32) {
    yazid_bridge_fail(503, 'bridge_not_configured', 'The private bridge is not configured.');
}
$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 90 * 1024 * 1024) {
    yazid_bridge_fail(413, 'body_too_large', 'Request body is too large.');
}

$timestamp = (string) ($_SERVER['HTTP_X_YAZID_TIMESTAMP'] ?? '');
$idempotencyKey = (string) ($_SERVER['HTTP_X_YAZID_IDEMPOTENCY_KEY'] ?? '');
$signature = (string) ($_SERVER['HTTP_X_YAZID_SIGNATURE'] ?? '');
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');

require_once __DIR__ . '/factory_bridge_auth.php';
$authError = yazid_bridge_auth_error($secret, 'POST', $path, $timestamp, $idempotencyKey, $signature, $rawBody);
if ($authError !== null) {
    $status = $authError === 'bridge_not_configured' ? 503 : 401;
    yazid_bridge_fail($status, $authError, 'Bridge authentication failed.');
}

$decoded = json_decode($rawBody, true);
if (!is_array($decoded) || array_is_list($decoded)) {
    yazid_bridge_fail(400, 'invalid_json', 'A JSON object is required.');
}

require_once __DIR__ . '/factory_bridge_contract.php';
$payloadError = yazid_bridge_validate_payload($decoded);
if ($payloadError !== null) {
    yazid_bridge_fail(422, 'invalid_payload', $payloadError);
}
$action = (string) $decoded['action'];
if (str_starts_with($action, 'backup_')) {
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
}
$customerId = (string) $decoded['customer_telegram_id'];

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/botapi.php';
require_once __DIR__ . '/factory_standalone_lib.php';
require_once __DIR__ . '/factory_bot_admin_lib.php';
require_once __DIR__ . '/factory_backup_lib.php';
global $pdo, $APIKEY, $domainhosts;
if (!$pdo instanceof PDO || !is_string($APIKEY ?? null)) {
    yazid_bridge_fail(503, 'database_unavailable', 'YAZID database is unavailable.');
}

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_factory_bridge_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        idempotency_key VARCHAR(128) NOT NULL UNIQUE,
        request_hash CHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'pending',
        response_json LONGTEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $responseColumn = $pdo->query("SHOW COLUMNS FROM yazid_factory_bridge_requests LIKE 'response_json'")->fetch(PDO::FETCH_ASSOC);
    if (is_array($responseColumn) && stripos((string) ($responseColumn['Type'] ?? ''), 'longtext') !== 0) {
        $pdo->exec('ALTER TABLE yazid_factory_bridge_requests MODIFY response_json LONGTEXT NULL');
    }

    $lockName = 'yazid_bridge_' . substr(hash('sha256', $idempotencyKey), 0, 40);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        yazid_bridge_fail(409, 'request_in_progress', 'This idempotency key is currently being processed.');
    }

    $requestHash = hash('sha256', $rawBody);
    $existing = $pdo->prepare('SELECT request_hash, status, response_json FROM yazid_factory_bridge_requests WHERE idempotency_key = ? LIMIT 1');
    $existing->execute([$idempotencyKey]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        if (!hash_equals((string) $row['request_hash'], $requestHash)) {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            yazid_bridge_fail(409, 'idempotency_conflict', 'This idempotency key was already used for a different request.');
        }
        if ($row['status'] === 'completed' && is_string($row['response_json'])) {
            $cached = json_decode($row['response_json'], true);
            if (is_array($cached) && isset($cached['instance']['web_password_cipher'])) {
                $cached['instance']['web_password'] = ybf_decrypt((string) $cached['instance']['web_password_cipher']);
                unset($cached['instance']['web_password_cipher']);
            }
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            yazid_bridge_reply(200, is_array($cached) ? $cached : ['ok' => false, 'error' => 'invalid_cached_response']);
        }
        // GET_LOCK guarantees no concurrent request with this key is still running.
        // Re-run pending/failed work with the exact same body and idempotency key;
        // provision/lifecycle operations must therefore remain safely repeatable.
        $retry = $pdo->prepare("UPDATE yazid_factory_bridge_requests SET status = 'pending', response_json = NULL WHERE idempotency_key = ? AND request_hash = ?");
        $retry->execute([$idempotencyKey, $requestHash]);
    } else {
        $insert = $pdo->prepare("INSERT INTO yazid_factory_bridge_requests (idempotency_key, request_hash, status) VALUES (?, ?, 'pending')");
        $insert->execute([$idempotencyKey, $requestHash]);
    }

    $backupLockName = 'yazid_factory_backup_global';
    $backupLockHeld = false;
    if (str_starts_with($action, 'backup_')) {
        $backupLock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $backupLock->execute([$backupLockName]);
        if ((int) $backupLock->fetchColumn() !== 1) {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            yazid_bridge_fail(429, 'backup_busy', 'Another backup or restore is running; retry shortly.');
        }
        $backupLockHeld = true;
    }

    try {
        if ($action === 'factory_status') {
            // Verify the native Suite standalone factory without depending on
            // the central Telegram bot identity or its webhook.
            $checks = ybf_factory_selfcheck();
            $failed = [];
            foreach ($checks as $name => $check) {
                if (empty($check['ok'])) $failed[] = (string) $name;
            }
            if ($failed) {
                throw new RuntimeException('بررسی مستقیم Factory در Suite ناموفق بود: ' . implode(', ', $failed));
            }
            $result = [
                'status' => 'ready',
                'runtime' => 'suite_native_standalone',
                'checks' => array_map(
                    static fn(array $check): bool => !empty($check['ok']),
                    $checks
                ),
            ];
        } elseif ($action === 'primary_status') {
            // Legacy read-only discovery of the central YAZID bot.
            // Never creates a bot row, database, folder, token copy, or webhook.
            $admin = $pdo->prepare("SELECT rule FROM admin WHERE id_admin = ? LIMIT 1");
            $admin->execute([(int) $customerId]);
            if ((string) $admin->fetchColumn() !== 'administrator') {
                throw new RuntimeException('دسترسی مدیر اصلی به ربات مرکزی تأیید نشد.');
            }
            $identity = ybf_telegram('getMe', [], (string) $APIKEY);
            if (empty($identity['ok']) || empty($identity['result']['id']) || empty($identity['result']['username'])) {
                throw new RuntimeException('هویت ربات اصلی از تلگرام دریافت نشد.');
            }
            $username = preg_replace('/[^A-Za-z0-9_]/', '', (string) $identity['result']['username']);
            if ($username === '' || (isset($usernamebot) && (string) $usernamebot !== '' && strcasecmp($username, (string) $usernamebot) !== 0)) {
                throw new RuntimeException('هویت ربات تلگرام با تنظیمات ربات اصلی YAZID یکسان نیست.');
            }
            $webhook = ybf_telegram('getWebhookInfo', [], (string) $APIKEY);
            if (empty($webhook['ok'])) {
                throw new RuntimeException('وضعیت وب‌هوک ربات اصلی از تلگرام دریافت نشد.');
            }
            $webhookUrl = (string) ($webhook['result']['url'] ?? '');
            $result = [
                'bot_id' => (string) $identity['result']['id'],
                'username' => $username,
                'display_name' => (string) ($identity['result']['first_name'] ?? $username),
                'status' => $webhookUrl !== '' ? 'active' : 'webhook_missing',
                'pending_update_count' => (int) ($webhook['result']['pending_update_count'] ?? 0),
                'runtime' => 'central_suite',
                'managed_existing_installation' => true,
            ];
        } elseif ($action === 'text_catalog') {
            $botId = (string) $decoded['bot_id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
            [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
            if ($runtimeType !== 'standalone' || $validatedBotId !== $botId) {
                throw new RuntimeException('جستجوی متن فقط برای ربات اختصاصی مجاز است.');
            }
            $childPdo = yazid_factory_open_child_pdo(dirname(__DIR__) . '/' . $folder . '/config.php');
            $language = require dirname(__DIR__) . '/lang/fa.php';
            $textRead = $childPdo->prepare("SELECT value FROM config WHERE scope = 'setting' AND name = 'text_edit' LIMIT 1");
            $textRead->execute();
            $allOverrides = json_decode((string) $textRead->fetchColumn(), true);
            $overrides = is_array($allOverrides['fa'] ?? null) ? $allOverrides['fa'] : [];
            $query = trim((string) $decoded['query']);
            $allItems = [];
            $flatten = static function (array $node, string $prefix = '') use (&$flatten, &$allItems, $overrides): void {
                if (count($allItems) >= 2000) return;
                foreach ($node as $key => $value) {
                    if (count($allItems) >= 2000) return;
                    $path = $prefix === '' ? (string) $key : $prefix . '.' . (string) $key;
                    // bottext.items is a label-to-key index, not a text subtree; add its entries below.
                    if ($path === 'bottext.items' || str_starts_with($path, 'bottext.items.')) continue;
                    if (is_array($value)) {
                        $flatten($value, $path);
                        continue;
                    }
                    if (!is_string($value)) continue;
                    $current = $overrides;
                    foreach (explode('.', $path) as $segment) {
                        if (!is_array($current) || !array_key_exists($segment, $current)) {
                            $current = null;
                            break;
                        }
                        $current = $current[$segment];
                    }
                    $allItems[$path] = [
                        'key' => $path,
                        'label' => $path,
                        'text' => mb_substr(is_string($current) ? $current : $value, 0, 350),
                    ];
                }
            };
            $flatten($language);

            // Include the explicit customer-facing menu button catalogue, which was
            // previously skipped because bottext.items contains descriptors.
            foreach (($language['bottext']['items'] ?? []) as $menuItem) {
                if (!is_array($menuItem)) continue;
                $path = (string) ($menuItem['key'] ?? '');
                $label = (string) ($menuItem['label'] ?? $path);
                if ($path === '' || !preg_match('/^[A-Za-z0-9_.]+$/', $path)) continue;
                $default = $language;
                foreach (explode('.', $path) as $segment) {
                    if (!is_array($default) || !array_key_exists($segment, $default)) {
                        $default = null;
                        break;
                    }
                    $default = $default[$segment];
                }
                if (!is_string($default)) continue;
                $current = $overrides;
                foreach (explode('.', $path) as $segment) {
                    if (!is_array($current) || !array_key_exists($segment, $current)) {
                        $current = null;
                        break;
                    }
                    $current = $current[$segment];
                }
                $allItems[$path] = [
                    'key' => $path,
                    'label' => $label,
                    'text' => mb_substr(is_string($current) ? $current : $default, 0, 350),
                ];
            }

            $filtered = [];
            foreach ($allItems as $item) {
                if ($query !== '*' && mb_stripos($item['key'] . "\n" . $item['label'] . "\n" . $item['text'], $query) === false) continue;
                $filtered[] = $item;
            }
            $total = count($filtered);
            $offset = (int) $decoded['offset'];
            $pageSize = 20;
            $page = array_slice($filtered, $offset, $pageSize);
            $nextOffset = ($offset + count($page) < $total) ? $offset + count($page) : null;
            $result = [
                'bot_id' => $validatedBotId,
                'items' => array_values($page),
                'total' => $total,
                'offset' => $offset,
                'next_offset' => $nextOffset,
                'truncated' => count($allItems) >= 2000,
            ];
        } elseif ($action === 'source_update') {
            $botId = (string) $decoded['bot_id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
            [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
            if ($runtimeType !== 'standalone' || !in_array((string) ($instance['status'] ?? ''), ['active', 'paused'], true)) {
                throw new RuntimeException('آپدیت سورس فقط برای ربات اختصاصی فعال یا متوقف‌شده مجاز است.');
            }
            $root = dirname(__DIR__);
            $target = $root . '/' . $folder;
            if (is_link($target) || !is_dir($target) || realpath($target) !== realpath($root . '/' . $folder)) {
                throw new RuntimeException('مسیر فایل‌های ربات معتبر نیست؛ آپدیت متوقف شد.');
            }
            // Back up the current code (not the private config or external MySQL data),
            // then use the exact same source-copy rules as a fresh standalone install.
            $backup = sys_get_temp_dir() . '/yazid-source-update-' . $validatedBotId . '-' . bin2hex(random_bytes(6));
            ybf_copy_tree($target, $backup);
            try {
                ybf_copy_tree($root, $target);
            } catch (Throwable $updateError) {
                try { ybf_copy_tree($backup, $target); }
                catch (Throwable $restoreError) {
                    error_log('YAZID child source rollback failed bot=' . $validatedBotId . ': ' . $restoreError->getMessage());
                }
                throw $updateError;
            } finally {
                ybf_remove_tree($backup);
            }
            $result = [
                'bot_id' => $validatedBotId,
                'updated' => true,
                'status' => (string) $instance['status'],
                'source_updated_at' => gmdate('c'),
            ];
        } elseif ($action === 'settings_get') {
            $botId = (string) $decoded['bot_id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
            [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
            if ($runtimeType !== 'standalone' || $validatedBotId !== $botId) {
                throw new RuntimeException('خواندن تنظیمات فقط برای ربات اختصاصی مجاز است.');
            }
            $childPdo = yazid_factory_open_child_pdo(dirname(__DIR__) . '/' . $folder . '/config.php');
            $settings = [];
            $read = $childPdo->prepare("SELECT name, value FROM config WHERE scope = 'setting' AND name IN ('button_catalog','button_styles','premium_emoji_map','button_icons','text_edit')");
            $read->execute();
            foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $setting) {
                $decodedValue = json_decode((string) $setting['value'], true);
                if (is_array($decodedValue)) $settings[(string) $setting['name']] = $decodedValue;
            }
            $result = ['bot_id' => $validatedBotId, 'settings' => $settings];
        } elseif ($action === 'recover') {
            // Re-attach a Suite bot that still belongs to this customer but whose
            // Factory-side SQLite record was removed. Never provision a duplicate.
            $token = (string) $decoded['bot_token'];
            $identity = ybf_telegram('getMe', [], $token);
            if (empty($identity['ok']) || empty($identity['result']['id'])) {
                throw new RuntimeException('توکن جدید توسط تلگرام تأیید نشد.');
            }
            $botId = (string) $identity['result']['id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) {
                throw new RuntimeException('رباتی با این توکن برای حساب شما در Suite پیدا نشد؛ مالکیت یا شناسه مدیر را بررسی کنید.');
            }
            [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
            $instanceStatus = (string) ($instance['status'] ?? '');
            if ($runtimeType !== 'standalone' || !in_array($instanceStatus, ['active', 'paused', 'deleting'], true)) {
                throw new RuntimeException('این ربات قابل بازیابی نیست یا از نوع اختصاصی پشتیبانی‌شده نیست.');
            }
            $username = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($identity['result']['username'] ?? ''));
            if ($username === '') throw new RuntimeException('نام کاربری ربات از تلگرام دریافت نشد.');
            $encryptedToken = ybf_encrypt($token);
            $pdo->beginTransaction();
            try {
                $save = $pdo->prepare('UPDATE yazidbot.yazid_bot_instances SET token_cipher = ?, bot_username = ? WHERE bot_id = ? AND admin_id = ?');
                $save->execute([$encryptedToken, $username, (int) $validatedBotId, $customerId]);
                if ($save->rowCount() !== 1) throw new RuntimeException('ذخیره توکن جدید ناموفق بود.');
                if ($instanceStatus !== 'deleting') {
                    $hookUrl = 'https://' . $domainhosts . '/' . $folder . '/index.php?secret=' . (string) $instance['webhook_secret'];
                    if ($instanceStatus === 'active') {
                        $hook = ybf_telegram('setWebhook', ['url' => $hookUrl], $token);
                        if (empty($hook['ok'])) throw new RuntimeException('راه‌اندازی وب‌هوک با توکن جدید ناموفق بود.');
                    } else {
                        $hook = ybf_telegram('deleteWebhook', ['drop_pending_updates' => false], $token);
                        if (empty($hook['ok']) && stripos((string) ($hook['description'] ?? ''), 'webhook is not set') === false) {
                            throw new RuntimeException('تأیید وضعیت توقف با توکن جدید ناموفق بود.');
                        }
                    }
                }
                $pdo->commit();
            } catch (Throwable $recoverError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $recoverError;
            }
            $result = ['bot_id' => $validatedBotId, 'username' => $username, 'status' => $instanceStatus, 'recovered' => true, 'deletion_retry_required' => $instanceStatus === 'deleting'];
        } elseif ($action === 'provision') {
            $result = yazid_factory_standalone_create($pdo, (string) $decoded['bot_token'], $customerId);
        } elseif ($action === 'web_credentials_reset') {
            $result = yazid_factory_standalone_reset_web_credentials($pdo, (string) $decoded['bot_id'], $customerId);
        } elseif ($action === 'primary_web_credentials_reset') {
            $admin = $pdo->prepare("SELECT rule FROM admin WHERE id_admin = ? LIMIT 1");
            $admin->execute([(int) $customerId]);
            if ((string) $admin->fetchColumn() !== 'administrator') {
                throw new RuntimeException('دسترسی مدیر اصلی به ربات مرکزی تأیید نشد.');
            }
            $identity = ybf_telegram('getMe', [], (string) $APIKEY);
            if (empty($identity['ok']) || empty($identity['result']['id']) || empty($identity['result']['username'])) {
                throw new RuntimeException('هویت ربات اصلی از تلگرام دریافت نشد.');
            }
            $username = preg_replace('/[^A-Za-z0-9_]/', '', (string) $identity['result']['username']);
            if ($username === '' || (isset($usernamebot) && (string) $usernamebot !== '' && strcasecmp($username, (string) $usernamebot) !== 0)) {
                throw new RuntimeException('هویت ربات تلگرام با تنظیمات ربات اصلی YAZID یکسان نیست.');
            }
            $credentials = yazid_factory_reset_existing_web_credentials($pdo, $customerId);
            $result = [
                'bot_id' => (string) $identity['result']['id'],
                'username' => $username,
                'web_panel_url' => 'https://' . (string) $domainhosts . '/panel/login.php',
            ] + $credentials;
        } elseif (in_array($action, ['token_rotate', 'admin_change', 'transfer'], true)) {
            $botId = (string) $decoded['bot_id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
            [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
            if ($runtimeType !== 'standalone' || !in_array((string) ($instance['status'] ?? ''), ['active', 'paused'], true)) {
                throw new RuntimeException('این عملیات فقط برای ربات اختصاصی فعال یا متوقف‌شده مجاز است.');
            }

            if ($action === 'token_rotate') {
                $newToken = (string) $decoded['bot_token'];
                $identity = ybf_telegram('getMe', [], $newToken);
                if (empty($identity['ok']) || (string) ($identity['result']['id'] ?? '') !== $validatedBotId) {
                    throw new RuntimeException('توکن جدید متعلق به همین ربات نیست یا توسط تلگرام تأیید نشد.');
                }
                $newUsername = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($identity['result']['username'] ?? ''));
                if ($newUsername === '') throw new RuntimeException('نام کاربری ربات از تلگرام دریافت نشد.');
                $hookUrl = 'https://' . $domainhosts . '/' . $folder . '/index.php?secret=' . (string) $instance['webhook_secret'];
                $encryptedNewToken = ybf_encrypt($newToken);
                $pdo->beginTransaction();
                try {
                    $saveToken = $pdo->prepare('UPDATE yazidbot.yazid_bot_instances SET token_cipher = ?, bot_username = ? WHERE bot_id = ? AND admin_id = ?');
                    $saveToken->execute([$encryptedNewToken, $newUsername, (int) $validatedBotId, $customerId]);
                    if ($saveToken->rowCount() !== 1) throw new RuntimeException('ذخیره توکن جدید در Suite ناموفق بود.');
                    if ((string) $instance['status'] === 'active') {
                        $hook = ybf_telegram('setWebhook', ['url' => $hookUrl], $newToken);
                        if (empty($hook['ok'])) throw new RuntimeException('ثبت وب‌هوک با توکن جدید ناموفق بود.');
                    } else {
                        $hook = ybf_telegram('deleteWebhook', ['drop_pending_updates' => false], $newToken);
                        if (empty($hook['ok']) && stripos((string) ($hook['description'] ?? ''), 'webhook is not set') === false) {
                            throw new RuntimeException('تأیید وضعیت توقف با توکن جدید ناموفق بود.');
                        }
                    }
                    $pdo->commit();
                } catch (Throwable $tokenError) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $tokenError;
                }
                $result = ['bot_id' => $validatedBotId, 'username' => $newUsername, 'status' => (string) $instance['status'], 'token_rotated' => true];
            } elseif ($action === 'admin_change') {
                $newAdmin = (string) $decoded['new_admin_telegram_id'];
                $childPdo = yazid_factory_open_child_pdo(dirname(__DIR__) . '/' . $folder . '/config.php');
                $exists = $childPdo->prepare('SELECT COUNT(*) FROM admin WHERE id_admin = ?');
                $exists->execute([(int) $newAdmin]);
                if ((int) $exists->fetchColumn() > 0) {
                    // Recovery may be retried with the manager ID already configured.
                    $result = ['bot_id' => $validatedBotId, 'new_admin_telegram_id' => $newAdmin, 'admin_changed' => false, 'already_configured' => true];
                } else {
                    $change = $childPdo->prepare('UPDATE admin SET id_admin = ? WHERE id_admin = ?');
                $change->execute([(int) $newAdmin, (int) $customerId]);
                    if ($change->rowCount() !== 1) throw new RuntimeException('مدیر فعلی در دیتابیس اختصاصی ربات پیدا نشد؛ تغییری اعمال نشد.');
                    $result = ['bot_id' => $validatedBotId, 'new_admin_telegram_id' => $newAdmin, 'admin_changed' => true];
                }
            } else {
                $newOwner = (string) $decoded['new_owner_telegram_id'];
                $childPdo = yazid_factory_open_child_pdo(dirname(__DIR__) . '/' . $folder . '/config.php');
                $pdo->beginTransaction();
                $childPdo->beginTransaction();
                try {
                    $exists = $childPdo->prepare('SELECT COUNT(*) FROM admin WHERE id_admin = ?');
                    $exists->execute([(int) $newOwner]);
                    if ((int) $exists->fetchColumn() > 0) throw new RuntimeException('مالک جدید از قبل در فهرست مدیران ربات وجود دارد.');
                    $adminChange = $childPdo->prepare('UPDATE admin SET id_admin = ? WHERE id_admin = ?');
                    $adminChange->execute([(int) $newOwner, (int) $customerId]);
                    if ($adminChange->rowCount() !== 1) throw new RuntimeException('مدیر فعلی در دیتابیس اختصاصی ربات پیدا نشد.');
                    $change = $pdo->prepare('UPDATE yazidbot.yazid_bot_instances SET admin_id = ? WHERE bot_id = ? AND admin_id = ?');
                    $change->execute([$newOwner, (int) $validatedBotId, $customerId]);
                    if ($change->rowCount() !== 1) throw new RuntimeException('انتقال مالکیت در Suite ثبت نشد.');
                    $childPdo->commit();
                    $pdo->commit();
                } catch (Throwable $transferError) {
                    if ($childPdo->inTransaction()) $childPdo->rollBack();
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $transferError;
                }
                $result = ['bot_id' => $validatedBotId, 'new_owner_telegram_id' => $newOwner, 'transferred' => true];
            }
        } elseif ($action === 'backup_sql_export_orphan') {
            $botId = (string) $decoded['bot_id'];
            $adminId = $customerId;
            $root = dirname(__DIR__);
            $botsRoot = realpath($root . '/bots');
            $target = $root . '/bots/y' . $botId;
            if ($botsRoot === false || is_link($target) || !is_dir($target)
                || realpath($target) !== $botsRoot . '/y' . $botId
                || !is_file($target . '/config.php') || is_link($target . '/config.php')) {
                throw new RuntimeException('مسیر ربات برای بکاپ امن نیست.');
            }
            $childPdo = yazid_factory_open_child_pdo($target . '/config.php');
            $ownerCheck = $childPdo->prepare("SELECT COUNT(*) FROM admin WHERE id_admin = ? AND rule = 'administrator'");
            $ownerCheck->execute([(int) $adminId]);
            if ((int) $ownerCheck->fetchColumn() !== 1) {
                throw new RuntimeException('مالکیت ربات در دیتابیس اختصاصی تأیید نشد.');
            }
            $backupId = bin2hex(random_bytes(16));
            $dump = '/var/lib/yazid-factory/backups/dump-' . $botId . '-' . $backupId . '.sql';
            try {
                ybf_db_helper(['action' => 'backup_dump_orphan', 'bot_id' => $botId,
                    'admin_id' => $adminId, 'backup_id' => $backupId]);
                if (is_link($dump) || !is_file($dump)) {
                    throw new RuntimeException('فایل SQL دیتابیس ساخته نشد.');
                }
                $size = filesize($dump);
                if (!is_int($size) || $size < 20 || $size > 48 * 1024 * 1024) {
                    throw new RuntimeException('حجم فایل SQL برای ارسال تلگرام معتبر نیست.');
                }
                $sql = file_get_contents($dump);
                if (!is_string($sql) || strlen($sql) !== $size) {
                    throw new RuntimeException('خواندن کامل فایل SQL ناموفق بود.');
                }
                $result = ['bot_id' => $botId, 'file_name' => 'YAZID-' . $botId . '-' . gmdate('Ymd-His') . '.sql',
                    'file_size' => $size, 'sha256' => hash('sha256', $sql), 'file_base64' => base64_encode($sql)];
            } finally {
                if (is_file($dump) && !is_link($dump)) @unlink($dump);
            }
        } elseif ($action === 'orphan_delete') {
            $botId = (string) $decoded['bot_id'];
            $adminId = $customerId;
            $registeredCheck = $pdo->prepare('SELECT COUNT(*) FROM yazidbot.yazid_bot_instances WHERE bot_id = ?');
            $registeredCheck->execute([(int) $botId]);
            if ((int) $registeredCheck->fetchColumn() !== 0) {
                throw new RuntimeException('این ربات رکورد مرکزی دارد؛ مسیر حذف عادی باید استفاده شود.');
            }
            $root = dirname(__DIR__);
            $botsRoot = realpath($root . '/bots');
            $target = $root . '/bots/y' . $botId;
            if ($botsRoot === false || is_link($target) || !is_dir($target)
                || realpath($target) !== $botsRoot . '/y' . $botId
                || !is_file($target . '/config.php') || is_link($target . '/config.php')) {
                throw new RuntimeException('مسیر ربات برای حذف امن نیست.');
            }
            $childPdo = yazid_factory_open_child_pdo($target . '/config.php');
            $ownerCheck = $childPdo->prepare("SELECT COUNT(*) FROM admin WHERE id_admin = ? AND rule = 'administrator'");
            $ownerCheck->execute([(int) $adminId]);
            if ((int) $ownerCheck->fetchColumn() !== 1) {
                throw new RuntimeException('مالکیت ربات برای حذف تأیید نشد.');
            }
            ybf_db_helper(['action' => 'delete_orphan', 'bot_id' => $botId, 'admin_id' => $adminId]);
            ybf_remove_tree($target);
            $result = ['bot_id' => $botId, 'deleted' => true, 'orphan' => true];
        } elseif (str_starts_with($action, 'backup_')) {
            $botId = (string) $decoded['bot_id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
            yazid_factory_backup_validate_instance($pdo, $botId, $customerId);
            if ($action === 'backup_sql_export') {
                $result = yazid_factory_backup_export_sql($pdo, $instance);
            } elseif ($action === 'backup_create') {
                $result = yazid_factory_backup_create($pdo, $instance, (string) $APIKEY);
            } elseif ($action === 'backup_create_expiry') {
                $result = yazid_factory_backup_create($pdo, $instance, (string) $APIKEY, true);
            } elseif ($action === 'backup_list') {
                $result = ['items' => yazid_factory_backup_list($pdo, $botId, $customerId)];
            } elseif ($action === 'backup_download') {
                $result = yazid_factory_backup_download($pdo, $botId, $customerId, (string) $decoded['backup_id']);
            } elseif ($action === 'backup_import') {
                $result = yazid_factory_backup_import_file(
                    $pdo, $instance, (string) $decoded['file_name'],
                    (string) $decoded['file_base64']
                );
            } elseif ($action === 'backup_restore') {
                $result = yazid_factory_backup_restore($pdo, $instance, (string) $decoded['backup_id'], (string) $APIKEY);
            } elseif ($action === 'backup_reset') {
                $result = yazid_factory_backup_reset($pdo, $instance, (string) $APIKEY);
            } else {
                yazid_factory_backup_delete($pdo, $botId, $customerId, (string) $decoded['backup_id']);
                $result = ['backup_id' => (string) $decoded['backup_id'], 'deleted' => true];
            }
        } elseif ($action === 'settings_update') {
            $botId = (string) $decoded['bot_id'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
            [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
            if ($runtimeType !== 'standalone' || $validatedBotId !== $botId) {
                throw new RuntimeException('تنظیمات فقط برای ربات اختصاصی مجاز است.');
            }
            if (!in_array((string) ($instance['status'] ?? ''), ['active', 'paused'], true)) {
                throw new RuntimeException('وضعیت فعلی ربات اجازه ویرایش تنظیمات را نمی‌دهد.');
            }
            $childConfig = dirname(__DIR__) . '/' . $folder . '/config.php';
            $childPdo = yazid_factory_open_child_pdo($childConfig);
            $allowedSettings = ['text_edit', 'button_styles', 'premium_emoji_map', 'button_icons'];
            $saved = [];
            $childPdo->beginTransaction();
            try {
                foreach ($decoded['settings'] as $name => $incoming) {
                    if (!in_array($name, $allowedSettings, true) || !is_array($incoming)) {
                        throw new RuntimeException('کلید تنظیمات مجاز نیست.');
                    }
                    $read = $childPdo->prepare("SELECT value FROM config WHERE scope = 'setting' AND name = ? LIMIT 1");
                    $read->execute([$name]);
                    $rawCurrent = $read->fetchColumn();
                    $current = is_string($rawCurrent) ? json_decode($rawCurrent, true) : [];
                    if (!is_array($current)) $current = [];
                    if ($name === 'premium_emoji_map') {
                        foreach ($incoming as $item) {
                            if (!is_array($item)
                                || !is_string($item['emoji'] ?? null)
                                || !is_string($item['id'] ?? null)
                                || !preg_match('/^[0-9]{5,30}$/', $item['id'])
                                || mb_strlen($item['emoji'], 'UTF-8') > 12) {
                                throw new RuntimeException('قالب ایموجی پرمیوم معتبر نیست.');
                            }
                        }
                        $next = $incoming;
                    } elseif ($name === 'button_icons') {
                        foreach ($incoming as $buttonKey => $emojiId) {
                            if (!is_string($buttonKey) || $buttonKey === '' || strlen($buttonKey) > 191
                                || !preg_match('/^(?:keyboard|inline_keyboard):text:|^callback:|^url:|^webapp:/', $buttonKey)
                                || ($emojiId !== null && (!is_string($emojiId) || !preg_match('/^[0-9]{5,30}$/', $emojiId)))) {
                                throw new RuntimeException('شناسه ایموجی یکی از دکمه‌ها معتبر نیست.');
                            }
                            if ($emojiId === null) {
                                unset($current[$buttonKey]);
                            } else {
                                $current[$buttonKey] = $emojiId;
                            }
                        }
                        $next = $current;
                    } elseif ($name === 'button_styles') {
                        foreach ($incoming as $buttonKey => $style) {
                            if (!is_string($buttonKey) || strlen($buttonKey) > 191
                                || !in_array($style, ['default', 'primary', 'success', 'danger'], true)) {
                                throw new RuntimeException('رنگ یکی از دکمه‌ها معتبر نیست.');
                            }
                        }
                        $next = array_replace($current, $incoming);
                    } else {
                        $merge = static function (array $base, array $patch) use (&$merge): array {
                            foreach ($patch as $key => $value) {
                                if (!is_string($key) || $key === '' || strlen($key) > 100) {
                                    throw new RuntimeException('مسیر یکی از متن‌ها معتبر نیست.');
                                }
                                if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                                    $base[$key] = $merge($base[$key], $value);
                                } elseif (is_string($value) && mb_strlen($value, 'UTF-8') <= 3500) {
                                    $base[$key] = $value;
                                } else {
                                    throw new RuntimeException('مقدار یکی از متن‌ها معتبر نیست.');
                                }
                            }
                            return $base;
                        };
                        $next = $merge($current, $incoming);
                    }
                    $encoded = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $write = $childPdo->prepare("INSERT INTO config (scope, name, value) VALUES ('setting', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
                    $write->execute([$name, $encoded]);
                    $saved[] = $name;
                }
                $childPdo->commit();
            } catch (Throwable $error) {
                if ($childPdo->inTransaction()) $childPdo->rollBack();
                throw $error;
            }
            if (array_intersect(['premium_emoji_map', 'button_icons'], $saved)) {
                // A previous permission failure is cached per child bot. A new
                // owner-supplied emoji map must be retried immediately.
                $emojiCache = dirname(__DIR__) . '/' . $folder . '/storage/cache/custom_emoji_v3.json';
                if (is_file($emojiCache)) @unlink($emojiCache);
            }
            $result = ['bot_id' => $validatedBotId, 'settings_saved' => $saved, 'status' => (string) $instance['status']];
        } else {
            $botId = (string) $decoded['bot_id'];
            $operation = (string) $decoded['operation'];
            $find = $pdo->prepare('SELECT * FROM yazidbot.yazid_bot_instances WHERE bot_id = ? AND admin_id = ? LIMIT 1');
            $find->execute([(int) $botId, $customerId]);
            $instance = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($instance)) {
                // Deletion is idempotent: a previous attempt or a manual Suite-side
                // deletion may already have removed the instance. Report success so
                // Factory can finish purging its expired-trial record.
                if ($operation !== 'delete') {
                    throw new RuntimeException('ربات متعلق به این حساب نیست یا پیدا نشد.');
                }
                $result = ['bot_id' => $botId, 'operation' => 'delete', 'status' => 'already_deleted'];
            } else {
                [$validatedBotId, $folder, $dbName, $runtimeType] = yazid_factory_admin_validate_row($instance);
                if ($runtimeType !== 'standalone') throw new RuntimeException('این عملیات فقط برای ربات اختصاصی مجاز است.');
                $instanceStatus = (string) ($instance['status'] ?? '');
                if (!in_array($instanceStatus, ['active', 'paused'], true)
                    && !($operation === 'delete' && $instanceStatus === 'deleting')) {
                    throw new RuntimeException('وضعیت فعلی ربات اجازه این عملیات را نمی‌دهد.');
                }
                $botToken = yazid_factory_admin_decrypt_token((string) $instance['token_cipher'], (string) $APIKEY);
                $hookUrl = 'https://' . $domainhosts . '/' . $folder . '/index.php?secret=' . (string) $instance['webhook_secret'];

                if ($operation === 'pause') {
                    $hook = ybf_telegram('deleteWebhook', ['drop_pending_updates' => false], $botToken);
                    if (empty($hook['ok']) && stripos((string) ($hook['description'] ?? ''), 'webhook is not set') === false) {
                        throw new RuntimeException('توقف وب‌هوک ربات ناموفق بود.');
                    }
                    $pdo->prepare("UPDATE yazidbot.yazid_bot_instances SET status = 'paused' WHERE bot_id = ? AND admin_id = ?")
                        ->execute([(int) $validatedBotId, $customerId]);
                } elseif ($operation === 'resume' || $operation === 'restart') {
                    if ($operation === 'restart') {
                        ybf_telegram('deleteWebhook', ['drop_pending_updates' => false], $botToken);
                    }
                    $hook = ybf_telegram('setWebhook', ['url' => $hookUrl], $botToken);
                    if (empty($hook['ok'])) throw new RuntimeException('فعال‌سازی وب‌هوک ربات ناموفق بود.');
                    $pdo->prepare("UPDATE yazidbot.yazid_bot_instances SET status = 'active' WHERE bot_id = ? AND admin_id = ?")
                        ->execute([(int) $validatedBotId, $customerId]);
                } else {
                    yazid_factory_admin_delete($pdo, $instance, (string) $APIKEY);
                }
                $result = ['bot_id' => $validatedBotId, 'operation' => $operation, 'status' => $operation === 'delete' ? 'deleted' : ($operation === 'pause' ? 'paused' : 'active')];
            }
        }

        $response = ['ok' => true, 'instance' => $result];
        $cachedResponse = $response;
        if (isset($cachedResponse['instance']['web_password'])) {
            $cachedResponse['instance']['web_password_cipher'] = ybf_encrypt((string) $cachedResponse['instance']['web_password']);
            unset($cachedResponse['instance']['web_password']);
        }
        $save = $pdo->prepare("UPDATE yazid_factory_bridge_requests SET status = 'completed', response_json = ? WHERE idempotency_key = ?");
        $save->execute([json_encode($cachedResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $idempotencyKey]);
        if ($backupLockHeld) $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$backupLockName]);
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        yazid_bridge_reply(201, $response);
    } catch (Throwable $error) {
        $logAction = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($action ?? 'unknown'));
        error_log('YAZID Factory bridge action failed [action=' . ($logAction !== '' ? $logAction : 'unknown') . ']: ' . $error->getMessage());
        // Expose only the known missing-instance signal so Factory can safely
        // fall back from archived-instance recovery to fresh provisioning.
        // Keep every other internal exception behind the generic public message.
        $recoverMissing = ($action === 'recover'
            && str_contains($error->getMessage(), 'رباتی با این توکن برای حساب شما در Suite پیدا نشد'));
        $safe = [
            'ok' => false,
            'error' => $recoverMissing ? 'instance_not_found' : 'operation_failed',
            'message' => $recoverMissing
                ? $error->getMessage()
                : 'عملیات انجام نشد؛ گزارش خطا در سرور ثبت شد.',
        ];
        $save = $pdo->prepare("UPDATE yazid_factory_bridge_requests SET status = 'failed', response_json = ? WHERE idempotency_key = ?");
        $save->execute([json_encode($safe, JSON_UNESCAPED_UNICODE), $idempotencyKey]);
        if ($backupLockHeld) $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$backupLockName]);
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        yazid_bridge_reply(422, $safe);
    }
} catch (Throwable $error) {
    error_log('YAZID Factory bridge error: ' . $error->getMessage());
    yazid_bridge_fail(500, 'bridge_error', 'The YAZID bridge could not process this request.');
}
