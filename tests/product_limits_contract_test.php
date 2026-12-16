<?php
$root = dirname(__DIR__);
$checks = [
    'db/tables/product.php' => ["['limit_ip'", "['limit_hwid'"],
    'api/product.php' => ["'limit_ip' => max(0, requireInt", "'limit_hwid' => max(0, requireInt"],
    'panel/product.php' => ['name="limit_ip"', 'name="limit_hwid"', 'limit_hwid=?'],
    'panel/js/product.js' => ["edit_limit_hwid", "p.limit_hwid"],
    'admin.php' => ["get_product_ip_limit", "get_product_hwid_limit", "change_product_limit_ip", "change_product_limit_hwid", 'strtr(trim($text)', "'limit_ip' => max(0", "'limit_hwid' => max(0", "':limit_ip' =>", "':limit_hwid' =>"],
    'keyboard.php' => ['محدودیت کاربر/IP', 'محدودیت دستگاه (HWID)'],
    'panels/Api/x-ui_single.php' => ['$limitHwid = 0', '$data["limitHwid"]'],
    'panels/Drivers/XuiSingle.php' => ["limit_hwid", "limitHwid"],
    'panels/Drivers/XuiLegacy.php' => ["supportsIpLimit", "supportsHwidLimit", "limitIp", "limitHwid"],
    'panels/Drivers/VpnUi.php' => ['HWID', "limitIp"],
    'panels/BasePanelDriver.php' => ['supportsIpLimit', 'supportsHwidLimit'],
    'panels.php' => ['does not provide verified simultaneous-IP limit enforcement', 'does not provide verified HWID/device limit enforcement'],
    'db/migrations/017_product_hwid_limit.php' => ["hasColumn('product', 'limit_hwid')", "INT NOT NULL DEFAULT 0"],
];
foreach ($checks as $path => $needles) {
    $content = file_get_contents($root . '/' . $path);
    if (!is_string($content)) {
        fwrite(STDERR, "Missing file: {$path}\n");
        exit(1);
    }
    foreach ($needles as $needle) {
        if (strpos($content, $needle) === false) {
            fwrite(STDERR, "Contract failed: {$path} missing {$needle}\n");
            exit(1);
        }
    }
}
echo "Product IP/HWID limit contract checks passed.\n";
