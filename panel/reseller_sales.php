<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();
try { $pdo->exec("ALTER TABLE product ADD COLUMN reseller_sale TINYINT(1) NOT NULL DEFAULT 0"); } catch (Throwable $e) { if (stripos($e->getMessage(), 'Duplicate column') === false) error_log('reseller product migration: '.$e->getMessage()); }
require_once __DIR__ . '/../vpnbot/Default/reseller_sales.php';

$pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_panel (
 bot_token varchar(191) NOT NULL PRIMARY KEY, panel_type varchar(32) NOT NULL DEFAULT 'vpn_ui',
 panel_url varchar(500) NOT NULL, public_url varchar(500) NOT NULL DEFAULT '', panel_username varchar(191) NOT NULL, panel_password text NOT NULL,
 inbound_ids text NOT NULL, enabled tinyint(1) NOT NULL DEFAULT 0, menu_enabled tinyint(1) NOT NULL DEFAULT 0,
 updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_packages (
 id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, bot_token varchar(191) NOT NULL, product_id bigint unsigned NOT NULL DEFAULT 0,
 title varchar(191) NOT NULL, quota_gb int unsigned NOT NULL, price bigint unsigned NOT NULL,
 inbound_ids text NOT NULL, max_users int unsigned NOT NULL DEFAULT 0, days_per_gb int unsigned NOT NULL DEFAULT 0,
 min_create_gb int unsigned NOT NULL DEFAULT 1, min_add_gb int unsigned NOT NULL DEFAULT 1,
 enabled tinyint(1) NOT NULL DEFAULT 1, created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_reseller_pkg_bot (bot_token,enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_orders (
 id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, bot_token varchar(191) NOT NULL,
 user_id bigint NOT NULL, package_id bigint unsigned NOT NULL, package_title varchar(191) NOT NULL,
 quota_gb int unsigned NOT NULL, price bigint unsigned NOT NULL, inbound_ids text NOT NULL, max_users int unsigned NOT NULL DEFAULT 0,
 days_per_gb int unsigned NOT NULL DEFAULT 0, min_create_gb int unsigned NOT NULL DEFAULT 1, min_add_gb int unsigned NOT NULL DEFAULT 1,
 username varchar(64) NOT NULL, password_value varchar(128) NOT NULL,
 receipt_file_id varchar(512) DEFAULT NULL, status varchar(24) NOT NULL DEFAULT 'draft',
 panel_username varchar(64) DEFAULT NULL, created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reviewed_at timestamp NULL DEFAULT NULL, KEY idx_reseller_order_bot (bot_token,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
foreach ([['yazid_reseller_sales_panel','public_url',"VARCHAR(500) NOT NULL DEFAULT ''"],['yazid_reseller_sales_packages','product_id','BIGINT UNSIGNED NOT NULL DEFAULT 0'],['yazid_reseller_sales_packages','max_users','INT UNSIGNED NOT NULL DEFAULT 0'],['yazid_reseller_sales_orders','max_users','INT UNSIGNED NOT NULL DEFAULT 0']] as [$table,$column,$definition]) { try { $check=$pdo->query("SHOW COLUMNS FROM `$table` LIKE ".$pdo->quote($column)); if(!$check->fetch(PDO::FETCH_ASSOC)) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition"); } catch (Throwable $e) { error_log('YAZID reseller schema migration: '.$e->getMessage()); } }

$botToken = (string)($config['bot_token'] ?? '');
if ($botToken === '' && isset($dbname)) {
    // The parent bot token is resolved from the active database's bot registry.
    try { $botToken = (string)$pdo->query("SELECT bot_token FROM botsaz ORDER BY id DESC LIMIT 1")->fetchColumn(); } catch (Throwable $e) {}
}
$botToken = trim((string)($_GET['bot'] ?? $botToken));
if ($botToken === '') {
    try { $botToken = (string)$pdo->query("SELECT bot_token FROM botsaz ORDER BY id DESC LIMIT 1")->fetchColumn(); } catch (Throwable $e) {}
}
$pdo->exec("CREATE TABLE IF NOT EXISTS yazid_main_menu_visibility (bot_token varchar(191) NOT NULL, button_key varchar(64) NOT NULL, enabled tinyint(1) NOT NULL DEFAULT 1, updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY(bot_token,button_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$notice = '';
$error = '';
$panel = $pdo->prepare("SELECT * FROM yazid_reseller_sales_panel WHERE bot_token=?");
$panel->execute([$botToken]); $panelRow = $panel->fetch(PDO::FETCH_ASSOC) ?: [
 'panel_type'=>'vpn_ui','panel_url'=>'','public_url'=>'','panel_username'=>'','panel_password'=>'','inbound_ids'=>'','enabled'=>0,'menu_enabled'=>0
];
$availableScopes=[]; $connectionError=''; $scopeLabel=$panelRow['panel_type']==='pasarguard'?'گروه‌های قابل واگذاری':'Inboundهای قابل واگذاری';
if (!empty($panelRow['panel_url']) && !empty($panelRow['panel_username']) && !empty($panelRow['panel_password'])) {
 if ($panelRow['panel_type']==='pasarguard') {
  require_once __DIR__ . '/../panels/Api/pasarguard_reseller.php';
  $testSession=yazidPasarGuardLogin(['url_panel'=>$panelRow['panel_url'],'username_panel'=>$panelRow['panel_username'],'password_panel'=>$panelRow['panel_password']]);
  if(!empty($testSession['ok'])){$scopeResult=yazidPasarGuardGroups($testSession);if(!empty($scopeResult['ok']))$availableScopes=$scopeResult['groups'];else $connectionError=(string)($scopeResult['msg']??'دریافت گروه‌ها ناموفق بود.');yazidPasarGuardLogout($testSession);}else $connectionError=(string)($testSession['msg']??'اتصال به PasarGuard ناموفق بود.');
 } else {
  require_once __DIR__ . '/../panels/Api/vpn_ui.php';
  $testSession=yazidVpnUiLogin(['url_panel'=>$panelRow['panel_url'],'username_panel'=>$panelRow['panel_username'],'password_panel'=>$panelRow['panel_password']]);
  if(!empty($testSession['ok'])){$scopeResult=yazidVpnUiResellerInbounds($testSession);if(!empty($scopeResult['ok']))$availableScopes=$scopeResult['inbounds'];else $connectionError=(string)($scopeResult['msg']??'دریافت Inboundها ناموفق بود.');yazidVpnUiLogout($testSession);}else $connectionError=(string)($testSession['msg']??'اتصال به VPN-UI ناموفق بود.');
 }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
 csrf_check_post();
 try {
  $action = (string)($_POST['action'] ?? '');
  if ($action === 'save_panel') {
   $type=(string)($_POST['panel_type']??'vpn_ui'); if(!in_array($type,['vpn_ui','pasarguard'],true))throw new RuntimeException('نوع پنل پشتیبانی نمی‌شود.');
   $url=rtrim(trim((string)($_POST['panel_url']??'')),'/');$publicUrl=rtrim(trim((string)($_POST['public_url']??'')),'/');$user=trim((string)($_POST['panel_username']??''));$pass=(string)($_POST['panel_password']??'');
   if(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)||!filter_var($publicUrl,FILTER_VALIDATE_URL)||!in_array(parse_url($publicUrl,PHP_URL_SCHEME),['http','https'],true)||$user===''||($pass===''&&empty($panelRow['panel_password'])))throw new RuntimeException('آدرس، نام کاربری و رمز پنل الزامی است.');
   $pass=$pass!==''?$pass:(string)$panelRow['panel_password'];$panelConfig=['url_panel'=>$url,'username_panel'=>$user,'password_panel'=>$pass];
   if($type==='pasarguard'){require_once __DIR__.'/../panels/Api/pasarguard_reseller.php';$test=yazidPasarGuardLogin($panelConfig);if(empty($test['ok']))throw new RuntimeException('اتصال PasarGuard ناموفق: '.($test['msg']??''));$scopeResult=yazidPasarGuardGroups($test);yazidPasarGuardLogout($test);$scopeRows=$scopeResult['groups']??[];}
   else{require_once __DIR__.'/../panels/Api/vpn_ui.php';$test=yazidVpnUiLogin($panelConfig);if(empty($test['ok']))throw new RuntimeException('اتصال VPN-UI ناموفق: '.($test['msg']??''));$scopeResult=yazidVpnUiResellerInbounds($test);yazidVpnUiLogout($test);$scopeRows=$scopeResult['inbounds']??[];}
   if(empty($scopeResult['ok']))throw new RuntimeException((string)($scopeResult['msg']??'دریافت محدوده‌های پنل ناموفق بود.'));
   $raw=$_POST['inbound_ids']??[];$raw=is_array($raw)?$raw:preg_split('/[,\\s]+/',(string)$raw);$selected=array_values(array_unique(array_filter(array_map('intval',$raw),static fn($v)=>$v>0)));
   $valid=array_map(static fn($row)=>(int)$row['id'],$scopeRows);$inbounds=array_values(array_intersect($selected,$valid));
   if(!$inbounds||count($inbounds)!==count($selected))throw new RuntimeException('حداقل یک محدوده معتبر انتخاب کن؛ فقط موارد قابل دسترس همین حساب مدیر پذیرفته می‌شوند.');
   $stmt=$pdo->prepare("INSERT INTO yazid_reseller_sales_panel (bot_token,panel_type,panel_url,public_url,panel_username,panel_password,inbound_ids,enabled,menu_enabled) VALUES (?,?,?,?,?,?,?,1,?) ON DUPLICATE KEY UPDATE panel_type=VALUES(panel_type),panel_url=VALUES(panel_url),public_url=VALUES(public_url),panel_username=VALUES(panel_username),panel_password=VALUES(panel_password),inbound_ids=VALUES(inbound_ids),enabled=1,menu_enabled=VALUES(menu_enabled)");
   $stmt->execute([$botToken,$type,$url,$publicUrl,$user,$pass,json_encode($inbounds),!empty($_POST['menu_enabled'])?1:0]);
   $notice=$type==='pasarguard'?'اتصال PasarGuard و گروه‌های نماینده ذخیره شد.':'اتصال VPN-UI و Inboundهای نماینده ذخیره شد.';
  } elseif ($action === 'save_main_menu') {
   $allowedKeys=['text_sell','text_usertest','text_Purchased_services','accountwallet','text_support','text_help','text_Tariff_list','text_affiliates','text_wheel_luck','text_extend','text_agentpanel','text_requestagent','text_about','text_reseller_sales','text_Admin'];
   $selected=array_values(array_intersect($allowedKeys,array_map('strval',(array)($_POST['menu_buttons']??[]))));
   $save=$pdo->prepare("INSERT INTO yazid_main_menu_visibility (bot_token,button_key,enabled) VALUES (?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)");
   foreach($allowedKeys as $key){$save->execute([$botToken,$key,in_array($key,$selected,true)?1:0]);}
   $notice='نمایش دکمه‌های منوی اصلی ذخیره شد.';
  } elseif ($action === 'toggle_menu') {
   $pdo->prepare("UPDATE yazid_reseller_sales_panel SET menu_enabled=? WHERE bot_token=?")->execute([!empty($_POST['menu_enabled'])?1:0,$botToken]);
   $notice='وضعیت نمایش دکمه ذخیره شد.';
  } elseif ($action === 'add_package') {
   $title=trim((string)($_POST['title']??'')); $quota=max(1,(int)($_POST['quota_gb']??0)); $price=max(0,(int)($_POST['price']??0));
   $rawPackageInbounds=$_POST['package_inbound_ids']??[];$rawPackageInbounds=is_array($rawPackageInbounds)?$rawPackageInbounds:preg_split('/[,\\s]+/',(string)$rawPackageInbounds);$inbounds=array_values(array_intersect(array_map('intval',json_decode((string)$panelRow['inbound_ids'],true)?:[]),array_map('intval',$rawPackageInbounds)));$maxUsers=$panelRow['panel_type']==='pasarguard'?max(1,(int)($_POST['max_users']??0)):0;
   if(!$inbounds||($panelRow['panel_type']==='pasarguard'&&$maxUsers<1)) throw new RuntimeException('محدوده‌های مجاز و محدودیت کاربران بسته را مشخص کن.');
   $productId=max(0,(int)($_POST['product_id']??0)); if($productId){$pq=$pdo->prepare('SELECT id,name_product,price_product,Volume_constraint,reseller_sale FROM product WHERE id=?');$pq->execute([$productId]);$productRow=$pq->fetch(PDO::FETCH_ASSOC);if(!$productRow||(int)$productRow['reseller_sale']!==1)throw new RuntimeException('محصول انتخابی برای فروش نمایندگی فعال نیست.');$title=(string)$productRow['name_product'];$quota=max(1,(int)$productRow['Volume_constraint']);$price=(int)$productRow['price_product'];if($price<1)throw new RuntimeException('قیمت محصول انتخاب‌شده باید بیشتر از صفر باشد.');} else {throw new RuntimeException('ابتدا یک محصول را در بخش محصولات برای فروش نمایندگی فعال و انتخاب کن.');}
   $pdo->prepare("INSERT INTO yazid_reseller_sales_packages (bot_token,product_id,title,quota_gb,price,inbound_ids,max_users,days_per_gb,min_create_gb,min_add_gb) VALUES (?,?,?,?,?,?,?,?,?,?)")->execute([$botToken,$productId,$title,$quota,$price,json_encode($inbounds),$maxUsers,max(0,(int)($_POST['days_per_gb']??0)),max(1,(int)($_POST['min_create_gb']??1)),max(1,(int)($_POST['min_add_gb']??1))]);
   $notice='بسته نمایندگی اضافه شد.';
  } elseif ($action === 'delete_package') {
   $pdo->prepare("DELETE FROM yazid_reseller_sales_packages WHERE id=? AND bot_token=?")->execute([(int)$_POST['id'],$botToken]); $notice='بسته حذف شد.';
  } elseif ($action === 'review_order') {
   $orderId=(int)($_POST['id']??0); $decision=(string)($_POST['decision']??'');
   $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND status='pending'"); $q->execute([$orderId,$botToken]); $order=$q->fetch(PDO::FETCH_ASSOC);
   if(!$order) throw new RuntimeException('سفارش در انتظار بررسی پیدا نشد.');
   if($decision==='reject') {
    $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='rejected',reviewed_at=NOW() WHERE id=?")->execute([$orderId]);
    yazidResellerSalesNotify($botToken,(int)$order['user_id'],"❌ رسید سفارش نمایندگی شما تأیید نشد. برای پیگیری با پشتیبانی تماس بگیرید.");
    $notice='سفارش رد شد.';
   } elseif($decision==='approve') {
    $panelConfig=['url_panel'=>$panelRow['panel_url'],'username_panel'=>$panelRow['panel_username'],'password_panel'=>$panelRow['panel_password']];
    if($panelRow['panel_type']==='pasarguard'){
     require_once __DIR__.'/../panels/Api/pasarguard_reseller.php';$session=yazidPasarGuardLogin($panelConfig);
     if(empty($session['ok']))throw new RuntimeException('ورود به PasarGuard ناموفق بود: '.($session['msg']??''));
     try{$created=yazidPasarGuardCreateReseller($session,['username'=>$order['username'],'password'=>$order['password_value'],'allowance_gb'=>(int)$order['quota_gb'],'max_users'=>(int)$order['max_users'],'group_ids'=>json_decode($order['inbound_ids'],true)?:[]]);}finally{yazidPasarGuardLogout($session);}
    }else{
     require_once __DIR__.'/../panels/Api/vpn_ui.php';$session=yazidVpnUiLogin($panelConfig);
     if(empty($session['ok']))throw new RuntimeException('ورود به VPN-UI ناموفق بود: '.($session['msg']??''));
     try{$created=yazidVpnUiCreateReseller($session,['username'=>$order['username'],'password'=>$order['password_value'],'nickname'=>$order['username'],'allowance_gb'=>(int)$order['quota_gb'],'inbound_ids'=>json_decode($order['inbound_ids'],true)?:[],'days_per_gb'=>(int)$order['days_per_gb'],'min_create_gb'=>(int)$order['min_create_gb'],'min_add_gb'=>(int)$order['min_add_gb']]);}finally{yazidVpnUiLogout($session);}
    }
    if(empty($created['ok'])) throw new RuntimeException((string)($created['msg']??'ساخت نماینده در پنل ناموفق بود.'));
    $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='approved',panel_username=?,password_value='',reviewed_at=NOW() WHERE id=?")->execute([$order['username'],$orderId]);
    $url=htmlspecialchars($panelRow['public_url']?:$panelRow['panel_url'],ENT_QUOTES,'UTF-8');
    $msg="✅ <b>سفارش نمایندگی تأیید شد</b>\n\nآدرس پنل: {$url}\nنام کاربری: <code>".htmlspecialchars($order['username'],ENT_QUOTES,'UTF-8')."</code>\nرمز عبور: <code>".htmlspecialchars($order['password_value'],ENT_QUOTES,'UTF-8')."</code>\nسهمیه اولیه: <b>".(int)$order['quota_gb']." GB</b>\n\nبا تشکر از خرید شما.";
    yazidResellerSalesNotify($botToken,(int)$order['user_id'],$msg);
    $notice='نماینده در پنل انتخابی ساخته و اطلاعات ارسال شد.';
   } else throw new RuntimeException('عملیات نامعتبر است.');
  }
 } catch(Throwable $e) { $error=$e->getMessage(); }
 $panel->execute([$botToken]); $panelRow=$panel->fetch(PDO::FETCH_ASSOC) ?: $panelRow;
}
$packagesQ=$pdo->prepare("SELECT * FROM yazid_reseller_sales_packages WHERE bot_token=? ORDER BY id DESC");$packagesQ->execute([$botToken]);$packages=$packagesQ->fetchAll(PDO::FETCH_ASSOC);
$ordersQ=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE bot_token=? ORDER BY id DESC LIMIT 50");$ordersQ->execute([$botToken]);$orders=$ordersQ->fetchAll(PDO::FETCH_ASSOC);
$pageTitle='فروش پنل نمایندگی';$pageLede='اتصال VPN-UI یا PasarGuard، تعریف بسته‌ها و بررسی سفارش‌های نمایندگی';$activeNav='reseller_sales';include __DIR__.'/inc/layout_head.php';
function yazidResellerSalesH($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
?>
<?php if($notice):?><div class="card" style="margin-bottom:14px"><?=yazidResellerSalesH($notice)?></div><?php endif;?>
<?php if($error):?><div class="card" style="margin-bottom:14px;border-color:#d45a6b"><?=yazidResellerSalesH($error)?></div><?php endif;?>
<div class="card fade-up" style="margin-bottom:16px"><div class="card-body">
<h2>اتصال پنل نمایندگی</h2><p class="field-hint">VPN-UI با نشست ورود خود پنل و PasarGuard با توکن ورود مدیر متصل می‌شود؛ هیچ سرویس واسطه‌ای نصب نمی‌شود. در PasarGuard دسترسی با Groupهای انتخابی محدود می‌شود.</p><?php if($connectionError):?><p class="field-hint" style="color:#d45a6b"><?=yazidResellerSalesH($connectionError)?></p><?php elseif($availableInbounds):?><p class="field-hint">اتصال برقرار است؛ <?=count($availableScopes)?> محدوده از پنل دریافت شد.</p><?php endif;?>
<form method="post"><input type="hidden" name="_csrf" value="<?=yazidResellerSalesH(csrf_token())?>"><input type="hidden" name="action" value="save_panel">
<div class="two-col">
<label class="field"><span>نوع پنل</span><select class="input" name="panel_type"><option value="vpn_ui" <?=($panelRow['panel_type']??'vpn_ui')==='vpn_ui'?'selected':''?>>VPN-UI (نماینده با Inbound)</option><option value="pasarguard" <?=($panelRow['panel_type']??'')==='pasarguard'?'selected':''?>>PasarGuard (نماینده با Group و Role محدود)</option></select></label><label class="field"><span>آدرس اصلی پنل (فقط اتصال مدیر)</span><input class="input" type="url" name="panel_url" value="<?=yazidResellerSalesH($panelRow['panel_url'])?>" required></label><label class="field"><span>آدرس ورود مشتری (نمایشی)</span><input class="input" type="url" name="public_url" value="<?=yazidResellerSalesH($panelRow['public_url']??'')?>" placeholder="https://customer-panel.example.com" required></label>
<label class="field"><span>نام کاربری مدیر</span><input class="input" name="panel_username" value="<?=yazidResellerSalesH($panelRow['panel_username'])?>" required></label>
<label class="field"><span>رمز مدیر (خالی = بدون تغییر)</span><input class="input" type="password" name="panel_password" autocomplete="new-password"></label>
<div class="field"><span><?=yazidResellerSalesH($scopeLabel)?></span><?php if($availableScopes):?><select class="input" name="inbound_ids[]" multiple size="5" required><?php foreach($availableScopes as $scope):?><option value="<?=(int)$scope['id']?>" <?=in_array((int)$scope['id'],array_map('intval',json_decode((string)$panelRow['inbound_ids'],true)?:[]),true)?'selected':''?>><?=yazidResellerSalesH($scope['remark']??$scope['name']??('ID '.$scope['id']))?> · #<?=(int)$scope['id']?> <?=yazidResellerSalesH(isset($scope['protocol'])?$scope['protocol']:implode(',',(array)($scope['inbound_tags']??[])))?></option><?php endforeach;?></select><small class="field-hint">موارد انتخابی از سطح دسترسی مدیر پنل فراتر نمی‌روند.</small><?php else:?><input class="input" name="inbound_ids" value="<?=yazidResellerSalesH(implode(',',json_decode((string)$panelRow['inbound_ids'],true)?:[]))?>" placeholder="IDها با کاما" required><?php endif;?></div>
</div><label style="display:block;margin:12px 0"><input type="checkbox" name="menu_enabled" value="1" <?=!empty($panelRow['menu_enabled'])?'checked':''?>> نمایش «خرید پنل نمایندگی» در منوی اصلی</label><button class="btn btn-primary">ذخیره اتصال و تنظیمات</button></form></div></div>
<div class="card fade-up" style="margin-bottom:16px"><div class="card-body"><h2>مدیریت نمایش دکمه‌های منوی اصلی</h2><p class="field-hint">این تنظیم مستقل از تنظیمات فروشگاه است و فقط نمایش دکمه را کنترل می‌کند؛ مجوزهای امنیتی پنل مدیریت همچنان رعایت می‌شوند.</p><form method="post"><input type="hidden" name="_csrf" value="<?=yazidResellerSalesH(csrf_token())?>"><input type="hidden" name="action" value="save_main_menu"><div class="two-col"><?php
$menuLabels=['text_sell'=>'خرید اشتراک','text_usertest'=>'سرویس تست','text_Purchased_services'=>'سرویس‌های من','accountwallet'=>'حساب کاربری و کیف پول','text_support'=>'پشتیبانی','text_help'=>'راهنما','text_Tariff_list'=>'لیست تعرفه‌ها','text_affiliates'=>'زیرمجموعه‌گیری','text_wheel_luck'=>'گردونه شانس','text_extend'=>'تمدید سرویس','text_agentpanel'=>'پنل نمایندگی','text_requestagent'=>'درخواست نمایندگی','text_about'=>'درباره ربات','text_reseller_sales'=>'خرید پنل نمایندگی','text_Admin'=>'پنل مدیریت'];
$menuState=$pdo->prepare("SELECT button_key,enabled FROM yazid_main_menu_visibility WHERE bot_token=?");$menuState->execute([$botToken]);$savedMenu=[];foreach($menuState->fetchAll(PDO::FETCH_ASSOC) as $row)$savedMenu[$row['button_key']]=(int)$row['enabled'];
foreach($menuLabels as $key=>$label){$checked=($savedMenu[$key]??1)===1;if($key==='text_reseller_sales' && empty($panelRow['enabled']))$checked=false;?>
<label class="field"><span><input type="checkbox" name="menu_buttons[]" value="<?=yazidResellerSalesH($key)?>" <?=$checked?'checked':''?>> <?=yazidResellerSalesH($label)?></span></label>
<?php }?></div><button class="btn btn-primary" style="margin-top:12px">ذخیره نمایش منو</button></form></div></div>
<div class="card fade-up" style="margin-bottom:16px"><div class="card-body"><h2>افزودن بسته نمایندگی</h2>
<form method="post"><input type="hidden" name="_csrf" value="<?=yazidResellerSalesH(csrf_token())?>"><input type="hidden" name="action" value="add_package"><div class="two-col">
<label class="field"><span>محصول فعال‌شده برای فروش نمایندگی</span><select class="input" name="product_id" required><option value="">انتخاب محصول</option><?php foreach(db_fetchAll($pdo,"SELECT id,name_product FROM product WHERE reseller_sale=1 ORDER BY display_order,id") as $rp):?><option value="<?=(int)$rp['id']?>"><?=yazidResellerSalesH($rp['name_product'])?></option><?php endforeach;?></select></label>
<div class="field-hint">نام، حجم و قیمت بسته مستقیماً از محصول انتخاب‌شده خوانده می‌شود.</div><div class="field"><span><?=yazidResellerSalesH($panelRow['panel_type']==='pasarguard'?'Groupهای این بسته':'Inboundهای این بسته')?></span><?php if($availableScopes):?><select class="input" name="package_inbound_ids[]" multiple size="4" required><?php foreach($availableScopes as $scope): if(!in_array((int)$scope['id'],array_map('intval',json_decode((string)$panelRow['inbound_ids'],true)?:[]),true)) continue;?><option value="<?=(int)$scope['id']?>"><?=yazidResellerSalesH($scope['remark']??$scope['name']??('ID '.$scope['id']))?> · #<?=(int)$scope['id']?></option><?php endforeach;?></select><?php else:?><input class="input" name="package_inbound_ids" placeholder="IDها با کاما" required><?php endif;?></div>
<?php if($panelRow['panel_type']==='pasarguard'):?><label class="field"><span>حداکثر تعداد کاربر/کلاینت</span><input class="input" type="number" min="1" name="max_users" value="10" required></label><?php endif;?><label class="field"><span>روز به‌ازای هر GB (اختیاری)</span><input class="input" type="number" min="0" name="days_per_gb" value="0"></label><label class="field"><span>حداقل GB ساخت کلاینت</span><input class="input" type="number" min="1" name="min_create_gb" value="1"></label>
<label class="field"><span>حداقل GB افزایش کلاینت</span><input class="input" type="number" min="1" name="min_add_gb" value="1"></label></div><button class="btn btn-primary" style="margin-top:12px">افزودن بسته</button></form>
<?php foreach($packages as $p):?><div style="display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-bottom:1px solid var(--bd)"><div><b><?=yazidResellerSalesH($p['title'])?></b><div class="field-hint"><?=number_format((int)$p['quota_gb'])?> GB · <?=number_format((int)$p['price'])?> تومان · محدوده <?=yazidResellerSalesH($p['inbound_ids'])?><?=!empty($p['max_users'])?' · حداکثر '.(int)$p['max_users'].' کاربر':''?></div></div><form method="post"><input type="hidden" name="_csrf" value="<?=yazidResellerSalesH(csrf_token())?>"><input type="hidden" name="action" value="delete_package"><input type="hidden" name="id" value="<?=(int)$p['id']?>"><button class="btn btn-ghost" onclick="return confirm('حذف بسته؟')">حذف</button></form></div><?php endforeach;?>
</div></div>
<div class="card fade-up"><div class="card-body"><h2>سفارش‌های نمایندگی</h2>
<?php if(!$orders):?><p class="field-hint">سفارشی ثبت نشده است.</p><?php endif;?>
<?php foreach($orders as $o):?><div style="padding:14px 0;border-bottom:1px solid var(--bd)"><b>#<?=(int)$o['id']?> · <?=yazidResellerSalesH($o['package_title'])?></b><div class="field-hint">کاربر <?=(int)$o['user_id']?> · <?=yazidResellerSalesH($o['username'])?> · <?=number_format((int)$o['price'])?> تومان · وضعیت: <?=yazidResellerSalesH($o['status'])?></div>
<?php if($o['receipt_file_id']):?><div class="field-hint">شناسه رسید تلگرام: <?=yazidResellerSalesH($o['receipt_file_id'])?></div><?php endif;?>
<?php if($o['status']==='pending'):?><form method="post" style="display:flex;gap:8px;margin-top:8px"><input type="hidden" name="_csrf" value="<?=yazidResellerSalesH(csrf_token())?>"><input type="hidden" name="action" value="review_order"><input type="hidden" name="id" value="<?=(int)$o['id']?>"><button class="btn btn-primary" name="decision" value="approve">تأیید و ساخت نماینده</button><button class="btn btn-ghost" name="decision" value="reject">رد رسید</button></form><?php endif;?></div><?php endforeach;?>
</div></div>
<?php include __DIR__.'/inc/layout_foot.php'; ?>
