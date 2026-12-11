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
expectValid($base + ['action' => 'backup_sql_export'], 'backup_sql_export');
expectValid($base + ['action' => 'backup_create'], 'backup_create');
expectValid($base + ['action' => 'backup_list'], 'backup_list');
expectValid($base + ['action' => 'backup_reset'], 'backup_reset');
expectValid($base + ['action' => 'backup_import', 'file_name' => 'customer-backup.sql', 'file_base64' => str_repeat('A', 100)], 'backup_import');
expectValid($base + ['action' => 'backup_restore', 'backup_id' => 'backup_12345678'], 'backup_restore');
expectValid($base + ['action' => 'backup_delete', 'backup_id' => 'backup_12345678'], 'backup_delete');
expectValid(['action' => 'provision', 'customer_telegram_id' => '123456789', 'bot_token' => '123456:abcdefghijklmnopqrstuvwxyz_ABC-123'], 'provision');
expectValid(['action' => 'lifecycle', 'customer_telegram_id' => '123456789', 'bot_id' => '987654321', 'operation' => 'pause'], 'lifecycle');
expectValid($base + ['action' => 'token_rotate', 'bot_token' => '987654321:abcdefghijklmnopqrstuvwxyz_ABC-123'], 'token_rotate');
expectValid($base + ['action' => 'admin_change', 'new_admin_telegram_id' => '1234567890'], 'admin_change');
expectValid($base + ['action' => 'transfer', 'new_owner_telegram_id' => '1234567890'], 'transfer');
expectValid($base + ['action' => 'settings_get'], 'settings_get');
expectValid($base + ['action' => 'text_catalog', 'query' => 'خرید', 'offset' => 0], 'text_catalog');
expectValid($base + ['action' => 'text_catalog', 'query' => '*', 'offset' => 20], 'text_catalog paginated');
expectValid($base + ['action' => 'settings_update', 'settings' => ['text_edit' => ['fa' => ['users' => ['text_start' => 'سلام']]]]], 'settings_update text');
expectValid($base + ['action' => 'settings_update', 'settings' => ['button_styles' => ['callback:buy' => 'success']]], 'settings_update button style');
expectValid($base + ['action' => 'settings_update', 'settings' => ['premium_emoji_map' => [['emoji' => '🛒', 'id' => '123456789012345']]]], 'settings_update premium emoji');
expectValid($base + ['action' => 'settings_update', 'settings' => ['button_icons' => ['keyboard:text:سرویس تست' => '123456789012345']]], 'settings_update reply keyboard icon');
expectValid($base + ['action' => 'settings_update', 'settings' => ['button_icons' => ['keyboard:text:سرویس تست' => null]]], 'settings_update remove reply keyboard icon');


expectInvalid($base + ['action' => 'token_rotate', 'bot_token' => 'wrong'], 'invalid token rotation');
expectValid($base + ['action' => 'web_credentials_reset'], 'web_credentials_reset');
expectValid(['action' => 'primary_web_credentials_reset', 'customer_telegram_id' => '123456789'], 'primary_web_credentials_reset');
expectInvalid($base + ['action' => 'web_credentials_reset', 'extra' => 'field'], 'web credential reset rejects extra fields');
expectInvalid(['action' => 'primary_web_credentials_reset', 'customer_telegram_id' => '123456789', 'bot_id' => '987654321'], 'primary web credential reset rejects bot id');
expectInvalid(['action' => 'web_credentials_reset', 'customer_telegram_id' => '123456789', 'bot_id' => 'bad'], 'web credential reset rejects invalid bot id');
expectInvalid($base + ['action' => 'transfer', 'new_owner_telegram_id' => '123456789'], 'transfer to same owner');
expectInvalid($base + ['action' => 'backup_sql_export', 'backup_id' => 'unexpected_id'], 'unexpected backup_sql_export field');
expectInvalid($base + ['action' => 'backup_create', 'backup_id' => 'unexpected_id'], 'unexpected backup_create field');
expectInvalid($base + ['action' => 'backup_reset', 'backup_id' => 'unexpected_id'], 'unexpected backup_reset field');
expectInvalid($base + ['action' => 'backup_import', 'file_name' => 'customer-backup.ybk', 'file_base64' => str_repeat('A', 100)], 'backup import rejects YBK extension');
expectInvalid($base + ['action' => 'backup_import', 'file_name' => 'customer-backup.ybk', 'file_base64' => 'not base64!'], 'backup import rejects malformed base64');
expectInvalid($base + ['action' => 'backup_restore'], 'restore without backup id');
expectInvalid($base + ['action' => 'backup_delete', 'backup_id' => '../escape'], 'unsafe backup id');
expectInvalid($base + ['action' => 'backup_list', 'extra' => 'field'], 'unexpected backup_list field');
expectInvalid(['action' => 'unknown', 'customer_telegram_id' => '123456789'], 'unknown action');
expectInvalid(['action' => 'provision', 'customer_telegram_id' => '123456789', 'bot_token' => 'not-a-token'], 'malformed token');
expectInvalid($base + ['action' => 'text_catalog', 'query' => '', 'offset' => 0], 'empty text catalog query');
expectInvalid($base + ['action' => 'text_catalog', 'query' => '*'], 'missing text catalog offset');
expectInvalid($base + ['action' => 'text_catalog', 'query' => '*', 'offset' => -1], 'negative text catalog offset');
expectInvalid($base + ['action' => 'settings_update', 'settings' => ['unknown_setting' => ['x' => 'y']]], 'unknown settings key');
expectInvalid($base + ['action' => 'settings_update', 'settings' => ['button_styles' => ['callback:buy' => 'purple']]], 'unsupported button style');
expectInvalid($base + ['action' => 'settings_update', 'settings' => ['button_icons' => ['invalid:key' => '123456789012345']]], 'invalid reply keyboard icon key');
expectInvalid($base + ['action' => 'settings_update', 'settings' => ['button_icons' => ['keyboard:text:سرویس تست' => 'not-an-id']]], 'invalid reply keyboard emoji ID');


echo "FACTORY_BRIDGE_PAYLOAD_CONTRACT_OK\n";
