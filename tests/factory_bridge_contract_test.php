<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/factory_bridge_contract.php';

function expectValid(array $payload, string $label): void {
    $error = yazid_bridge_validate_payload($payload);
    if ($error !== null) throw new RuntimeException($label . ' should be accepted: ' . $error);
}
function expectInvalid(array $payload, string $label): void {
    if (yazid_bridge_validate_payload($payload) === null) {
        throw new RuntimeException($label . ' should be rejected.');
    }
}

$base = ['customer_telegram_id' => '123456789', 'bot_id' => '987654321'];
expectValid($base + ['action' => 'backup_create'], 'backup_create');
expectValid($base + ['action' => 'backup_list'], 'backup_list');
expectValid($base + ['action' => 'backup_restore', 'backup_id' => 'backup_12345678'], 'backup_restore');
expectValid($base + ['action' => 'backup_delete', 'backup_id' => 'backup_12345678'], 'backup_delete');
expectValid(['action' => 'provision', 'customer_telegram_id' => '123456789', 'bot_token' => '123456:abcdefghijklmnopqrstuvwxyz_ABC-123'], 'provision');
expectValid(['action' => 'lifecycle', 'customer_telegram_id' => '123456789', 'bot_id' => '987654321', 'operation' => 'pause'], 'lifecycle');

expectInvalid($base + ['action' => 'backup_create', 'backup_id' => 'unexpected_id'], 'unexpected backup_create field');
expectInvalid($base + ['action' => 'backup_restore'], 'restore without backup id');
expectInvalid($base + ['action' => 'backup_delete', 'backup_id' => '../escape'], 'unsafe backup id');
expectInvalid($base + ['action' => 'backup_list', 'extra' => 'field'], 'unexpected backup_list field');
expectInvalid(['action' => 'unknown', 'customer_telegram_id' => '123456789'], 'unknown action');
expectInvalid(['action' => 'provision', 'customer_telegram_id' => '123456789', 'bot_token' => 'not-a-token'], 'malformed token');

echo "FACTORY_BRIDGE_PAYLOAD_CONTRACT_OK\n";
