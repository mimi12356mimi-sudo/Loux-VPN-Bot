<?php
return [
    'create' => <<<SQL
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bot_token VARCHAR(200) NOT NULL,
        category_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        description TEXT NULL,
        price BIGINT UNSIGNED NOT NULL DEFAULT 0,
        currency VARCHAR(10) NOT NULL DEFAULT 'TOMAN',
        delivery_mode VARCHAR(12) NOT NULL DEFAULT 'single',
        shared_delivery_type VARCHAR(12) NULL,
        shared_payload MEDIUMBLOB NULL,
        shared_file_name VARCHAR(255) NULL,
        shared_mime_type VARCHAR(120) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        SQL,
];
