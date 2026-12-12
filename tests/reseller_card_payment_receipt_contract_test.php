<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$func = file_get_contents($root . '/vpnbot/Default/func.php');
$index = file_get_contents($root . '/vpnbot/Default/index.php');
$mainIndex = file_get_contents($root . '/index.php');

$checks = [
    'random rial amount is unique across all active reseller card receipts' => str_contains($func, 'yazidAgentUniqueCardRialAmount')
        && str_contains($func, "payment_Status IN ('Unpaid', 'waiting') AND (dec_not_confirmed = ? OR dec_not_confirmed LIKE CONCAT(?, '\\n%'))")
        && !str_contains($func, "WHERE bottype = ? AND Payment_Method = 'cart to cart'"),
    'main suite creates a unique rial amount without changing invoice price' => str_contains($mainIndex, '$baseRialAmount = $invoiceAmount * 10')
        && str_contains($mainIndex, '$baseRialAmount + random_int(100, 999)')
        && str_contains($mainIndex, 'dec_not_confirmed) VALUES (?,?,?,?,?,?,?)')
        && str_contains($mainIndex, '$price_copy = $uniqueRialAmount')
        && str_contains($mainIndex, "payment_Status IN ('Unpaid', 'waiting') AND (dec_not_confirmed = ? OR dec_not_confirmed LIKE CONCAT(?, '\\n%'))"),
    'main receipt report preserves and displays the exact rial amount' => str_contains($mainIndex, '$exactRialAmount')
        && str_contains($mainIndex, 'مبلغ دقیق قابل واریز')
        && str_contains($mainIndex, '$receiptDetails'),
    'copy buttons use Telegram copy_text' => str_contains($func, 'copy_text')
        && str_contains($func, '$copyCardNumber') && str_contains($func, '$amountRial'),
    'receipt action is present and handled' => str_contains($func, "'callback_data' => 'agent_receipt_ready'")
        && str_contains($index, '$datain ===') && str_contains($index, 'agent_receipt_ready'),
    'receipt report uses reseller payments topic or main financial topic fallback' => str_contains($func, "name = 'Channel_Report'")
        && str_contains($func, '$agentTopics')
        && str_contains($func, "'depositreport'"),
    'receipt group delivery uses resolved topic id' => str_contains($index, '$receiptTarget')
        && str_contains($index, '$groupReceipt') && str_contains($index, "message_thread_id'] = (int) "),
    'receipt delivery uses the active reseller bot token, not the parent API token' => (function () use ($index): bool {
        $start = strpos($index, '    $adminDeliveryOk = true;');
        $end = strpos($index, '    step(\'home\', $from_id);', $start ?: 0);
        if ($start === false || $end === false) return false;
        $delivery = substr($index, $start, $end - $start);
        return !str_contains($delivery, '$APIKEY')
            && str_contains($delivery, "telegram('sendphoto'")
            && str_contains($delivery, "telegram('sendmessage'");
    })(),
    'insufficient-balance purchase offers top-up or exact invoice payment' => str_contains($index, "'agent_purchase_pay_order'")
        && str_contains($index, "'agent_purchase_payment_choice'")
        && str_contains($index, "'get_agent_order_payment'"),
    'invoice payment is linked to the purchase and settled as a service order' => str_contains($func, 'string $linkedInvoiceId =')
        && str_contains($func, 'linkPaymentToOrder($orderId')
        && str_contains($func, 'DirectPayment($order_id, $image)')
        && str_contains($func, 'yazid_manual_store_wallet_balance')
        && str_contains($func, 'yazid_manual_store_update_json_wallet')
        && str_contains($func, 'GET_LOCK'),
    'reseller order payment is card-only and uses the exact invoice amount' => str_contains($index, "'agentpay_card'")
        && str_contains($index, 'yazidAgentCreatePayment(\'card\', $orderAmount'),
    'main suite offers top-up or direct invoice payment when direct purchase is disabled' => str_contains($mainIndex, 'purchase_topup_balance')
        && str_contains($mainIndex, 'purchase_pay_order')
        && str_contains($mainIndex, 'step(\'get_step_payment_buy\', $from_id)'),
    'main suite keeps invoice base amount separate from random card transfer amount' => str_contains($mainIndex, '$invoiceAmount = (int) $user[\'Processing_value\']')
        && str_contains($mainIndex, '$uniqueRialAmount')
        && str_contains($mainIndex, '$invoiceAmount, $payment_Status, $Payment_Method, (string) $uniqueRialAmount')
];

foreach ($checks as $name => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
}
echo "OK: reseller card payment and receipt routing contracts\n";
