<?php
declare(strict_types=1);

/** PasarGuard native reseller provisioning through its documented OAuth password flow. */
function yazidPasarGuardRequest(array $session,string $method,string $path,array $data=[]): array {
 $url=rtrim((string)($session['base']??''),'/').'/'.ltrim($path,'/');
 if($method==='GET'&&$data)$url.='?'.http_build_query($data);
 $headers=['Accept: application/json','Authorization: Bearer '.(string)($session['token']??'')];
 $ch=curl_init($url);$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false];
 if($method==='POST'||$method==='PUT'){$opts[CURLOPT_CUSTOMREQUEST]=$method;$opts[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$headers[]='Content-Type: application/json';$opts[CURLOPT_HTTPHEADER]=$headers;}
 curl_setopt_array($ch,$opts);$body=curl_exec($ch);$error=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 $json=is_string($body)?json_decode($body,true):null;
 if($body===false||$code<200||$code>=300||!is_array($json))return ['ok'=>false,'msg'=>$error!==''?$error:('PasarGuard HTTP '.$code.': '.(is_array($json)?json_encode($json,JSON_UNESCAPED_UNICODE):(string)$body))];
 return ['ok'=>true,'data'=>$json,'http_code'=>$code];
}
function yazidPasarGuardLogin(array $panel): array {
 $base=rtrim(trim((string)($panel['url_panel']??'')),'/');$username=trim((string)($panel['username_panel']??''));$password=(string)($panel['password_panel']??'');
 if($base===''||$username===''||$password==='')return ['ok'=>false,'msg'=>'آدرس یا اطلاعات ورود PasarGuard ناقص است.'];
 if(!function_exists('curl_init'))return ['ok'=>false,'msg'=>'PHP cURL extension is required.'];
 $ch=curl_init($base.'/api/admin/token');curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['username'=>$username,'password'=>$password]),CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false]);
 $body=curl_exec($ch);$error=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$json=is_string($body)?json_decode($body,true):null;
 if($body===false||$code<200||$code>=300||empty($json['access_token']))return ['ok'=>false,'msg'=>$error!==''?$error:(string)($json['detail']??'ورود به PasarGuard ناموفق بود.')];
 return ['ok'=>true,'base'=>$base,'token'=>(string)$json['access_token']];
}
function yazidPasarGuardRoles(array $session): array {
 $r=yazidPasarGuardRequest($session,'GET','/api/admin-role/s/simple');
 if(empty($r['ok']))return $r;
 $rows=$r['data']['roles']??[];$roles=[];
 foreach($rows as $row){if(!is_array($row)||empty($row['id'])||!isset($row['name']))continue;$roles[]=['id'=>(int)$row['id'],'name'=>(string)$row['name'],'is_owner'=>(bool)($row['is_owner']??false)];}
 return ['ok'=>true,'roles'=>$roles];
}
function yazidPasarGuardCreateReseller(array $session,array $spec): array {
 $username=trim((string)($spec['username']??''));$password=(string)($spec['password']??'');$quotaGb=(int)($spec['allowance_gb']??0);$roleId=(int)($spec['role_id']??0);
 if(!preg_match('/^[A-Za-z0-9._-]{3,64}$/',$username))return ['ok'=>false,'msg'=>'نام کاربری نماینده معتبر نیست.'];
 if(strlen($password)<8||strlen($password)>128)return ['ok'=>false,'msg'=>'رمز نماینده باید بین ۸ تا ۱۲۸ کاراکتر باشد.'];
 if($quotaGb<1||$quotaGb>1073741824||$roleId<1)return ['ok'=>false,'msg'=>'سهمیه یا نقش نمایندگی نامعتبر است.'];
 $roles=yazidPasarGuardRoles($session);if(empty($roles['ok']))return $roles;
 $validRole=false;foreach($roles['roles'] as $role){if($role['id']===$roleId&&!$role['is_owner']){$validRole=true;break;}}
 if(!$validRole)return ['ok'=>false,'msg'=>'نقش انتخاب‌شده در PasarGuard وجود ندارد یا نقش مالک است.'];
 $bytes=$quotaGb*1000000000;
 $created=yazidPasarGuardRequest($session,'POST','/api/admin',['username'=>$username,'password'=>$password,'role_id'=>$roleId,'data_limit'=>$bytes,'status'=>'active','note'=>'Created by YAZID reseller sales']);
 if(empty($created['ok']))return $created;
 $check=yazidPasarGuardRequest($session,'GET','/api/admins',['username'=>$username,'limit'=>100]);
 if(empty($check['ok']))return ['ok'=>false,'created'=>true,'msg'=>'PasarGuard درخواست ساخت را پذیرفت، اما تأیید فهرست ادمین‌ها ممکن نشد.'];
 $admins=$check['data']['admins']??[];$found=false;foreach($admins as $admin){if(is_array($admin)&&strcasecmp((string)($admin['username']??''),$username)===0){$found=true;break;}}
 if(!$found)return ['ok'=>false,'created'=>true,'msg'=>'PasarGuard ساخت را پذیرفت اما نماینده در فهرست تأیید نشد.'];
 return ['ok'=>true,'username'=>$username,'password'=>$password,'allowance_gb'=>$quotaGb,'role_id'=>$roleId,'reseller'=>$created['data']];
}
