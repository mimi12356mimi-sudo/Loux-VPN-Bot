<?php
return [
    'create' => <<<SQL
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bot_token VARCHAR(200) NOT NULL,
        telegram_update_id BIGINT UNSIGNED NULL,
        user_id VARCHAR(64) NOT NULL,
        user_bottype VARCHAR(200) NULL,
        wallet_type VARCHAR(10) NOT NULL DEFAULT 'sql',
        product_id BIGINT UNSIGNED NOT NULL,
        product_title VARCHAR(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        price BIGINT UNSIGNED NOT NULL,
        wallet_debit BIGINT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(10) NOT NULL DEFAULT 'TOMAN',
        inventory_id BIGINT UNSIGNED NULL,
        delivery_type VARCHAR(12) NOT NULL,
        delivery_payload MEDIUMBLOB NOT NULL,
        file_name VARCHAR(255) NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'pending',
        delivery_started_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        delivered_at TIMESTAMP NULL DEFAULT NULL
        SQL,
    'columns' => [
        ['user_bottype', null, 'VARCHAR(200) NULL'],
        ['wallet_type', 'sql', "VARCHAR(10) NOT NULL DEFAULT 'sql'"],
        ['wallet_debit', 0, 'BIGINT UNSIGNED NOT NULL DEFAULT 0'],
        ['delivery_started_at', null, 'TIMESTAMP NULL DEFAULT NULL'],
    ],
];
