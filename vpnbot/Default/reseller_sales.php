<?php
declare(strict_types=1);

if (!function_exists('yazidNormalizeReplyMenuLabel')) {
 function yazidNormalizeReplyMenuLabel($value): string {
  $value=html_entity_decode((string)$value,ENT_QUOTES|ENT_HTML5,'UTF-8');
  $value=preg_replace('#<tg-emoji\\b[^>]*>.*?</tg-emoji>#isu',' ',$value)??$value;
  $value=strip_tags($value);
  $value=preg_replace('/[\\x{1F000}-\\x{1FAFF}\\x{2600}-\\x{27BF}\\x{FE0F}\\x{FE0E}\\x{200D}\\x{1F1E6}-\\x{1F1FF}]/u',' ',$value)??$value;
  $value=strtr($value,['ي'=>'ی','ى'=>'ی','ك'=>'ک','ۀ'=>'ه','ة'=>'ه','ـ'=>'']);
  $value=preg_replace('/[\\p{P}\\p{S}]+/u',' ',$value)??$value;
  $value=preg_replace('/\\s+/u',' ',trim($value))??trim($value);
  return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
 }
}

function yazidResellerSalesEnsure(PDO $pdo): void {
 static $ready = false; if ($ready) return; $ready = true;
 $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_panel (bot_token varchar(191) NOT NULL PRIMARY KEY,panel_type varchar(32) NOT NULL DEFAULT 'vpn_ui',panel_url varchar(500) NOT NULL,public_url varchar(500) NOT NULL DEFAULT '',panel_username varchar(191) NOT NULL,panel_password text NOT NULL,inbound_ids text NOT NULL,enabled tinyint(1) NOT NULL DEFAULT 0,menu_enabled tinyint(1) NOT NULL DEFAULT 0,updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_packages (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,bot_token varchar(191) NOT NULL,title varchar(191) NOT NULL,quota_gb int unsigned NOT NULL,price bigint unsigned NOT NULL,inbound_ids text NOT NULL,max_users int unsigned NOT NULL DEFAULT 0,days_per_gb int unsigned NOT NULL DEFAULT 0,min_create_gb int unsigned NOT NULL DEFAULT 1,min_add_gb int unsigned NOT NULL DEFAULT 1,enabled tinyint(1) NOT NULL DEFAULT 1,created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,KEY idx_reseller_pkg_bot(bot_token,enabled)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_main_menu_visibility (bot_token varchar(191) NOT NULL,button_key varchar(64) NOT NULL,enabled tinyint(1) NOT NULL DEFAULT 1,updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(bot_token,button_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_setup_state (bot_token varchar(191) NOT NULL,admin_id bigint NOT NULL,step varchar(32) NOT NULL,data_json longtext NOT NULL,updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(bot_token,admin_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_credential_state (bot_token varchar(191) NOT NULL,user_id bigint NOT NULL,order_id bigint unsigned NOT NULL,step varchar(24) NOT NULL,data_json longtext NOT NULL,updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(bot_token,user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $pdo->exec("CREATE TABLE IF NOT EXISTS yazid_reseller_sales_orders (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,bot_token varchar(191) NOT NULL,user_id bigint NOT NULL,package_id bigint unsigned NOT NULL,package_title varchar(191) NOT NULL,quota_gb int unsigned NOT NULL,price bigint unsigned NOT NULL,inbound_ids text NOT NULL,max_users int unsigned NOT NULL DEFAULT 0,days_per_gb int unsigned NOT NULL DEFAULT 0,min_create_gb int unsigned NOT NULL DEFAULT 1,min_add_gb int unsigned NOT NULL DEFAULT 1,username varchar(64) NOT NULL,password_value varchar(128) NOT NULL,receipt_file_id varchar(512) DEFAULT NULL,status varchar(24) NOT NULL DEFAULT 'draft',panel_username varchar(64) DEFAULT NULL,created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,reviewed_at timestamp NULL DEFAULT NULL,KEY idx_reseller_order_bot(bot_token,status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 foreach ([['yazid_reseller_sales_packages','max_users','INT UNSIGNED NOT NULL DEFAULT 0'],['yazid_reseller_sales_orders','max_users','INT UNSIGNED NOT NULL DEFAULT 0'],['yazid_reseller_sales_orders','payment_amount_rial','BIGINT UNSIGNED NOT NULL DEFAULT 0'],['yazid_reseller_sales_orders','expires_at','DATETIME NULL DEFAULT NULL']] as [$table,$column,$definition]) { try { $check=$pdo->query("SHOW COLUMNS FROM `$table` LIKE ".$pdo->quote($column)); if(!$check->fetch(PDO::FETCH_ASSOC)) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition"); } catch (Throwable $e) { error_log('YAZID reseller schema migration: '.$e->getMessage()); } }
 try {
  $passwordColumn=$pdo->query("SHOW COLUMNS FROM yazid_reseller_sales_orders LIKE 'password_value'")->fetch(PDO::FETCH_ASSOC);
  if($passwordColumn && preg_match('/^varchar\\((\\d+)\\)$/i',(string)($passwordColumn['Type']??''),$columnMatch) && (int)$columnMatch[1]<512) {
   $pdo->exec("ALTER TABLE yazid_reseller_sales_orders MODIFY password_value varchar(512) NOT NULL");
  }
 } catch (Throwable $e) { error_log('YAZID reseller credential column migration: '.$e->getMessage()); }
}
function yazidResellerSalesNotify(string $token,int $chatId,string $message): void {
 $ch=curl_init('https://api.telegram.org/bot'.$token.'/sendMessage');
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['chat_id'=>$chatId,'text'=>$message,'parse_mode'=>'HTML'],CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20]);
 curl_exec($ch);curl_close($ch);
}

function yazidResellerSalesBuyerIdentity(PDO $pdo, string $token, string $userId): array {
 $identity=['username'=>'بدون یوزرنیم','name'=>'','id'=>$userId];
 try {
  $q=$pdo->prepare('SELECT username,namecustom,number FROM user WHERE id=? LIMIT 1');
  $q->execute([$userId]);$row=$q->fetch(PDO::FETCH_ASSOC)?:[];
  $username=trim((string)($row['username']??''));
  if($username!==''&&!in_array(strtolower($username),['none','null','0','-'],true))$identity['username']='@'.ltrim($username,'@');
  $name=trim((string)($row['namecustom']??''));
  if($name!==''&&!in_array(strtolower($name),['none','null','0','-'],true))$identity['name']=$name;
 } catch(Throwable $e){error_log('YAZID reseller buyer identity DB lookup: '.$e->getMessage());}
 if($identity['username']==='بدون یوزرنیم'){
  try{$chat=telegram('getChat',['chat_id'=>(int)$userId],$token);$u=trim((string)($chat['result']['username']??''));if(!empty($chat['ok'])&&$u!=='')$identity['username']='@'.ltrim($u,'@');$first=trim((string)($chat['result']['first_name']??''));$last=trim((string)($chat['result']['last_name']??''));if($identity['name']==='')$identity['name']=trim($first.' '.$last);}catch(Throwable $e){error_log('YAZID reseller buyer identity Telegram lookup: '.$e->getMessage());}
 }
 return $identity;
}
function yazidResellerSalesProtectPassword(string $password, string $token): string {
 if(!function_exists('openssl_encrypt')) return $password;
 $key=hash('sha256','YAZID-RESELLER-CREDENTIAL|'.$token,true);
 $iv=random_bytes(12);$tag='';
 $cipher=openssl_encrypt($password,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'',16);
 if($cipher===false) throw new RuntimeException('Could not protect reseller credential');
 return 'enc:v1:'.base64_encode($iv.$tag.$cipher);
}
function yazidResellerSalesRevealPassword(string $stored, string $token): string {
 if(!str_starts_with($stored,'enc:v1:')) return $stored; // legacy pending/plain records
 if(!function_exists('openssl_decrypt')) return '';
 $raw=base64_decode(substr($stored,7),true);
 if(!is_string($raw)||strlen($raw)<29) return '';
 $key=hash('sha256','YAZID-RESELLER-CREDENTIAL|'.$token,true);
 $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
 return is_string($plain)?$plain:'';
}
function yazidResellerSalesShowProducts(PDO $pdo,string $token,int $chatId): void {
 $q=$pdo->prepare("SELECT MIN(id) AS id,title FROM yazid_reseller_sales_packages WHERE bot_token=? AND enabled=1 GROUP BY title ORDER BY MIN(id)");
 $q->execute([$token]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$kb=['inline_keyboard'=>[]];
 foreach($rows as $row)$kb['inline_keyboard'][]=[['text'=>(string)$row['title'],'callback_data'=>'reseller_product_'.$row['id']]];
 $kb['inline_keyboard'][]=[['text'=>'بازگشت به منوی اصلی','callback_data'=>'backuser']];
 sendmessage($chatId,$rows?"📦 <b>محصولات پنل نمایندگی</b>\n\nابتدا نام محصول موردنظرت را انتخاب کن:":'فعلاً محصولی برای فروش ثبت نشده است.',json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');
}
function yazidResellerSalesSendInvoice(int $chatId,array $order): void {
 $days=(int)$order['quota_gb']*(int)$order['days_per_gb'];$rial=(int)($order['payment_amount_rial']??0);
 $title=htmlspecialchars((string)$order['package_title'],ENT_QUOTES,'UTF-8');
 $message="🧾 <b>پیش‌فاکتور خرید پنل نمایندگی</b>\n\nمحصول: <b>{$title}</b>\nحجم انتخابی: <b>".(int)$order['quota_gb']." گیگابایت</b>\nمدت: <b>".($days>0?$days.' روز':'بدون محدودیت زمانی')."</b>\nقیمت پایه: <b>".number_format((int)$order['price'])." تومان</b>\nمبلغ دقیق پرداخت: <b>".number_format($rial)." ریال</b>\n\n⏳ اعتبار پیش‌فاکتور: <b>۱ ساعت از همین لحظه</b>\nپس از تأیید، مشخصات نمایندگی را ثبت کن و پرداخت را انجام بده.";
 $kb=['inline_keyboard'=>[[['text'=>'✅ تأیید پیش‌فاکتور و ادامه','callback_data'=>'reseller_invoice_confirm_'.$order['id']]],[['text'=>'↩️ انتخاب محصول دیگر','callback_data'=>'reseller_back_packages']],[['text'=>'لغو سفارش','callback_data'=>'reseller_cancel_'.$order['id']]]]];
 sendmessage($chatId,$message,json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');
}
function yazidResellerSalesSendPayment(int $chatId, array $order, array $card): void {
 $payableRial=(int)($order['payment_amount_rial']??0);
 $cardNumber=(string)($card['cardnumber']??'');
 $message="🔐 رمز نمایندگی: <code>".htmlspecialchars((string)($order['password_value']??''),ENT_QUOTES,'UTF-8')."</code>\n\n💳 <b>مبلغ دقیق قابل واریز: ".number_format($payableRial)." ریال</b>\n⚠️ حتماً همین مبلغ ریالی را دقیق و بدون کم‌وزیاد واریز کن؛ مبلغ پایین را کپی کن.\n\nشماره کارت: <code>".htmlspecialchars($cardNumber,ENT_QUOTES,'UTF-8')."</code>\nبه نام: ".htmlspecialchars((string)($card['namecard']??''),ENT_QUOTES,'UTF-8')."\n\nبعد از واریز، دکمه «واریز کردم، ارسال رسید» را بزن و عکس رسید را بفرست.";
 $keyboard=['inline_keyboard'=>[
  [['text'=>'📋 کپی شماره کارت','copy_text'=>['text'=>$cardNumber]]],
  [['text'=>'📋 کپی مبلغ به ریال','copy_text'=>['text'=>(string)$payableRial]]],
  [['text'=>'✅ واریز کردم، ارسال رسید','callback_data'=>'reseller_paid_'.(int)$order['id']]],
  [['text'=>'↩️ بازگشت به بسته‌ها','callback_data'=>'reseller_back_packages']]
 ]];
 sendmessage($chatId,$message,json_encode($keyboard,JSON_UNESCAPED_UNICODE),'HTML');
}
function yazidResellerSalesHandle(): bool {
 global $pdo,$ApiToken,$from_id,$text,$datain,$update,$message_id,$admin_ids,$admin_idsmain,$APIKEY,$textbotlang;
 if(!isset($pdo)||!isset($from_id)) return false;
 $resellerBotToken = (isset($ApiToken) && is_string($ApiToken) && $ApiToken !== '') ? $ApiToken : (string)($APIKEY ?? '');
 if($resellerBotToken === '') return false;
 yazidResellerSalesEnsure($pdo);
 $panelStmt=$pdo->prepare("SELECT * FROM yazid_reseller_sales_panel WHERE bot_token=? AND enabled=1 LIMIT 1");$panelStmt->execute([$resellerBotToken]);$panel=$panelStmt->fetch(PDO::FETCH_ASSOC);
 $registeredAdmin=false; try{$registeredAdmin=select('admin','*','id_admin',$from_id,'select');}catch(Throwable $e){} $mainAdmins=[]; try{$mainAdmins=select('admin','id_admin','rule','administrator','FETCH_COLUMN');}catch(Throwable $e){} $isAdmin=($registeredAdmin!==false && is_array($registeredAdmin) && !empty($registeredAdmin['id_admin'])) || in_array((string)$from_id,array_map('strval',array_merge((array)($admin_ids??[]),(array)($admin_idsmain??[]),(array)$mainAdmins)),true);
 $cb=(string)($datain??''); $incoming=(string)($text??'');

 $normalizedIncoming=$incoming!==''?yazidNormalizeReplyMenuLabel($incoming):'';
 $credentialStateQ=$pdo->prepare('SELECT * FROM yazid_reseller_sales_credential_state WHERE bot_token=? AND user_id=? LIMIT 1');
 $credentialStateQ->execute([$resellerBotToken,(int)$from_id]);$credentialState=$credentialStateQ->fetch(PDO::FETCH_ASSOC);
 if($credentialState && $incoming!==''){
  $credentialData=json_decode((string)$credentialState['data_json'],true)?:[];$credentialOrderId=(int)$credentialState['order_id'];
  if($incoming==='/cancel'){
   $pdo->prepare('DELETE FROM yazid_reseller_sales_credential_state WHERE bot_token=? AND user_id=?')->execute([$resellerBotToken,(int)$from_id]);
   sendmessage($from_id,'تغییر اطلاعات ورود لغو شد.',null,'HTML');return true;
  }
  $orderQ=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND user_id=? AND status='approved' LIMIT 1");
  $orderQ->execute([$credentialOrderId,$resellerBotToken,(int)$from_id]);$credentialOrder=$orderQ->fetch(PDO::FETCH_ASSOC);
  if(!$credentialOrder){$pdo->prepare('DELETE FROM yazid_reseller_sales_credential_state WHERE bot_token=? AND user_id=?')->execute([$resellerBotToken,(int)$from_id]);sendmessage($from_id,'این پنل دیگر برای حساب شما فعال نیست.',null,'HTML');return true;}
  if($credentialState['step']==='username'){
   $newUsername=trim($incoming);
   if($newUsername==='-')$newUsername=(string)$credentialOrder['panel_username'];
   if(!preg_match('/^[A-Za-z0-9._-]{3,64}$/',$newUsername)){sendmessage($from_id,'نام کاربری باید ۳ تا ۶۴ کاراکتر و فقط شامل حروف انگلیسی، عدد، نقطه، خط تیره یا زیرخط باشد. دوباره بفرست یا برای حفظ نام فعلی - بفرست.',null,'HTML');return true;}
   $credentialData['new_username']=$newUsername;
   $pdo->prepare("UPDATE yazid_reseller_sales_credential_state SET step='password',data_json=? WHERE bot_token=? AND user_id=?")->execute([json_encode($credentialData,JSON_UNESCAPED_UNICODE),$resellerBotToken,(int)$from_id]);
   sendmessage($from_id,'حالا رمز عبور جدید پنلت را بفرست (حداقل ۸ و حداکثر ۱۲۸ کاراکتر). برای لغو /cancel بفرست.',null,'HTML');return true;
  }
  if($credentialState['step']==='password'){
   $newPassword=$incoming;
   if(strlen($newPassword)<8||strlen($newPassword)>128){sendmessage($from_id,'رمز باید بین ۸ تا ۱۲۸ کاراکتر باشد؛ دوباره بفرست.',null,'HTML');return true;}
   if(!$panel){sendmessage($from_id,'اتصال پنل موقتاً در دسترس نیست؛ بعداً دوباره تلاش کن.',null,'HTML');return true;}
   $newUsername=(string)($credentialData['new_username']??$credentialOrder['panel_username']);
   try{
    if(($panel['panel_type']??'vpn_ui')==='pasarguard'){
     require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';
     $parentSession=yazidPasarGuardLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
     if(empty($parentSession['ok']))$change=['ok'=>false,'msg'=>$parentSession['msg']??'اتصال مدیر پنل ناموفق بود.'];
     else{try{$change=yazidPasarGuardChangeResellerCredentials($parentSession,(string)$credentialOrder['panel_username'],yazidResellerSalesRevealPassword((string)$credentialOrder['password_value'],(string)$resellerBotToken),$newUsername,$newPassword);}finally{yazidPasarGuardLogout($parentSession);}}
    }else{
     require_once dirname(__DIR__,2).'/panels/Api/vpn_ui.php';require_once dirname(__DIR__,2).'/panels/Api/vpn_ui_reseller.php';
     $parentSession=yazidVpnUiLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
     if(empty($parentSession['ok']))$change=['ok'=>false,'msg'=>$parentSession['msg']??'اتصال مدیر پنل ناموفق بود.'];
     else{try{$change=yazidVpnUiChangeResellerCredentials($parentSession,(string)$credentialOrder['panel_username'],yazidResellerSalesRevealPassword((string)$credentialOrder['password_value'],(string)$resellerBotToken),$newUsername,$newPassword);}finally{yazidVpnUiLogout($parentSession);}}
    }
   }catch(Throwable $e){error_log('YAZID reseller credential update failed order='.$credentialOrderId.': '.$e->getMessage());$change=['ok'=>false,'msg'=>'خطای داخلی هنگام تغییر اطلاعات ورود.'];}
   if(empty($change['ok'])){sendmessage($from_id,'❌ تغییر اطلاعات ورود انجام نشد: '.htmlspecialchars((string)($change['msg']??'خطای نامشخص'),ENT_QUOTES,'UTF-8')."\nاطلاعات قبلی حفظ شده است؛ می‌توانی دوباره تلاش کنی یا /cancel بفرستی.",null,'HTML');return true;}
   $protected=yazidResellerSalesProtectPassword($newPassword,(string)$resellerBotToken);
   $pdo->prepare("UPDATE yazid_reseller_sales_orders SET panel_username=?,password_value=? WHERE id=? AND bot_token=? AND user_id=? AND status='approved'")->execute([$newUsername,$protected,$credentialOrderId,$resellerBotToken,(int)$from_id]);
   $pdo->prepare('DELETE FROM yazid_reseller_sales_credential_state WHERE bot_token=? AND user_id=?')->execute([$resellerBotToken,(int)$from_id]);
   sendmessage($from_id,'✅ نام کاربری و رمز پنل با موفقیت تغییر کرد. از این به بعد با اطلاعات جدید وارد پنل شو.',null,'HTML');return true;
  }
 }
 if($cb==='reseller_my_panel_edit_cancel'){
  $pdo->prepare('DELETE FROM yazid_reseller_sales_credential_state WHERE bot_token=? AND user_id=?')->execute([$resellerBotToken,(int)$from_id]);
  sendmessage($from_id,'تغییر اطلاعات ورود لغو شد.',null,'HTML');return true;
 }
 if(preg_match('/^reseller_my_panel_edit_(\\d+)$/',$cb,$editMatch)){
  $editQ=$pdo->prepare("SELECT id FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND user_id=? AND status='approved' LIMIT 1");
  $editQ->execute([(int)$editMatch[1],$resellerBotToken,(int)$from_id]);
  if(!$editQ->fetch(PDO::FETCH_ASSOC)){sendmessage($from_id,'این پنل برای حساب شما پیدا نشد.',null,'HTML');return true;}
  $pdo->prepare("INSERT INTO yazid_reseller_sales_credential_state (bot_token,user_id,order_id,step,data_json) VALUES (?,?,?,'username','{}') ON DUPLICATE KEY UPDATE order_id=VALUES(order_id),step='username',data_json='{}'")->execute([$resellerBotToken,(int)$from_id,(int)$editMatch[1]]);
  sendmessage($from_id,'نام کاربری جدید پنل را بفرست. اگر می‌خواهی نام فعلی حفظ شود، فقط - بفرست. برای لغو /cancel بفرست.',null,'HTML');return true;
 }
 if($incoming!=='' && $normalizedIncoming===yazidNormalizeReplyMenuLabel('📂 پنل‌های من')){
  $q=$pdo->prepare("SELECT id,panel_username FROM yazid_reseller_sales_orders WHERE bot_token=? AND user_id=? AND status='approved' ORDER BY id DESC");
  $q->execute([$resellerBotToken,(int)$from_id]);$owned=$q->fetchAll(PDO::FETCH_ASSOC);
  $kb=['inline_keyboard'=>[]];
  foreach($owned as $o)$kb['inline_keyboard'][]=[['text'=>'پنل '.(string)$o['panel_username'],'callback_data'=>'reseller_my_panel_'.$o['id']]];
  $kb['inline_keyboard'][]=[['text'=>'↩️ بازگشت','callback_data'=>'backuser']];
  sendmessage($from_id,$owned?'📂 <b>پنل‌های من</b>\nپنل موردنظرت را انتخاب کن:':'هنوز پنل نمایندگی تأییدشده‌ای برای حساب شما ثبت نشده است.',json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if(preg_match('/^reseller_my_panel_(\d+)$/',$cb,$pm)){
  $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND user_id=? AND status='approved' LIMIT 1");
  $q->execute([(int)$pm[1],$resellerBotToken,(int)$from_id]);$order=$q->fetch(PDO::FETCH_ASSOC);
  if(!$order||!$panel){sendmessage($from_id,'پنل فعال شما پیدا نشد یا اتصال پنل موقتاً غیرفعال است.',null,'HTML');return true;}
  $gb=1073741824;$plain=yazidResellerSalesRevealPassword((string)($order['password_value']??''),(string)$resellerBotToken);
  $url=trim((string)($panel['public_url']??''))?:trim((string)($panel['panel_url']??''));
  if($url!==''&&!preg_match('#^https?://#i',$url))$url='https://'.$url;
  $safeUrl=htmlspecialchars($url,ENT_QUOTES,'UTF-8');
  $lines=['📂 <b>پنل نمایندگی شما</b>','نوع پنل: '.htmlspecialchars(strtoupper((string)($panel['panel_type']??'vpn_ui')),ENT_QUOTES,'UTF-8'),'نام کاربری: <code>'.htmlspecialchars((string)$order['panel_username'],ENT_QUOTES,'UTF-8').'</code>','رمز عبور: <code>'.htmlspecialchars($plain!==''?$plain:'برای این خرید ذخیره نشده',ENT_QUOTES,'UTF-8').'</code>'];
  if(($panel['panel_type']??'vpn_ui')==='pasarguard'){
   require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';
   $session=yazidPasarGuardLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
   if(!empty($session['ok'])){
    try{$details=yazidPasarGuardResellerDetails($session,(string)$order['panel_username']);}finally{yazidPasarGuardLogout($session);}
    if(!empty($details['ok'])){$ad=$details['admin'];$usage=$details['usage'];$used=max(0,(int)($usage['used_traffic']??$ad['used_traffic']??0));$quota=max(0,(int)($ad['data_limit']??$usage['data_limit']??0));$lines[]='وضعیت: '.htmlspecialchars((string)($ad['status']??'نامشخص'),ENT_QUOTES,'UTF-8');$lines[]='حجم مصرف‌شده: '.number_format($used/$gb,2).' GB';$lines[]='حجم کل: '.($quota>0?number_format($quota/$gb,2).' GB':'نامحدود');$lines[]='حجم باقی‌مانده: '.($quota>0?number_format(max(0,$quota-$used)/$gb,2).' GB':'نامحدود');$lines[]='تعداد مشتری‌ها: '.count((array)($details['users']??[]));}
    else $lines[]='آمار لحظه‌ای در دسترس نیست: '.htmlspecialchars((string)($details['msg']??''),ENT_QUOTES,'UTF-8');
   }else $lines[]='اتصال برای دریافت آمار ناموفق بود: '.htmlspecialchars((string)($session['msg']??''),ENT_QUOTES,'UTF-8');
  }else{
   require_once dirname(__DIR__,2).'/panels/Api/vpn_ui.php';require_once dirname(__DIR__,2).'/panels/Api/vpn_ui_reseller.php';
   $details=yazidVpnUiResellerDetails(['base'=>rtrim((string)$panel['panel_url'],'/')],(string)$order['panel_username'],$plain);
   if(!empty($details['ok'])){$u=$details['usage'];$lines[]='وضعیت: فعال';$lines[]='تعداد مشتری‌ها: '.(int)$u['clients'];$lines[]='حجم مصرف‌شده: '.number_format($u['used_bytes']/$gb,2).' GB';$lines[]='حجم کل: '.number_format($u['quota_bytes']/$gb,2).' GB';$lines[]='حجم باقی‌مانده: '.number_format($u['remaining_bytes']/$gb,2).' GB';}
   else $lines[]='آمار لحظه‌ای در دسترس نیست: '.htmlspecialchars((string)($details['msg']??''),ENT_QUOTES,'UTF-8');
  }
  $lines[]='';$lines[]=$safeUrl!==''?'🔗 <a href="'.$safeUrl.'">ورود به پنل خودم</a>':'آدرس ورود پنل ثبت نشده است.';
  sendmessage($from_id,implode("\n",$lines),json_encode(['inline_keyboard'=>[[['text'=>'🔄 بروزرسانی آمار','callback_data'=>'reseller_my_panel_'.$order['id']]],[['text'=>'🔐 تغییر یوزرنیم و پسورد','callback_data'=>'reseller_my_panel_edit_'.$order['id']]],[['text'=>'↩️ پنل‌های من','callback_data'=>'reseller_my_panels']]]],JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($cb==='reseller_my_panels'){
  $q=$pdo->prepare("SELECT id,panel_username FROM yazid_reseller_sales_orders WHERE bot_token=? AND user_id=? AND status='approved' ORDER BY id DESC");$q->execute([$resellerBotToken,(int)$from_id]);$owned=$q->fetchAll(PDO::FETCH_ASSOC);
  $kb=['inline_keyboard'=>[]];foreach($owned as $o)$kb['inline_keyboard'][]=[['text'=>'پنل '.(string)$o['panel_username'],'callback_data'=>'reseller_my_panel_'.$o['id']]];
  $kb['inline_keyboard'][]=[['text'=>'↩️ بازگشت','callback_data'=>'backuser']];
  sendmessage($from_id,'📂 <b>پنل‌های من</b>',json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 $setupLabel=yazidNormalizeReplyMenuLabel('تنظیم فروش پنل نماینده');
 $isSetupRequest=$normalizedIncoming!=='' && (
  $normalizedIncoming===$setupLabel ||
  (function_exists('mb_strpos')?mb_strpos($normalizedIncoming,$setupLabel,0,'UTF-8')!==false:strpos($normalizedIncoming,$setupLabel)!==false)
 );
 if($isSetupRequest){
  if(!$isAdmin){
   error_log('YAZID reseller setup button pressed by non-admin id='.$from_id.' bot='.substr((string)$resellerBotToken,-8));
   sendmessage($from_id,'⛔ دسترسی این بخش فقط برای مدیر ربات فعال است.',null,'HTML');
   return true;
  }
  try {
   $pdo->prepare("INSERT INTO yazid_reseller_sales_setup_state (bot_token,admin_id,step,data_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE step=VALUES(step),data_json=VALUES(data_json)")->execute([$resellerBotToken,$from_id,'type','{}']);
   sendmessage($from_id,'نوع پنل اصلی را انتخاب کن. اگر قبلاً پنلی وصل کرده‌ای، همین مسیر برای ویرایش آدرس و اطلاعات ورود هم استفاده می‌شود.',json_encode(['inline_keyboard'=>[[['text'=>'VPN-UI','callback_data'=>'reseller_setup_type_vpn_ui'],['text'=>'PasarGuard','callback_data'=>'reseller_setup_type_pasarguard']],[['text'=>'🔄 ویرایش یا تعویض اتصال پنل','callback_data'=>'reseller_setup_edit']],[['text'=>'لغو','callback_data'=>'reseller_setup_cancel']]]],JSON_UNESCAPED_UNICODE),'HTML');
  } catch (Throwable $e) {
   error_log('YAZID reseller setup start failed: '.$e->getMessage());
   sendmessage($from_id,'❌ شروع تنظیم پنل انجام نشد. خطای پایگاه داده ثبت شد؛ دوباره تلاش کن.',null,'HTML');
  }
  return true;
 }

 if($isAdmin && $incoming==='👥 مدیریت خریداران نمایندگی'){
  $q=$pdo->prepare("SELECT id,user_id,package_title,quota_gb,panel_username,status,reviewed_at FROM yazid_reseller_sales_orders WHERE bot_token=? AND status IN ('approved','removed') ORDER BY id DESC LIMIT 50");$q->execute([$resellerBotToken]);$buyers=$q->fetchAll(PDO::FETCH_ASSOC);
  $kb=['inline_keyboard'=>[]];$lines=['👥 <b>مدیریت خریداران نمایندگی</b>'];
  foreach($buyers as $b){$identity=yazidResellerSalesBuyerIdentity($pdo,(string)$resellerBotToken,(string)$b['user_id']);$lines[]='#'.(int)$b['id'].' — نام: '.htmlspecialchars($identity['name']!==''?$identity['name']:'ثبت‌نشده',ENT_QUOTES,'UTF-8').' — یوزرنیم: '.htmlspecialchars($identity['username'],ENT_QUOTES,'UTF-8').' — آیدی: <code>'.htmlspecialchars((string)$identity['id'],ENT_QUOTES,'UTF-8').'</code> — پنل: '.htmlspecialchars((string)($b['panel_username']??'حذف‌شده'),ENT_QUOTES,'UTF-8').' — '.htmlspecialchars((string)$b['status'],ENT_QUOTES,'UTF-8');if($b['status']==='approved')$kb['inline_keyboard'][]=[['text'=>'مدیریت '.$b['panel_username'].' | '.$identity['username'],'callback_data'=>'reseller_customer_'.$b['id']]];}
  if(!$buyers)$lines[]='هنوز خرید تأییدشده‌ای ثبت نشده است.';
  $kb['inline_keyboard'][]=[['text'=>'↩️ بازگشت','callback_data'=>'backuser']];
  sendmessage($from_id,implode("\n",$lines),json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($isAdmin && preg_match('/^reseller_customer_(\\d+)$/',$cb,$cm)){
  $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND status='approved' LIMIT 1");$q->execute([(int)$cm[1],$resellerBotToken]);$order=$q->fetch(PDO::FETCH_ASSOC);
  if(!$order||!$panel){sendmessage($from_id,'سفارش یا اتصال پنل پیدا نشد.',null,'HTML');return true;}
  $gb=1073741824;$buyerIdentity=yazidResellerSalesBuyerIdentity($pdo,(string)$resellerBotToken,(string)$order['user_id']);
  if(($panel['panel_type']??'vpn_ui')==='pasarguard'){
   require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';$session=yazidPasarGuardLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
   if(empty($session['ok'])){sendmessage($from_id,'اتصال به PasarGuard ناموفق بود: '.htmlspecialchars((string)($session['msg']??''),ENT_QUOTES,'UTF-8'),null,'HTML');return true;}
   try{$details=yazidPasarGuardResellerDetails($session,(string)$order['panel_username']);}finally{yazidPasarGuardLogout($session);}
   if(empty($details['ok'])){sendmessage($from_id,'دریافت اطلاعات خریدار ناموفق بود: '.htmlspecialchars((string)($details['msg']??''),ENT_QUOTES,'UTF-8'),null,'HTML');return true;}
   $a=$details['admin'];$usage=$details['usage'];$used=max(0,(int)($usage['used_traffic']??$a['used_traffic']??0));$quota=max(0,(int)($a['data_limit']??$usage['data_limit']??0));$users=$details['users']??[];
   $lines=['👤 <b>مدیریت نماینده PasarGuard</b>','خریدار: '.htmlspecialchars($buyerIdentity['name']!==''?$buyerIdentity['name']:'ثبت‌نشده',ENT_QUOTES,'UTF-8').' — '.htmlspecialchars($buyerIdentity['username'],ENT_QUOTES,'UTF-8').' — آیدی <code>'.htmlspecialchars((string)$buyerIdentity['id'],ENT_QUOTES,'UTF-8').'</code>','نام کاربری: <code>'.htmlspecialchars((string)$order['panel_username'],ENT_QUOTES,'UTF-8').'</code>','وضعیت: '.htmlspecialchars((string)($a['status']??'نامشخص'),ENT_QUOTES,'UTF-8'),'تعداد کاربران: '.(int)($usage['total_users']??$a['total_users']??count($users)),'حجم مصرف‌شده: '.number_format($used/$gb,2).' GB','سهمیه کل: '.($quota>0?number_format($quota/$gb,2).' GB':'نامحدود'),'حجم باقی‌مانده: '.($quota>0?number_format(max(0,$quota-$used)/$gb,2).' GB':'نامحدود'),'','📋 <b>کانفیگ‌های این نماینده</b>'];
   foreach(array_slice($users,0,25) as $a){$uUsed=max(0,(int)($a['used_traffic']??0));$uQuota=max(0,(int)($a['data_limit']??0));$lines[]='• '.htmlspecialchars((string)($a['username']??''),ENT_QUOTES,'UTF-8').' — '.htmlspecialchars((string)($a['status']??'نامشخص'),ENT_QUOTES,'UTF-8').' — مصرف '.number_format($uUsed/$gb,2).' از '.($uQuota>0?number_format($uQuota/$gb,2).' GB':'نامحدود');}
   if(!$users)$lines[]='هنوز کانفیگی برای این نماینده ثبت نشده است.';
  }else{
   require_once dirname(__DIR__,2).'/panels/Api/vpn_ui.php';require_once dirname(__DIR__,2).'/panels/Api/vpn_ui_reseller.php';
   $session=yazidVpnUiLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
   if(empty($session['ok'])){sendmessage($from_id,'اتصال به VPN-UI ناموفق بود: '.htmlspecialchars((string)($session['msg']??''),ENT_QUOTES,'UTF-8'),null,'HTML');return true;}
   try{$details=yazidVpnUiResellerDetails($session,(string)$order['panel_username'],yazidResellerSalesRevealPassword((string)($order['password_value']??''),(string)$resellerBotToken));}finally{yazidVpnUiLogout($session);}
   if(empty($details['ok'])){sendmessage($from_id,'دریافت اطلاعات خریدار ناموفق بود: '.htmlspecialchars((string)($details['msg']??''),ENT_QUOTES,'UTF-8'),null,'HTML');return true;}
   $u=$details['usage'];$lines=['👤 <b>مدیریت نماینده VPN-UI</b>','خریدار: '.htmlspecialchars($buyerIdentity['name']!==''?$buyerIdentity['name']:'ثبت‌نشده',ENT_QUOTES,'UTF-8').' — '.htmlspecialchars($buyerIdentity['username'],ENT_QUOTES,'UTF-8').' — آیدی <code>'.htmlspecialchars((string)$buyerIdentity['id'],ENT_QUOTES,'UTF-8').'</code>','نام کاربری: <code>'.htmlspecialchars((string)$order['panel_username'],ENT_QUOTES,'UTF-8').'</code>','وضعیت: '.(!empty($details['reseller']['enable'])?'فعال':'غیرفعال'),'تعداد کانفیگ‌ها: '.(int)$u['clients'],'حجم مصرف‌شده: '.number_format($u['used_bytes']/$gb,2).' GB','حجم کل کانفیگ‌ها: '.number_format($u['quota_bytes']/$gb,2).' GB','حجم باقی‌مانده: '.number_format($u['remaining_bytes']/$gb,2).' GB',''];
   foreach($details['accounts'] as $a){$used=max(0,(int)($a['up']??0))+max(0,(int)($a['down']??0));$total=max(0,(int)($a['totalGB']??0));$lines[]='• '.htmlspecialchars((string)($a['email']??''),ENT_QUOTES,'UTF-8').' — مصرف '.number_format($used/$gb,2).' از '.number_format($total/$gb,2).' GB — '.(!empty($a['enable'])?'فعال':'غیرفعال');}
  }
  $kb=['inline_keyboard'=>[[['text'=>'🗑 حذف نماینده و تمام کانفیگ‌های خودش','callback_data'=>'reseller_customer_delete_'.$order['id']]],[['text'=>'↩️ فهرست خریداران','callback_data'=>'reseller_customer_list']]]];
  sendmessage($from_id,implode("\n",$lines),json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($isAdmin && $cb==='reseller_customer_list'){
  $q=$pdo->prepare("SELECT id,user_id,package_title,panel_username,status FROM yazid_reseller_sales_orders WHERE bot_token=? AND status IN ('approved','removed') ORDER BY id DESC LIMIT 50");$q->execute([$resellerBotToken]);$buyers=$q->fetchAll(PDO::FETCH_ASSOC);
  $kb=['inline_keyboard'=>[]];$lines=['👥 <b>مدیریت خریداران نمایندگی</b>'];
  foreach($buyers as $b){$identity=yazidResellerSalesBuyerIdentity($pdo,(string)$resellerBotToken,(string)$b['user_id']);$lines[]='#'.(int)$b['id'].' — نام: '.htmlspecialchars($identity['name']!==''?$identity['name']:'ثبت‌نشده',ENT_QUOTES,'UTF-8').' — یوزرنیم: '.htmlspecialchars($identity['username'],ENT_QUOTES,'UTF-8').' — آیدی: <code>'.htmlspecialchars((string)$identity['id'],ENT_QUOTES,'UTF-8').'</code> — پنل: '.htmlspecialchars((string)($b['panel_username']??'حذف‌شده'),ENT_QUOTES,'UTF-8').' — '.htmlspecialchars((string)$b['status'],ENT_QUOTES,'UTF-8');if($b['status']==='approved')$kb['inline_keyboard'][]=[['text'=>'مدیریت '.$b['panel_username'].' | '.$identity['username'],'callback_data'=>'reseller_customer_'.$b['id']]];}
  if(!$buyers)$lines[]='هنوز خرید تأییدشده‌ای ثبت نشده است.';
  $kb['inline_keyboard'][]=[['text'=>'↩️ بازگشت','callback_data'=>'backuser']];
  sendmessage($from_id,implode("\n",$lines),json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($isAdmin && preg_match('/^reseller_customer_delete_(\\d+)$/',$cb,$dm)){
  $q=$pdo->prepare("SELECT id,panel_username FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND status='approved'");$q->execute([(int)$dm[1],$resellerBotToken]);$o=$q->fetch(PDO::FETCH_ASSOC);
  if(!$o){sendmessage($from_id,'این خریدار دیگر فعال نیست.',null,'HTML');return true;}
  sendmessage($from_id,'⚠️ حذف نماینده <code>'.htmlspecialchars((string)$o['panel_username'],ENT_QUOTES,'UTF-8').'</code> تمام کانفیگ‌هایی را که همین نماینده ساخته حذف می‌کند. این کار قابل بازگشت نیست. تأیید می‌کنی؟',json_encode(['inline_keyboard'=>[[['text'=>'🗑 بله، حذف نماینده و کانفیگ‌های خودش','callback_data'=>'reseller_customer_delete_confirm_'.$o['id']]],[['text'=>'انصراف','callback_data'=>'reseller_customer_'.$o['id']]]]],JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($isAdmin && preg_match('/^reseller_customer_delete_confirm_(\\d+)$/',$cb,$dm)){
  $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND status='approved'");$q->execute([(int)$dm[1],$resellerBotToken]);$o=$q->fetch(PDO::FETCH_ASSOC);
  if(!$o||!$panel){sendmessage($from_id,'سفارش یا اتصال پنل پیدا نشد.',null,'HTML');return true;}
  if(($panel['panel_type']??'vpn_ui')==='pasarguard'){
   require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';$session=yazidPasarGuardLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
   if(empty($session['ok'])){sendmessage($from_id,'ورود به PasarGuard ناموفق بود؛ چیزی حذف نشد.',null,'HTML');return true;}
   try{$deleted=yazidPasarGuardDeleteReseller($session,(string)$o['panel_username']);}finally{yazidPasarGuardLogout($session);}
  }else{
   require_once dirname(__DIR__,2).'/panels/Api/vpn_ui.php';require_once dirname(__DIR__,2).'/panels/Api/vpn_ui_reseller.php';
   $session=yazidVpnUiLogin(['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']]);
   if(empty($session['ok'])){sendmessage($from_id,'ورود به VPN-UI ناموفق بود؛ چیزی حذف نشد.',null,'HTML');return true;}
   try{$list=yazidVpnUiRequest($session,'GET','/panel/resellers/list');$target=null;foreach(($list['data']??[]) as $row){if(is_array($row)&&strcasecmp((string)($row['username']??''),(string)$o['panel_username'])===0){$target=$row;break;}}$deleted=$target?yazidVpnUiDeleteReseller($session,(int)($target['id']??0),true):['ok'=>false,'msg'=>'نماینده در پنل پیدا نشد.'];}finally{yazidVpnUiLogout($session);}
  }
  if(empty($deleted['ok'])){sendmessage($from_id,'حذف انجام نشد: '.htmlspecialchars((string)($deleted['msg']??''),ENT_QUOTES,'UTF-8'),null,'HTML');return true;}
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='removed',panel_username=NULL WHERE id=? AND bot_token=?")->execute([$o['id'],$resellerBotToken]);
  sendmessage($from_id,'✅ نماینده و کانفیگ‌های متعلق به خودش از VPN-UI حذف شدند.',null,'HTML');return true;
 }
 if($isAdmin && $incoming==='📦 مدیریت بسته‌های نمایندگی'){
  if(!$panel){sendmessage($from_id,'اول اتصال پنل نمایندگی را از بخش تنظیم فروش پنل نماینده کامل کن.',null,'HTML');return true;}
  $pq=$pdo->prepare('SELECT id,title,quota_gb,price,days_per_gb FROM yazid_reseller_sales_packages WHERE bot_token=? ORDER BY id DESC');$pq->execute([$resellerBotToken]);$pkgs=$pq->fetchAll(PDO::FETCH_ASSOC);
  $buttons=[[['text'=>'➕ افزودن بسته','callback_data'=>'reseller_admin_add']],[['text'=>'👥 مدیریت خریداران نمایندگی','callback_data'=>'reseller_customer_list']],[['text'=>((int)$panel['menu_enabled']===1?'🙈 مخفی‌کردن دکمه خرید برای کاربران':'👁 نمایش دکمه خرید برای کاربران'),'callback_data'=>'reseller_admin_toggle']]];
  $lines=['📦 <b>بسته‌های فروش نمایندگی</b>'];
  foreach($pkgs as $p){$days=(int)$p['quota_gb']*(int)$p['days_per_gb'];$lines[]='• '.htmlspecialchars($p['title'],ENT_QUOTES,'UTF-8').' — '.(int)$p['quota_gb'].' GB — '.number_format((int)$p['price']).' تومان — '.($days>0?$days.' روز':'بدون محدودیت زمانی');$buttons[]=[['text'=>'🗑 حذف '.$p['title'],'callback_data'=>'reseller_admin_delete_'.$p['id']]];}
  $buttons[]=[['text'=>'بازگشت','callback_data'=>'backuser']];
  sendmessage($from_id,implode("\n",$lines),json_encode(['inline_keyboard'=>$buttons],JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($isAdmin && $cb==='reseller_admin_toggle'){
  $new=(!empty($panel)&&(int)$panel['menu_enabled']===1)?0:1;
  $pdo->prepare('UPDATE yazid_reseller_sales_panel SET menu_enabled=? WHERE bot_token=?')->execute([$new,$resellerBotToken]);
  $pdo->prepare('INSERT INTO yazid_main_menu_visibility (bot_token,button_key,enabled) VALUES (?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)')->execute([$resellerBotToken,'text_reseller_sales',$new]);
  sendmessage($from_id,$new?'دکمه خرید پنل نمایندگی برای کاربران نمایش داده شد.':'دکمه خرید پنل نمایندگی از منوی کاربران مخفی شد.',null,'HTML');return true;
 }
 if($isAdmin && $cb==='reseller_admin_add'){
  $pdo->prepare("INSERT INTO yazid_reseller_sales_setup_state (bot_token,admin_id,step,data_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE step=VALUES(step),data_json=VALUES(data_json)")->execute([$resellerBotToken,$from_id,'pkg_title','{}']);
  sendmessage($from_id,'نام بسته را بفرست. برای لغو /cancel',null,'HTML');return true;
 }
 if($isAdmin && preg_match('/^reseller_admin_delete_(\d+)$/',$cb,$dm)){
  $pdo->prepare('DELETE FROM yazid_reseller_sales_packages WHERE id=? AND bot_token=?')->execute([(int)$dm[1],$resellerBotToken]);
  sendmessage($from_id,'بسته انتخاب‌شده حذف شد.',null,'HTML');return true;
 }
 if($isAdmin){
  $setupQ=$pdo->prepare('SELECT * FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=? LIMIT 1');$setupQ->execute([$resellerBotToken,$from_id]);$setup=$setupQ->fetch(PDO::FETCH_ASSOC);
  if($cb==='reseller_setup_cancel'){$pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);sendmessage($from_id,'تنظیمات لغو شد.',null,'HTML');return true;}
  if($cb==='reseller_setup_edit'){
   $pdo->prepare("INSERT INTO yazid_reseller_sales_setup_state (bot_token,admin_id,step,data_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE step=VALUES(step),data_json=VALUES(data_json)")->execute([$resellerBotToken,$from_id,'type','{}']);
   sendmessage($from_id,'برای ویرایش اتصال، نوع پنل را انتخاب کن؛ سپس آدرس، آدرس ورود مشتری و نام کاربری و رمز جدید را وارد کن.',json_encode(['inline_keyboard'=>[[['text'=>'VPN-UI','callback_data'=>'reseller_setup_type_vpn_ui'],['text'=>'PasarGuard','callback_data'=>'reseller_setup_type_pasarguard']],[['text'=>'لغو','callback_data'=>'reseller_setup_cancel']]]],JSON_UNESCAPED_UNICODE),'HTML');return true;
  }
  if(preg_match('/^reseller_setup_type_(vpn_ui|pasarguard)$/',$cb,$tm)){
   $data=['panel_type'=>$tm[1]];$pdo->prepare('UPDATE yazid_reseller_sales_setup_state SET step=?,data_json=? WHERE bot_token=? AND admin_id=?')->execute(['panel_url',json_encode($data,JSON_UNESCAPED_UNICODE),$resellerBotToken,$from_id]);
   sendmessage($from_id,'آدرس پنل اصلی را بفرست.',null,'HTML');return true;
  }
  if($setup && str_starts_with((string)$setup['step'],'pkg_') && $incoming!==''){
   if($incoming==='/cancel'){$pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);sendmessage($from_id,'ساخت بسته لغو شد.',null,'HTML');return true;}
   $data=json_decode((string)$setup['data_json'],true)?:[];$step=(string)$setup['step'];$numberInput=strtr($incoming,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
   if($step==='pkg_title'){
    $title=trim($incoming);if($title===''||mb_strlen($title)>120){sendmessage($from_id,'نام بسته باید بین ۱ تا ۱۲۰ حرف باشد.',null,'HTML');return true;}
    $data['title']=$title;$next='pkg_quota';$prompt='حجم بسته را به گیگابایت بفرست (مثلاً ۳۰).';
   }elseif($step==='pkg_quota'){
    $v=(int)$numberInput;if(!preg_match('/^[0-9]+$/',$numberInput)||$v<1||$v>100000){sendmessage($from_id,'حجم معتبر نیست؛ عدد گیگابایت را بفرست.',null,'HTML');return true;}
    $data['quota_gb']=$v;$next='pkg_price';$prompt='قیمت بسته را به تومان بفرست.';
   }elseif($step==='pkg_price'){
    $v=(int)preg_replace('/[^0-9]/','',$numberInput);if($v<1){sendmessage($from_id,'قیمت باید بیشتر از صفر باشد.',null,'HTML');return true;}
    $data['price']=$v;$next='pkg_days';$prompt='مدت کل بسته را به روز بفرست (مثلاً برای بسته ۱۰ گیگ با مدت ۳۰ روز، عدد ۳۰). برای بدون محدودیت زمانی عدد ۰.';
   }elseif($step==='pkg_days'){
    $totalDays=(int)$numberInput;
    if(!preg_match('/^[0-9]+$/',$numberInput)||$totalDays<0||$totalDays>3650){sendmessage($from_id,'مدت معتبر نیست؛ مدت کل را به روز و از ۰ تا ۳۶۵۰ بفرست.',null,'HTML');return true;}
    $quotaGb=(int)$data['quota_gb'];
    if($totalDays>0 && ($quotaGb<1 || $totalDays%$quotaGb!==0)){
     $nearest=intdiv($totalDays,$quotaGb)*$quotaGb;
     $sendable=$nearest>0?$nearest:0;
     sendmessage($from_id,'با توجه به محدودیت پنل، مدت کل باید مضرب حجم بسته باشد تا دقیق اعمال شود. برای '.$quotaGb.' گیگ، نمونه مدت‌های دقیق: '.($sendable>0?$sendable.' یا '.($sendable+$quotaGb).' روز':'۰ (نامحدود) یا '.$quotaGb.' روز').'. دوباره مدت کل را بفرست.',null,'HTML');return true;
    }
    $daysPerGb=$totalDays>0?intdiv($totalDays,$quotaGb):0;
    $inbounds=json_decode((string)$panel['inbound_ids'],true)?:[];if(!$inbounds){sendmessage($from_id,'هیچ محدوده مجازی برای این پنل ثبت نشده؛ اتصال را دوباره تنظیم کن.',null,'HTML');return true;}
    $maxUsers=($panel['panel_type']==='pasarguard')?10:0;
    $pdo->prepare('INSERT INTO yazid_reseller_sales_packages (bot_token,title,quota_gb,price,inbound_ids,max_users,days_per_gb,min_create_gb,min_add_gb,enabled) VALUES (?,?,?,?,?,?,?,?,?,1)')->execute([$resellerBotToken,$data['title'],$quotaGb,$data['price'],json_encode($inbounds),$maxUsers,$daysPerGb,1,1]);
    $pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);
    sendmessage($from_id,'✅ بسته ساخته شد: '.htmlspecialchars($data['title'],ENT_QUOTES,'UTF-8').' — '.$quotaGb.' GB — '.number_format($data['price']).' تومان — '.($totalDays>0?$totalDays.' روز':'بدون محدودیت زمانی'),null,'HTML');return true;
   }else{$next='pkg_title';$prompt='نام بسته را بفرست.';}
   $pdo->prepare('UPDATE yazid_reseller_sales_setup_state SET step=?,data_json=? WHERE bot_token=? AND admin_id=?')->execute([$next,json_encode($data,JSON_UNESCAPED_UNICODE),$resellerBotToken,$from_id]);sendmessage($from_id,$prompt,null,'HTML');return true;
  }
  if($setup && $incoming!==''){
   $data=json_decode((string)$setup['data_json'],true)?:[];$step=(string)$setup['step'];
   if($incoming==='/cancel'){$pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);sendmessage($from_id,'تنظیمات لغو شد.',null,'HTML');return true;}
   if($step==='panel_url'||$step==='public_url'){
    $v=rtrim(trim($incoming),'/');if(!filter_var($v,FILTER_VALIDATE_URL)||!in_array(parse_url($v,PHP_URL_SCHEME),['http','https'],true)){sendmessage($from_id,'آدرس معتبر با http یا https بفرست.',null,'HTML');return true;}
    if($step==='panel_url'){$data['panel_url']=$v;$next='public_url';$prompt='آدرس ورود مشتری را بفرست؛ این آدرس برای مشتری ارسال می‌شود.';}
    else{$data['public_url']=$v;$next='username';$prompt='نام کاربری مدیر پنل اصلی را بفرست.';}
   }elseif($step==='username'){
    if(strlen($incoming)<2||strlen($incoming)>191){sendmessage($from_id,'نام کاربری معتبر نیست؛ دوباره بفرست.',null,'HTML');return true;}
    $data['panel_username']=$incoming;$next='password';$prompt='رمز مدیر پنل اصلی را بفرست. این رمز فقط برای اتصال استفاده می‌شود.';
   }elseif($step==='password'){
    if(strlen($incoming)<3||strlen($incoming)>512){sendmessage($from_id,'رمز واردشده معتبر نیست؛ دوباره بفرست.',null,'HTML');return true;}
    $data['panel_password']=$incoming;$cfg=['url_panel'=>$data['panel_url'],'username_panel'=>$data['panel_username'],'password_panel'=>$incoming];
    if($data['panel_type']==='pasarguard'){require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';$session=yazidPasarGuardLogin($cfg);if(empty($session['ok'])){$pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);sendmessage($from_id,'اتصال برقرار نشد؛ اطلاعات ورود را بررسی کن و دوباره شروع کن.',null,'HTML');return true;}try{$sc=yazidPasarGuardGroups($session);}finally{yazidPasarGuardLogout($session);}$scopes=$sc['groups']??[];}
    else{require_once dirname(__DIR__,2).'/panels/Api/vpn_ui.php';require_once dirname(__DIR__,2).'/panels/Api/vpn_ui_reseller.php';$session=yazidVpnUiLogin($cfg);if(empty($session['ok'])){$pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);sendmessage($from_id,'اتصال برقرار نشد؛ اطلاعات ورود را بررسی کن و دوباره شروع کن.',null,'HTML');return true;}try{$sc=yazidVpnUiResellerInbounds($session);}finally{yazidVpnUiLogout($session);}$scopes=$sc['inbounds']??[];}
    if(empty($sc['ok'])||!$scopes){$pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);sendmessage($from_id,'اتصال انجام شد اما محدوده‌ای برای واگذاری پیدا نشد.',null,'HTML');return true;}
    $data['available_scopes']=array_values(array_map(static function($x){return ['id'=>(int)($x['id']??0),'label'=>(string)($x['remark']??$x['name']??('ID '.($x['id']??'')))];},$scopes));
    $list=[];foreach($data['available_scopes'] as $x)$list[]=$x['label'].' ('.$x['id'].')';
    $next='scope_ids';$prompt="اتصال برقرار شد. محدوده‌های پنل:\n".implode("\n",$list)."\n\nشناسه‌های مجاز برای فروش را با کاما بفرست.";
   }elseif($step==='scope_ids'){
    $ids=array_values(array_unique(array_filter(array_map('intval',preg_split('/[,،\s]+/u',trim($incoming))?:[]))));
    $allowed=array_column($data['available_scopes']??[],'id');$ids=array_values(array_intersect($ids,$allowed));
    if(!$ids){sendmessage($from_id,'حداقل یک شناسه معتبر از فهرست بالا بفرست.',null,'HTML');return true;}
    $pdo->prepare("INSERT INTO yazid_reseller_sales_panel (bot_token,panel_type,panel_url,public_url,panel_username,panel_password,inbound_ids,enabled,menu_enabled) VALUES (?,?,?,?,?,?,?,1,1) ON DUPLICATE KEY UPDATE panel_type=VALUES(panel_type),panel_url=VALUES(panel_url),public_url=VALUES(public_url),panel_username=VALUES(panel_username),panel_password=VALUES(panel_password),inbound_ids=VALUES(inbound_ids),enabled=1,menu_enabled=1")->execute([$resellerBotToken,$data['panel_type'],$data['panel_url'],$data['public_url'],$data['panel_username'],$data['panel_password'],json_encode($ids)]);
    $pdo->prepare('INSERT INTO yazid_main_menu_visibility (bot_token,button_key,enabled) VALUES (?,?,1) ON DUPLICATE KEY UPDATE enabled=1')->execute([$resellerBotToken,'text_reseller_sales']);
    $pdo->prepare('DELETE FROM yazid_reseller_sales_setup_state WHERE bot_token=? AND admin_id=?')->execute([$resellerBotToken,$from_id]);
    sendmessage($from_id,'✅ اتصال پنل ذخیره شد. حالا از منوی مدیریت، «📦 مدیریت بسته‌های نمایندگی» را بزن و بسته‌ها را با حجم، قیمت و مدت بساز.',null,'HTML');return true;
   }else{$next=$step;$prompt='مقدار را دوباره بفرست.';}
   $pdo->prepare('UPDATE yazid_reseller_sales_setup_state SET step=?,data_json=? WHERE bot_token=? AND admin_id=?')->execute([$next,json_encode($data,JSON_UNESCAPED_UNICODE),$resellerBotToken,$from_id]);sendmessage($from_id,$prompt,null,'HTML');return true;
  }
 }
 if($incoming!=='' && yazidNormalizeReplyMenuLabel($incoming)===yazidNormalizeReplyMenuLabel('🛍 خرید پنل نمایندگی')) $cb='reseller_buy';
 if($cb==='reseller_buy'){
  if(!$panel||empty($panel['menu_enabled'])){sendmessage($from_id,'در حال حاضر فروش پنل نمایندگی فعال نیست.',null,'HTML');return true;}
  yazidResellerSalesShowProducts($pdo,$resellerBotToken,(int)$from_id);return true;
 }
 if(preg_match('/^reseller_product_(\d+)$/',$cb,$m)){
  $q=$pdo->prepare("SELECT title FROM yazid_reseller_sales_packages WHERE id=? AND bot_token=? AND enabled=1");$q->execute([(int)$m[1],$resellerBotToken]);$product=$q->fetch(PDO::FETCH_ASSOC);
  if(!$product){sendmessage($from_id,'این محصول دیگر فعال نیست.',null,'HTML');return true;}
  $q=$pdo->prepare("SELECT id,quota_gb FROM yazid_reseller_sales_packages WHERE bot_token=? AND title=? AND enabled=1 ORDER BY quota_gb,id");$q->execute([$resellerBotToken,$product['title']]);$volumes=$q->fetchAll(PDO::FETCH_ASSOC);
  $kb=['inline_keyboard'=>[]];foreach($volumes as $v)$kb['inline_keyboard'][]=[['text'=>(int)$v['quota_gb'].' GB','callback_data'=>'reseller_volume_'.$v['id']]];
  $kb['inline_keyboard'][]=[['text'=>'↩️ بازگشت به محصولات','callback_data'=>'reseller_back_packages']];
  sendmessage($from_id,'📦 <b>'.htmlspecialchars((string)$product['title'],ENT_QUOTES,'UTF-8')."</b>\n\nحجم موردنظرت را انتخاب کن:",json_encode($kb,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if(preg_match('/^reseller_volume_(\d+)$/',$cb,$m)){
  $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_packages WHERE id=? AND bot_token=? AND enabled=1");$q->execute([(int)$m[1],$resellerBotToken]);$pkg=$q->fetch(PDO::FETCH_ASSOC);
  if(!$pkg){sendmessage($from_id,'این حجم دیگر فعال نیست؛ دوباره محصول را انتخاب کن.',null,'HTML');return true;}
  $payableRial=((int)$pkg['price']+random_int(100,999))*10;$expiresAt=date('Y-m-d H:i:s',time()+3600);
  $pdo->prepare("INSERT INTO yazid_reseller_sales_orders (bot_token,user_id,package_id,package_title,quota_gb,price,inbound_ids,max_users,days_per_gb,min_create_gb,min_add_gb,username,password_value,status,payment_amount_rial,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'invoice',?,?)")->execute([$resellerBotToken,$from_id,$pkg['id'],$pkg['title'],$pkg['quota_gb'],$pkg['price'],$pkg['inbound_ids'],$pkg['max_users'],$pkg['days_per_gb'],$pkg['min_create_gb'],$pkg['min_add_gb'],'','',$payableRial,$expiresAt]);
  $id=(int)$pdo->lastInsertId();$pdo->prepare("UPDATE yazid_reseller_sales_orders SET username=? WHERE id=?")->execute(['#'.$id,$id]);
  $order=$pkg;$order['id']=$id;$order['package_title']=$pkg['title'];$order['payment_amount_rial']=$payableRial;yazidResellerSalesSendInvoice((int)$from_id,$order);return true;
 }
 if(preg_match('/^reseller_invoice_confirm_(\d+)$/',$cb,$m)){
  $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND user_id=? AND status='invoice' LIMIT 1");$q->execute([(int)$m[1],$resellerBotToken,$from_id]);$order=$q->fetch(PDO::FETCH_ASSOC);
  if(!$order||empty($order['expires_at'])||strtotime((string)$order['expires_at'])<=time()){if($order)$pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='expired' WHERE id=?")->execute([$order['id']]);sendmessage($from_id,'⏳ پیش‌فاکتور منقضی شده است؛ لطفاً دوباره محصول و حجم را انتخاب کن.',null,'HTML');return true;}
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='username' WHERE id=?")->execute([$order['id']]);
  sendmessage($from_id,'نام کاربری دلخواه نمایندگی را بفرست (فقط حروف انگلیسی، عدد، نقطه، خط تیره و زیرخط؛ حداقل ۳ کاراکتر).',json_encode(['inline_keyboard'=>[[['text'=>'↩️ بازگشت به محصولات','callback_data'=>'reseller_back_packages']],[['text'=>'لغو سفارش','callback_data'=>'reseller_cancel_'.$order['id']]]]],JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if(preg_match('/^reseller_random_password_(\\d+)$/',$cb,$rm)){
  $rq=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND user_id=? AND status='password'");$rq->execute([(int)$rm[1],$resellerBotToken,$from_id]);$randomOrder=$rq->fetch(PDO::FETCH_ASSOC);
  if(!$randomOrder||(!empty($randomOrder['expires_at'])&&strtotime((string)$randomOrder['expires_at'])<=time())){if($randomOrder){$pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='expired' WHERE id=?")->execute([$randomOrder['id']]);}sendmessage($from_id,'⏳ مهلت پیش‌فاکتور تمام شده است؛ دوباره سفارش بده.',null,'HTML');return true;}
  $cards=$pdo->query("SELECT cardnumber,namecard FROM card_number ORDER BY cardnumber")->fetchAll(PDO::FETCH_ASSOC);
  if(!$cards){sendmessage($from_id,'روش کارت‌به‌کارت هنوز تنظیم نشده؛ با پشتیبانی تماس بگیر.',null,'HTML');return true;}
  $randomPassword=bin2hex(random_bytes(8));$payableRial=(int)$randomOrder['payment_amount_rial'];
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET password_value=?,payment_amount_rial=?,status='receipt' WHERE id=?")->execute([$randomPassword,$payableRial,$randomOrder['id']]);
  $randomOrder['password_value']=$randomPassword;$randomOrder['payment_amount_rial']=$payableRial;
  telegram('answerCallbackQuery',['callback_query_id'=>$update['callback_query']['id']??'','text'=>'رمز تصادفی ساخته شد.'],$APIKEY);
  yazidResellerSalesSendPayment((int)$from_id,$randomOrder,$cards[0]);return true;
 }
 $stateQ=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE bot_token=? AND user_id=? AND status IN ('invoice','username','password','receipt') ORDER BY id DESC LIMIT 1");$stateQ->execute([$resellerBotToken,$from_id]);$draft=$stateQ->fetch(PDO::FETCH_ASSOC);
 if($draft && $incoming!=='' && $incoming!=='/cancel'){
  $mainMenuLabels=['بازگشت','منوی اصلی','🛍 خرید پنل نمایندگی'];
  foreach(['sell','extend','userTest','purchasedServices','accountWallet','support','help','affiliates','tariffList','agentPanel','requestAgent'] as $menuKey){
   if(isset($textbotlang['textbot'][$menuKey])) $mainMenuLabels[]=(string)$textbotlang['textbot'][$menuKey];
  }
  $normalizedMenuLabels=array_map('yazidNormalizeReplyMenuLabel',$mainMenuLabels);
  if(in_array($normalizedIncoming,$normalizedMenuLabels,true)){
   $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='cancelled' WHERE id=?")->execute([$draft['id']]);
   if($normalizedIncoming!==yazidNormalizeReplyMenuLabel('🛍 خرید پنل نمایندگی')) return false;
   $draft=false;
  }
 }
 if($draft && !empty($draft['expires_at']) && strtotime((string)$draft['expires_at'])<=time()) {
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='expired' WHERE id=? AND status IN ('invoice','username','password','receipt')")->execute([$draft['id']]);
  sendmessage($from_id,'⏳ مهلت یک‌ساعته پیش‌فاکتور تمام شده است. لطفاً دوباره محصول را انتخاب کن.',null,'HTML');$draft=false;
 }
 if($cb==='backuser' && $draft){$pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='cancelled' WHERE id=?")->execute([$draft['id']]);return false;}
 if($incoming==='/cancel'&&$draft){$pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='cancelled' WHERE id=?")->execute([$draft['id']]);sendmessage($from_id,'سفارش لغو شد.',null,'HTML');return true;}
 if($draft&&$draft['status']==='username'&&$incoming!==''){
  if(!preg_match('/^[A-Za-z0-9._-]{3,64}$/',$incoming)){sendmessage($from_id,'نام کاربری معتبر نیست؛ دوباره بفرست.',null,'HTML');return true;}
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET username=?,status='password' WHERE id=?")->execute([$incoming,$draft['id']]);
  $passwordKeyboard=['inline_keyboard'=>[
   [['text'=>'🎲 ساخت رمز تصادفی','callback_data'=>'reseller_random_password_'.$draft['id']]],
   [['text'=>'↩️ بازگشت به بسته‌ها','callback_data'=>'reseller_back_packages']],
   [['text'=>'لغو سفارش','callback_data'=>'reseller_cancel_'.$draft['id']]]
  ]];
  sendmessage($from_id,'رمز دلخواه نمایندگی را بفرست یا رمز تصادفی بساز.',json_encode($passwordKeyboard,JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if($draft&&$draft['status']==='password'&&$incoming!==''){
  if(strlen($incoming)<8||strlen($incoming)>128){sendmessage($from_id,'رمز باید بین ۸ تا ۱۲۸ کاراکتر باشد.',null,'HTML');return true;}
  $cards=$pdo->query("SELECT cardnumber,namecard FROM card_number ORDER BY cardnumber")->fetchAll(PDO::FETCH_ASSOC);
  if(!$cards){sendmessage($from_id,'روش کارت‌به‌کارت هنوز تنظیم نشده؛ با پشتیبانی تماس بگیر.',null,'HTML');return true;}
  $payableRial=(int)$draft['payment_amount_rial'];
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET password_value=?,payment_amount_rial=?,status='receipt' WHERE id=?")->execute([$incoming,$payableRial,$draft['id']]);
  $draft['password_value']=$incoming;$draft['payment_amount_rial']=$payableRial;
  yazidResellerSalesSendPayment((int)$from_id,$draft,$cards[0]);return true;
 }
 if(preg_match('/^reseller_paid_(\d+)$/',$cb,$paidMatch)){
  $paidQ=$pdo->prepare("SELECT id,status FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND user_id=? LIMIT 1");
  $paidQ->execute([(int)$paidMatch[1],$resellerBotToken,$from_id]);$paidOrder=$paidQ->fetch(PDO::FETCH_ASSOC);
  if(!$paidOrder||$paidOrder['status']!=='receipt'){sendmessage($from_id,'این مرحله پرداخت دیگر فعال نیست.',null,'HTML');return true;}
  sendmessage($from_id,'حالا عکس واضح رسید واریز را همین‌جا ارسال کن. تا وقتی عکس رسید را نفرستی، سفارش برای مدیر ارسال نمی‌شود.',json_encode(['inline_keyboard'=>[[['text'=>'↩️ بازگشت به بسته‌ها','callback_data'=>'reseller_back_packages']],[['text'=>'لغو سفارش','callback_data'=>'reseller_cancel_'.$paidOrder['id']]]]],JSON_UNESCAPED_UNICODE),'HTML');return true;
 }
 if(preg_match('/^reseller_cancel_(\d+)$/',$cb,$cancelMatch)){
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='cancelled' WHERE id=? AND bot_token=? AND user_id=? AND status IN ('invoice','username','password','receipt')")->execute([(int)$cancelMatch[1],$resellerBotToken,$from_id]);
  sendmessage($from_id,'سفارش لغو شد. هر زمان خواستی می‌توانی از منوی خرید پنل نمایندگی دوباره شروع کنی.',null,'HTML');return true;
 }
 if($cb==='reseller_back_packages'){
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='cancelled' WHERE bot_token=? AND user_id=? AND status IN ('invoice','username','password','receipt')")->execute([$resellerBotToken,$from_id]);
  yazidResellerSalesShowProducts($pdo,$resellerBotToken,(int)$from_id);return true;
 }
 if($draft&&$draft['status']==='receipt'&&!empty($update['message']['photo'])){
  $photos=$update['message']['photo'];$fileId=(string)end($photos)['file_id'];
  $pdo->prepare("UPDATE yazid_reseller_sales_orders SET receipt_file_id=?,status='pending' WHERE id=?")->execute([$fileId,$draft['id']]);
  $admins=array_values(array_unique(array_merge((array)($admin_ids??[]),(array)($admin_idsmain??[]))));
  foreach($admins as $admin){$caption="🧾 رسید سفارش نمایندگی #".(int)$draft['id']."\nکاربر: {$from_id}\nبسته: ".htmlspecialchars($draft['package_title'],ENT_QUOTES,'UTF-8')."\nنام کاربری: ".htmlspecialchars($draft['username'],ENT_QUOTES,'UTF-8')."\nمبلغ واریزی: ".number_format((int)($draft['payment_amount_rial']??0))." ریال";
   $kb=['inline_keyboard'=>[[['text'=>'تأیید و ساخت نماینده','callback_data'=>'reseller_approve_'.$draft['id']],['text'=>'رد رسید','callback_data'=>'reseller_reject_'.$draft['id']]]]];
   telegram('sendphoto',['chat_id'=>$admin,'photo'=>$fileId,'caption'=>$caption,'parse_mode'=>'HTML','reply_markup'=>json_encode($kb,JSON_UNESCAPED_UNICODE)],$APIKEY);
  }
  sendmessage($from_id,'رسید ثبت شد و برای مدیر ارسال گردید. پس از بررسی، نتیجه برایت ارسال می‌شود.',null,'HTML');return true;
 }
 if(preg_match('/^reseller_(approve|reject)_(\d+)$/',$cb,$m)&&$isAdmin){
  $q=$pdo->prepare("SELECT * FROM yazid_reseller_sales_orders WHERE id=? AND bot_token=? AND status='pending'");$q->execute([(int)$m[2],$resellerBotToken]);$order=$q->fetch(PDO::FETCH_ASSOC);
  if(!$order){telegram('answerCallbackQuery',['callback_query_id'=>$update['callback_query']['id']??'','text'=>'سفارش قبلاً بررسی شده است.','show_alert'=>true],$APIKEY);return true;}
  if($m[1]==='reject'){$pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='rejected',reviewed_at=NOW() WHERE id=?")->execute([$order['id']]);sendmessage($order['user_id'],'❌ رسید سفارش نمایندگی تأیید نشد.',null,'HTML');}
  else{
   if(!$panel){sendmessage($from_id,'اتصال پنل نمایندگی غیرفعال است؛ مدیر باید ابتدا آن را فعال کند.',null,'HTML');return true;}
  $panelConfig=['url_panel'=>$panel['panel_url'],'username_panel'=>$panel['panel_username'],'password_panel'=>$panel['panel_password']];
   if(($panel['panel_type']??'vpn_ui')==='pasarguard'){require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';$session=yazidPasarGuardLogin($panelConfig);if(empty($session['ok'])){sendmessage($from_id,'ورود به PasarGuard ناموفق بود: '.($session['msg']??''),null,'HTML');return true;}try{$created=yazidPasarGuardCreateReseller($session,['username'=>$order['username'],'password'=>$order['password_value'],'allowance_gb'=>(int)$order['quota_gb'],'max_users'=>(int)$order['max_users'],'days_per_gb'=>(int)$order['days_per_gb'],'group_ids'=>json_decode($order['inbound_ids'],true)?:[]]);}finally{yazidPasarGuardLogout($session);}}
   else{require_once dirname(__DIR__,2).'/panels/Api/vpn_ui.php';$session=yazidVpnUiLogin($panelConfig);if(empty($session['ok'])){sendmessage($from_id,'ورود به VPN-UI ناموفق بود: '.($session['msg']??''),null,'HTML');return true;}try{$created=yazidVpnUiCreateReseller($session,['username'=>$order['username'],'password'=>$order['password_value'],'nickname'=>$order['username'],'allowance_gb'=>(int)$order['quota_gb'],'inbound_ids'=>json_decode($order['inbound_ids'],true)?:[],'days_per_gb'=>(int)$order['days_per_gb'],'min_create_gb'=>(int)$order['min_create_gb'],'min_add_gb'=>(int)$order['min_add_gb']]);}finally{yazidVpnUiLogout($session);}}
   if(empty($created['ok'])){sendmessage($from_id,'ساخت نماینده ناموفق بود: '.($created['msg']??''),null,'HTML');return true;}
   if(($panel['panel_type']??'vpn_ui')==='pasarguard'){
    require_once dirname(__DIR__,2).'/panels/Api/pasarguard_reseller.php';
    $credentialCheck=yazidPasarGuardVerifyResellerCredentials($panelConfig,(string)$order['username'],(string)$order['password_value']);
   }else{
    require_once dirname(__DIR__,2).'/panels/Api/vpn_ui_reseller.php';
    $credentialCheck=yazidVpnUiVerifyResellerCredentials($panelConfig,(string)$order['username'],(string)$order['password_value']);
   }
   if(empty($credentialCheck['ok'])){
    // Roll back the just-created reseller so a failed credential check cannot leave
    // an inaccessible account behind or make the next approval collide by username.
    try {
     if(($panel['panel_type']??'vpn_ui')==='pasarguard'){
      $rollbackSession=yazidPasarGuardLogin($panelConfig);
      if(!empty($rollbackSession['ok'])){try{yazidPasarGuardDeleteReseller($rollbackSession,(string)$order['username']);}finally{yazidPasarGuardLogout($rollbackSession);}}
     }else{
      $rollbackSession=yazidVpnUiLogin($panelConfig);
      if(!empty($rollbackSession['ok'])){try{$rollbackList=yazidVpnUiRequest($rollbackSession,'GET','/panel/resellers/list');$rollbackTarget=null;foreach(($rollbackList['data']??[]) as $rollbackRow){if(is_array($rollbackRow)&&strcasecmp((string)($rollbackRow['username']??''),(string)$order['username'])===0){$rollbackTarget=$rollbackRow;break;}}if($rollbackTarget)yazidVpnUiDeleteReseller($rollbackSession,(int)($rollbackTarget['id']??0),true);}finally{yazidVpnUiLogout($rollbackSession);}}
     }
    } catch(Throwable $rollbackError) { error_log('YAZID reseller rollback failed order='.$order['id'].': '.$rollbackError->getMessage()); }
    error_log('YAZID reseller credential verification failed order='.$order['id'].' panel_type='.$panel['panel_type']);
    sendmessage($from_id,'⚠️ ورود با اطلاعات مشتری تأیید نشد. تلاش برای پاک‌سازی حساب ناموفق/ایجادشده انجام شد؛ سفارش همچنان در انتظار بررسی است. جزئیات: '.htmlspecialchars((string)($credentialCheck['msg']??''),ENT_QUOTES,'UTF-8'),null,'HTML');
    return true;
   }
   $customerPassword=(string)$order['password_value'];
   // Keep the verified customer credential encrypted so management can
   // authenticate as this reseller without storing its password in plain text.
   $protectedPassword=yazidResellerSalesProtectPassword($customerPassword,(string)$resellerBotToken);
   $pdo->prepare("UPDATE yazid_reseller_sales_orders SET status='approved',panel_username=?,password_value=?,reviewed_at=NOW() WHERE id=?")->execute([$order['username'],$protectedPassword,$order['id']]);
   sendmessage($order['user_id'],"✅ <b>نماینده ساخته شد</b>\nآدرس پنل: ".htmlspecialchars(($panel['public_url']??'')?:$panel['panel_url'],ENT_QUOTES,'UTF-8')."\nنام کاربری: <code>".htmlspecialchars($order['username'],ENT_QUOTES,'UTF-8')."</code>\nرمز: <code>".htmlspecialchars($customerPassword,ENT_QUOTES,'UTF-8')."</code>\nسهمیه: ".(int)$order['quota_gb']." GB\nبا تشکر از خرید شما.",null,'HTML');
  }
  telegram('answerCallbackQuery',['callback_query_id'=>$update['callback_query']['id']??'','text'=>'ثبت شد.'],$APIKEY);if(!empty($message_id)){ $approvalKb=($m[1]==='approve')?['inline_keyboard'=>[[['text'=>'👤 مدیریت کاربر','callback_data'=>'reseller_customer_'.$order['id']]]]]:['inline_keyboard'=>[]]; telegram('editMessageReplyMarkup',['chat_id'=>$from_id,'message_id'=>$message_id,'reply_markup'=>json_encode($approvalKb,JSON_UNESCAPED_UNICODE)],$APIKEY);}return true;
 }
 return false;
}
