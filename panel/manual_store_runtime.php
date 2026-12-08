<?php
declare(strict_types=1);

require_once __DIR__ . '/manual_store_lib.php';

function yazid_manual_store_render_categories(PDO $pdo, string $botToken): array
{
    $rows = ['inline_keyboard' => []];
    foreach (yazid_manual_store_categories($pdo, $botToken) as $category) {
        $rows['inline_keyboard'][] = [[
            'text' => (string) $category['title'],
            'callback_data' => 'manual_store_category_' . (int) $category['id'],
        ]];
    }
    $rows['inline_keyboard'][] = [['text' => '📦 سفارش‌های فروشگاه من', 'callback_data' => 'manual_store_orders']];
    $rows['inline_keyboard'][] = [['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'backuser']];
    return $rows;
}

function yazid_manual_store_handle_customer(
    PDO $pdo,
    string $botToken,
    int $chatId,
    string $userId,
    string $text,
    string $callbackData,
    int $messageId,
    array $update,
    bool $allowNullUserTenant = false
): bool {
    $isCallback = $callbackData !== '' && !empty($update['callback_query']['id']);
    if ($isCallback && str_starts_with($callbackData, 'manual_store') && !str_starts_with($callbackData, 'manual_store_admin')) telegram('answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]);
    $edit = static function (string $message, array $keyboard = []) use ($chatId, $messageId, $isCallback): void {
        $markup = $keyboard ? json_encode($keyboard, JSON_UNESCAPED_UNICODE) : null;
        if ($isCallback && $messageId > 0) {
            Editmessagetext($chatId, $messageId, $message, $markup, 'HTML');
        } else {
            sendmessage($chatId, $message, $markup, 'HTML');
        }
    };

    if (in_array($callbackData, ['manual_store', 'manual_store_home'], true)
        || in_array(trim($text), ['🛍 فروشگاه دستی', '/store', 'store'], true)) {
        $categories = yazid_manual_store_categories($pdo, $botToken);
        if (!$categories) {
            $edit('🛍 <b>فروشگاه دستی</b>\n\nفعلاً محصولی برای فروش ثبت نشده است.', [
                'inline_keyboard' => [[['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'backuser']]],
            ]);
        } else {
            $edit('🛍 <b>فروشگاه دستی</b>\n\nدسته‌بندی موردنظرت را انتخاب کن:', yazid_manual_store_render_categories($pdo, $botToken));
        }
        return true;
    }

    if (preg_match('/^manual_store_category_(\d+)$/', $callbackData, $match)) {
        $categoryId = (int) $match[1];
        $categoryStmt = $pdo->prepare('SELECT title FROM manual_store_categories WHERE id = ? AND bot_token = ? AND is_active = 1 LIMIT 1');
        $categoryStmt->execute([$categoryId, $botToken]);
        $categoryTitle = $categoryStmt->fetchColumn();
        if (!is_string($categoryTitle)) {
            $edit('❌ این دسته‌بندی دیگر در دسترس نیست.', yazid_manual_store_render_categories($pdo, $botToken));
            return true;
        }
        $products = yazid_manual_store_products($pdo, $botToken, $categoryId);
        $keyboard = ['inline_keyboard' => []];
        foreach ($products as $product) {
            $stock = ($product['delivery_mode'] ?? '') === 'shared' ? '∞' : (string) (int) ($product['stock_count'] ?? 0);
            $keyboard['inline_keyboard'][] = [[
                'text' => (string) $product['title'] . ' · ' . number_format((int) $product['price']) . ' ' . (($product['currency'] ?? 'TOMAN') === 'RIAL' ? 'ریال' : 'تومان') . ' · موجودی ' . $stock,
                'callback_data' => 'manual_store_product_' . (int) $product['id'],
            ]];
        }
        $keyboard['inline_keyboard'][] = [['text' => '🔙 دسته‌بندی‌ها', 'callback_data' => 'manual_store_home']];
        $edit('📂 <b>' . htmlspecialchars($categoryTitle, ENT_QUOTES, 'UTF-8') . "</b>\n\nمحصول موردنظرت را انتخاب کن:", $keyboard);
        return true;
    }

    if (preg_match('/^manual_store_product_(\d+)$/', $callbackData, $match)) {
        $product = yazid_manual_store_product($pdo, $botToken, (int) $match[1]);
        if (!$product) {
            $edit('❌ این محصول دیگر در دسترس نیست.', yazid_manual_store_render_categories($pdo, $botToken));
            return true;
        }
        $stock = ($product['delivery_mode'] ?? '') === 'shared' ? 'نامحدود (لینک/محتوای مشترک)' : number_format((int) ($product['stock_count'] ?? 0));
        $description = trim((string) ($product['description'] ?? ''));
        $message = '🛍 <b>' . htmlspecialchars((string) $product['title'], ENT_QUOTES, 'UTF-8') . "</b>\n";
        if ($description !== '') $message .= "\n" . htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
        $message .= "\n💰 قیمت: <b>" . number_format((int) $product['price']) . ' ' . (($product['currency'] ?? 'TOMAN') === 'RIAL' ? 'ریال' : 'تومان') . "</b>";
        if (($product['currency'] ?? 'TOMAN') === 'RIAL') $message .= "\nمعادل کسر از کیف پول: <b>" . number_format((int) ceil((int) $product['price'] / 10)) . " تومان</b>";
        $walletBalance = yazid_manual_store_wallet_balance($pdo, $botToken, $userId, $allowNullUserTenant);
        $message .= "\n💳 موجودی کیف پول: <b>" . number_format($walletBalance) . " تومان</b>";
        $message .= "\n📦 موجودی: {$stock}";
        $keyboard = ['inline_keyboard' => []];
        if (($product['delivery_mode'] ?? '') === 'shared' || (int) ($product['stock_count'] ?? 0) > 0) {
            $keyboard['inline_keyboard'][] = [['text' => '✅ خرید با کیف پول', 'callback_data' => 'manual_store_buy_' . (int) $product['id']]];
        }
        $keyboard['inline_keyboard'][] = [['text' => '🔙 بازگشت به دسته', 'callback_data' => 'manual_store_category_' . (int) $product['category_id']]];
        $edit($message, $keyboard);
        return true;
    }

    if (preg_match('/^manual_store_buy_(\d+)$/', $callbackData, $match)) {
        $productId = (int) $match[1];
        try {
            $purchase = yazid_manual_store_purchase($pdo, $botToken, $userId, $productId, (int) ($update['update_id'] ?? 0), $allowNullUserTenant);
            if (!empty($purchase['duplicate']) && !in_array((string) ($purchase['status'] ?? ''), ['pending', 'delivering'], true)) {
                $status = ['delivered' => 'تحویل‌شده', 'refunded' => 'مبلغ برگشت داده شده', 'failed' => 'ناموفق'][$purchase['status'] ?? ''] ?? 'در حال بررسی';
                $edit('ℹ️ این سفارش قبلاً ثبت شده است. وضعیت: <b>' . $status . '</b>');
                return true;
            }
            $result = yazid_manual_store_finish_purchase(
                $pdo,
                $botToken,
                (int) $purchase['order_id'],
                static fn(array $order): array => yazid_manual_store_send_telegram($order, $chatId)
            );
            if (!empty($result['ok'])) {
                $order = $result['order'] ?? [];
                $message = '✅ خرید با موفقیت انجام شد.\nشماره سفارش: <code>' . (int) ($order['id'] ?? $purchase['order_id']) . '</code>';
                sendmessage($chatId, $message . "\\n💳 موجودی باقی‌مانده: <b>" . number_format(yazid_manual_store_wallet_balance($pdo, $botToken, $userId, $allowNullUserTenant)) . " تومان</b>", null, 'HTML');
                if (function_exists('yazidSendAgentReport')) {
                    $report = '🛍 <b>فروش دستی جدید</b>\n'
                        . 'ربات: @' . htmlspecialchars((string) ($GLOBALS['dataBase']['username'] ?? ''), ENT_QUOTES, 'UTF-8') . "\n"
                        . 'کاربر: <code>' . htmlspecialchars($userId, ENT_QUOTES, 'UTF-8') . '</code>\n'
                        . 'محصول: ' . htmlspecialchars((string) ($order['product_title'] ?? ''), ENT_QUOTES, 'UTF-8') . "\n"
                        . 'مبلغ: ' . number_format((int) ($order['price'] ?? 0)) . ' ' . (($order['currency'] ?? 'TOMAN') === 'RIAL' ? 'ریال' : 'تومان') . "\n"
                        . 'سفارش: <code>' . (int) ($order['id'] ?? $purchase['order_id']) . '</code>';
                    yazidSendAgentReport('buyreport', $report);
                } else {
                    $reportGroup = config_get('setting', 'Channel_Report', '');
                    $reportThread = (int) config_get('topic', 'buyreport', 0);
                    if (!isTelegramChatIdEmpty($reportGroup)) {
                        telegram('sendMessage', [
                            'chat_id' => $reportGroup,
                            'message_thread_id' => $reportThread > 0 ? $reportThread : null,
                            'text' => $report,
                            'parse_mode' => 'HTML',
                            'disable_web_page_preview' => true,
                        ]);
                    }
                }
            } elseif (!empty($result['busy'])) {
                sendmessage($chatId, '⏳ سفارش قبلی هنوز در حال تحویل است. کمی بعد وضعیت آن را از سفارش‌های فروشگاه بررسی کن.', null, 'HTML');
            } elseif (!empty($result['refunded'])) {
                sendmessage($chatId, '❌ تحویل محصول ناموفق بود؛ مبلغ به کیف پولت برگشت داده شد و موجودی آزاد شد.', null, 'HTML');
            } else {
                sendmessage($chatId, '⚠️ وضعیت سفارش هنوز نهایی نشده است؛ برای جلوگیری از خرید تکراری، دوباره پرداخت نکن و با پشتیبانی تماس بگیر.', null, 'HTML');
            }
        } catch (Throwable $e) {
            error_log('YAZID manual store purchase failed: ' . $e->getMessage());
            if (isset($purchase['order_id'])) {
                $edit('⚠️ سفارش ثبت شده اما تحویل/تسویه هنوز نهایی نشده است. دوباره پرداخت نکن؛ کمی بعد وضعیت سفارش را بررسی کن یا با پشتیبانی تماس بگیر.');
            } else {
                $edit('❌ خرید انجام نشد: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            }
        }
        return true;
    }

    if ($callbackData === 'manual_store_orders' || trim($text) === '/orders') {
        $pendingStmt = $pdo->prepare("SELECT id FROM manual_store_orders WHERE bot_token = ? AND user_id = ? AND status IN ('pending', 'delivering') ORDER BY id ASC LIMIT 3");
        $pendingStmt->execute([$botToken, $userId]);
        foreach ($pendingStmt->fetchAll(PDO::FETCH_COLUMN) as $pendingOrderId) {
            try {
                $retryResult = yazid_manual_store_finish_purchase(
                    $pdo,
                    $botToken,
                    (int) $pendingOrderId,
                    static fn(array $order): array => yazid_manual_store_send_telegram($order, $chatId)
                );
                if (!empty($retryResult['refunded'])) {
                    sendmessage($chatId, '❌ تحویل سفارش ناموفق بود و مبلغ آن به کیف پولت برگشت داده شد.', null, 'HTML');
                }
            } catch (Throwable $e) {
                error_log('YAZID manual store order retry failed: ' . $e->getMessage());
            }
        }
        $orders = yazid_manual_store_orders($pdo, $botToken, $userId, 10);
        if (!$orders) {
            $edit('📦 هنوز سفارشی از فروشگاه دستی ثبت نکرده‌ای.', [
                'inline_keyboard' => [[['text' => '🛍 بازگشت به فروشگاه', 'callback_data' => 'manual_store_home']]],
            ]);
            return true;
        }
        $lines = ['📦 <b>آخرین سفارش‌های فروشگاه دستی</b>'];
        foreach ($orders as $order) {
            $status = ['delivered' => 'تحویل‌شده', 'pending' => 'در انتظار تحویل', 'delivering' => 'در حال تحویل', 'refunded' => 'مبلغ برگشت داده شد', 'failed' => 'ناموفق'][$order['status']] ?? (string) $order['status'];
            $lines[] = "\n#" . (int) $order['id'] . ' · ' . htmlspecialchars((string) $order['product_title'], ENT_QUOTES, 'UTF-8')
                . ' · ' . number_format((int) $order['price']) . ' ' . (($order['currency'] ?? 'TOMAN') === 'RIAL' ? 'ریال' : 'تومان')
                . "\nوضعیت: " . $status;
        }
        $edit(implode("\n", $lines), [
            'inline_keyboard' => [[['text' => '🛍 بازگشت به فروشگاه', 'callback_data' => 'manual_store_home']]],
        ]);
        return true;
    }
    return false;
}
