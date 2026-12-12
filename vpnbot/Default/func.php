<?php

function readJsonFileIfExists($path, $default = [])
{
    if (!is_file($path)) {
        return $default;
    }

    $content = file_get_contents($path);
    if ($content === false || $content === '') {
        return $default;
    }

    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : $default;
}

function yazidSendAgentReport(string $topic, string $message): bool
{
    global $setting;
    $chatId = $setting['agent_report_group'] ?? '';
    $topics = $setting['agent_report_topics'] ?? [];
    $threadId = is_array($topics) ? (int) ($topics[$topic] ?? 0) : 0;
    if (isTelegramChatIdEmpty($chatId) || $threadId <= 0 || trim($message) === '') {
        return false;
    }
    $result = telegram('sendMessage', [
        'chat_id' => $chatId,
        'message_thread_id' => $threadId,
        'text' => $message,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ]);
    return !empty($result['ok']);
}

function DirectPaymentbot($order_id,$image = 'images.jpg'){
    global $Confirm_pay,$from_id,$message_id,$datatextbot;
    $Payment_report = select("payment_report", "*", "id_order", $order_id,"select");
    if (!is_array($Payment_report)) {
        throw new RuntimeException('Reseller payment order not found: ' . (string) $order_id);
    }
    $linkedOrder = paymentOrder($order_id);
    if (!empty($linkedOrder['invoice']) || !empty($linkedOrder['service'])) {
        global $pdo, $ApiToken;
        $customerId = (string) $Payment_report['id_user'];
        $walletLock = 'mirza_user_' . $customerId;
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lockStmt->execute([$walletLock]);
        if ((int) $lockStmt->fetchColumn() !== 1) {
            throw new RuntimeException('Could not lock reseller customer wallet for order settlement.');
        }
        try {
            // Reseller customer balances are stored in their JSON wallet. Mirror
            // that balance into the shared order engine while the customer lock
            // prevents concurrent bot updates, then persist the resulting delta.
            $walletBefore = yazid_manual_store_wallet_balance($pdo, (string) $ApiToken, $customerId, false);
            $syncBalance = $pdo->prepare('UPDATE user SET Balance = ? WHERE id = ? AND bottype = ?');
            $syncBalance->execute([$walletBefore, $customerId, $ApiToken]);
            clearSelectCache('user');
            $existsStmt = $pdo->prepare('SELECT 1 FROM user WHERE id = ? AND bottype = ? LIMIT 1');
            $existsStmt->execute([$customerId, $ApiToken]);
            if ($existsStmt->fetchColumn() === false) {
                throw new RuntimeException('Reseller customer record not found for order settlement.');
            }
            try {
                DirectPayment($order_id, $image);
            } finally {
                $afterStmt = $pdo->prepare('SELECT Balance FROM user WHERE id = ? AND bottype = ? LIMIT 1');
                $afterStmt->execute([$customerId, $ApiToken]);
                $walletAfter = $afterStmt->fetchColumn();
                if ($walletAfter !== false) {
                    $walletDelta = (int) $walletAfter - $walletBefore;
                    if ($walletDelta !== 0) {
                        yazid_manual_store_update_json_wallet($customerId, $walletDelta);
                    }
                }
                clearSelectCache('user');
            }
        } finally {
            $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $releaseStmt->execute([$walletLock]);
        }
        return;
    }
    $format_price_cart = number_format($Payment_report['price']);
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'],"select");
    update("user","Processing_value","0", "id",$Balance_id['id']);
    update("user","Processing_value_one","0", "id",$Balance_id['id']);
    update("user","Processing_value_tow","0", "id",$Balance_id['id']);
    update("user","Processing_value_four","0", "id",$Balance_id['id']);
    try {
        $Balance_confrim = yazid_manual_store_update_json_wallet((string) $Payment_report['id_user'], (int) $Payment_report['price']);
        $Balance_id['Balance'] = $Balance_confrim;
    } catch (Throwable $e) {
        error_log('YAZID reseller wallet top-up failed: ' . $e->getMessage());
        sendmessage($Payment_report['id_user'], '❌ افزایش موجودی انجام نشد؛ لطفاً با پشتیبانی تماس بگیر.', null, 'HTML');
        return;
    }
        update("payment_report","payment_Status","paid","id_order",$Payment_report['id_order']);
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if($Payment_report['Payment_Method'] == "cart to cart" or   $Payment_report['Payment_Method'] == "arze digital offline"){
        $textconfrom = "⭕️ یک پرداخت جدید انجام شده است
        افزایش موجودی.
👤 شناسه کاربر: <code>{$Balance_id['id']}</code>
🛒 کد پیگیری پرداخت: {$Payment_report['id_order']}
⚜️ نام کاربری: @{$Balance_id['username']}
💸 مبلغ پرداختی: $format_price_cart تومان
✍️ توضیحات : {$Payment_report['dec_not_confirmed']}";
        Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
        }
        sendmessage($Payment_report['id_user'], "💎 کاربر گرامی مبلغ {$Payment_report['price']} تومان به کیف پول شما واریز گردید با تشکراز پرداخت شما.
                
🛒 کد پیگیری شما: {$Payment_report['id_order']}", null, 'HTML');
}
function channel_check($id_channel){
    global $from_id;
        if (isTelegramChatIdEmpty($id_channel)) {
            return [];
        }
        $channel_link = array();
         $response = telegram('getChatMember',[
                'chat_id' => $id_channel,
                'user_id' => $from_id
                ]);
            if($response['ok']){
        if(!in_array($response['result']['status'], ['member', 'creator', 'administrator'])){
                $channel_link[] = $id_channel;
            }
        }
        
        if(count($channel_link) == 0){
            return [];
        }else{
            return $channel_link;
        }
}


/**
 * Reseller payment settings are stored in botsaz.setting.agent_payment.
 * The root payment helpers read them through setPaymentBotContext(), so every
 * invoice and callback remains isolated to the bot token recorded in bottype.
 */
function yazidAgentPaymentOptions(): array
{
    $items = [
        'card' => ['label' => '💳 کارت‌به‌کارت', 'setting' => 'Cartstatus', 'on' => 'oncard', 'off' => 'offcard'],
        'plisio' => ['label' => '🌐 Plisio', 'setting' => 'nowpaymentstatus', 'on' => 'onnowpayment', 'off' => 'offnowpayment'],
        'nowpayment' => ['label' => '🌐 NOWPayments', 'setting' => 'statusnowpayment', 'on' => '1', 'off' => '0'],
        'iranpay1' => ['label' => '🇮🇷 ایران‌پی ۱', 'setting' => 'statusSwapWallet', 'on' => 'onSwapinoBot', 'off' => 'offSwapinoBot'],
        'iranpay2' => ['label' => '🇮🇷 ایران‌پی ۲', 'setting' => 'statustarnado', 'on' => 'onternado', 'off' => 'offternado'],
        'iranpay4' => ['label' => '🇮🇷 آبان‌گیت‌وی', 'setting' => 'statusiranpay4', 'on' => 'oniranpay4', 'off' => 'offiranpay4'],
        'iranpay3' => ['label' => '🇮🇷 ایران‌پی ۳', 'setting' => 'statusiranpay3', 'on' => 'oniranpay3', 'off' => 'offiranpay3'],
        'aqayepardakht' => ['label' => '💠 آقای پرداخت', 'setting' => 'statusaqayepardakht', 'on' => 'onaqayepardakht', 'off' => 'offaqayepardakht'],
        'zarinpal' => ['label' => '💛 زرین‌پال', 'setting' => 'zarinpalstatus', 'on' => 'onzarinpal', 'off' => 'offzarinpal'],
        'variza' => ['label' => '🟣 واریزا', 'setting' => 'variza_status', 'on' => 'onvariza', 'off' => 'offvariza'],
        'digi' => ['label' => '₿ پرداخت رمزارزی دستی', 'setting' => 'digistatus', 'on' => 'ondigi', 'off' => 'offdigi'],
        'star' => ['label' => '⭐ Telegram Stars', 'setting' => 'statusstar', 'on' => '1', 'off' => '0'],
    ];
    $enabled = [];
    foreach ($items as $key => $item) {
        if ((string) config_get('pay', $item['setting'], $item['off']) === $item['on']) {
            $enabled[$key] = $item;
        }
    }
    return $enabled;
}

function yazidAgentPaymentKeyboard(): string
{
    $rows = [];
    foreach (yazidAgentPaymentOptions() as $key => $item) {
        $rows[] = [['text' => $item['label'], 'callback_data' => 'agentpay_' . $key]];
    }
    $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'account']];
    return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
}

