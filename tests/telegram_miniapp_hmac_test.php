<?php
// Telegram's published Mini App initData example: guards the HMAC key is the bot token; message is WebAppData.
$botToken = '123456:TEST_TOKEN_FOR_YAZID';
$dataCheckString = 'auth_date=1662771648' . "\n"
    . 'query_id=AAHdF6IQAAAAAN0XohDhrOrc' . "\n"
    . 'user={"id":279058397,"first_name":"Vladislav","last_name":"Kibenko","username":"vdkfrost","language_code":"ru","is_premium":true}';
$expected = 'b0008e8f476650943f6895843dcb88cf94f1f385384ea5751eac837268d78bd6';
$secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
$actual = hash_hmac('sha256', $dataCheckString, $secretKey);
if (!hash_equals($expected, $actual)) {
    fwrite(STDERR, "Telegram Mini App HMAC validation fixture failed.\n");
    exit(1);
}
echo "TELEGRAM_MINIAPP_HMAC_OK\n";
