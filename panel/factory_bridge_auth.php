<?php
declare(strict_types=1);

/** Cross-language HMAC contract shared with app/integrations/suite_bridge.py. */
function yazid_bridge_auth_error(
    string $secret, string $method, string $path, string $timestamp,
    string $idempotencyKey, string $signature, string $rawBody,
    ?int $now = null, int $maxAgeSeconds = 300
): ?string {
    if (strlen($secret) < 32) return 'bridge_not_configured';
    if (strtoupper(trim($method)) !== 'POST' || $path !== '/panel/factory_bridge.php'
        || !preg_match('/^\d{10}$/', $timestamp)
        || !preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey)
        || !preg_match('/^[a-f0-9]{64}$/', $signature)) return 'invalid_auth_headers';
    if (abs(($now ?? time()) - (int) $timestamp) > $maxAgeSeconds) return 'stale_request';
    $canonical = implode("\n", ['POST', $path, $timestamp, $idempotencyKey, hash('sha256', $rawBody)]);
    if (!hash_equals(hash_hmac('sha256', $canonical, $secret), $signature)) return 'invalid_signature';
    return null;
}
