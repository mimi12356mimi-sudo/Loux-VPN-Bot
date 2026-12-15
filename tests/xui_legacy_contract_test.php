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
    'legacy management has inbound and subscription settings' => is_string($keyboard) && strpos($keyboard, "'x-ui_legacy' =>") !== false && strpos($keyboard, "'setProtocolInbound'") !== false && strpos($keyboard, "'subLinkDomain'") !== false,
    'legacy inbound is detected from the sample username, not preselected' => is_string($admin) && strpos($admin, 'yazidXuiLegacyFindClient($legacyInbound, $sampleUsername)') !== false && strpos($admin, 'تنظیم Inbound در 3x-ui قدیمی') !== false,
    'legacy inbound matcher rejects missing and duplicate sample users' => is_string($admin) && strpos($admin, 'count($matches) !== 1') !== false,
    'legacy menu hides inbound deactivation' => is_string($keyboard) && strpos($keyboard, "in_array(\$panelType, ['x-ui_legacy', 'x-ui_single'], true)") !== false && strpos($keyboard, "'inboundDeactivate'") !== false,
    '3x-ui version labels are clean' => is_string($keyboard) && strpos($keyboard, '3x-ui نسخه 3.0 به بالا') !== false && strpos($keyboard, '3x-ui نسخه 3.0 به پایین قدیمی') !== false && strpos($keyboard, 'Sanaei/API') === false,
    'legacy panel creation never starts with deactivated inbound' => is_string(file_get_contents($root . '/function.php')) && strpos(file_get_contents($root . '/function.php'), "'inbound_deactive' => \"0\"") !== false,
    'legacy setup note instructs sample inbound user and subscription link' => is_string(file_get_contents($root . '/function.php')) && strpos(file_get_contents($root . '/function.php'), 'نام کاربری (Email)') !== false && strpos(file_get_contents($root . '/function.php'), 'لینک کامل Subscription') !== false,
    'legacy panel credentials are verified before save' => is_string(file_get_contents($root . '/function.php')) && strpos(file_get_contents($root . '/function.php'), 'yazidXuiLegacyLogin') !== false,
    'legacy subscription setting asks for and validates a real sample user link' => is_string($admin) && strpos($admin, 'لینک کامل Subscription همان کاربر آزمایشی') !== false && strpos($admin, 'hasConfig') !== false && strpos($admin, 'dirname($path)') !== false,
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

