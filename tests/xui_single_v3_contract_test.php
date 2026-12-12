<?php
$root = dirname(__DIR__);
$driver = file_get_contents($root . '/panels/Drivers/XuiSingle.php');
$api = file_get_contents($root . '/panels/Api/x-ui_single.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$admin = file_get_contents($root . '/admin.php');

$revokeStart = strpos($driver, 'public function revokeSub(array $vars)');
$revokeEnd = strpos($driver, 'public function remove(array $vars)', $revokeStart);
$revoke = ($revokeStart !== false && $revokeEnd !== false) ? substr($driver, $revokeStart, $revokeEnd - $revokeStart) : '';

$modifyStart = strpos($driver, 'public function modify(array $vars)');
$modifyEnd = strpos($driver, 'public function changeStatus(array $vars)', $modifyStart);
$modify = ($modifyStart !== false && $modifyEnd !== false) ? substr($driver, $modifyStart, $modifyEnd - $modifyStart) : '';

$checks = [
    '3x-ui v3 API uses Bearer token' => strpos($api, 'setBearerToken($panel[\'password_panel\'])') !== false,
    'subscription rotation changes subId without replacing client UUID' => $revoke !== ''
        && strpos($revoke, '"subId" => $subId') !== false
        && strpos($revoke, 'generateUUID()') === false
        && strpos($revoke, '"id" =>') === false,
    'client update endpoint uses actual 3x-ui UUID' => strpos($modify, "$clientUuid = trim((string) ($client['id'] ?? ''))") !== false
        && strpos($modify, 'updateClient($Get_Data_Panel, $clientUuid, $data)') !== false
        && strpos($modify, 'updateClient($Get_Data_Panel, $username, $data)') === false,
    'v3 panel menu hides username and inbound deactivation options' => strpos($keyboard, "in_array($panelType, ['x-ui_legacy', 'x-ui_single'], true)") !== false
        && strpos($keyboard, "'inboundDeactivate', 'inbound_deactivate', 'editUsername'") !== false,
    'v3 panel menu labels API token accurately' => strpos($keyboard, 'ویرایش API Token') !== false,
    'panel feature status only exposes inbound deactivation for supported Marzban panels' => strpos($admin, "if ($panel['type'] == \"marzban\" && $panel['version_panel'] != \"1\")") !== false,
    'new 3x-ui v3 panel setup requests API token without panel username' => strpos($admin, "in_array($paneltype, [\"WGDashboard\", \"x-ui_single\", \"mirza_agent\", \"rebecca\", \"nexora\", \"wg_mate\"], true)") !== false,
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "3x-ui v3 contract failed: {$name}\n");
        exit(1);
    }
}
echo "3x-ui v3 WireGuard and management contracts passed.\n";
