<?php
declare(strict_types=1);

/** PasarGuard native reseller: a scoped admin role limited to selected groups. */
function yazidPasarGuardRequest(array $session,string $method,string $path,array $data=[]): array {
 $url=rtrim((string)($session['base']??''),'/').'/'.ltrim($path,'/');
 if($method==='GET'&&$data)$url.='?'.http_build_query($data);
 $headers=['Accept: application/json','Authorization: Bearer '.(string)($session['token']??'')];
 $ch=curl_init($url);$opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false];
 if(in_array($method,['POST','PUT','PATCH','DELETE'],true)){$opts[CURLOPT_CUSTOMREQUEST]=$method;if(in_array($method,['POST','PUT','PATCH'],true)){$opts[CURLOPT_POSTFIELDS]=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$headers[]='Content-Type: application/json';$opts[CURLOPT_HTTPHEADER]=$headers;}}
 curl_setopt_array($ch,$opts);$body=curl_exec($ch);$error=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$json=is_string($body)?json_decode($body,true):null;
 if($body===false||$code<200||$code>=300)return ['ok'=>false,'msg'=>$error!==''?$error:('PasarGuard HTTP '.$code.': '.(is_array($json)?json_encode($json,JSON_UNESCAPED_UNICODE):(string)$body))];
 if(!is_array($json)){if($method==='DELETE'&&trim((string)$body)==='')return ['ok'=>true,'data'=>[],'http_code'=>$code];return ['ok'=>false,'msg'=>'پاسخ JSON معتبر از PasarGuard دریافت نشد.'];}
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
function yazidPasarGuardLogout(array $session): void { if(isset($session['token']))$session['token']=''; }
function yazidPasarGuardGroups(array $session): array {
 $r=yazidPasarGuardRequest($session,'GET','/api/groups',['limit'=>1000]);
 if(empty($r['ok']))return $r;
 $rows=$r['data']['groups']??[];$out=[];
 foreach($rows as $g){if(!is_array($g)||empty($g['id']))continue;$out[]=['id'=>(int)$g['id'],'name'=>(string)($g['name']??('Group '.$g['id'])),'inbound_tags'=>array_values(array_filter((array)($g['inbound_tags']??[]),'is_string')),'is_disabled'=>(bool)($g['is_disabled']??false)];}
 return ['ok'=>true,'groups'=>$out];
}
function yazidPasarGuardCreateReseller(array $session,array $spec): array {
 $username=trim((string)($spec['username']??''));$password=(string)($spec['password']??'');$quotaGb=(int)($spec['allowance_gb']??0);$maxUsers=(int)($spec['max_users']??0);
 $groupIds=array_values(array_unique(array_filter(array_map('intval',(array)($spec['group_ids']??[])),static fn($id)=>$id>0)));
 if(!preg_match('/^[A-Za-z0-9._-]{3,64}$/',$username))return ['ok'=>false,'msg'=>'نام کاربری نماینده معتبر نیست.'];
 if(strlen($password)<8||strlen($password)>128)return ['ok'=>false,'msg'=>'رمز نماینده باید بین ۸ تا ۱۲۸ کاراکتر باشد.'];
 if($quotaGb<1||$quotaGb>1073741824||$maxUsers<1||$maxUsers>1000000||!$groupIds)return ['ok'=>false,'msg'=>'سهمیه، تعداد کاربران و گروه‌های نماینده نامعتبر است.'];
 $groups=yazidPasarGuardGroups($session);if(empty($groups['ok']))return $groups;
 $valid=[];foreach($groups['groups'] as $g){if(in_array($g['id'],$groupIds,true)&&!$g['is_disabled'])$valid[]=$g['id'];}
 if(count($valid)!==count($groupIds))return ['ok'=>false,'msg'=>'یک یا چند گروه انتخاب‌شده وجود ندارد یا غیرفعال است.'];
 $quotaBytes=$quotaGb*1024*1024*1024;
 $roleName='yzr_'.substr(hash('sha256',$username.'|'.implode(',',$valid).'|'.$maxUsers.'|'.$quotaGb),0,28);
 $roleList=yazidPasarGuardRequest($session,'GET','/api/admin-roles',['limit'=>1000]);
 if(empty($roleList['ok']))return $roleList;
 $roles=$roleList['data']['roles']??[];$roleId=0;
 foreach($roles as $role){if(is_array($role)&&($role['name']??'')===$roleName){$roleId=(int)$role['id'];break;}}
 if($roleId<1){
  $rolePayload=['name'=>$roleName,'permissions'=>[
   'users'=>['create'=>true,'read'=>true,'read_simple'=>true,'update'=>true,'delete'=>true,'reset_usage'=>true],
   'groups'=>['read'=>true,'read_simple'=>true],
   'templates'=>['read'=>true,'read_simple'=>true],
   'client_templates'=>['read'=>true,'read_simple'=>true],
  ],'limits'=>['max_users'=>$maxUsers,'data_limit_min'=>0,'data_limit_max'=>$quotaBytes],
  'features'=>['can_use_reset_strategy'=>true,'can_use_next_plan'=>true],
  'access'=>['require_template'=>false,'allowed_template_ids'=>null,'allowed_group_ids'=>$valid],
  'hwid'=>[],'disabled_when_limited'=>true,'disconnect_users_when_limited'=>true,'disconnect_users_when_disabled'=>true];
  $made=yazidPasarGuardRequest($session,'POST','/api/admin-role',$rolePayload);
  if(empty($made['ok']))return $made;
  $roleId=(int)($made['data']['id']??0);
  if($roleId<1)return ['ok'=>false,'msg'=>'نقش محدود نماینده ساخته شد اما شناسه نقش دریافت نشد.'];
 }
 $created=yazidPasarGuardRequest($session,'POST','/api/admin',['username'=>$username,'password'=>$password,'role_id'=>$roleId,'data_limit'=>$quotaBytes,'status'=>'active','note'=>'YAZID reseller sales']);
 if(empty($created['ok']))return $created;
 $check=yazidPasarGuardRequest($session,'GET','/api/admins',['search'=>$username,'limit'=>1000]);
 if(empty($check['ok']))return ['ok'=>false,'created'=>true,'msg'=>'درخواست ساخت نماینده پذیرفته شد اما تأیید نهایی حساب ممکن نشد؛ قبل از تلاش مجدد پنل را بررسی کن.'];
 $admins=$check['data']['admins']??[];$found=null;foreach($admins as $a){if(is_array($a)&&strcasecmp((string)($a['username']??''),$username)===0){$found=$a;break;}}
 if(!$found)return ['ok'=>false,'created'=>true,'msg'=>'نماینده در پاسخ نهایی PasarGuard پیدا نشد؛ پنل را بررسی کن.'];
 return ['ok'=>true,'username'=>$username,'password'=>$password,'allowance_gb'=>$quotaGb,'max_users'=>$maxUsers,'group_ids'=>$valid,'role_id'=>$roleId,'reseller'=>$found];
}

