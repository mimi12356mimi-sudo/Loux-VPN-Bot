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

require_once $root . '/panels/Api/x-ui_legacy.php';
$GLOBALS['yazidLegacyTransportCalls'] = [];
$GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT'] = static function ($method, $url, $data, $cookie) {
    $GLOBALS['yazidLegacyTransportCalls'][] = [$method, $url, $data, $cookie];
    if (str_ends_with($url, '/login')) {
        return ['http_code' => 200, 'body' => json_encode(['success' => true]), 'cookie' => "sessionid=ci-cookie\n"];
    }
    if (str_ends_with($url, '/panel/api/inbounds/list')) {
        if (strpos($cookie, 'sessionid=ci-cookie') === false) {
            return ['http_code' => 401, 'body' => json_encode(['success' => false, 'msg' => 'missing session'])];
        }
        return ['http_code' => 200, 'body' => json_encode(['success' => true, 'obj' => [[
            'id' => 7,
            'settings' => json_encode(['clients' => [['email' => 'ci-user', 'id' => 'ci-uuid']]]),
        ]]])];
    }
    return ['http_code' => 404, 'body' => json_encode(['success' => false, 'msg' => 'not found'])];
};
$session = yazidXuiLegacyLogin([
    'url_panel' => 'https://legacy.example/prefix',
    'username_panel' => 'ci-user',
    'password_panel' => 'ci-pass',
]);
if (empty($session['ok']) || !is_file($session['cookie'])) {
    throw new RuntimeException('Legacy panel login did not establish a cookie session');
}
$inbounds = yazidXuiLegacyInbounds($session);
if (empty($inbounds['ok']) || (int)($inbounds['inbounds'][0]['id'] ?? 0) !== 7
    || !yazidXuiLegacyFindClient($inbounds['inbounds'][0], 'ci-user')) {
    throw new RuntimeException('Legacy panel authenticated inbound listing failed');
}
$loginCall = $GLOBALS['yazidLegacyTransportCalls'][0] ?? [];
$apiCall = $GLOBALS['yazidLegacyTransportCalls'][1] ?? [];
if (($loginCall[1] ?? '') !== 'https://legacy.example/prefix/login'
    || strpos((string)($apiCall[3] ?? ''), 'sessionid=ci-cookie') === false) {
    throw new RuntimeException('Legacy panel URL base path or cookie propagation failed');
}
$cookiePath = $session['cookie'];
yazidXuiLegacyLogout($session);
if (is_file($cookiePath)) throw new RuntimeException('Legacy panel session cookie was not cleaned up');
$GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT'] = static fn() => ['http_code' => 401, 'body' => json_encode(['success' => false, 'msg' => 'unauthorized'])];
$failedLogin = yazidXuiLegacyLogin(['url_panel'=>'https://legacy.example','username_panel'=>'x','password_panel'=>'bad']);
if (!empty($failedLogin['ok'])) throw new RuntimeException('Legacy panel accepted an unsuccessful login response');
unset($GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT']);
echo "Legacy 3x-ui session driver contract checks passed.\n";
