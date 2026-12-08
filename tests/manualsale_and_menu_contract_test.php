<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/api/panels.php');
$product = file_get_contents($root . '/panel/product.php');
$admin = file_get_contents($root . '/admin.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$config = file_get_contents($root . '/db/tables/config.php');
$labels = file_get_contents($root . '/lang/fa.php');

$checks = [
    'Manualsale panel creation does not require remote panel credentials' =>
        str_contains($api, '$isManualSale = $panelType === \'Manualsale\';')
        && str_contains($api, "if (!\$isManualSale) {\n        requireFields(\$data, ['url', 'username_panel', 'password_panel']);")
        && str_contains($api, "'url_panel' => \$isManualSale ? 'null'")
        && str_contains($api, "'type' => \$panelType"),
    'product form keeps panel and category selectors distinct' =>
        str_contains($product, 'name="category_product"')
        && str_contains($product, 'name="namepanel"')
        && str_contains($product, '🗂 دسته‌بندی محصول')
        && str_contains($product, '🧩 پنل فروش / محل ارائه')
        && str_contains($product, "=== 'Manualsale' ? ' · فروش دستی'"),
    'legacy Telegram Manualsale setup and inventory remain available' =>
        str_contains($admin, 'typepanel#')
        && str_contains($admin, '"Manualsale"')
        && str_contains($admin, 'manualsell'),
    'customer menu defaults to the requested eight editable actions' =>
        str_contains($config, '"text_sell"')
        && str_contains($config, '"text_usertest"')
        && str_contains($config, '"accountwallet"')
        && str_contains($config, '"text_Purchased_services"')
        && str_contains($config, '"text_help"')
        && str_contains($config, '"text_support"')
        && str_contains($config, '"text_requestagent"')
        && str_contains($config, '"text_agentpanel"'),
    'default customer-facing labels are branded and editable through text keys' =>
        str_contains($labels, "'sell' => '⚡ خرید کانفیگ'")
        && str_contains($labels, "'userTest' => '🧪 تست رایگان'")
        && str_contains($labels, "'accountWallet' => '💰 کیف پول و شارژ'")
        && str_contains($labels, "'purchasedServices' => '🗂 کانفیگ‌های من'")
        && str_contains($labels, "'help' => '📡 راهنمای اتصال'")
        && str_contains($labels, "'support' => '🎧 پشتیبانی'")
        && str_contains($labels, "'requestAgent' => '🤝 درخواست نمایندگی'")
        && str_contains($labels, "'agentPanel' => '🏢 پنل نمایندگی'"),
    'independent storefront is not exposed in customer menus' =>
        !str_contains($keyboard, 'text_manual_store')
        && !str_contains(file_get_contents($root . '/vpnbot/Default/keyboard.php'), 'text_manual_store')
        && !str_contains(file_get_contents($root . '/vpnbot/Default/index.php'), 'manual_store_handle_customer'),
    'test access policy entry is in general settings keyboard' =>
        str_contains($keyboard, "'setTestAccountLimitAll'")
        && str_contains(file_get_contents($root . '/panel/test_access_admin.php'), "\$textbotlang['keyboard']['setTestAccountLimitAll']"),
];

foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "YAZID menu/manual-sale contract failed: {$name}\n");
        exit(1);
    }
}
echo "YAZID_MANUALSALE_AND_MENU_CONTRACT_OK\n";
