<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$func = file_get_contents($root . '/vpnbot/Default/func.php');
$index = file_get_contents($root . '/vpnbot/Default/index.php');

$checks = [
    'random rial amount is unique among pending card invoices' => str_contains($func, 'yazidAgentUniqueCardRialAmount')
        && str_contains($func, "payment_Status = 'Unpaid' AND dec_not_confirmed = ?"),
    'copy buttons use Telegram copy_text' => str_contains($func, "'copy_text' => ['text' => $copyCardNumber]")
        && str_contains($func, "'copy_text' => ['text' => (string) $amountRial]"),
    'receipt action is present and handled' => str_contains($func, "'callback_data' => 'agent_receipt_ready'")
        && str_contains($index, '$datain ===') && str_contains($index, 'agent_receipt_ready'),
    'receipt report falls back to main report group and uses deposit topic' => str_contains($func, "name = 'Channel_Report'")
        && str_contains($func, "config_get('topic', 'depositreport'"),
    'receipt group delivery uses resolved topic id' => str_contains($index, '$receiptTarget')
        && str_contains($index, "$groupReceipt") && str_contains($index, "message_thread_id'] = (int) $receiptTarget"),
];

foreach ($checks as $name => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
}
echo "OK: reseller card payment and receipt routing contracts\n";