/** Verify the newly provisioned reseller can authenticate with the exact customer credentials. */
function yazidPasarGuardVerifyResellerCredentials(array $panel, string $username, string $password): array
{
    $probe = yazidPasarGuardLogin([
        'url_panel' => (string)($panel['url_panel'] ?? ''),
        'username_panel' => $username,
        'password_panel' => $password,
    ]);
    if (empty($probe['ok'])) {
        return ['ok'=>false,'msg'=>'حساب در PasarGuard ساخته شد اما ورود با اطلاعات مشتری تأیید نشد: '.(string)($probe['msg'] ?? 'خطای ورود')];
    }
    yazidPasarGuardLogout($probe);
    return ['ok'=>true];
}

/** Read one reseller admin and aggregate traffic/user totals from PasarGuard. */
function yazidPasarGuardResellerDetails(array $session, string $username): array
{
    $r = yazidPasarGuardRequest($session, 'GET', '/api/admins', ['username'=>$username,'limit'=>1000]);
    if (empty($r['ok'])) return $r;
    $rows = $r['data']['admins'] ?? [];
    $admin = null;
    foreach ($rows as $row) {
        if (is_array($row) && strcasecmp((string)($row['username'] ?? ''), $username) === 0) { $admin=$row; break; }
    }
    if (!$admin) return ['ok'=>false,'msg'=>'نماینده در PasarGuard پیدا نشد.'];
    $usage = yazidPasarGuardRequest($session, 'GET', '/api/admin/'.rawurlencode($username).'/usage');
    if (empty($usage['ok'])) return ['ok'=>false,'msg'=>$usage['msg'] ?? 'دریافت آمار مصرف نماینده ناموفق بود.'];

    // List only users whose owner is this exact reseller. PasarGuard's admin
    // filter is applied server-side; the second check protects against APIs
    // that ignore an unknown filter parameter.
    $users = yazidPasarGuardRequest($session, 'GET', '/api/users', ['admin'=>$username, 'limit'=>1000]);
    if (empty($users['ok'])) return ['ok'=>false,'msg'=>$users['msg'] ?? 'دریافت کانفیگ‌های نماینده ناموفق بود.'];
    $ownedUsers = array_values(array_filter((array)($users['data']['users'] ?? []), static function($user) use ($username) {
        return is_array($user) && strcasecmp((string)($user['admin']['username'] ?? $user['admin_username'] ?? ''), $username) === 0;
    }));

    return ['ok'=>true,'admin'=>$admin,'usage'=>$usage['data'],'users'=>$ownedUsers];
}

