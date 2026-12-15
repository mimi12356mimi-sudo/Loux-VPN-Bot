<?php
// Telegram's published Mini App initData example: guards the HMAC argument order.
$botToken = '5768337691:AAH5YkoiEuPk8-FZa32hStHTqXiLPtAEhx8';
$dataCheckString = 'auth_date=1662771648' . "\n"
    . 'query_id=AAHdF6IQAAAAAN0XohDhrOrc' . "\n"
    . 'user={"id":279058397,"first_name":"Vladislav","last_name":"Kibenko","username":"vdkfrost","language_code":"ru","is_premium":true}';
$expected = 'c501b71e775f74ce10e377dea85a7ea24ecd640b223ea86dfe453e0eaed2e2b2';
$secretKey = hash_hmac('sha256', 'WebAppData', $botToken, true);
$actual = hash_hmac('sha256', $dataCheckString, $secretKey);
if (!hash_equals($expected, $actual)) {
    fwrite(STDERR, "Telegram Mini App HMAC validation fixture failed.\n");
    exit(1);
}
echo "TELEGRAM_MINIAPP_HMAC_OK\n";
