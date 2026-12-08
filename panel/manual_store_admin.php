<?php
declare(strict_types=1);

require_once __DIR__ . '/manual_store_lib.php';

function yazid_manual_store_admin_keyboard(): string
{
    return json_encode(['inline_keyboard' => [
        [['text' => '➕ افزودن دسته‌بندی', 'callback_data' => 'manual_store_admin_add_category']],
        [['text' => '📂 مدیریت دسته‌بندی‌ها', 'callback_data' => 'manual_store_admin_categories']],
        [['text' => '➕ افزودن محصول', 'callback_data' => 'manual_store_admin_add_product']],
        [['text' => '🛍 مدیریت محصولات', 'callback_data' => 'manual_store_admin_products']],
        [['text' => '📦 افزودن موجودی محصول', 'callback_data' => 'manual_store_admin_stock']],
    ]], JSON_UNESCAPED_UNICODE);
}

function yazid_manual_store_admin_file_payload(array $update, string $botToken): ?array
{
    $document = $update['message']['document'] ?? null;
    if (!is_array($document) || empty($document['file_id'])) return null;
    $name = basename((string) ($document['file_name'] ?? 'manual-config.conf'));
    if (!preg_match('/^[A-Za-z0-9._-]{1,120}$/', $name) || !preg_match('/\.(conf|ovpn|txt)$/i', $name)) {
        throw new RuntimeException('فقط فایل‌های .conf، .ovpn و .txt پذیرفته می‌شوند.');
    }
    if ((int) ($document['file_size'] ?? 0) > 1572864) throw new RuntimeException('حداکثر حجم فایل ۱.۵ مگابایت است.');
    $fileInfo = telegram('getFile', ['file_id' => (string) $document['file_id']], $botToken);
    $remotePath = (string) ($fileInfo['result']['file_path'] ?? '');
    if (empty($fileInfo['ok']) || $remotePath === '' || str_contains($remotePath, '..')) {
        throw new RuntimeException('دریافت فایل از تلگرام ناموفق بود.');
    }
    $ch = curl_init('https://api.telegram.org/file/bot' . $botToken . '/' . $remotePath);
    if ($ch === false) throw new RuntimeException('اتصال دریافت فایل آغاز نشد.');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]);
    $content = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($content) || $status !== 200 || $content === '' || strlen($content) > 1572864) {
        throw new RuntimeException('فایل خالی، بزرگ یا غیرقابل دریافت است.');
    }
    return ['type' => 'file', 'payload' => $content, 'file_name' => $name, 'mime_type' => 'application/octet-stream'];
}