function yazidAgentUniqueCardRialAmount(int $amount): int
{
    global $pdo, $ApiToken;
    $baseRial = $amount * 10;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $candidate = $baseRial + random_int(100, 999);
        // Reserve the amount across all Suite and reseller bots, including
        // receipts already submitted and waiting for admin review.
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM payment_report WHERE Payment_Method = 'cart to cart' AND payment_Status IN ('Unpaid', 'waiting') AND (dec_not_confirmed = ? OR dec_not_confirmed LIKE CONCAT(?, '\\n%'))");
        $stmt->execute([(string) $candidate, (string) $candidate]);
        if ((int) $stmt->fetchColumn() === 0) return $candidate;
    }
    throw new RuntimeException('ساخت مبلغ ریالی یکتا ممکن نشد؛ دوباره تلاش کن.');
}

function yazidAgentReceiptReportTarget(): array
{
    global $pdo, $ApiToken;

    $agentStmt = $pdo->prepare("SELECT setting FROM botsaz WHERE bot_token = ? LIMIT 1");
    $agentStmt->execute([$ApiToken]);
    $agentRaw = $agentStmt->fetchColumn();
    $agentSettings = is_string($agentRaw) ? json_decode($agentRaw, true) : [];
    $agentGroup = is_array($agentSettings) ? trim((string) ($agentSettings['agent_report_group'] ?? '')) : '';
    $agentTopics = is_array($agentSettings['agent_report_topics'] ?? null) ? $agentSettings['agent_report_topics'] : [];

    // A dedicated reseller report group must use its own payments topic only.
    if (!isTelegramChatIdEmpty($agentGroup)) {
        return [
            'chat_id' => $agentGroup,
            'message_thread_id' => max(0, (int) ($agentTopics['payments'] ?? 0)),
        ];
    }

    // Otherwise use the main YAZID report group and its matching financial topic.
    $mainGroupStmt = $pdo->prepare("SELECT value FROM config WHERE scope = 'setting' AND name = 'Channel_Report' LIMIT 1");
    $mainGroupStmt->execute();
    $mainGroup = trim((string) ($mainGroupStmt->fetchColumn() ?: ''));

    $topicStmt = $pdo->prepare("SELECT value FROM config WHERE scope = 'topic' AND name = ? LIMIT 1");
    $topicStmt->execute(['depositreport']);
    $mainTopic = (int) ($topicStmt->fetchColumn() ?: 0);
    if ($mainTopic <= 0) {
        $topicStmt->execute(['paymentreport']);
        $mainTopic = (int) ($topicStmt->fetchColumn() ?: 0);
    }

    return ['chat_id' => $mainGroup, 'message_thread_id' => $mainTopic];
}


