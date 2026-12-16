<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/panels/Api/vpn_ui_reseller.php');
$baseApi = file_get_contents($root . '/panels/Api/vpn_ui.php');

$checks = [
    'native VPN-UI reseller endpoints are used' => str_contains($api, '/panel/resellers/inbounds')
        && str_contains($api, '/panel/resellers/add')
        && str_contains($api, '/panel/resellers/list'),
    'reseller creation uses existing authenticated VPN-UI session' => str_contains($api, "yazidVpnUiRequest($session, 'GET'")
        && str_contains($api, "CURLOPT_COOKIEFILE => $cookie")
        && str_contains($baseApi, 'function yazidVpnUiLogin'),
    'inbound ids are sent as repeated form keys' => str_contains($api, "'&inboundIds=' . rawurlencode((string) $id)")
        && !str_contains($api, "'inboundIds' =>"),
    'requested inbound grants are validated against manager-visible inbounds' => str_contains($api, 'yazidVpnUiResellerInbounds($session)')
        && str_contains($api, 'in_array($id, $allowedIds, true)'),
    'quota and credentials are validated before provisioning' => str_contains($api, '$allowanceGb < 1')
        && str_contains($api, 'strlen($password) < 8')
        && str_contains($api, 'preg_match'),
    'created reseller is verified from native reseller listing' => str_contains($api, "yazidVpnUiRequest($session, 'GET', '/panel/resellers/list')")
        && str_contains($api, "strcasecmp((string) ($row['username'] ?? ''), $username)"),
    'no external reseller sidecar is introduced' => !str_contains($api, 'shell_exec(')
        && !str_contains($api, 'exec(')
        && !str_contains($api, 'https://') ,
];

foreach ($checks as $name => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
}
echo "YAZID_VPN_UI_RESELLER_API_CONTRACT_OK\n";
