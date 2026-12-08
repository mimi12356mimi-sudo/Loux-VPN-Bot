<?php
$root = dirname(__DIR__);
$function = file_get_contents($root . '/function.php');
$main = file_get_contents($root . '/index.php');
$admin = file_get_contents($root . '/admin.php');
$agent = file_get_contents($root . '/vpnbot/Default/index.php');
$checks = [
    'subscription uses a dedicated copy button' =>
        strpos($function, '\'copy_text\' => [\'text\' => $subscription]') !== false
        && strpos($function, '$caption .= "\\n\\n🔗 لینک اشتراک:') === false,
    'config message follows the service receipt and subscription button' =>
        strpos($function, "'📥 <b>کانفیگ اتصال</b>'") !== false
        && strpos($function, 'sendmessage($user_id, $caption') < strpos($function, "'📥 <b>کانفیگ اتصال</b>'"),
    'raw WireGuard URI is excluded from text configs' =>
        strpos($function, 'stripos($item, \'wireguard://\') !== 0') !== false
        && strpos($main, 'stripos(trim($link), \'wireguard://\') !== 0') !== false,
    'WireGuard files are sent independently of generic config toggle' =>
        strpos($function, 'sendWireguardFiles($user_id, $wireguard, $username_service);') !== false,
    'OpenVPN profiles are sent as files' =>
        strpos($function, 'sendOpenVpnFile($user_id, $openvpn, $protocol)') !== false,
    'agent test and paid delivery use shared helper' =>
        substr_count($agent, 'sendMessageService(') >= 2,
    'agent test does not combine subscription and configs in receipt' =>
        strpos($agent, 'str_replace(\'{config}\', \'\', $textcreatuser)') !== false,
    'admin-created VPN-UI services pass OpenVPN profiles to shared helper' =>
        strpos($admin, 'openvpn: $DataUserOut') !== false
        && strpos($admin, 'openvpn: $dataoutput') !== false,
    'WGDashboard payload is always routed as a .conf file' =>
        strpos($function, '$isWireguardDashboard && $subscription !==') !== false,
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "Service delivery contract failed: {$name}\\n");
        exit(1);
    }
}
echo "Service delivery contract: OK\\n";
