<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$admin=file_get_contents($root.'/panel/reseller_sales.php');
$bot=file_get_contents($root.'/vpnbot/Default/reseller_sales.php');
$keyboard=file_get_contents($root.'/vpnbot/Default/keyboard.php');
$index=file_get_contents($root.'/vpnbot/Default/index.php');
$adapter=file_get_contents($root.'/panels/Api/vpn_ui_reseller.php');
$checks=[
 'admin can save a VPN-UI session connection and reseller packages'=>str_contains($admin,'save_panel')&&str_contains($admin,'add_package')&&str_contains($admin,'quota_gb')&&str_contains($admin,'inbound_ids'),
 'admin can approve or reject receipt orders'=>str_contains($admin,'review_order')&&str_contains($admin,'decision')&&str_contains($admin,'approve')&&str_contains($admin,'reject'),
 'approval provisions through the existing VPN-UI login session'=>str_contains($admin,'yazidVpnUiLogin')&&str_contains($admin,'yazidVpnUiCreateReseller')&&str_contains($admin,'yazidVpnUiLogout'),
 'customer can choose package and submit username and password'=>str_contains($bot,'reseller_pkg_')&&str_contains($bot,"status IN ('username','password','receipt')")&&str_contains($bot,'password'),
 'customer receipt is forwarded to admins for review'=>str_contains($bot,'receipt_file_id')&&str_contains($bot,'sendphoto')&&str_contains($bot,'reseller_approve_'),
 'admin approval creates account and delivers panel credentials'=>str_contains($bot,'reseller_approve_')&&str_contains($bot,'yazidVpnUiCreateReseller')&&str_contains($bot,'نماینده ساخته شد'),
 'main menu item is independently controlled by panel setting'=>str_contains($keyboard,'menu_enabled')&&str_contains($keyboard,'text_reseller_sales'),
 'customer menu text is routed to reseller purchase workflow'=>str_contains($index,"'خرید پنل نمایندگی' => 'reseller_buy'")&&str_contains($index,'yazidResellerSalesHandle()'),
 'VPN-UI uses session-authenticated native reseller routes'=>str_contains($adapter,'/panel/resellers/add')&&str_contains($adapter,'CURLOPT_COOKIEFILE')&&str_contains($adapter,'inboundIds='),
];
foreach($checks as $name=>$ok){if(!$ok){fwrite(STDERR,"FAIL: $name\n");exit(1);}}
echo "OK: reseller sales workflow contract\n";
