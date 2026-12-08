<?php
declare(strict_types=1);

function yazid_manual_store_categories(PDO $pdo, string $botToken, bool $activeOnly = true): array
{
    $sql = 'SELECT * FROM manual_store_categories WHERE bot_token = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$botToken]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function yazid_manual_store_products(PDO $pdo, string $botToken, int $categoryId, bool $activeOnly = true): array
{
    $sql = 'SELECT p.*, (SELECT COUNT(*) FROM manual_store_inventory i WHERE i.bot_token = p.bot_token AND i.product_id = p.id AND i.status = \'available\') AS stock_count
            FROM manual_store_products p
            INNER JOIN manual_store_categories c ON c.id = p.category_id AND c.bot_token = p.bot_token
            WHERE p.bot_token = ? AND p.category_id = ? AND c.is_active = 1'
        . ($activeOnly ? ' AND p.is_active = 1' : '') . ' ORDER BY p.sort_order, p.id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$botToken, $categoryId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function yazid_manual_store_product(PDO $pdo, string $botToken, int $productId): ?array
{
    $stmt = $pdo->prepare('SELECT p.*, c.title AS category_title,
        (SELECT COUNT(*) FROM manual_store_inventory i WHERE i.bot_token = p.bot_token AND i.product_id = p.id AND i.status = \'available\') AS stock_count
        FROM manual_store_products p
        INNER JOIN manual_store_categories c ON c.id = p.category_id AND c.bot_token = p.bot_token
        WHERE p.id = ? AND p.bot_token = ? AND p.is_active = 1 AND c.is_active = 1 LIMIT 1');
    $stmt->execute([$productId, $botToken]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function yazid_manual_store_orders(PDO $pdo, string $botToken, string $userId, int $limit = 10): array
{
    $limit = max(1, min(25, $limit));
    $stmt = $pdo->prepare('SELECT id, product_title, price, currency, status, created_at, delivered_at
        FROM manual_store_orders WHERE bot_token = ? AND user_id = ? ORDER BY id DESC LIMIT ' . $limit);
    $stmt->execute([$botToken, $userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function yazid_manual_store_purchase(PDO $pdo, string $botToken, string $userId, int $productId, int $updateId, bool $allowNullUserTenant = false): array
{
    if ($botToken === '' || $userId === '' || $productId <= 0) {
        throw new InvalidArgumentException('درخواست خرید فروشگاه معتبر نیست.');
    }
    if ($updateId > 0) {
        $existing = $pdo->prepare('SELECT id, status FROM manual_store_orders WHERE bot_token = ? AND telegram_update_id = ? LIMIT 1');
        $existing->execute([$botToken, $updateId]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) return ['duplicate' => true, 'order_id' => (int) $row['id'], 'status' => (string) $row['status']];
    }

    $walletHandle = null;
    $walletOriginal = null;
    $walletPath = null;
    $pdo->beginTransaction();
    try {
        $pendingStmt = $pdo->prepare("SELECT id, status FROM manual_store_orders
            WHERE bot_token = ? AND user_id = ? AND product_id = ? AND status IN ('pending', 'delivering')
            ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $pendingStmt->execute([$botToken, $userId, $productId]);
        $pendingOrder = $pendingStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($pendingOrder)) {
            $pdo->commit();
            return ['duplicate' => true, 'order_id' => (int) $pendingOrder['id'], 'status' => (string) $pendingOrder['status'], 'existing_pending' => true];
        }
        $productStmt = $pdo->prepare('SELECT p.* FROM manual_store_products p
            INNER JOIN manual_store_categories c ON c.id = p.category_id AND c.bot_token = p.bot_token
            WHERE p.id = ? AND p.bot_token = ? AND p.is_active = 1 AND c.is_active = 1 FOR UPDATE');
        $productStmt->execute([$productId, $botToken]);
        $product = $productStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($product)) throw new RuntimeException('این محصول در دسترس نیست یا غیرفعال شده است.');

        $price = (int) ($product['price'] ?? 0);
        $currency = (string) ($product['currency'] ?? 'TOMAN');
        $walletDebit = $currency === 'RIAL' ? (int) ceil($price / 10) : $price;
        if ($price <= 0 || $walletDebit <= 0 || !in_array($currency, ['TOMAN', 'RIAL'], true)) {
            throw new RuntimeException('قیمت یا واحد پول محصول معتبر نیست.');
        }

        $deliveryType = '';
        $payload = '';
        $fileName = null;
        $inventoryId = null;
        if (($product['delivery_mode'] ?? 'single') === 'shared') {
            $deliveryType = (string) ($product['shared_delivery_type'] ?? '');
            $payload = (string) ($product['shared_payload'] ?? '');
            $fileName = $product['shared_file_name'] ?? null;
        } else {
            $stockStmt = $pdo->prepare("SELECT * FROM manual_store_inventory
                WHERE bot_token = ? AND product_id = ? AND status = 'available'
                ORDER BY id LIMIT 1 FOR UPDATE");
            $stockStmt->execute([$botToken, $productId]);
            $stock = $stockStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($stock)) throw new RuntimeException('موجودی این محصول به پایان رسیده است.');
            $deliveryType = (string) $stock['delivery_type'];
            $payload = (string) $stock['payload'];
            $fileName = $stock['file_name'] ?? null;
            $inventoryId = (int) $stock['id'];
        }
        if (!in_array($deliveryType, ['url', 'text', 'file'], true) || $payload === '') {
            throw new RuntimeException('اطلاعات تحویل این محصول ناقص است؛ خرید انجام نشد.');
        }

        $userSql = 'SELECT id, Balance, agent, maxbuyagent, bottype FROM user WHERE id = ? AND (bottype = ?' . ($allowNullUserTenant ? ' OR bottype IS NULL' : '') . ') FOR UPDATE';
        $userStmt = $pdo->prepare($userSql);
        $userStmt->execute([$userId, $botToken]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user)) throw new RuntimeException('حساب کاربری این ربات پیدا نشد.');
        $minimumBalance = ((string) ($user['agent'] ?? '') === 'n2' && (int) ($user['maxbuyagent'] ?? 0) > 0)
            ? -(int) $user['maxbuyagent'] : 0;
        $walletType = $allowNullUserTenant ? 'sql' : 'json';
        if ($walletType === 'sql') {
            $debitSql = 'UPDATE user SET Balance = Balance - ? WHERE id = ? AND (bottype = ? OR bottype IS NULL) AND Balance - ? >= ?';
            $debit = $pdo->prepare($debitSql);
            $debit->execute([$walletDebit, $userId, $botToken, $walletDebit, $minimumBalance]);
            if ($debit->rowCount() !== 1) throw new RuntimeException('موجودی کیف پول برای خرید این محصول کافی نیست.');
        } else {
            // Reseller customers use their established per-bot JSON wallet.
            $walletPath = 'data/' . $userId . '/' . $userId . '.json';
            $walletHandle = @fopen($walletPath, 'c+');
            if (!is_resource($walletHandle) || !flock($walletHandle, LOCK_EX)) {
                if (is_resource($walletHandle)) fclose($walletHandle);
                $walletHandle = null;
                throw new RuntimeException('فایل کیف پول کاربر در دسترس نیست.');
            }
            rewind($walletHandle);
            $walletOriginal = stream_get_contents($walletHandle);
            $walletData = json_decode((string) $walletOriginal, true);
            if (!is_array($walletData) || !array_key_exists('Balance', $walletData)) {
                throw new RuntimeException('ساختار کیف پول کاربر معتبر نیست.');
            }
            $walletBalance = (int) $walletData['Balance'];
            if ($walletBalance - $walletDebit < $minimumBalance) throw new RuntimeException('موجودی کیف پول برای خرید این محصول کافی نیست.');
            $walletData['Balance'] = $walletBalance - $walletDebit;
            $walletEncoded = json_encode($walletData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($walletEncoded)) throw new RuntimeException('ذخیره موجودی کیف پول ناموفق بود.');
            rewind($walletHandle);
            if (!ftruncate($walletHandle, 0) || fwrite($walletHandle, $walletEncoded) === false || !fflush($walletHandle)) {
                throw new RuntimeException('ذخیره موجودی کیف پول ناموفق بود.');
            }
        }

        $orderStmt = $pdo->prepare('INSERT INTO manual_store_orders
            (bot_token, telegram_update_id, user_id, user_bottype, wallet_type, product_id, product_title, price, wallet_debit, currency, inventory_id, delivery_type, delivery_payload, file_name, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\')');
        $orderStmt->execute([
            $botToken, $updateId > 0 ? $updateId : null, $userId, $user['bottype'] !== null ? (string) $user['bottype'] : null, $walletType, $productId,
            (string) $product['title'], $price, $walletDebit, $currency, $inventoryId, $deliveryType, $payload, $fileName,
        ]);
        $orderId = (int) $pdo->lastInsertId();

        if ($inventoryId !== null) {
            $reserve = $pdo->prepare("UPDATE manual_store_inventory SET status = 'reserved', order_id = ? WHERE id = ? AND bot_token = ? AND status = 'available'");
            $reserve->execute([$orderId, $inventoryId, $botToken]);
            if ($reserve->rowCount() !== 1) throw new RuntimeException('رزرو موجودی ناموفق بود؛ دوباره تلاش کن.');
        }
        $pdo->commit();
        if (is_resource($walletHandle)) { flock($walletHandle, LOCK_UN); fclose($walletHandle); $walletHandle = null; }
        return ['duplicate' => false, 'order_id' => $orderId, 'status' => 'pending', 'product_title' => (string) $product['title'], 'price' => $price, 'currency' => $currency];
    } catch (Throwable $e) {
        if (is_resource($walletHandle)) {
            if (is_string($walletOriginal)) {
                rewind($walletHandle);
                ftruncate($walletHandle, 0);
                fwrite($walletHandle, $walletOriginal);
                fflush($walletHandle);
            }
            flock($walletHandle, LOCK_UN);
            fclose($walletHandle);
        }
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($updateId > 0) {
            $existing = $pdo->prepare('SELECT id, status FROM manual_store_orders WHERE bot_token = ? AND telegram_update_id = ? LIMIT 1');
            $existing->execute([$botToken, $updateId]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) return ['duplicate' => true, 'order_id' => (int) $row['id'], 'status' => (string) $row['status']];
        }
        throw $e;
    }
}

/**
 * Deliver a committed order and compensate the wallet/stock if Telegram rejects it.
 * The callback must return ['ok' => bool].
 */
function yazid_manual_store_finish_purchase(PDO $pdo, string $botToken, int $orderId, callable $deliver): array
{
    $walletHandle = null;
    $walletOriginal = null;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM manual_store_orders WHERE id = ? AND bot_token = ? FOR UPDATE");
        $stmt->execute([$orderId, $botToken]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order)) throw new RuntimeException('سفارش فروشگاه پیدا نشد.');
        if (($order['status'] ?? '') === 'delivered') {
            $pdo->commit();
            return ['ok' => true, 'duplicate' => true, 'order' => $order];
        }
        if (($order['status'] ?? '') === 'refunded') {
            $pdo->commit();
            return ['ok' => false, 'duplicate' => true, 'refunded' => true, 'status' => 'refunded', 'order' => $order];
        }
        if (!in_array((string) ($order['status'] ?? ''), ['pending', 'delivering'], true)) {
            $pdo->commit();
            return ['ok' => false, 'duplicate' => true, 'status' => (string) $order['status'], 'order' => $order];
        }
        $claim = $pdo->prepare("UPDATE manual_store_orders
            SET status = 'delivering', delivery_started_at = CURRENT_TIMESTAMP
            WHERE id = ? AND bot_token = ?
              AND (status = 'pending' OR (status = 'delivering' AND (delivery_started_at IS NULL OR delivery_started_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 120 SECOND))))");
        $claim->execute([$orderId, $botToken]);
        if ($claim->rowCount() !== 1) {
            $pdo->commit();
            return ['ok' => false, 'busy' => true, 'status' => 'delivering', 'order' => $order];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    try {
        $result = $deliver($order);
        $delivered = is_array($result) && !empty($result['ok']);
    } catch (Throwable $e) {
        error_log('YAZID manual store delivery failed: ' . $e->getMessage());
        $delivered = false;
    }

    $pdo->beginTransaction();
    try {
        if ($delivered) {
            $finish = $pdo->prepare("UPDATE manual_store_orders SET status = 'delivered', delivered_at = CURRENT_TIMESTAMP WHERE id = ? AND bot_token = ? AND status = 'delivering'");
            $finish->execute([$orderId, $botToken]);
            if ($finish->rowCount() !== 1) throw new RuntimeException('ثبت وضعیت تحویل سفارش ناموفق بود.');
            if (!empty($order['inventory_id'])) {
                $sold = $pdo->prepare("UPDATE manual_store_inventory SET status = 'sold' WHERE id = ? AND bot_token = ? AND order_id = ? AND status = 'reserved'");
                $sold->execute([(int) $order['inventory_id'], $botToken, $orderId]);
                if ($sold->rowCount() !== 1) throw new RuntimeException('ثبت فروش موجودی ناموفق بود.');
            }
        } else {
            if (($order['wallet_type'] ?? 'sql') === 'json') {
                $walletPath = 'data/' . (string) $order['user_id'] . '/' . (string) $order['user_id'] . '.json';
                $walletHandle = @fopen($walletPath, 'c+');
                if (!is_resource($walletHandle) || !flock($walletHandle, LOCK_EX)) {
                    if (is_resource($walletHandle)) fclose($walletHandle);
                    throw new RuntimeException('بازگرداندن موجودی کیف پول نمایندگی ناموفق بود.');
                }
                rewind($walletHandle);
                $walletOriginal = stream_get_contents($walletHandle);
                $walletData = json_decode((string) $walletOriginal, true);
                if (!is_array($walletData) || !array_key_exists('Balance', $walletData)) {
                    throw new RuntimeException('فایل کیف پول برای بازپرداخت معتبر نیست.');
                }
                $walletData['Balance'] = (int) $walletData['Balance'] + (int) ($order['wallet_debit'] ?? $order['price']);
                $walletEncoded = json_encode($walletData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                rewind($walletHandle);
                if (!is_string($walletEncoded) || !ftruncate($walletHandle, 0) || fwrite($walletHandle, $walletEncoded) === false || !fflush($walletHandle)) {
                    throw new RuntimeException('ذخیره بازپرداخت کیف پول ناموفق بود.');
                }
            } else {
                $refund = $pdo->prepare('UPDATE user SET Balance = Balance + ? WHERE id = ? AND ((bottype = ?) OR (bottype IS NULL AND ? IS NULL))');
                $refund->execute([(int) ($order['wallet_debit'] ?? $order['price']), (string) $order['user_id'], $order['user_bottype'], $order['user_bottype']]);
                if ($refund->rowCount() !== 1) throw new RuntimeException('بازگرداندن موجودی کیف پول ناموفق بود.');
            }
            $refunded = $pdo->prepare("UPDATE manual_store_orders SET status = 'refunded' WHERE id = ? AND bot_token = ? AND status = 'delivering'");
            $refunded->execute([$orderId, $botToken]);
            if ($refunded->rowCount() !== 1) throw new RuntimeException('ثبت بازپرداخت سفارش ناموفق بود.');
            if (!empty($order['inventory_id'])) {
                $released = $pdo->prepare("UPDATE manual_store_inventory SET status = 'available', order_id = NULL WHERE id = ? AND bot_token = ? AND order_id = ? AND status = 'reserved'");
                $released->execute([(int) $order['inventory_id'], $botToken, $orderId]);
                if ($released->rowCount() !== 1) throw new RuntimeException('آزادسازی موجودی پس از بازپرداخت ناموفق بود.');
            }
        }
        $pdo->commit();
        if (is_resource($walletHandle)) { flock($walletHandle, LOCK_UN); fclose($walletHandle); $walletHandle = null; }
    } catch (Throwable $e) {
        if (is_resource($walletHandle)) {
            if (is_string($walletOriginal)) {
                rewind($walletHandle); ftruncate($walletHandle, 0); fwrite($walletHandle, $walletOriginal); fflush($walletHandle);
            }
            flock($walletHandle, LOCK_UN); fclose($walletHandle);
        }
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('YAZID manual store order settlement failed: ' . $e->getMessage());
        throw new RuntimeException('تحویل/تسویه سفارش کامل نشد؛ سفارش در گزارش خطا باقی ماند.', 0, $e);
    }
    return ['ok' => $delivered, 'refunded' => !$delivered, 'order' => $order];
}

function yazid_manual_store_send_telegram(array $order, int $chatId): array
{
    $type = (string) ($order['delivery_type'] ?? '');
    $payload = (string) ($order['delivery_payload'] ?? '');
    if ($payload === '') return ['ok' => false];
    if ($type === 'file') {
        $fileName = basename((string) ($order['file_name'] ?? 'manual-config.conf'));
        if (!preg_match('/^[A-Za-z0-9._-]{1,120}$/', $fileName)
            || !preg_match('/\.(conf|ovpn|txt)$/i', $fileName)
            || strlen($payload) > 1572864) {
            return ['ok' => false, 'description' => 'Invalid or oversized delivery file'];
        }
        $tempPath = tempnam(sys_get_temp_dir(), 'yazid-store-');
        if ($tempPath === false) return ['ok' => false];
        try {
            if (file_put_contents($tempPath, $payload, LOCK_EX) === false) return ['ok' => false];
            $safeCaption = '✅ سفارش ' . (int) $order['id'] . ' · ' . htmlspecialchars((string) $order['product_title'], ENT_QUOTES, 'UTF-8');
            return sendDocument($chatId, $tempPath, $safeCaption);
        } finally {
            @unlink($tempPath);
        }
    }
    $safePayload = htmlspecialchars($payload, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $caption = $type === 'url' ? '🔗 لینک تحویل سفارش:' : '📦 اطلاعات تحویل سفارش:';
    return sendmessage($chatId, $caption . "\n<code>" . $safePayload . '</code>', null, 'HTML');
}

/** Atomically adjust the legacy per-reseller JSON wallet while cooperating with the storefront lock. */
function yazid_manual_store_update_json_wallet(string $userId, int $delta, ?int $minimumBalance = null): int
{
    if (!preg_match('/^[1-9][0-9]{4,19}$/', $userId)) throw new InvalidArgumentException('شناسه کیف پول معتبر نیست.');
    $path = 'data/' . $userId . '/' . $userId . '.json';
    $handle = @fopen($path, 'c+');
    if (!is_resource($handle) || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) fclose($handle);
        throw new RuntimeException('فایل کیف پول کاربر در دسترس نیست.');
    }
    try {
        rewind($handle);
        $raw = stream_get_contents($handle);
        $wallet = json_decode((string) $raw, true);
        if (!is_array($wallet) || !array_key_exists('Balance', $wallet)) {
            throw new RuntimeException('ساختار کیف پول کاربر معتبر نیست.');
        }
        $newBalance = (int) $wallet['Balance'] + $delta;
        if ($minimumBalance !== null && $newBalance < $minimumBalance) {
            throw new RuntimeException('موجودی کیف پول کافی نیست.');
        }
        $wallet['Balance'] = $newBalance;
        $encoded = json_encode($wallet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) throw new RuntimeException('رمزگذاری کیف پول ناموفق بود.');
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $encoded) === false || !fflush($handle)) {
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string) $raw);
            fflush($handle);
            throw new RuntimeException('ذخیره کیف پول ناموفق بود.');
        }
        return $newBalance;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function yazid_manual_store_wallet_balance(PDO $pdo, string $botToken, string $userId, bool $allowNullUserTenant = false): int
{
    if ($allowNullUserTenant) {
        $stmt = $pdo->prepare('SELECT Balance FROM user WHERE id = ? AND (bottype = ? OR bottype IS NULL) LIMIT 1');
        $stmt->execute([$userId, $botToken]);
        $value = $stmt->fetchColumn();
        return $value === false ? 0 : (int) $value;
    }
    $path = 'data/' . $userId . '/' . $userId . '.json';
    $handle = @fopen($path, 'r');
    if (!is_resource($handle)) return 0;
    try {
        if (!flock($handle, LOCK_SH)) return 0;
        $wallet = json_decode((string) stream_get_contents($handle), true);
        return is_array($wallet) ? (int) ($wallet['Balance'] ?? 0) : 0;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
