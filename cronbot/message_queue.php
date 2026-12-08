<?php
/**
 * Durable Telegram delivery queue.
 *
 * Payloads may use any Telegram Bot API method accepted by telegram(), including
 * photo/video/document/audio/voice/animation/sticker/video_note and media groups.
 * Media IDs and media-group JSON are stored as ordinary JSON; never persist bot tokens.
 */

function yazid_message_queue_enqueue(PDO $pdo, string $chatId, string $method, array $payload, ?string $idempotencyKey = null, ?string $batchKey = null): int
{
    $chatId = trim($chatId);
    if ($chatId === '' || !preg_match('/^[0-9A-Za-z_:-]{1,64}$/', $chatId)) {
        throw new InvalidArgumentException('Invalid Telegram chat identifier');
    }
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]{1,63}$/', $method)) {
        throw new InvalidArgumentException('Invalid Telegram method');
    }
    $payload['chat_id'] = $chatId;
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $keyMaterial = $idempotencyKey ?? bin2hex(random_bytes(24));
    $dedupe = hash('sha256', $keyMaterial);

    $stmt = $pdo->prepare(
        "INSERT INTO message_queue (chat_id, method, payload_json, status, attempts, available_at, idempotency_key, batch_key)
         VALUES (?, ?, ?, 'pending', 0, UTC_TIMESTAMP(), ?, ?)
         ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)"
    );
    $stmt->execute([$chatId, $method, $encoded, $dedupe, $batchKey]);
    return (int) $pdo->lastInsertId();
}


function yazid_message_queue_cancel_batch(PDO $pdo, string $batchKey): int
{
    if (!preg_match('/^[a-f0-9]{64}$/', $batchKey)) return 0;
    $stmt = $pdo->prepare(
        "UPDATE message_queue SET status = 'cancelled', locked_at = NULL
         WHERE batch_key = ? AND status = 'pending'"
    );
    $stmt->execute([$batchKey]);
    return $stmt->rowCount();
}

function yazid_message_queue_claim(PDO $pdo): ?array
{
    $pdo->beginTransaction();
    try {
        // Recover jobs abandoned by a killed worker. The retry count remains intact.
        $pdo->exec(
            "UPDATE message_queue
             SET status = 'pending', locked_at = NULL, available_at = UTC_TIMESTAMP()
             WHERE status = 'sending' AND locked_at < (UTC_TIMESTAMP() - INTERVAL 5 MINUTE)"
        );
        $row = $pdo->query(
            "SELECT id, chat_id, method, payload_json, attempts
             FROM message_queue
             WHERE status = 'pending' AND available_at <= UTC_TIMESTAMP()
             ORDER BY id ASC LIMIT 1 FOR UPDATE"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->commit();
            return null;
        }
        $update = $pdo->prepare(
            "UPDATE message_queue SET status = 'sending', attempts = attempts + 1, locked_at = UTC_TIMESTAMP()
             WHERE id = ? AND status = 'pending'"
        );
        $update->execute([(int) $row['id']]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            return null;
        }
        $pdo->commit();
        $row['attempts'] = (int) $row['attempts'] + 1;
        return $row;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function yazid_message_queue_complete(PDO $pdo, int $id, bool $success, string $error = '', int $retryAfter = 0, int $attempts = 0): void
{
    if ($success) {
        $stmt = $pdo->prepare(
            "UPDATE message_queue SET status = 'sent', sent_at = UTC_TIMESTAMP(), locked_at = NULL,
             last_error = NULL WHERE id = ? AND status = 'sending'"
        );
        $stmt->execute([$id]);
        return;
    }

    $retryable = $attempts < 8;
    $delay = max(1, $retryAfter > 0 ? $retryAfter : min(3600, 5 * (2 ** min(8, $attempts))));
    if ($retryable) {
        $stmt = $pdo->prepare(
            "UPDATE message_queue SET status = 'pending', available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$delay} SECOND),
             locked_at = NULL, last_error = ? WHERE id = ? AND status = 'sending'"
        );
        $stmt->execute([mb_substr($error, 0, 2000), $id]);
    } else {
        $stmt = $pdo->prepare(
            "UPDATE message_queue SET status = 'failed', locked_at = NULL, last_error = ?
             WHERE id = ? AND status = 'sending'"
        );
        $stmt->execute([mb_substr($error, 0, 2000), $id]);
    }
}

function yazid_message_queue_process(PDO $pdo, int $limit = 20): int
{
    if (!function_exists('telegram')) return 0;
    $processed = 0;
    $limit = max(1, min(100, $limit));
    while ($processed < $limit) {
        $job = yazid_message_queue_claim($pdo);
        if (!$job) break;
        $payload = json_decode((string) $job['payload_json'], true);
        $success = false;
        $error = 'Invalid queued payload';
        $retryAfter = 0;
        $attemptCount = (int) $job['attempts'];
        if (is_array($payload)) {
            $pinAfter = !empty($payload['_pin_after']);
            unset($payload['_pin_after']);
            try {
                $method = (string) $job['method'];
                if ($method === 'sendMessage' && function_exists('splitTelegramText') && isset($payload['text'])) {
                    $chunks = splitTelegramText((string) $payload['text']);
                    $response = ['ok' => false];
                    foreach ($chunks as $index => $chunk) {
                        $chunkPayload = $payload;
                        $chunkPayload['text'] = $chunk;
                        if ($index !== array_key_last($chunks)) unset($chunkPayload['reply_markup']);
                        $response = telegram($method, $chunkPayload);
                        if (empty($response['ok'])) break;
                    }
                } else {
                    $response = telegram($method, $payload);
                }
                $success = !empty($response['ok']);
                if (!$success) {
                    $error = (string) ($response['description'] ?? 'Telegram delivery failed');
                    $errorCode = (int) ($response['error_code'] ?? 0);
                    if (in_array($errorCode, [400, 401, 403, 404], true)) {
                        $attemptCount = 8; // permanent Telegram rejection; do not retry a bad payload or blocked chat
                    }
                    if ($errorCode === 429) {
                        $retryAfter = max(1, (int) ($response['parameters']['retry_after'] ?? 1));
                    }
                } elseif ($pinAfter && !empty($response['result']['message_id'])) {
                    $pin = telegram('pinChatMessage', [
                        'chat_id' => (string) $job['chat_id'],
                        'message_id' => (int) $response['result']['message_id'],
                    ]);
                    if (empty($pin['ok'])) {
                        error_log('[YAZID message queue] delivery succeeded but pin failed for job ' . $job['id']);
                    }
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
        yazid_message_queue_complete($pdo, (int) $job['id'], $success, $error, $retryAfter, $attemptCount);
        $processed++;
    }
    return $processed;
}
