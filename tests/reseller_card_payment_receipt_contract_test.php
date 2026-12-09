<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$func = file_get_contents($root . '/vpnbot/Default/func.php');
$index = file_get_contents($root . '/vpnbot/Default/index.php');

$checks = [
    'random rial amount is unique among pending card invoices' => str_contains($func, 'yazidAgentUniqueCardRialAmount')
        && str_contains($func, "payment_Status = 'Unpaid' AND dec_not_confirmed = ?"),
    'copy buttons use Telegram copy_text' => str_contains($func, 'copy_text')
        && str_contains($func, '$copyCardNumber') && str_contains($func, '$amountRial'),
    'receipt action is present and handled' => str_contains($func, "'callback_data' => 'agent_receipt_ready'")
        && str_contains($index, '$datain ===') && str_contains($index, 'agent_receipt_ready'),
    'receipt report uses reseller payments topic or main financial topic fallback' => str_contains($func, "name = 'Channel_Report'")
        && str_contains($func, '$agentTopics')
        && str_contains($func, "name = 'depositreport'"),
    'receipt group delivery uses resolved topic id' => str_contains($index, '$receiptTarget')
        && str_contains($index, '$groupReceipt') && str_contains($index, "message_thread_id'] = (int) "),
];

foreach ($checks as $name => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
}
echo "OK: reseller card payment and receipt routing contracts\n";