if (!class_exists('ManagePanel')) { class ManagePanel {} }
require_once $root . '/panels/BasePanelDriver.php';
require_once $root . '/panels/Drivers/XuiLegacy.php';
if (!function_exists('generateUUID')) { function generateUUID() { return 'ci-legacy-uuid'; } }
if (!function_exists('outputlink')) { function outputlink($url) { return 'vless://ci-legacy-config'; } }
if (!function_exists('isBase64')) { function isBase64($value) { return false; } }
$GLOBALS['yazidLegacyPanelState'] = ['clients' => [], 'ignore_hwid' => false];
$GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT'] = static function ($method, $url, $data, $cookie) {
    $state =& $GLOBALS['yazidLegacyPanelState'];
    if (str_ends_with($url, '/login')) {
        return ['http_code'=>200,'body'=>json_encode(['success'=>true]),'cookie'=>"sessionid=driver-test\n"];
    }
    if (strpos($cookie, 'sessionid=driver-test') === false) {
        return ['http_code'=>401,'body'=>json_encode(['success'=>false,'msg'=>'unauthorized'])];
    }
    if ($method === 'GET' && str_ends_with($url, '/panel/api/inbounds/list')) {
        return ['http_code'=>200,'body'=>json_encode(['success'=>true,'obj'=>[[
            'id'=>7,
            'settings'=>json_encode(['clients'=>array_values($state['clients'])]),
            'clientStats'=>[],
        ]]])];
    }
    if ($method === 'POST' && str_ends_with($url, '/panel/api/inbounds/addClient')) {
        $settings = json_decode((string)($data['settings'] ?? '{}'), true);
        $client = $settings['clients'][0] ?? [];
        if (!empty($state['ignore_hwid'])) unset($client['limitHwid']);
        if (!empty($client['id'])) $state['clients'][$client['id']] = $client;
        return ['http_code'=>200,'body'=>json_encode(['success'=>true,'obj'=>true])];
    }
    if ($method === 'POST' && preg_match('~/panel/api/inbounds/updateClient/([^/]+)$~', $url, $match)) {
        $settings = json_decode((string)($data['settings'] ?? '{}'), true);
        $client = $settings['clients'][0] ?? [];
        if (!empty($state['clients'][$match[1]])) $state['clients'][$match[1]] = $client;
        return ['http_code'=>200,'body'=>json_encode(['success'=>true,'obj'=>true])];
    }
    if ($method === 'POST' && preg_match('~/panel/api/inbounds/7/delClient/([^/]+)$~', $url, $match)) {
        unset($state['clients'][$match[1]]);
        return ['http_code'=>200,'body'=>json_encode(['success'=>true,'obj'=>true])];
    }
    return ['http_code'=>404,'body'=>json_encode(['success'=>false,'msg'=>'unhandled mock endpoint'])];
};
$driver = new XuiLegacyPanelDriver(new ManagePanel());
$panel = ['url_panel'=>'https://legacy.example','username_panel'=>'ci','password_panel'=>'ci','inboundid'=>'7','linksubx'=>'https://sub.example/sub'];
$vars = [
    'Get_Data_Panel'=>$panel,
    'Get_Data_Product'=>['limit_ip'=>2,'limit_hwid'=>3,'name_product'=>'CI plan'],
    'usernameC'=>'ci-user',
    'expire'=>0,
    'data_limit'=>1073741824,
    'Data_Config'=>['from_id'=>'123456','username'=>'ci-user','type'=>'normal'],
    'note'=>'contract-test',
    'Output'=>[],
    'invoice'=>false,
    'domainhosts'=>'ci.example',
];
$created = $driver->create($vars);
if (($created['status'] ?? '') !== 'successful' || count($GLOBALS['yazidLegacyPanelState']['clients']) !== 1) {
    throw new RuntimeException('Legacy driver create did not provision a client with verified limits: ' . json_encode($created));
}
$client = reset($GLOBALS['yazidLegacyPanelState']['clients']);
if ((int)($client['limitIp'] ?? 0) !== 2 || (int)($client['limitHwid'] ?? 0) !== 3) {
    throw new RuntimeException('Legacy driver did not persist both IP and HWID limits');
}
$read = $driver->read(['Get_Data_Panel'=>$panel,'username'=>'ci-user']);
if (($read['status'] ?? '') !== 'active' || (int)($read['data_limit'] ?? 0) !== 1073741824) {
    throw new RuntimeException('Legacy driver read did not return the created service state');
}
$modified = $driver->modify(['Get_Data_Panel'=>$panel,'username'=>'ci-user','config'=>['limitIp'=>1,'limitHwid'=>2]]);
if (empty($modified['status']) || (int)($modified['data']['limitIp'] ?? 0) !== 1 || (int)($modified['data']['limitHwid'] ?? 0) !== 2) {
    throw new RuntimeException('Legacy driver modify did not verify updated connection/device limits');
}
$removed = $driver->remove(['Get_Data_Panel'=>$panel,'username'=>'ci-user']);
if (($removed['status'] ?? '') !== 'successful' || count($GLOBALS['yazidLegacyPanelState']['clients']) !== 0) {
    throw new RuntimeException('Legacy driver remove did not delete the client');
}
$GLOBALS['yazidLegacyPanelState']['ignore_hwid'] = true;
$rolledBack = $driver->create($vars);
if (($rolledBack['status'] ?? '') !== 'Unsuccessful' || count($GLOBALS['yazidLegacyPanelState']['clients']) !== 0) {
    throw new RuntimeException('Legacy driver did not rollback a client when HWID enforcement was not confirmed');
}
unset($GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT']);
echo "Legacy 3x-ui session driver contract checks passed.\n";
