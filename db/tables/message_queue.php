<?php

return [
    'create' => <<<SQL
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        chat_id VARCHAR(64) NOT NULL,
        method VARCHAR(64) NOT NULL,
        payload_json LONGTEXT NOT NULL,
        status ENUM('pending','sending','sent','failed','cancelled') NOT NULL DEFAULT 'pending',
        attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        available_at DATETIME NOT NULL,
        batch_key CHAR(64) NULL,
        locked_at DATETIME NULL,
        sent_at DATETIME NULL,
        last_error TEXT NULL,
        idempotency_key CHAR(64) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_message_queue_idempotency (idempotency_key)
        SQL,
    'columns' => [
        ['batch_key', null, 'CHAR(64) NULL'],
    ],
];
