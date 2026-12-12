<?php
declare(strict_types=1);

/**
 * Validate the exact public payload contract shared by YAZID BOT FACTORY.
 * Returns a safe error message, or null when the payload is valid.
 */
function yazid_bridge_validate_payload(array $payload): ?string
{
    $action = $payload['action'] ?? null;
    $customerId = $payload['customer_telegram_id'] ?? null;
    if (!is_string($customerId) || !preg_match('/^[1-9]\\d{4,19}$/', $customerId)) {
        return 'Customer Telegram ID is invalid.';
    }

    $keys = array_keys($payload);
    sort($keys);

    if ($action === 'factory_status' || $action === 'primary_status') {
        $expected = ['action', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected) {
            return 'Factory status request fields are invalid.';
        }
        return null;
    }

    if ($action === 'web_credentials_reset') {
        $expected = ['action', 'bot_id', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])) {
            return 'Web credential reset fields are invalid.';
        }
        return null;
    }

    if ($action === 'primary_web_credentials_reset') {
        $expected = ['action', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected) {
            return 'Primary web credential reset fields are invalid.';
        }
        return null;
    }

    if ($action === 'recover') {
        $expected = ['action', 'bot_token', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_token'] ?? null)
            || !preg_match('/^[0-9]{5,15}:[A-Za-z0-9_-]{20,}$/', $payload['bot_token'])) {
            return 'Recover request fields are invalid.';
        }
        return null;
    }

    if ($action === 'provision') {
        $expected = ['action', 'bot_token', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_token'] ?? null)
            || !preg_match('/^[0-9]{5,15}:[A-Za-z0-9_-]{20,}$/', $payload['bot_token'])) {
            return 'Provision request fields are invalid.';
        }
        return null;
    }

    if ($action === 'lifecycle') {
        $expected = ['action', 'bot_id', 'customer_telegram_id', 'operation'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])
            || !in_array($payload['operation'] ?? null, ['pause', 'resume', 'restart', 'delete'], true)) {
            return 'Lifecycle request fields are invalid.';
        }
        return null;
    }

    if ($action === 'token_rotate') {
        $expected = ['action', 'bot_id', 'bot_token', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])
            || !is_string($payload['bot_token'] ?? null)
            || !preg_match('/^[0-9]{5,15}:[A-Za-z0-9_-]{20,}$/', $payload['bot_token'])) {
            return 'Token rotation request fields are invalid.';
        }
        return null;
    }

    foreach (['admin_change' => 'new_admin_telegram_id', 'transfer' => 'new_owner_telegram_id'] as $ownerAction => $idField) {
        if ($action !== $ownerAction) continue;
        $expected = ['action', 'bot_id', 'customer_telegram_id', $idField];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])
            || !is_string($payload[$idField] ?? null)
            || !preg_match('/^[1-9]\\d{4,19}$/', $payload[$idField])
            || $payload[$idField] === $customerId) {
            return 'Ownership or admin change request fields are invalid.';
        }
        return null;
    }

    if ($action === 'text_catalog') {
        $expected = ['action', 'bot_id', 'customer_telegram_id', 'offset', 'query'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])
            || !is_string($payload['query'] ?? null)
            || mb_strlen(trim($payload['query']), 'UTF-8') < 1
            || mb_strlen($payload['query'], 'UTF-8') > 128
            || !is_int($payload['offset'] ?? null)
            || $payload['offset'] < 0 || $payload['offset'] > 10000) {
            return 'Text catalog request fields are invalid.';
        }
        return null;
    }

    if ($action === 'source_update') {
        $expected = ['action', 'bot_id', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])) {
            return 'Source update request fields are invalid.';
        }
        return null;
    }

    if ($action === 'settings_get') {
        $expected = ['action', 'bot_id', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])) {
            return 'Settings lookup fields are invalid.';
        }
        return null;
    }

    if ($action === 'settings_update') {
        $expected = ['action', 'bot_id', 'customer_telegram_id', 'settings'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])
            || !is_array($payload['settings'] ?? null)
            || array_is_list($payload['settings'])
            || count($payload['settings']) < 1
            || count($payload['settings']) > 4) {
            return 'Settings request fields are invalid.';
        }
        $allowed = ['text_edit', 'button_styles', 'premium_emoji_map', 'button_icons'];
        foreach ($payload['settings'] as $name => $value) {
            if (!in_array($name, $allowed, true) || !is_array($value)) {
                return 'A settings key or value is not supported.';
            }
            if ($name === 'premium_emoji_map' && !array_is_list($value)) {
                return 'Premium emoji settings must be a list.';
            }
            if ($name !== 'premium_emoji_map' && array_is_list($value)) {
                return 'Text and button settings must be objects.';
            }
            if ($name === 'button_icons') {
                foreach ($value as $buttonKey => $emojiId) {
                    if (!is_string($buttonKey) || $buttonKey === '' || strlen($buttonKey) > 191
                        || !preg_match('/^(?:keyboard|inline_keyboard):text:|^callback:|^url:|^webapp:/', $buttonKey)
                        || ($emojiId !== null && (!is_string($emojiId) || !preg_match('/^[0-9]{5,30}$/', $emojiId)))) {
                        return 'Button Premium emoji settings are invalid.';
                    }
                }
            }
            if ($name === 'button_styles') {
                foreach ($value as $buttonKey => $style) {
                    if (!is_string($buttonKey) || $buttonKey === '' || strlen($buttonKey) > 191
                        || !is_string($style)
                        || !in_array($style, ['default', 'primary', 'success', 'danger'], true)) {
                        return 'Button style settings are invalid.';
                    }
                }
            }
        }
        return null;
    }

    if ($action === 'orphan_delete') {
        $expected = ['action', 'bot_id', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])) {
            return 'Orphan delete request fields are invalid.';
        }
        return null;
    }

    if ($action === 'backup_sql_export_orphan') {
        $expected = ['action', 'bot_id', 'customer_telegram_id'];
        sort($expected);
        if ($keys !== $expected || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])) {
            return 'Orphan backup request fields are invalid.';
        }
        return null;
    }

    if ($action === 'backup_import') {
        $expected = ['action', 'bot_id', 'customer_telegram_id', 'file_name', 'file_base64'];
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])
            || !is_string($payload['file_name'] ?? null)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,90}\\.sql$/i', $payload['file_name'])
            || !is_string($payload['file_base64'] ?? null)
            || strlen($payload['file_base64']) > 88 * 1024 * 1024
            || !preg_match('/^[A-Za-z0-9+\\/]+={0,2}$/', $payload['file_base64'])) {
            return 'SQL backup import fields are invalid.';
        }
        return null;
    }

    $backupActions = ['backup_sql_export', 'backup_create', 'backup_create_expiry', 'backup_list', 'backup_restore', 'backup_delete', 'backup_download', 'backup_reset'];
    if (in_array($action, $backupActions, true)) {
        $needsBackupId = in_array($action, ['backup_restore', 'backup_delete', 'backup_download'], true);
        $expected = ['action', 'bot_id', 'customer_telegram_id'];
        if ($needsBackupId) $expected[] = 'backup_id';
        sort($expected);
        if ($keys !== $expected
            || !is_string($payload['bot_id'] ?? null)
            || !preg_match('/^[1-9]\\d{4,14}$/', $payload['bot_id'])) {
            return 'Backup request fields are invalid.';
        }
        if ($needsBackupId
            && (!is_string($payload['backup_id'] ?? null)
                || !preg_match('/^[A-Za-z0-9_-]{8,128}$/', $payload['backup_id']))) {
            return 'Backup identifier is invalid.';
        }
        return null;
    }

    return 'The requested bridge action is not supported.';
}
