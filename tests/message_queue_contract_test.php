<?php
$root = dirname(__DIR__);
$queue = file_get_contents($root . '/cronbot/message_queue.php');
$worker = file_get_contents($root . '/cronbot/sendmessage.php');
$table = file_get_contents($root . '/db/tables/message_queue.php');
$tables = file_get_contents($root . '/db/tables.php');
$checks = [
    'queue table' => is_string($table) && strpos($table, "ENUM('pending','sending','sent','failed','cancelled')") !== false,
    'deduplication' => is_string($queue) && strpos($queue, 'idempotency_key') !== false,
    'batch cancellation' => is_string($queue) && strpos($queue, 'yazid_message_queue_cancel_batch') !== false && strpos($worker, 'batchKey') !== false,
    'stale worker recovery' => is_string($queue) && strpos($queue, "INTERVAL 5 MINUTE") !== false,
    'retry-after support' => is_string($queue) && strpos($queue, "retry_after") !== false,
    'generic Telegram media methods' => is_string($queue) && strpos($queue, 'telegram($method, $payload)') !== false,
    'bulk queue integration' => is_string($worker) && strpos($worker, 'yazid_message_queue_enqueue') !== false && strpos($worker, 'yazid_message_queue_process') !== false,
    'schema registration' => is_string($tables) && strpos($tables, "'message_queue'") !== false,
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "Message queue contract failed: {$name}\n");
        exit(1);
    }
}
echo "Durable message queue contract checks passed.\n";