function yazidAgentStoreReceiptMessage(string $orderId, string $chatId, int $messageId, string $mediaType, string $body): void
{
    global $pdo, $ApiToken;
    if ($messageId <= 0 || trim($chatId) === '') return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_agent_receipt_messages (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bottype VARCHAR(255) NOT NULL,
        id_order VARCHAR(100) NOT NULL,
        chat_id VARCHAR(64) NOT NULL,
        message_id BIGINT NOT NULL,
        media_type VARCHAR(10) NOT NULL,
        message_body TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_yazid_agent_receipt_copy (bottype, id_order, chat_id, message_id),
        KEY idx_yazid_agent_receipt_order (bottype, id_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $stmt = $pdo->prepare("INSERT INTO yazid_agent_receipt_messages
        (bottype, id_order, chat_id, message_id, media_type, message_body)
        VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE media_type = VALUES(media_type), message_body = VALUES(message_body)");
    $stmt->execute([$ApiToken, $orderId, $chatId, $messageId, $mediaType, $body]);
}

function yazidAgentUpdateReceiptMessages(string $orderId, string $userId): int
{
    global $pdo, $ApiToken;
    $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_agent_receipt_messages (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bottype VARCHAR(255) NOT NULL,
        id_order VARCHAR(100) NOT NULL,
        chat_id VARCHAR(64) NOT NULL,
        message_id BIGINT NOT NULL,
        media_type VARCHAR(10) NOT NULL,
        message_body TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_yazid_agent_receipt_copy (bottype, id_order, chat_id, message_id),
        KEY idx_yazid_agent_receipt_order (bottype, id_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $stmt = $pdo->prepare("SELECT chat_id, message_id, media_type, message_body FROM yazid_agent_receipt_messages WHERE bottype = ? AND id_order = ?");
    $stmt->execute([$ApiToken, $orderId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;
    $keyboard = json_encode(['inline_keyboard' => [
        [['text' => 'تأیید شده ✅', 'callback_data' => 'receipt_paid']],
        [['text' => '👤 مدیریت کاربر', 'callback_data' => 'manageuser_' . $userId]],
    ]], JSON_UNESCAPED_UNICODE);
    $updated = 0;
    foreach ($rows as $row) {
        $body = preg_replace('/^\\s*⭕️\\s*رسید پرداخت جدید\\s*/u', '', (string) $row['message_body']);
        $approvedText = "تأیید شده ✅\n\n" . (trim((string) $body) !== '' ? $body : ltrim((string) $row['message_body']));
        $method = ($row['media_type'] ?? '') === 'photo' ? 'editMessageCaption' : 'editMessageText';
        $payload = [
            'chat_id' => $row['chat_id'],
            'message_id' => (int) $row['message_id'],
            ($method === 'editMessageCaption' ? 'caption' : 'text') => $approvedText,
            'parse_mode' => 'HTML',
            'reply_markup' => $keyboard,
        ];
        $result = telegram($method, $payload, $ApiToken);
        if (!empty($result['ok'])) $updated++;
        else error_log('YAZID reseller receipt status sync failed: ' . (string) ($result['description'] ?? 'Telegram API error'));
    }
    return $updated;
}

function yazidAgentPaymentInsert(string $orderId, string $method, int $userId, int $amount, string $dec = ''): void
{
    global $pdo, $ApiToken;
    $stmt = $pdo->prepare("INSERT INTO payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,dec_not_confirmed,id_invoice,bottype) VALUES (?,?,?,?,?,?,?,?,?)");
    $stmt->execute([$userId, $orderId, date('Y/m/d H:i:s'), $amount, 'Unpaid', $method, $dec, '0 | 0', $ApiToken]);
}

function yazidAgentSendPaymentHelp(string $gateway): void
{
    global $from_id;
    $keys = [
        'card' => 'helpcart', 'plisio' => 'helpplisio', 'nowpayment' => 'helpnowpayment',
        'iranpay1' => 'helpiranpay1', 'iranpay2' => 'helpiranpay2', 'iranpay3' => 'helpiranpay3',
        'iranpay4' => 'helpiranpay4', 'aqayepardakht' => 'helpaqayepardakht', 'zarinpal' => 'helpzarinpal',
        'variza' => 'helpvariza', 'digi' => 'helpofflinearze', 'star' => 'helpstar',
    ];
    if (!isset($keys[$gateway])) return;
    $raw = config_get('pay', $keys[$gateway], '2');
    if ($raw === null || $raw === '' || $raw === '2') return;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($data)) {
        if (($data['type'] ?? '') === 'text' && !empty($data['text'])) sendmessage($from_id, $data['text'], null, 'HTML');
        elseif (($data['type'] ?? '') === 'photo' && !empty($data['photoid'])) sendphoto($from_id, $data['photoid'], $data['text'] ?? '');
        elseif (($data['type'] ?? '') === 'video' && !empty($data['videoid'])) sendvideo($from_id, $data['videoid'], $data['text'] ?? '');
        return;
    }
    sendmessage($from_id, (string) $raw, null, 'HTML');
}

function yazidAgentPaymentSendLink(string $orderId, string $method, int $amount, string $url, string $label = 'رفتن به صفحه پرداخت', bool $isOrder = false): void
{
    global $from_id, $textbotlang, $keyboard;
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true)) {
        sendmessage($from_id, '❌ لینک پرداخت از درگاه دریافت نشد. تنظیمات درگاه را بررسی کن.', $keyboard, 'HTML');
        step('home', $from_id);
        return;
    }
    $markup = json_encode(['inline_keyboard' => [[['text' => $label, 'url' => $url]]]], JSON_UNESCAPED_UNICODE);
    $invoiceTitle = $isOrder ? "🧾 فاکتور پرداخت سفارش" : "🧾 فاکتور افزایش موجودی";
    $response = sendmessage($from_id, $invoiceTitle . "\n\nکد پیگیری: <code>{$orderId}</code>\nمبلغ: " . number_format($amount) . " تومان\n\nبرای تکمیل پرداخت روی دکمه زیر بزن.", $markup, 'HTML');
    updatePaymentMessageId($response, $orderId);
    step('home', $from_id);
}

function yazidAgentCreatePayment(string $gateway, int $amount, string $linkedInvoiceId = ''): bool
{
    global $from_id, $user, $username, $ApiToken, $setting, $textbotlang, $keyboard, $pdo;
    setPaymentBotContext($ApiToken);
    $available = yazidAgentPaymentOptions();
    if (!isset($available[$gateway])) {
        sendmessage($from_id, '❌ این روش پرداخت برای همین ربات فعال نیست.', $keyboard, 'HTML');
        step('home', $from_id);
        return false;
    }

    $rangeKeys = [
        'card' => ['minbalancecart', 'maxbalancecart'],
        'plisio' => ['minbalanceplisio', 'maxbalanceplisio'],
        'nowpayment' => ['minbalancenowpayment', 'maxbalancenowpayment'],
        'iranpay1' => ['minbalanceiranpay1', 'maxbalanceiranpay1'],
        'iranpay2' => ['minbalanceiranpay2', 'maxbalanceiranpay2'],
        'iranpay4' => ['minbalanceiranpay4', 'maxbalanceiranpay4'],
        'iranpay3' => ['minbalanceiranpay', 'maxbalanceiranpay'],
        'aqayepardakht' => ['minbalanceaqayepardakht', 'maxbalanceaqayepardakht'],
        'zarinpal' => ['minbalancezarinpal', 'maxbalancezarinpal'],
        'variza' => ['minbalancevariza', 'maxbalancevariza'],
        'digi' => ['minbalancedigitaltron', 'maxbalancedigitaltron'],
        'star' => ['minbalancestar', 'maxbalancestar'],
    ];
    [$minKey, $maxKey] = $rangeKeys[$gateway] ?? ['', ''];
    $min = $minKey !== '' ? (int) config_get('pay', $minKey, 0) : 0;
    $max = $maxKey !== '' ? (int) config_get('pay', $maxKey, 0) : 0;
    if ($linkedInvoiceId === '' && (($min > 0 && $amount < $min) || ($max > 0 && $amount > $max))) {
        sendmessage($from_id, '❌ مبلغ واردشده خارج از محدوده مجاز این درگاه است. حداقل: ' . number_format($min) . ' و حداکثر: ' . number_format($max) . ' تومان.', $keyboard, 'HTML');
        step('home', $from_id);
        return false;
    }
    if ($gateway === 'iranpay4') {
        $dailyLimit = max(0, (int) config_get('pay', 'dailylimitiranpay4', 0));
        if ($dailyLimit > 0) {
            $today = date('Y/m/d');
            $dailyStmt = $pdo->prepare("SELECT COALESCE(SUM(price), 0) FROM payment_report WHERE Payment_Method = 'AbanGateway' AND payment_Status = 'paid' AND bottype = ? AND time LIKE ?");
            $dailyStmt->execute([$ApiToken, '%' . $today . '%']);
            if ((int) $dailyStmt->fetchColumn() >= $dailyLimit) {
                sendmessage($from_id, '❌ سقف پرداخت روزانه این درگاه تکمیل شده است.', $keyboard, 'HTML');
                step('home', $from_id);
                return false;
            }
        }
    }

    $orderId = generatePaymentOrderId();
    $method = '';
    $url = '';
    $dec = '';
    $linkOrder = static function () use ($linkedInvoiceId, $orderId, $from_id): void {
        if ($linkedInvoiceId !== '') {
            linkPaymentToOrder($orderId, [
                'step' => 'get_step_payment_buy',
                'id' => $from_id,
                'Processing_value_one' => $linkedInvoiceId,
            ]);
        }
    };

    if ($gateway === 'card') {
        $cardNumber = trim((string) ($setting['card_number'] ?? ''));
        $cardOwner = trim((string) ($setting['card_owner'] ?? ''));
        $cardBank = trim((string) ($setting['card_bank'] ?? ''));
        $cardDescription = trim((string) ($setting['card_description'] ?? ''));
        $legacyCardInfo = trim((string) ($setting['cart_info'] ?? ''));
        if ($cardNumber !== '' && $cardOwner !== '') {
            $cardInfo = "🏦 بانک: " . ($cardBank !== '' ? htmlspecialchars($cardBank, ENT_QUOTES, 'UTF-8') : 'ثبت نشده')
                . "\n💳 شماره کارت: <code>" . htmlspecialchars($cardNumber, ENT_QUOTES, 'UTF-8') . "</code>"
                . "\n👤 به نام: <b>" . htmlspecialchars($cardOwner, ENT_QUOTES, 'UTF-8') . "</b>";
            if ($cardDescription !== '') $cardInfo .= "\n📝 " . htmlspecialchars($cardDescription, ENT_QUOTES, 'UTF-8');
        } elseif ($legacyCardInfo !== '') {
            $cardInfo = htmlspecialchars($legacyCardInfo, ENT_QUOTES, 'UTF-8');
        } else {
            sendmessage($from_id, '❌ اطلاعات کارت‌به‌کارت این ربات کامل نیست. شماره کارت و نام صاحب کارت باید در پنل مالی تنظیم شوند.', $keyboard, 'HTML');
            step('home', $from_id);
            return false;
        }
        $copyCardNumber = preg_replace('/\D+/', '', $cardNumber);
        if ($copyCardNumber === '' && $legacyCardInfo !== '' && preg_match('/(?<!\d)(?:\d[\s-]?){16,19}(?!\d)/', $legacyCardInfo, $cardMatch)) {
            $copyCardNumber = preg_replace('/\D+/', '', $cardMatch[0]);
        }
        $amountRial = yazidAgentUniqueCardRialAmount($amount);
        yazidAgentPaymentInsert($orderId, 'cart to cart', (int) $from_id, $amount, (string) $amountRial);
        $linkOrder();
        savedata('clear', 'id_order', $orderId);
        step('getresidcart', $from_id);
        $cardRows = [];
        if (strlen($copyCardNumber) >= 16 && strlen($copyCardNumber) <= 19) {
            $cardRows[] = [['text' => '📋 کپی شماره کارت', 'copy_text' => ['text' => $copyCardNumber]]];
        }
        $cardRows[] = [['text' => '📋 کپی مبلغ دقیق ریالی', 'copy_text' => ['text' => (string) $amountRial]]];
        $cardRows[] = [['text' => '✅ پرداخت کردم، ارسال رسید', 'callback_data' => 'agent_receipt_ready']];
        $cardRows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'account']];
        $cardPaymentKeyboard = json_encode(['inline_keyboard' => $cardRows], JSON_UNESCAPED_UNICODE);
        $amountLabel = $linkedInvoiceId !== '' ? 'مبلغ سفارش' : 'مبلغ شارژ کیف پول';
        sendmessage($from_id, $cardInfo . "\n\n💰 " . $amountLabel . ": <b>" . number_format($amount) . " تومان</b>\n💵 مبلغ دقیق قابل واریز: <b>" . number_format($amountRial) . " ریال</b>\n🧾 کد پیگیری: <code>{$orderId}</code>\n\nپس از واریز، دکمه «پرداخت کردم، ارسال رسید» را بزن و تصویر رسید را همین‌جا بفرست.", $cardPaymentKeyboard, 'HTML');
        yazidAgentSendPaymentHelp('card');
        return true;
    }

    if ($gateway === 'aqayepardakht') {
        $pay = createPayaqayepardakht($amount, $orderId);
        if (($pay['status'] ?? '') !== 'success' || empty($pay['transid'])) return yazidAgentPaymentFailed();
        $method = 'aqayepardakht'; $dec = (string) $pay['transid'];
        $url = 'https://panel.aqayepardakht.ir/startpay/' . rawurlencode($dec);
    } elseif ($gateway === 'zarinpal') {
        $pay = createPayZarinpal($amount, $orderId);
        if ((int) ($pay['data']['code'] ?? 0) !== 100 || empty($pay['data']['authority'])) return yazidAgentPaymentFailed();
        $method = 'zarinpal'; $dec = (string) $pay['data']['authority'];
        $url = 'https://www.zarinpal.com/pg/StartPay/' . rawurlencode($dec);
    } elseif ($gateway === 'variza') {
        $pay = createPayVariza($amount, $orderId);
        if (empty($pay['pay_url']) || empty($pay['slug'])) return yazidAgentPaymentFailed();
        $method = 'variza'; $dec = (string) $pay['slug']; $url = (string) $pay['pay_url'];
    } elseif ($gateway === 'plisio' || $gateway === 'nowpayment') {
        $rates = rate_arze();
        if (!is_array($rates) || empty($rates['USD'])) return yazidAgentPaymentFailed();
        $usd = (float) $rates['USD'];
        $usdPrice = $amount / $usd;
        if ($gateway === 'plisio') {
            if ($usdPrice <= 1) return yazidAgentPaymentFailed();
            $pay = plisio($orderId, $usdPrice, $from_id);
            if (empty($pay['invoice_url']) || empty($pay['txn_id'])) return yazidAgentPaymentFailed();
            $method = 'plisio'; $dec = (string) $pay['txn_id']; $url = (string) $pay['invoice_url'];
        } else {
            $pay = nowPayments('invoice', $usdPrice, $orderId, 'Reseller topup - ' . $from_id);
            if (empty($pay['invoice_url']) || empty($pay['id'])) return yazidAgentPaymentFailed();
            $method = 'nowpayment'; $dec = (string) $pay['id']; $url = (string) $pay['invoice_url'];
        }
    } elseif ($gateway === 'iranpay1') {
        $pay = createInvoiceiranpay1($amount, $orderId);
        if ((string) ($pay['status'] ?? '') !== '100' || empty($pay['Authority']) || empty($pay['payment_url_bot'])) return yazidAgentPaymentFailed();
        $method = 'Currency Rial 1'; $dec = (string) $pay['Authority']; $url = (string) $pay['payment_url_bot'];
    } elseif ($gateway === 'iranpay2') {
        $pay = cubepay($orderId, $amount, $from_id);
        if (empty($pay['success']) || empty($pay['payment_link'])) return yazidAgentPaymentFailed();
        $method = 'Currency Rial 2'; $dec = (string) ($pay['authority'] ?? '');
        $url = (string) $pay['payment_link'];
    } elseif ($gateway === 'iranpay4') {
        $pay = createPayiranpay4($amount, $orderId, $from_id);
        if (empty($pay['success']) || empty($pay['payment_link'])) return yazidAgentPaymentFailed();
        $method = 'AbanGateway'; $dec = (string) ($pay['authority'] ?? '');
        $url = (string) $pay['payment_link'];
    } elseif ($gateway === 'iranpay3') {
        $rates = rate_arze();
        if (!is_array($rates) || empty($rates['TRX'])) return yazidAgentPaymentFailed();
        $pay = createInvoice($amount / (float) $rates['TRX']);
        if (empty($pay['success']) || empty($pay['data']['id'])) return yazidAgentPaymentFailed();
        $method = 'Currency Rial 3'; $dec = (string) $pay['data']['id'];
        yazidAgentPaymentInsert($orderId, $method, (int) $from_id, $amount, $dec);
        $linkOrder();
        savedata('clear', 'id_order', $orderId);
        step('getresidcart', $from_id);
        $voucherKeyboard = json_encode(['inline_keyboard' => [[['text' => 'باز کردن درگاه پرداخت', 'url' => 'https://t.me/AvidTrx_Bot?start=' . rawurlencode($dec)]]]], JSON_UNESCAPED_UNICODE);
        sendmessage($from_id, "🇮🇷 <b>ایران‌پی ۳</b>\nفاکتور: <code>{$orderId}</code>\nمبلغ: " . number_format($amount) . " تومان\nابتدا پرداخت را در ربات درگاه انجام بده، سپس رسید/کد پرداخت را همین‌جا ارسال کن تا مدیر بررسی کند.", $voucherKeyboard, 'HTML');
        yazidAgentSendPaymentHelp('iranpay3');
        return true;
    } elseif ($gateway === 'digi') {
        $rates = rate_arze();
        $wallet = trim((string) config_get('pay', 'walletaddress', ''));
        if (!is_array($rates) || empty($rates['TRX']) || $wallet === '') return yazidAgentPaymentFailed();
        $trx = round($amount / (float) $rates['TRX'], 2);
        if ($trx <= 1) return yazidAgentPaymentFailed();
        $method = 'arze digital offline';
        yazidAgentPaymentInsert($orderId, $method, (int) $from_id, $amount);
        $linkOrder();
        savedata('clear', 'id_order', $orderId);
        step('getresidcart', $from_id);
        sendmessage($from_id, "₿ <b>پرداخت رمزارزی</b>\n\nآدرس کیف پول: <code>" . htmlspecialchars($wallet, ENT_QUOTES, 'UTF-8') . "</code>\nمقدار تقریبی: <b>{$trx} TRX</b>\nمبلغ فاکتور: " . number_format($amount) . " تومان\nکد پیگیری: <code>{$orderId}</code>\n\nپس از پرداخت، رسید را ارسال کن.", $keyboard, 'HTML');
        yazidAgentSendPaymentHelp('digi');
        return true;
    } elseif ($gateway === 'star') {
        $rates = rate_arze();
        if (!is_array($rates) || empty($rates['USD'])) return yazidAgentPaymentFailed();
        $starAmount = (int) round($amount / ((float) $rates['USD'] * 0.016));
        if ($starAmount < 1) return yazidAgentPaymentFailed();
        $invoice = telegram('createInvoiceLink', [
            'title' => $linkedInvoiceId !== '' ? 'YAZID reseller order payment' : 'YAZID reseller wallet top-up',
            'description' => ($linkedInvoiceId !== '' ? 'Order payment ' : 'Wallet top-up ') . $orderId,
            'payload' => $orderId,
            'currency' => 'XTR',
            'prices' => json_encode([['label' => 'Top up', 'amount' => $starAmount]]),
        ]);
        if (empty($invoice['ok']) || empty($invoice['result'])) return yazidAgentPaymentFailed();
        $method = 'Star Telegram'; $dec = (string) $starAmount; $url = (string) $invoice['result'];
    }

    if ($method === '' || $url === '') return yazidAgentPaymentFailed();
    yazidAgentPaymentInsert($orderId, $method, (int) $from_id, $amount, $dec);
    $linkOrder();
    yazidAgentPaymentSendLink($orderId, $method, $amount, $url, $gateway === 'star' ? 'پرداخت با Telegram Stars' : 'پرداخت آنلاین', $linkedInvoiceId !== '');
    yazidAgentSendPaymentHelp($gateway);
    return true;
}

function yazidAgentPaymentFailed(): bool
{
    global $from_id, $keyboard;
    sendmessage($from_id, '❌ ساخت فاکتور پرداخت ناموفق بود. کلید API، آدرس درگاه و تنظیمات همین ربات را بررسی کن.', $keyboard, 'HTML');
    step('home', $from_id);
    return false;
}