function yazid_manual_store_admin_handle(PDO $pdo, string $botToken, int $adminId, string $text, string $callbackData, int $messageId, array $update, array $user, string $keyboardAdmin): bool
{
    $stepName = (string) ($user['step'] ?? '');
    $state = json_decode((string) ($user['Processing_value'] ?? ''), true);
    if (!is_array($state)) $state = [];
    $isCallback = $callbackData !== '' && !empty($update['callback_query']['id']);
    if ($isCallback && str_starts_with($callbackData, 'manual_store_admin')) telegram('answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]);
    $reply = static function (string $message, ?array $markup = null) use ($adminId, $messageId, $isCallback): void {
        $json = $markup === null ? null : json_encode($markup, JSON_UNESCAPED_UNICODE);
        if ($isCallback && $messageId > 0) Editmessagetext($adminId, $messageId, $message, $json, 'HTML');
        else sendmessage($adminId, $message, $json, 'HTML');
    };
    $setStep = static function (string $step, array $payload = []) use ($adminId): void {
        update('user', 'Processing_value', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'id', $adminId);
        step($step, $adminId);
    };
    $finish = static function () use ($adminId): void {
        update('user', 'Processing_value', '0', 'id', $adminId);
        step('home', $adminId);
    };
    $menu = static function () use ($reply): void {
        $reply('🛍 <b>مدیریت فروشگاه دستی</b>\n\nدسته‌بندی، محصول و موجودی فروش را از این بخش مدیریت کن.', json_decode(yazid_manual_store_admin_keyboard(), true));
    };

    if ($text === '🛍 مدیریت فروشگاه دستی' || $callbackData === 'manual_store_admin') {
        step('home', $adminId);
        $menu();
        return true;
    }

    if ($callbackData === 'manual_store_admin_add_category') {
        $setStep('manual_store_category_title');
        $reply('✏️ نام دسته‌بندی جدید را بفرست (حداکثر ۱۲۰ کاراکتر).');
        return true;
    }
    if ($stepName === 'manual_store_category_title') {
        $title = trim($text);
        if ($title === '' || mb_strlen($title, 'UTF-8') > 120) {
            $reply('❌ نام دسته باید بین ۱ تا ۱۲۰ کاراکتر باشد.');
            return true;
        }
        $stmt = $pdo->prepare('INSERT INTO manual_store_categories (bot_token, title) VALUES (?, ?)');
        $stmt->execute([$botToken, $title]);
        step('home', $adminId);
        $reply('✅ دسته‌بندی ساخته شد.', json_decode(yazid_manual_store_admin_keyboard(), true));
        return true;
    }

    if ($callbackData === 'manual_store_admin_categories') {
        $rows = ['inline_keyboard' => []];
        foreach (yazid_manual_store_categories($pdo, $botToken, false) as $category) {
            $id = (int) $category['id'];
            $active = (int) $category['is_active'] === 1;
            $rows['inline_keyboard'][] = [['text' => ($active ? '🟢 ' : '⚫ ') . (string) $category['title'], 'callback_data' => 'manual_store_admin_category_' . $id]];
        }
        $rows['inline_keyboard'][] = [['text' => '↩️ منوی فروشگاه', 'callback_data' => 'manual_store_admin']];
        $reply('📂 <b>دسته‌بندی‌ها</b>\nبرای مدیریت هر دسته انتخابش کن:', $rows);
        return true;
    }
    if (preg_match('/^manual_store_admin_category_(\d+)$/', $callbackData, $m)) {
        $id = (int) $m[1];
        $stmt = $pdo->prepare('SELECT * FROM manual_store_categories WHERE id = ? AND bot_token = ? LIMIT 1');
        $stmt->execute([$id, $botToken]);
        $category = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$category) { $reply('❌ دسته پیدا نشد.'); return true; }
        $rows = ['inline_keyboard' => [
            [['text' => ((int) $category['is_active'] ? '⏸ غیرفعال‌کردن' : '▶️ فعال‌کردن'), 'callback_data' => 'manual_store_admin_category_toggle_' . $id]],
            [['text' => '✏️ تغییر نام', 'callback_data' => 'manual_store_admin_category_edit_' . $id]],
            [['text' => '🗑 حذف دسته', 'callback_data' => 'manual_store_admin_category_delete_' . $id]],
            [['text' => '🔙 فهرست دسته‌ها', 'callback_data' => 'manual_store_admin_categories']],
        ]];
        $reply('📂 <b>' . htmlspecialchars((string) $category['title'], ENT_QUOTES, 'UTF-8') . '</b>\nوضعیت: ' . ((int) $category['is_active'] ? 'فعال' : 'غیرفعال'), $rows);
        return true;
    }
    if (preg_match('/^manual_store_admin_category_toggle_(\d+)$/', $callbackData, $m)) {
        $pdo->prepare('UPDATE manual_store_categories SET is_active = 1 - is_active WHERE id = ? AND bot_token = ?')->execute([(int) $m[1], $botToken]);
        $reply('✅ وضعیت دسته‌بندی تغییر کرد.', ['inline_keyboard' => [[['text' => '🔙 دسته‌بندی‌ها', 'callback_data' => 'manual_store_admin_categories']]]]);
        return true;
    }
    if (preg_match('/^manual_store_admin_category_delete_(\d+)$/', $callbackData, $m)) {
        $id = (int) $m[1];
        $check = $pdo->prepare('SELECT COUNT(*) FROM manual_store_products WHERE category_id = ? AND bot_token = ?');
        $check->execute([$id, $botToken]);
        if ((int) $check->fetchColumn() > 0) {
            $reply('❌ این دسته محصول دارد. ابتدا محصولات را حذف یا به دسته دیگری منتقل کن.', ['inline_keyboard' => [[['text' => '🔙 بازگشت', 'callback_data' => 'manual_store_admin_categories']]]]);
            return true;
        }
        $pdo->prepare('DELETE FROM manual_store_categories WHERE id = ? AND bot_token = ?')->execute([$id, $botToken]);
        $reply('🗑 دسته‌بندی حذف شد.', json_decode(yazid_manual_store_admin_keyboard(), true));
        return true;
    }
    if (preg_match('/^manual_store_admin_category_edit_(\d+)$/', $callbackData, $m)) {
        $setStep('manual_store_category_edit_title', ['category_id' => (int) $m[1]]);
        $reply('✏️ نام جدید دسته‌بندی را بفرست.');
        return true;
    }
    if ($stepName === 'manual_store_category_edit_title') {
        $title = trim($text);
        $id = (int) ($state['category_id'] ?? 0);
        if ($id <= 0 || $title === '' || mb_strlen($title, 'UTF-8') > 120) { $reply('❌ نام یا شناسه دسته معتبر نیست.'); return true; }
        $pdo->prepare('UPDATE manual_store_categories SET title = ? WHERE id = ? AND bot_token = ?')->execute([$title, $id, $botToken]);
        step('home', $adminId);
        $reply('✅ نام دسته‌بندی ویرایش شد.', json_decode(yazid_manual_store_admin_keyboard(), true));
        return true;
    }

    if ($callbackData === 'manual_store_admin_add_product') {
        $categories = yazid_manual_store_categories($pdo, $botToken, true);
        if (!$categories) { $reply('ابتدا یک دسته‌بندی بساز.', json_decode(yazid_manual_store_admin_keyboard(), true)); return true; }
        $setStep('manual_store_product_title');
        $reply('✏️ نام محصول را بفرست (حداکثر ۱۶۰ کاراکتر).');
        return true;
    }
    if ($stepName === 'manual_store_product_title') {
        $title = trim($text);
        if ($title === '' || mb_strlen($title, 'UTF-8') > 160) { $reply('❌ نام محصول باید بین ۱ تا ۱۶۰ کاراکتر باشد.'); return true; }
        $setStep('manual_store_product_category', ['title' => $title]);
        $rows = ['inline_keyboard' => []];
        foreach (yazid_manual_store_categories($pdo, $botToken, true) as $category) {
            $rows['inline_keyboard'][] = [['text' => (string) $category['title'], 'callback_data' => 'manual_store_admin_product_category_' . (int) $category['id']]];
        }
        $reply('📂 دسته‌بندی محصول را انتخاب کن:', $rows);
        return true;
    }
    if (preg_match('/^manual_store_admin_product_category_(\d+)$/', $callbackData, $m) && $stepName === 'manual_store_product_category') {
        $categoryId = (int) $m[1];
        $check = $pdo->prepare('SELECT id FROM manual_store_categories WHERE id = ? AND bot_token = ? AND is_active = 1 LIMIT 1');
        $check->execute([$categoryId, $botToken]);
        if (!$check->fetchColumn()) { $reply('❌ دسته‌بندی انتخابی معتبر نیست.'); return true; }
        $state['category_id'] = $categoryId;
        $setStep('manual_store_product_description', $state);
        $reply('📝 توضیحات محصول را بفرست؛ برای بدون توضیح «-» بفرست.');
        return true;
    }
    if ($stepName === 'manual_store_product_description') {
        $state['description'] = $text === '-' ? '' : trim($text);
        if (mb_strlen($state['description'], 'UTF-8') > 3000) { $reply('❌ توضیحات حداکثر ۳۰۰۰ کاراکتر باشد.'); return true; }
        $setStep('manual_store_product_price', $state);
        $reply('💰 قیمت محصول را به عدد بفرست.');
        return true;
    }
    if ($stepName === 'manual_store_product_price') {
        $price = preg_replace('/\D+/', '', $text) ?? '';
        if ($price === '' || (int) $price <= 0 || (int) $price > 2000000000) { $reply('❌ قیمت معتبر نیست؛ عددی بین ۱ تا ۲ میلیارد وارد کن.'); return true; }
        $state['price'] = (int) $price;
        $setStep('manual_store_product_currency', $state);
        $reply('واحد قیمت را انتخاب کن:', ['inline_keyboard' => [
            [['text' => 'تومان', 'callback_data' => 'manual_store_admin_currency_TOMAN']],
            [['text' => 'ریال', 'callback_data' => 'manual_store_admin_currency_RIAL']],
        ]]);
        return true;
    }
    if (preg_match('/^manual_store_admin_currency_(TOMAN|RIAL)$/', $callbackData, $m) && $stepName === 'manual_store_product_currency') {
        $state['currency'] = $m[1];
        $setStep('manual_store_product_delivery_mode', $state);
        $reply('نوع تحویل محصول را انتخاب کن:', ['inline_keyboard' => [
            [['text' => '📦 موجودی تک‌فروش (هر آیتم یک‌بار)', 'callback_data' => 'manual_store_admin_delivery_single']],
            [['text' => '🔗 تحویل مشترک (قابل فروش چندباره)', 'callback_data' => 'manual_store_admin_delivery_shared']],
        ]]);
        return true;
    }
    if (in_array($callbackData, ['manual_store_admin_delivery_single', 'manual_store_admin_delivery_shared'], true)
        && $stepName === 'manual_store_product_delivery_mode') {
        $state['delivery_mode'] = $callbackData === 'manual_store_admin_delivery_shared' ? 'shared' : 'single';
        if ($state['delivery_mode'] === 'shared') {
            $setStep('manual_store_product_shared_payload', $state);
            $reply('📨 متن، لینک یا فایل تحویل مشترک را ارسال کن. برای فایل فقط .conf، .ovpn یا .txt مجاز است.');
            return true;
        }
        $insert = $pdo->prepare('INSERT INTO manual_store_products (bot_token, category_id, title, description, price, currency, delivery_mode) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([$botToken, (int) $state['category_id'], (string) $state['title'], (string) ($state['description'] ?? ''), (int) $state['price'], (string) $state['currency'], 'single']);
        step('home', $adminId);
        $reply('✅ محصول ساخته شد. حالا از «افزودن موجودی» آیتم‌های تحویل را ثبت کن.', json_decode(yazid_manual_store_admin_keyboard(), true));
        return true;
    }
    if ($stepName === 'manual_store_product_shared_payload') {
        try {
            $file = yazid_manual_store_admin_file_payload($update, $botToken);
            if ($file) {
                $deliveryType = 'file'; $payload = $file['payload']; $fileName = $file['file_name']; $mimeType = $file['mime_type'];
            } else {
                $payload = trim($text);
                if ($payload === '' || strlen($payload) > 1572864) { $reply('❌ متن یا لینک تحویل خالی یا بیش از حد بزرگ است.'); return true; }
                $deliveryType = preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $payload) ? 'url' : 'text';
                $fileName = null; $mimeType = null;
            }
            $insert = $pdo->prepare('INSERT INTO manual_store_products (bot_token, category_id, title, description, price, currency, delivery_mode, shared_delivery_type, shared_payload, shared_file_name, shared_mime_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([$botToken, (int) $state['category_id'], (string) $state['title'], (string) ($state['description'] ?? ''), (int) $state['price'], (string) $state['currency'], 'shared', $deliveryType, $payload, $fileName, $mimeType]);
            step('home', $adminId);
            $reply('✅ محصول مشترک ساخته شد و آماده فروش است.', json_decode(yazid_manual_store_admin_keyboard(), true));
        } catch (Throwable $e) { $reply('❌ ثبت محصول ناموفق بود: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')); }
        return true;
    }

    if ($callbackData === 'manual_store_admin_products') {
        $stmt = $pdo->prepare('SELECT p.*, c.title AS category_title, (SELECT COUNT(*) FROM manual_store_inventory i WHERE i.bot_token=p.bot_token AND i.product_id=p.id AND i.status=\'available\') AS stock_count FROM manual_store_products p INNER JOIN manual_store_categories c ON c.id=p.category_id AND c.bot_token=p.bot_token WHERE p.bot_token=? ORDER BY p.id DESC');
        $stmt->execute([$botToken]);
        $rows = ['inline_keyboard' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
            $rows['inline_keyboard'][] = [['text' => ((int) $product['is_active'] ? '🟢 ' : '⚫ ') . (string) $product['title'] . ' · موجودی ' . (int) $product['stock_count'], 'callback_data' => 'manual_store_admin_product_' . (int) $product['id']]];
        }
        $rows['inline_keyboard'][] = [['text' => '↩️ منوی فروشگاه', 'callback_data' => 'manual_store_admin']];
        $reply('🛍 <b>محصولات فروشگاه</b>\nبرای مدیریت محصول انتخابش کن:', $rows);
        return true;
    }
    if (preg_match('/^manual_store_admin_product_(\d+)$/', $callbackData, $m)) {
        $id = (int) $m[1];
        $stmt = $pdo->prepare('SELECT * FROM manual_store_products WHERE id = ? AND bot_token = ? LIMIT 1');
        $stmt->execute([$id, $botToken]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) { $reply('❌ محصول پیدا نشد.'); return true; }
        $rows = ['inline_keyboard' => [
            [['text' => ((int) $product['is_active'] ? '⏸ غیرفعال‌کردن' : '▶️ فعال‌کردن'), 'callback_data' => 'manual_store_admin_product_toggle_' . $id]],
            [['text' => '✏️ تغییر نام محصول', 'callback_data' => 'manual_store_admin_product_edit_title_' . $id]],
            [['text' => '✏️ تغییر قیمت', 'callback_data' => 'manual_store_admin_product_edit_price_' . $id]],
            [['text' => '📦 افزودن موجودی', 'callback_data' => 'manual_store_admin_stock_product_' . $id]],
            [['text' => '🗑 حذف محصول', 'callback_data' => 'manual_store_admin_product_delete_' . $id]],
            [['text' => '🔙 فهرست محصولات', 'callback_data' => 'manual_store_admin_products']],
        ]];
        $reply('🛍 <b>' . htmlspecialchars((string) $product['title'], ENT_QUOTES, 'UTF-8') . '</b>\nقیمت: ' . number_format((int) $product['price']) . ' ' . (($product['currency'] ?? 'TOMAN') === 'RIAL' ? 'ریال' : 'تومان'), $rows);
        return true;
    }
    if (preg_match('/^manual_store_admin_product_toggle_(\d+)$/', $callbackData, $m)) {
        $pdo->prepare('UPDATE manual_store_products SET is_active = 1 - is_active WHERE id = ? AND bot_token = ?')->execute([(int) $m[1], $botToken]);
        $reply('✅ وضعیت محصول تغییر کرد.', ['inline_keyboard' => [[['text' => '🔙 محصولات', 'callback_data' => 'manual_store_admin_products']]]]);
        return true;
    }
    if (preg_match('/^manual_store_admin_product_delete_(\d+)$/', $callbackData, $m)) {
        $id = (int) $m[1];
        $check = $pdo->prepare('SELECT COUNT(*) FROM manual_store_orders WHERE product_id = ? AND bot_token = ?');
        $check->execute([$id, $botToken]);
        if ((int) $check->fetchColumn() > 0) { $reply('❌ این محصول سابقه سفارش دارد؛ برای حفظ سوابق فقط غیرفعالش کن.'); return true; }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM manual_store_inventory WHERE product_id = ? AND bot_token = ?')->execute([$id, $botToken]);
            $pdo->prepare('DELETE FROM manual_store_products WHERE id = ? AND bot_token = ?')->execute([$id, $botToken]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        $reply('🗑 محصول و موجودی استفاده‌نشده آن حذف شد.', json_decode(yazid_manual_store_admin_keyboard(), true));
        return true;
    }
    if (preg_match('/^manual_store_admin_product_edit_title_(\d+)$/', $callbackData, $m)) {
        $setStep('manual_store_product_edit_title', ['product_id' => (int) $m[1]]);
        $reply('✏️ نام جدید محصول را بفرست.');
        return true;
    }
    if ($stepName === 'manual_store_product_edit_title') {
        $id = (int) ($state['product_id'] ?? 0); $title = trim($text);
        if ($id <= 0 || $title === '' || mb_strlen($title, 'UTF-8') > 160) { $reply('❌ نام محصول معتبر نیست.'); return true; }
        $pdo->prepare('UPDATE manual_store_products SET title = ? WHERE id = ? AND bot_token = ?')->execute([$title, $id, $botToken]);
        step('home', $adminId); $reply('✅ نام محصول تغییر کرد.', json_decode(yazid_manual_store_admin_keyboard(), true)); return true;
    }
    if (preg_match('/^manual_store_admin_product_edit_price_(\d+)$/', $callbackData, $m)) {
        $setStep('manual_store_product_edit_price', ['product_id' => (int) $m[1]]);
        $reply('💰 قیمت جدید را به عدد بفرست.');
        return true;
    }
    if ($stepName === 'manual_store_product_edit_price') {
        $id = (int) ($state['product_id'] ?? 0); $price = preg_replace('/\D+/', '', $text) ?? '';
        if ($id <= 0 || $price === '' || (int) $price <= 0 || (int) $price > 2000000000) { $reply('❌ قیمت معتبر نیست.'); return true; }
        $pdo->prepare('UPDATE manual_store_products SET price = ? WHERE id = ? AND bot_token = ?')->execute([(int) $price, $id, $botToken]);
        step('home', $adminId); $reply('✅ قیمت محصول تغییر کرد.', json_decode(yazid_manual_store_admin_keyboard(), true)); return true;
    }

    if ($callbackData === 'manual_store_admin_stock') {
        $stmt = $pdo->prepare('SELECT id, title FROM manual_store_products WHERE bot_token = ? ORDER BY id DESC');
        $stmt->execute([$botToken]);
        $rows = ['inline_keyboard' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
            $rows['inline_keyboard'][] = [['text' => (string) $product['title'], 'callback_data' => 'manual_store_admin_stock_product_' . (int) $product['id']]];
        }
        $rows['inline_keyboard'][] = [['text' => '↩️ منوی فروشگاه', 'callback_data' => 'manual_store_admin']];
        $reply('📦 محصولی که می‌خواهی برایش موجودی ثبت کنی انتخاب کن:', $rows);
        return true;
    }
    if (preg_match('/^manual_store_admin_stock_product_(\d+)$/', $callbackData, $m)) {
        $id = (int) $m[1];
        $check = $pdo->prepare("SELECT id FROM manual_store_products WHERE id = ? AND bot_token = ? AND delivery_mode = 'single' LIMIT 1");
        $check->execute([$id, $botToken]);
        if (!$check->fetchColumn()) { $reply('❌ محصول تک‌فروش پیدا نشد؛ برای محصول مشترک نیازی به موجودی جداگانه نیست.'); return true; }
        $setStep('manual_store_stock_payload', ['product_id' => $id]);
        $reply('📨 یک لینک، متن کانفیگ یا فایل .conf/.ovpn/.txt بفرست. هر پیام یک موجودی جداگانه می‌شود.');
        return true;
    }
    if ($stepName === 'manual_store_stock_payload') {
        $productId = (int) ($state['product_id'] ?? 0);
        try {
            $file = yazid_manual_store_admin_file_payload($update, $botToken);
            if ($file) {
                $deliveryType = 'file'; $payload = $file['payload']; $fileName = $file['file_name']; $mimeType = $file['mime_type'];
            } else {
                $payload = trim($text);
                if ($payload === '' || strlen($payload) > 1572864) { $reply('❌ متن یا لینک خالی یا بیش از حد بزرگ است.'); return true; }
                $deliveryType = preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $payload) ? 'url' : 'text';
                $fileName = null; $mimeType = null;
            }
            $productCheck = $pdo->prepare("SELECT id FROM manual_store_products WHERE id = ? AND bot_token = ? AND delivery_mode = 'single' LIMIT 1");
            $productCheck->execute([$productId, $botToken]);
            if (!$productCheck->fetchColumn()) throw new RuntimeException('محصول انتخاب‌شده معتبر نیست.');
            $insert = $pdo->prepare('INSERT INTO manual_store_inventory (bot_token, product_id, delivery_type, payload, file_name, mime_type) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$botToken, $productId, $deliveryType, $payload, $fileName, $mimeType]);
            $reply('✅ یک موجودی جدید به محصول اضافه شد. برای ثبت مورد بعدی دوباره همین گزینه را بزن.', json_decode(yazid_manual_store_admin_keyboard(), true));
            step('home', $adminId);
        } catch (Throwable $e) { $reply('❌ ثبت موجودی ناموفق بود: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')); }
        return true;
    }
    return false;
}
