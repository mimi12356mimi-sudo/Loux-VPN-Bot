<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/panel/factory_bridge_auth.php';

$secret = str_repeat('a', 64);
$body = '{"action":"backup_list","bot_id":"987654321","customer_telegram_id":"123456789"}';
$signature = '02e2e5c35c512560afd97931580215ae062e9af43f79991c487e16f71e21d67f';
$args = [$secret, 'POST', '/panel/factory_bridge.php', '1800000000',
    'factory-cross-language-0001', $signature, $body, 1800000030];
if (yazid_bridge_auth_error(...$args) !== null) {
    throw new RuntimeException('Python Factory HMAC fixture was rejected by the PHP Suite verifier.');
}
$modified = $args;
$modified[6] .= ' ';
if (yazid_bridge_auth_error(...$modified) !== 'invalid_signature') {
    throw new RuntimeException('Modified raw body was not rejected.');
}
$stale = $args;
$stale[7] = 1800000400;
if (yazid_bridge_auth_error(...$stale) !== 'stale_request') {
    throw new RuntimeException('Stale signed request was not rejected.');
}
$wrongPath = $args;
$wrongPath[2] = '/panel/other.php';
if (yazid_bridge_auth_error(...$wrongPath) !== 'invalid_auth_headers') {
    throw new RuntimeException('Unexpected bridge path was not rejected.');
}
if (yazid_bridge_auth_error('short', 'POST', '/panel/factory_bridge.php',
    '1800000000', 'factory-cross-language-0001', $signature, $body, 1800000030) !== 'bridge_not_configured') {
    throw new RuntimeException('Short shared secret was not rejected.');
}
echo "FACTORY_BRIDGE_HMAC_CROSS_LANGUAGE_OK\n";
