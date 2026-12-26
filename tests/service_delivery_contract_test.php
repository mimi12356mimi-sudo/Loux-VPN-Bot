<?php
$root = dirname(__DIR__);
$function = file_get_contents($root . '/function.php');
$panels = file_get_contents($root . '/panels.php');
$vpnUi = file_get_contents($root . '/panels/Drivers/VpnUi.php');
$main = file_get_contents($root . '/index.php');
$admin = file_get_contents($root . '/admin.php');
$agent = file_get_contents($root . '/vpnbot/Default/index.php');
$agentKeyboard = file_get_contents($root . '/vpnbot/Default/keyboard.php');
$agentAdmin = file_get_contents($root . '/vpnbot/Default/admin.php');
$installer = file_get_contents($root . '/install.sh');
$language = file_get_contents($root . '/lang/fa.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$singleAdmin = file_get_contents($root . '/admin.php');
$mainKeyboard = file_get_contents($root . '/index.php');
$checks = [
    'subscription URL is shown in the combined receipt when short and always has a copy action' =>
        strpos($function, "'copy_text' => ['text' => \$subscription]") !== false
        && strpos($function, '$captionWithLink') !== false
        && strpos($function, "mb_strlen(\$captionWithLink, 'UTF-8') <= 1024") !== false,
    'QR photo and full service receipt are sent together before separate config actions' =>
        strpos($function, "'📥 <b>کانفیگ اتصال</b>'") !== false
        && strpos($function, '$receiptHasQr = sendServiceQrCodes(') < strpos($function, "'📥 <b>کانفیگ اتصال</b>'")
        && strpos($function, "'caption' => \$receiptCaption") !== false
        && strpos($function, "\$payload['reply_markup'] = \$replyMarkup;") !== false
        && strpos($function, 'if (!$receiptHasQr)') !== false,
    'raw WireGuard URI is excluded from text configs' =>
        strpos($function, "stripos(\$item, 'wireguard://') === 0") !== false
        && strpos($function, '$configItems = array_values(array_unique($regularConfigItems));') !== false,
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
    'x-ui v3 subscription accepts native WireGuard links' =>
        strpos($singleAdmin, "'socks', 'wireguard'") !== false
        && strpos($singleAdmin, 'wireguard):\\/\\//i') !== false,
    'representative bot does not expose web panel password controls' =>
        strpos($agentKeyboard, 'تغییر رمز پنل تحت وب') === false
        && strpos($agentAdmin, 'web_password_change') === false,
    'service action is labeled delete service, not refund' =>
        strpos($language, "'removeservice' => '❌ حذف سرویس'") !== false,
    'service is marked removed only after explicit driver success' =>
        strpos($mainKeyboard, 'if (!is_array($removeResult)') !== false
        && strpos($mainKeyboard, "update('invoice', 'status', 'removebyuser'") > strpos($mainKeyboard, 'if (!is_array($removeResult)'),
    'delete confirmation callback cannot be consumed by the initial delete matcher' =>
        strpos($mainKeyboard, "preg_match('/^removeauto-(\\\\w+)$/', (string) \$datain") !== false
        && strpos($mainKeyboard, "preg_match('/^confirmremoveauto-(\\\\w+)$/', (string) \$datain") !== false,
    'VPN-UI link rotation changes username, password and subscription token in-place' =>
        strpos($vpnUi, 'public function revokeSub(array $vars)') !== false
        && strpos($vpnUi, "\$client['id'] = \$newUsername;") !== false
        && strpos($vpnUi, "\$client['password'] = \$newPassword;") !== false
        && strpos($vpnUi, "\$client['subId'] = \$newSubId;") !== false
        && strpos($vpnUi, "'/panel/api/inbounds/updateClient/' . rawurlencode(\$oldPassword)") !== false
        && strpos($vpnUi, "did not revoke the previous OpenVPN username") !== false,
    'VPN-UI rotated identity is persisted on invoice and new OpenVPN credentials are sent' =>
        strpos($mainKeyboard, "update('invoice', 'username', (string) \$DataUserOut['username']") !== false
        && strpos($mainKeyboard, "sendOpenVpnFile(\$from_id, \$openvpn, \$protocol)") !== false,
    'WGDashboard payload is validated and sent as a .conf file' =>
        strpos($function, 'if ($isWireguardDashboard)') !== false
        && strpos($function, 'sendWireguardConfigFile($user_id, $subscription') !== false
        && strpos(file_get_contents($root . '/panels/Drivers/WGDashboard.php'), '/^\\s*\\[Interface\\]/mi') !== false,
    'WireGuard protocol extraction is shared across every panel type' =>
        strpos($panels, "function splitWireguardLinks") !== false
        && strpos($panels, "foreach (['configs', 'links', 'links2'] as \$key)") !== false,
    'final delivery extracts WireGuard URIs even when a driver leaves them in configs' =>
        strpos($function, '$wireguardItems = is_array($wireguard)') !== false
        && strpos($function, "stripos(\$item, 'wireguard://') === 0") !== false
        && strpos($function, 'sendWireguardFiles($user_id, $wireguard, $username_service);') !== false,
    'generic subscription prompt is not VPN-UI/OpenVPN-specific' =>
        strpos(file_get_contents($root . '/lang/fa.php'), 'برای تنظیم لینک Subscription پنل VPN-UI') === false
        && strpos($admin, 'elseif ($subPanelType === \'vpn_ui\')') !== false,
    'subscription setup validates selected panel before saving' =>
        strpos($admin, 'پنل انتخاب‌شده پیدا نشد. تنظیم لینک لغو شد') !== false
        && strpos($admin, '$typepanel[\'name_panel\']') !== false,
    'OpenVPN profiles are auto-detected from every panel config payload' =>
        strpos($function, '$isOpenVpnProfile = static function') !== false
        && strpos($function, "\$openvpn['profiles'][\$protocol]") !== false
        && strpos($function, 'sendOpenVpnFile($user_id, $openvpn, $protocol)') !== false,
    'WireGuard files contain real newlines and use a valid section matcher' =>
        strpos($function, '"[Interface]\\nPrivateKey') !== false
        && strpos($function, 'rtrim($content) . "\\n"') !== false
        && strpos($function, "preg_match('/^\\s*\\[Interface\\]/mi'") !== false,
    'installer updates sync main and default to current fixes through private Git' =>
        strpos($installer, 'git -C "$LOUX_SOURCE_REPO" show origin/rebrand/loux-complete:install.sh') !== false
        && strpos($installer, 'exec /root/install.sh menu') !== false,
    'representative bot creation accepts any typed numeric Telegram ID' =>
        strpos($admin, "step('factory_bot_agent_id'") !== false
        && strpos($admin, '$enteredAgentId') !== false
        && strpos($admin, 'ybf_create($factoryBotToken, $enteredAgentId)') !== false
        && strpos($admin, 'هر آیدی عددی معتبر را می‌توانی وارد کنی') !== false
        && strpos($admin, '$enteredAgentId !== $selectedAgentId') === false
        && strpos($admin, 'این شناسه در سیستم نماینده ثبت‌شده نیست') === false
        && strpos($admin, '$backCallback = ($agent &&') !== false
        && strpos($admin, 'enforces the three-bot quota against that entered ID') !== false,
    'service QR images are delivered through the shared test and paid service path' =>
        strpos($function, 'function sendServiceQrCodes(') !== false
        && strpos($function, '$receiptHasQr = sendServiceQrCodes(') !== false
        && strpos($function, "telegram('sendphoto'") !== false,
    'main and reseller service delivery do not add legacy duplicate buttons or post-delivery prompts' =>
        strpos($main, '$Shoppinginfo') === false
        && strpos($main, '$usertestinfo') === false
        && strpos($main, '$testDeliveryButtons') === false
        && strpos($main, '$deliveryButtons') === false
        && strpos($agent, '$usertestinfo') === false
        && strpos($agent, '$Shoppinginfo') === false
        && strpos($agent, "sendmessage(\$from_id, \$textbotlang['users']['selectoption'], \$keyboard, 'HTML');") === false,
    'paid purchases reload missing config links from the created panel account' =>
        strpos($function, '$createdUserData = $ManagePanel->DataUser($marzban_list_get[\'name_panel\'], $dataoutput[\'username\']);') !== false
        && strpos($function, '$dataoutput[\'configs\'] = $createdUserData[\'links\'];') !== false
        && strpos($function, 'Could not reload configs after paid service creation') !== false,
    'purchase and test receipts rely on one shared subscription copy action' =>
        strpos($function, 'sendMessageService($marzban_list_get, $dataoutput[\'configs\']') !== false
        && strpos($function, "\$deliveryButtons[] = ['text' => \$textbotlang['users']['status']['linksub']") === false
        && strpos($function, "'copy_text' => ['text' => \$subscription]") !== false
        && strpos($function, "\$Shoppinginfo") === false
        && strpos($agent, "\$usertestinfo,") === false
        && strpos($agent, "        null,\n        \$textcreatuser") !== false,
    'new generated service usernames never include the Telegram user ID or forced legacy prefix' =>
        strpos($function, "\$fallback = bin2hex(random_bytes(5));") !== false
        && strpos($function, "\$generated = \$randomString . \"_\" . \$user['number_username'];") !== false
        && strpos($function, "\$fallback = 'yzd_'") === false
        && strpos($function, "\$generated = 'yzd_'") === false
        && strpos($language, "'numericIdRandom' => 'شناسه تصادفی خصوصی (بدون آیدی تلگرام)'") !== false,
    'installer validates the deployed core username generator during every update' =>
        strpos($installer, 'Validating deployed service username generator') !== false,
    'checkout invoices preserve the exact sprintf placeholder count' =>
        substr_count(substr($language, strpos($language, "'preInvoice' => '🧾 <b>پیش‌فاکتور سفارش</b>"), strpos($language, "'preInvoice2' =>") - strpos($language, "'preInvoice' => '🧾 <b>پیش‌فاکتور سفارش</b>")), '%s') === 7
        && strpos($language, "'preInvoice2' => '🧾 <b>پیش‌فاکتور خرید چندسرویسی</b>") !== false,
    'customer test and purchase receipts explicitly describe the QR above the same message' =>
        strpos($language, 'QR اتصال بالای همین پیام قرار دارد') !== false
        && strpos($language, 'برای اتصال، QR یا اطلاعاتی را که در پیام‌های بعدی دریافت می‌کنید') === false,
    'checkout and manual payment copy has clear amount, receipt and confirmation instructions' =>
        strpos($language, 'مبلغ دقیق <b>{price} تومان</b>') !== false
        && strpos($language, 'تصویر رسید را ارسال کنید') !== false
        && strpos($language, 'پس از بررسی و تأیید پرداخت') !== false,
    'QR generation prefers real importable service configs and falls back to subscription URLs' =>
        strpos($function, 'createqrcode($payload)') !== false
        && strpos($function, '(?:vless|vmess|trojan|ss|ssr|socks|wireguard)://') !== false
        && strpos($function, 'FILTER_VALIDATE_URL') !== false
        && strpos($function, 'YAZID-Service-QR.png') !== false,
    'main and reseller test receipts use the editable password-aware test template' =>
        strpos($main, 'afterTextIbsng') !== false
        && strpos($agent, 'afterTextIbsng') !== false
        && strpos($language, "'afterTextIbsng' =>") !== false,
    'reseller purchases use the same editable YAZID receipt variants as the main bot' =>
        strpos($agent, "['textbot']['afterPay']") !== false
        && strpos($agent, "['textbot']['afterPayIbsng']") !== false
        && strpos($agent, "['textbot']['manual']") !== false
        && strpos($agent, "['textbot']['wgDashboard']") !== false,
    'special service receipt variants are editable from the bot text manager' =>
        strpos($language, "'key' => 'textbot.afterPayIbsng'") !== false
        && strpos($language, "'key' => 'textbot.manual'") !== false
        && strpos($language, "'key' => 'textbot.wgDashboard'") !== false
        && strpos($language, "'key' => 'textbot.afterTextIbsng'") !== false,
    'panel deletion reports success only after deleting and verifying the exact selected panel row' =>
        strpos($admin, '$panelNameToDelete = trim((string) ($user[\'Processing_value\'] ?? \'\'));') !== false
        && strpos($admin, 'DELETE FROM marzban_panel WHERE id = :panel_id AND name_panel = :panel_name') !== false
        && strpos($admin, 'SELECT id FROM marzban_panel WHERE id = :panel_id LIMIT 1') !== false
        && strpos($admin, '$deletePanelStmt->rowCount() === 1 && !$panelStillExists') !== false,
    'main admin tools expose a manual database backup and use the shared backup sender' =>
        strpos($keyboard, "['text' => \$textbotlang['keyboard']['manualMainBackup']]") !== false
        && strpos($language, "'manualMainBackup' =>") !== false
        && strpos($admin, "\$textbotlang['keyboard']['manualMainBackup']") !== false
        && strpos($admin, "yazid_secure_backup_send(") !== false,
    '3x-ui management picker resolves immutable panel IDs and persists canonical names' =>
        strpos($admin, "\$selectedPanelName = trim((string) \$text);") !== false
        && strpos($admin, "preg_match('/^\\\\[#([0-9]+)\\\\]\\\\s*/u', \$selectedPanelName, \$panelIdMatch)") !== false
        && strpos($admin, 'SELECT * FROM marzban_panel WHERE id = :panel_id LIMIT 1') !== false
        && strpos($admin, 'SELECT * FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') !== false
        && strpos($admin, "update(\"user\", \"Processing_value\", \$text, \"id\", \$from_id)") !== false
        && strpos($admin, "step('home', \$from_id);") !== false
        && strpos($keyboard, "'[#' . (int) \$panelRow['id'] . '] '") !== false
        && strpos($admin, "preg_match('/^\\\\[#([0-9]+)\\\\]\\\\s*/u', \$selectedPanelName, \$panelIdMatch)") !== false
        && strpos($admin, "SELECT Processing_value FROM user WHERE id = :user_id LIMIT 1") !== false
        && strpos($admin, "\$selectedPanelKey = trim((string) (\$selectedPanelStmt->fetchColumn() ?: ''));") !== false,
    'panel picker normalizes Persian Arabic and emoji variants without ambiguous matches' =>
        strpos($admin, '$normalizePanelLabel = static function (string $value): string') !== false
        && strpos($admin, "'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک'") !== false
        && strpos($admin, "preg_replace('/[^\\\\p{L}\\\\p{N}]+/u'") !== false
        && strpos($admin, 'count($normalizedMatches) === 1') !== false,
    '3x-ui API token menu label is handled and manual username or inbound controls are blocked' =>
        strpos($admin, "\$text === '🔑 ویرایش API Token'") !== false
        && strpos($admin, 'این پنل از احراز هویت API استفاده می‌کند') !== false
        && strpos($admin, 'غیرفعال‌سازی Inbound برای این نوع پنل پشتیبانی نمی‌شود') !== false,
    '3x-ui single keyboard excludes username editing and inbound deactivation' =>
        strpos($keyboard, "'x-ui_single' => [['manualCreateConfig'], ['panelName', 'deletePanel'], ['editPassword', 'subLinkDomain']") !== false
        && strpos($keyboard, "'x-ui_single' => [['manualCreateConfig'], ['panelName', 'deletePanel'], ['editPassword', 'editUsername']") === false,
    'VPN-UI inbound picker accepts every active protocol reported by the panel' =>
        strpos($admin, "\$vpnUiProtocol = strtolower(trim((string) (\$vpnUiInbound['protocol'] ?? '')))") !== false
        && strpos($admin, "پروتکل از اطلاعات خود پنل تشخیص داده می‌شود") !== false
        && strpos($admin, "هیچ Inbound فعال OpenVPN با پروتکل UDP یا TCP") === false,
    'VPN-UI non-OpenVPN creation verifies the client and rolls back if subscription config is invalid' =>
        strpos($vpnUi, 'private function createGenericClient(') !== false
        && strpos($vpnUi, 'private function subscriptionConfigs(') !== false
        && strpos($vpnUi, 'کلاینت ساخته‌شده حذف شد') !== false,
    'VPN-UI generic client read, subscription rotation and modification use the selected inbound' =>
        strpos($vpnUi, "strtolower((string) (\$inbound['protocol'] ?? '')) !== 'openvpn'") !== false
        && strpos($vpnUi, "strtolower((string) (\$loaded['inbound']['protocol'] ?? '')) !== 'openvpn'") !== false
        && strpos($vpnUi, "\$updateIdentity = \$isOpenVpn ?") !== false,
    'default generated usernames do not force the legacy yzd prefix' =>
        strpos($function, "\$fallback = bin2hex(random_bytes(5));") !== false
        && strpos($function, "\$generated = \$randomString . \"_\" . \$user['number_username'];") !== false
        && strpos($function, "\$fallback = 'yzd_'") === false
        && strpos($function, "\$generated = 'yzd_'") === false,
];
foreach ($checks as $name => $ok) {
    if (!$ok) {
        fwrite(STDERR, "Service delivery contract failed: {$name}\\n");
        exit(1);
    }
}
echo "Service delivery contract: OK\\n";
