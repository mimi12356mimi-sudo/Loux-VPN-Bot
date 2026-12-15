<?php
// Telegram's published Mini App initData example: guards the HMAC key is the bot token; message is WebAppData.
$botToken = 'test-bot-token';
$dataCheckString = 'auth_date=1662771648' . "\n"
    . 'query_id=AAHdF6IQAAAAAN0XohDhrOrc' . "\n"
    . 'user={"id":279058397,"first_name":"Vladislav","last_name":"Kibenko","username":"vdkfrost","language_code":"ru","is_premium":true}';
$expected = '5d96c5eed11265e8e95a18199d90e57b413b6ff633b26432a3230540e2b2eb98';
$secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
$actual = hash_hmac('sha256', $dataCheckString, $secretKey);
if (!hash_equals($expected, $actual)) {
    fwrite(STDERR, "Telegram Mini App HMAC validation fixture failed.\n");
    exit(1);
}
echo "TELEGRAM_MINIAPP_HMAC_OK\n";