/** Remove only the selected PasarGuard reseller and the users owned by that admin. */
function yazidPasarGuardDeleteReseller(array $session, string $username): array
{
    if ($username === '') return ['ok'=>false,'msg'=>'نام کاربری نماینده خالی است.'];
    $users = yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($username).'/users');
    if (empty($users['ok'])) return ['ok'=>false,'msg'=>'حذف کاربران نماینده ناموفق بود؛ خود نماینده حذف نشد. '.$users['msg']];
    $admin = yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($username));
    if (empty($admin['ok'])) return ['ok'=>false,'msg'=>'کاربران حذف شدند اما حذف حساب نماینده ناموفق بود: '.$admin['msg']];
    return ['ok'=>true];
}


/** Change a reseller's login. PasarGuard usernames are immutable, so a rename
 * creates the replacement admin, moves only the old reseller's users, then
 * removes the old admin. Any transfer failure is rolled back where possible. */
function yazidPasarGuardChangeResellerCredentials(array $session, string $oldUsername, string $oldPassword, string $newUsername, string $newPassword): array
{
    $listed = yazidPasarGuardRequest($session, 'GET', '/api/admins', ['search'=>$oldUsername,'limit'=>1000]);
    if (empty($listed['ok'])) return $listed;
    $admin = null;
    foreach ((array)($listed['data']['admins'] ?? []) as $row) {
        if (is_array($row) && strcasecmp((string)($row['username'] ?? ''), $oldUsername) === 0) { $admin=$row; break; }
    }
    if (!$admin) return ['ok'=>false,'msg'=>'نماینده فعلی در PasarGuard پیدا نشد.'];
    if ($newUsername === $oldUsername) {
        $changed = yazidPasarGuardRequest($session, 'PUT', '/api/admin/'.rawurlencode($oldUsername), ['password'=>$newPassword]);
        if (empty($changed['ok'])) return $changed;
        $probe = yazidPasarGuardLogin(['url_panel'=>$session['base'],'username_panel'=>$newUsername,'password_panel'=>$newPassword]);
        if (empty($probe['ok'])) {
            $rollback=yazidPasarGuardRequest($session,'PUT','/api/admin/'.rawurlencode($oldUsername),['password'=>$oldPassword]);
            return ['ok'=>false,'msg'=>'ورود با رمز جدید تأیید نشد؛ '.(!empty($rollback['ok'])?'رمز قبلی بازگردانده شد.':'بازگردانی رمز قبلی ناموفق بود؛ مدیر باید پنل را بررسی کند.')];
        }
        yazidPasarGuardLogout($probe);
        return ['ok'=>true,'username'=>$newUsername];
    }
    $roleId = (int)($admin['role_id'] ?? $admin['role']['id'] ?? 0);
    if ($roleId < 1) return ['ok'=>false,'msg'=>'شناسه نقش نماینده از PasarGuard دریافت نشد؛ تغییر نام امن انجام نشد.'];
    $created = yazidPasarGuardRequest($session, 'POST', '/api/admin', [
        'username'=>$newUsername,'password'=>$newPassword,'role_id'=>$roleId,
        'data_limit'=>(int)($admin['data_limit'] ?? 0),
        'status'=>((string)($admin['status'] ?? 'active') === 'disabled' ? 'disabled' : 'active'),
        'note'=>(string)($admin['note'] ?? 'YAZID reseller sales'),
    ]);
    if (empty($created['ok'])) return $created;
    $probe = yazidPasarGuardLogin(['url_panel'=>$session['base'],'username_panel'=>$newUsername,'password_panel'=>$newPassword]);
    if (empty($probe['ok'])) {
        yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($newUsername));
        return ['ok'=>false,'msg'=>'حساب جایگزین ساخته شد اما ورود با اطلاعات جدید تأیید نشد؛ حساب جایگزین پاک شد.'];
    }
    yazidPasarGuardLogout($probe);
    $ownedByName = [];
    for ($offset=0; $offset<100000; $offset+=1000) {
        $usersResult = yazidPasarGuardRequest($session, 'GET', '/api/users', ['admin'=>$oldUsername,'limit'=>1000,'offset'=>$offset]);
        if (empty($usersResult['ok'])) {
            yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($newUsername));
            return ['ok'=>false,'msg'=>'فهرست مشتری‌های نماینده قبلی دریافت نشد؛ تغییر نام انجام نشد.'];
        }
        $batch = (array)($usersResult['data']['users'] ?? []);
        foreach ($batch as $user) {
            if (!is_array($user)) continue;
            $ownerName = (string)($user['admin']['username'] ?? $user['admin_username'] ?? '');
            $customerName = (string)($user['username'] ?? '');
            if ($customerName !== '' && strcasecmp($ownerName, $oldUsername) === 0) $ownedByName[$customerName] = true;
        }
        if (count($batch)<1000) break;
    }
    $owned = array_keys($ownedByName);
    $expectedUsers = (int)($admin['total_users'] ?? 0);
    if ($expectedUsers > count($owned)) {
        yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($newUsername));
        return ['ok'=>false,'msg'=>'همه مشتری‌های نماینده در پاسخ API پیدا نشدند؛ برای جلوگیری از حذف یا جابه‌جایی ناقص، تغییر نام متوقف شد.'];
    }
    $moved = [];
    foreach ($owned as $customerName) {
        $move = yazidPasarGuardRequest($session, 'PUT', '/api/user/'.rawurlencode($customerName).'/set_owner?admin_username='.rawurlencode($newUsername));
        if (empty($move['ok'])) {
            foreach ($moved as $movedName) yazidPasarGuardRequest($session, 'PUT', '/api/user/'.rawurlencode($movedName).'/set_owner?admin_username='.rawurlencode($oldUsername));
            yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($newUsername));
            return ['ok'=>false,'msg'=>'انتقال مشتری‌های نماینده کامل نشد؛ انتقال‌های انجام‌شده بازگردانی شدند. '.$move['msg']];
        }
        $moved[] = $customerName;
    }
    $removed = yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($oldUsername));
    if (empty($removed['ok'])) {
        foreach ($moved as $movedName) yazidPasarGuardRequest($session, 'PUT', '/api/user/'.rawurlencode($movedName).'/set_owner?admin_username='.rawurlencode($oldUsername));
        yazidPasarGuardRequest($session, 'DELETE', '/api/admin/'.rawurlencode($newUsername));
        return ['ok'=>false,'msg'=>'حذف حساب قبلی ناموفق بود؛ مشتری‌ها به حساب قبلی برگردانده شدند. '.$removed['msg']];
    }
    return ['ok'=>true,'username'=>$newUsername];
}
