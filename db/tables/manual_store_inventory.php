<?php
return [
    'create' => <<<SQL
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bot_token VARCHAR(200) NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        delivery_type VARCHAR(12) NOT NULL,
        payload MEDIUMBLOB NOT NULL,
        file_name VARCHAR(255) NULL,
        mime_type VARCHAR(120) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'available',
        order_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        SQL,
];
