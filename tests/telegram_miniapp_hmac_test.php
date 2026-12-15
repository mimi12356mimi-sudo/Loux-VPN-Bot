<?php
// Telegram's published Mini App initData example: guards the HMAC argument order.
$botToken = '5768337691:AAH5YkoiEuPk8-FZa32hStHTqXiLPtAEhx8';
$dataCheckString = 'auth_date=1662771648' . "\n"
    . 'query_id=AAHdF6IQAAAAAN0XohDhrOrc' . "\n"
    . 'user={"id":279058397,"first_name":"Vladislav","last_name":"Kibenko","username":"vdkfrost","language_code":"ru","is_premium":true}';
$expected = '842811b8b9f242ee8a2be0dbf9d89adb6a3802d6bbeb89459a872ee6ce1885b9';
$secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
$actual = hash_hmac('sha256', $dataCheckString, $secretKey);
if (!hash_equals($expected, $actual)) {
    fwrite(STDERR, "Telegram Mini App HMAC validation fixture failed.\n");
    exit(1);
}
echo "TELEGRAM_MINIAPP_HMAC_OK\n";
