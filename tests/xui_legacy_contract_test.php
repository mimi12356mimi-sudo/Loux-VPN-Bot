<?php
$root = dirname(__DIR__);
$registry = file_get_contents($root . '/panels/PanelRegistry.php');
$api = file_get_contents($root . '/panels/Api/x-ui_legacy.php');
$driver = file_get_contents($root . '/panels/Drivers/XuiLegacy.php');
$bootstrap = file_get_contents($root . '/panels/bootstrap.php');
$admin = file_get_contents($root . '/admin.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$checks = [
    'registry mapping' => is_string($registry) && strpos($registry, "'x-ui_legacy' => 'XuiLegacy'") !== false,
    'session login' => is_string($api) && strpos($api, "'/login'") !== false && strpos($api, 'CURLOPT_COOKIEJAR') !== false,
    'legacy inbound API' => is_string($api) && strpos($api, '/panel/api/inbounds/list') !== false,
    'client create/update/delete' => is_string($driver) && strpos($driver, 'addClient') !== false && strpos($driver, 'updateClient') !== false && strpos($driver, 'delClient') !== false,
    'renewals use authenticated session driver' => is_string($driver) && strpos($driver, 'function extendService') && strpos($driver, 'function extraVolume') && strpos($driver, 'function extraTime') !== false,
    'limit verification and rollback' => is_string($driver) && strpos($driver, 'did not confirm the requested IP/device limits') !== false,
    'driver bootstrap' => is_string($bootstrap) && strpos($bootstrap, 'x-ui_legacy.php') !== false,
    'admin type selection' => is_string($admin) && strpos($admin, '"x-ui_legacy"') !== false && is_string($keyboard) && strpos($keyboard, 'typepanel#x-ui_legacy') !== false,
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "Legacy 3x-ui contract failed: {$name}\n");
        exit(1);
    }
}
echo "Legacy 3x-ui session driver contract checks passed.\n";
