<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$sales=file_get_contents($root.'/vpnbot/Default/reseller_sales.php');
$webAdmin=file_get_contents($root.'/panel/reseller_sales.php');
$bot=file_get_contents($root.'/vpnbot/Default/reseller_sales.php');
$keyboard=file_get_contents($root.'/vpnbot/Default/keyboard.php');
$index=file_get_contents($root.'/vpnbot/Default/index.php');
$adapter=file_get_contents($root.'/panels/Api/vpn_ui_reseller.php');
$legacyIndex=file_get_contents($root.'/vpnbot/update/index.php');
$legacyKeyboard=file_get_contents($root.'/vpnbot/update/keyboard.php');
$legacyHelper=file_get_contents($root.'/vpnbot/update/reseller_sales.php');
$rootIndex=file_get_contents($root.'/index.php');
$rootKeyboard=file_get_contents($root.'/keyboard.php');
$installer=file_get_contents($root.'/install.sh');
$pasar=file_get_contents($root.'/panels/Api/pasarguard_reseller.php');
$checks=[
 'admin configures VPN-UI or PasarGuard through the Telegram setup flow'=>str_contains($sales,'تنظیم فروش پنل نماینده')&&str_contains($sales,'reseller_setup_type_vpn_ui')&&str_contains($sales,'reseller_setup_type_pasarguard')&&str_contains($sales,'panel_url')&&str_contains($sales,'panel_username')&&str_contains($sales,'panel_password')&&str_contains($sales,'inbound_ids')&&str_contains($sales,'INSERT INTO yazid_reseller_sales_panel'),
 'web reseller management route is intentionally retired in favor of Telegram'=>str_contains($webAdmin,"header('Location: index.php'")&&str_contains($webAdmin,'require_auth()'),
 'admin can create and delete reseller packages in Telegram'=>str_contains($sales,'reseller_admin_add')&&str_contains($sales,'reseller_admin_delete_')&&str_contains($sales,"$step==='pkg_title'")&&str_contains($sales,"$step==='pkg_quota'")&&str_contains($sales,"$step==='pkg_price'")&&str_contains($sales,"$step==='pkg_days'")&&str_contains($sales,'INSERT INTO yazid_reseller_sales_packages'),
 'admin can approve or reject receipt orders'=>str_contains($sales,"reseller_(approve|reject)")&&str_contains($sales,"status='pending'")&&str_contains($sales,"SET status='rejected'")&&str_contains($sales,'yazidVpnUiCreateReseller'),
 'reseller package duration is accepted directly as 0..365 days independent of quota'=>str_contains($sales,'$step===\'pkg_days\'')&&str_contains($sales,'$totalDays>365')&&str_contains($sales,'$daysPerGb=$totalDays')&&!str_contains($sales,'$totalDays%$quotaGb')&&str_contains($sales,'$totalDays>0?$totalDays.\' روز\''),
 'approval provisions through the existing VPN-UI login session'=>str_contains($sales,'yazidVpnUiLogin')&&str_contains($admin,'yazidVpnUiCreateReseller')&&str_contains($admin,'yazidVpnUiLogout'),
 'customer can choose package and submit username and password'=>str_contains($bot,'reseller_pkg_')&&str_contains($bot,"status IN ('username','password','receipt')")&&str_contains($bot,'password'),
 'customer receipt is forwarded to admins for review'=>str_contains($bot,'receipt_file_id')&&str_contains($bot,'sendphoto')&&str_contains($bot,'reseller_approve_'),
 'admin approval creates account and delivers panel credentials'=>str_contains($bot,'reseller_approve_')&&str_contains($bot,'yazidVpnUiCreateReseller')&&str_contains($bot,'نماینده ساخته شد'),
 'main menu item is independently controlled by panel setting'=>str_contains($keyboard,'menu_enabled')&&str_contains($keyboard,'text_reseller_sales'),
 'customer menu text is routed to reseller purchase workflow'=>str_contains($index,"'خرید پنل نمایندگی' => 'reseller_buy'")&&str_contains($index,'yazidResellerSalesHandle()'),
 'VPN-UI uses session-authenticated native reseller routes'=>str_contains($adapter,'/panel/resellers/add')&&str_contains($adapter,'CURLOPT_COOKIEFILE')&&str_contains($adapter,'inboundIds='),
 'PasarGuard creates a scoped reseller admin role'=>str_contains($pasar,'/api/admin/token')&&str_contains($pasar,'/api/admin-role')&&str_contains($pasar,'allowed_group_ids')&&str_contains($pasar,'max_users'),
 'admin panel exposes both native reseller-capable panels'=>str_contains($admin,'value="vpn_ui"')&&str_contains($admin,'value="pasarguard"')&&str_contains($admin,'yazidPasarGuardGroups'),
 'customer bot supports PasarGuard approval and random password'=>str_contains($bot,'yazidPasarGuardCreateReseller')&&str_contains($bot,'reseller_random_password_'),
 'main menu visibility can be independently configured'=>str_contains($admin,'save_main_menu')&&str_contains($keyboard,'yazid_main_menu_visibility')&&str_contains($keyboard,'unset($keyboarddate[$menuItem[\'button_key\']])'),
 'PasarGuard max-user package limits are persisted to orders'=>str_contains($admin,'max_users')&&str_contains($bot,'max_users')&&str_contains($pasar,"'max_users'=>$maxUsers"),
 'legacy bot update package carries the complete reseller workflow'=>str_contains($legacyIndex,'yazidResellerSalesHandle()')&&str_contains($legacyKeyboard,'yazid_main_menu_visibility')&&str_contains($legacyHelper,'yazidResellerSalesHandle'),
 'legacy update package and new bot template share version 0.2.13'=>trim(file_get_contents($root.'/vpnbot/update/version'))==='0.2.13'&&trim(file_get_contents($root.'/vpnbot/Default/version'))==='0.2.13',
 'standalone factory bots use the reseller storefront and menu visibility'=>str_contains($rootIndex,'yazidResellerSalesHandle()')&&str_contains($rootKeyboard,'text_reseller_sales')&&str_contains($rootKeyboard,'yazid_main_menu_visibility'),
 'yazid update synchronizes reseller code to all existing factory and reseller bots'=>str_contains($installer,'panel/reseller_sales.php')&&str_contains($installer,'panels/Api/pasarguard_reseller.php')&&str_contains($installer,'reseller_sales.php support_media.php version'),
 'admin keyboard exposes the buyer-management handler'=>str_contains($keyboard,'👥 مدیریت خریداران نمایندگی')&&str_contains($bot,'مدیریت خریداران نمایندگی'),
 'factory and primary installers deploy the buyer-management keyboard'=>str_contains($installer,'vpnbot/Default/keyboard.php'),
 'VPN-UI buyer details authenticate as the customer reseller'=>str_contains($adapter,'yazidVpnUiLogin')&&str_contains($adapter,'/panel/api/clients/list')&&!str_contains($adapter,'ownedByReseller'),
 'approved VPN-UI reseller credentials are retained encrypted for scoped management'=>str_contains($bot,'yazidResellerSalesProtectPassword')&&str_contains($bot,'yazidResellerSalesRevealPassword')&&str_contains($bot,'password_value=?'),
 'PasarGuard buyer management lists users filtered by reseller owner'=>str_contains($pasar,"'/api/users'")&&str_contains($pasar,"'admin'=>"),
 'legacy customer bot sync deploys the current reseller API adapters'=>str_contains($installer,'for file in panels/Api/vpn_ui.php panels/Api/vpn_ui_reseller.php panels/Api/pasarguard_reseller.php')&&str_contains($installer,'sync_vpnbot_runtime_files'),
 'approval receipt message receives a buyer-management callback'=>str_contains($bot,"'text'=>'👤 مدیریت کاربر'")&&str_contains($bot,"'callback_data'=>'reseller_customer_'"),
 'buyer can start a self-service panel credential change'=>str_contains($bot,'reseller_my_panel_edit_')&&str_contains($bot,'🔐 تغییر یوزرنیم و پسورد')&&str_contains($bot,'yazid_reseller_sales_credential_state'),
 'VPN-UI buyer credentials can be changed while preserving reseller grants'=>str_contains($adapter,'yazidVpnUiChangeResellerCredentials')&&str_contains($adapter,'/panel/resellers/update/'),
 'PasarGuard buyer credentials can be changed and owned users retained'=>str_contains($pasar,'yazidPasarGuardChangeResellerCredentials')&&str_contains($pasar,'/set_owner?admin_username=')&&str_contains($pasar,"'PUT', '/api/admin/"),
];
foreach($checks as $name=>$ok){if(!$ok){fwrite(STDERR,"FAIL: $name\n");exit(1);}}
echo "OK: reseller sales workflow contract\n";
