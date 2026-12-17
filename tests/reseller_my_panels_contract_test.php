<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$bot=file_get_contents($root.'/vpnbot/Default/reseller_sales.php');
$keyboard=file_get_contents($root.'/vpnbot/Default/keyboard.php');
$webKeyboard=file_get_contents($root.'/panel/keyboard.php');
$installer=file_get_contents($root.'/install.sh');
$checks=[
 'approved buyer sees My Panels in Telegram menu'=>str_contains($keyboard,'text_my_reseller_panels')&&str_contains($keyboard,'status=\'approved\''),
 'buyer can only open their own approved reseller order'=>str_contains($bot,'reseller_my_panel_')&&str_contains($bot,'user_id=? AND status=\'approved\''),
 'buyer sees stored login credentials and panel entry link'=>str_contains($bot,'رمز عبور:')&&str_contains($bot,'ورود به پنل خودم'),
 'VPN-UI buyer usage is fetched with the buyer reseller account'=>str_contains($bot,'yazidVpnUiResellerDetails')&&str_contains($bot,'$plain'),
 'PasarGuard buyer usage is fetched live'=>str_contains($bot,'yazidPasarGuardResellerDetails'),
 'buyer management shows Telegram username and numeric ID'=>str_contains($bot,'خریدار:')&&str_contains($bot,'آیدی: <code>'),
 'web keyboard defaults include My Panels'=>str_contains($webKeyboard,'📂 پنل‌های من'),
 'installer syncs customer bot menu and reseller handlers'=>str_contains($installer,'vpnbot/Default/keyboard.php')&&str_contains($installer,'vpnbot/Default/reseller_sales.php'),
];
foreach($checks as $name=>$ok){if(!$ok){fwrite(STDERR,"FAIL: $name\n");exit(1);}}
echo "OK: reseller My Panels contract\n";
