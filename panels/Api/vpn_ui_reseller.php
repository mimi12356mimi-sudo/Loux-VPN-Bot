<?php
declare(strict_types=1);

/**
 * Native VPN-UI web-session adapter. VPN-UI has no API key; requests use its authenticated panel session cookie.
 *
 * Uses the existing YAZID VPN-UI login/session and the panel's own reseller
 * endpoints. No external reseller service or sidecar panel is installed.
 */

function yazidVpnUiResellerInbounds(array $session): array
{
    $result = yazidVpnUiRequest($session, 'GET', '/panel/resellers/inbounds');
    if (empty($result['ok'])) {
        return ['ok' => false, 'msg' => $result['msg'] ?? 'دریافت Inboundهای قابل واگذاری از VPN-UI ناموفق بود.'];
    }
    $rows = is_array($result['data']) ? $result['data'] : [];
    $inbounds = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $id = (int) ($row['id'] ?? $row['inboundId'] ?? 0);
        if ($id < 1) continue;
        $inbounds[] = [
            'id' => $id,
            'remark' => (string) ($row['remark'] ?? $row['tag'] ?? ('Inbound ' . $id)),
            'protocol' => (string) ($row['protocol'] ?? ''),
        ];
    }
    return ['ok' => true, 'inbounds' => $inbounds];
}

/**
 * Create a real VPN-UI reseller using its native /panel/resellers/add route.
 *
 * The panel binds InboundIds from repeated form keys, not PHP's usual indexed
 * array encoding. Keep that wire contract explicit here.
 */
function yazidVpnUiCreateReseller(array $session, array $spec): array
{
    $username = trim((string) ($spec['username'] ?? ''));
    $password = (string) ($spec['password'] ?? '');
    $nickname = trim((string) ($spec['nickname'] ?? $username));
    $allowanceGb = (int) ($spec['allowance_gb'] ?? 0);
    $inboundIds = array_values(array_unique(array_filter(
        array_map('intval', is_array($spec['inbound_ids'] ?? null) ? $spec['inbound_ids'] : []),
        static fn(int $id): bool => $id > 0
    )));

    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
        return ['ok' => false, 'msg' => 'نام کاربری نماینده باید ۳ تا ۶۴ کاراکتر معتبر باشد.'];
    }
    if (strlen($password) < 8 || strlen($password) > 128) {
        return ['ok' => false, 'msg' => 'رمز نماینده باید حداقل ۸ و حداکثر ۱۲۸ کاراکتر باشد.'];
    }
    if ($allowanceGb < 1 || $allowanceGb > 1073741824) {
        return ['ok' => false, 'msg' => 'سهمیهٔ نماینده باید حداقل ۱ گیگابایت و در محدودهٔ مجاز باشد.'];
    }
    if ($inboundIds === []) {
        return ['ok' => false, 'msg' => 'حداقل یک Inbound باید برای نماینده انتخاب شود.'];
    }

    $available = yazidVpnUiResellerInbounds($session);
    if (empty($available['ok'])) return $available;
    $allowedIds = array_map(static fn(array $row): int => (int) $row['id'], $available['inbounds']);
    foreach ($inboundIds as $id) {
        if (!in_array($id, $allowedIds, true)) {
            return ['ok' => false, 'msg' => 'یکی از Inboundهای انتخاب‌شده در دسترس این حساب مدیر VPN-UI نیست.'];
        }
    }

    $fields = [
        'username' => $username,
        'password' => $password,
        'nickname' => $nickname,
        'enable' => 'true',
        'unlimited' => 'false',
        'allowanceGb' => (string) $allowanceGb,
        'daysPerGb' => (string) max(0, (int) ($spec['days_per_gb'] ?? 0)),
        'minCreateGb' => (string) max(0, (int) ($spec['min_create_gb'] ?? 0)),
        'minAddGb' => (string) max(0, (int) ($spec['min_add_gb'] ?? 0)),
        'allowExternalProxy' => !empty($spec['allow_external_proxy']) ? 'true' : 'false',
        'allowOverview' => 'false',
        'allowOverviewManage' => 'false',
    ];

    $body = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    foreach ($inboundIds as $id) {
        $body .= '&inboundIds=' . rawurlencode((string) $id);
    }

    $url = rtrim((string) ($session['base'] ?? ''), '/') . '/panel/resellers/add';
    $cookie = (string) ($session['cookie'] ?? '');
    if ($url === '/panel/resellers/add' || $cookie === '' || !is_file($cookie)) {
        return ['ok' => false, 'msg' => 'نشست ورود VPN-UI معتبر نیست.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_HTTPHEADER => [
            'X-Requested-With: XMLHttpRequest',
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 35,
    ]);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($response === false || $httpCode < 200 || $httpCode >= 300 || !is_array($decoded) || empty($decoded['success'])) {
        return ['ok' => false, 'msg' => (string) ($decoded['msg'] ?? ($error !== '' ? $error : 'ساخت نماینده در VPN-UI ناموفق بود.'))];
    }

    // Verify that the native panel now lists the reseller and the same grants.
    $listed = yazidVpnUiRequest($session, 'GET', '/panel/resellers/list');
    if (empty($listed['ok']) || !is_array($listed['data'])) {
        return ['ok' => false, 'created' => true, 'msg' => 'VPN-UI درخواست ساخت را پذیرفت، اما تأیید نهایی حساب نماینده از فهرست پنل ممکن نشد. حساب را در پنل بررسی کن.'];
    }
    $created = null;
    foreach ($listed['data'] as $row) {
        if (is_array($row) && strcasecmp((string) ($row['username'] ?? ''), $username) === 0) {
            $created = $row;
            break;
        }
    }
    if ($created === null) {
        return ['ok' => false, 'created' => true, 'msg' => 'VPN-UI ساخت را پذیرفت اما حساب در فهرست نمایندگان تأیید نشد؛ قبل از تلاش مجدد پنل را بررسی کن.'];
    }

    return [
        'ok' => true,
        'username' => $username,
        'password' => $password,
        'allowance_gb' => $allowanceGb,
        'inbound_ids' => $inboundIds,
        'reseller' => $created,
    ];
}


/** Verify that the credentials just created can actually authenticate. */
function yazidVpnUiVerifyResellerCredentials(array $panel, string $username, string $password): array
{
    $probe = yazidVpnUiLogin([
        'url_panel' => (string)($panel['url_panel'] ?? ''),
        'username_panel' => $username,
        'password_panel' => $password,
    ]);
    if (empty($probe['ok'])) {
        return ['ok' => false, 'msg' => 'حساب ساخته شد اما ورود با نام کاربری/رمز مشتری تأیید نشد: '.(string)($probe['msg'] ?? 'خطای ورود')];
    }
    yazidVpnUiLogout($probe);
    return ['ok' => true];
}

/** Return a reseller and the exact customer accounts owned by that reseller. */
function yazidVpnUiResellerDetails(array $session, string $username, string $password = ''): array
{
    $base = (string) ($session['base'] ?? '');
    if ($base === '' || $password === '') {
        return ['ok' => false, 'msg' => 'رمز ورود خریدار برای دریافت فهرست کانفیگ‌ها در دسترس نیست.'];
    }

    // Authenticate as the purchased reseller. VPN-UI scopes its client list to
    // the logged-in reseller's own ownership ledger; the owner session cannot
    // safely infer ownership from arbitrary client JSON fields.
    $customer = yazidVpnUiLogin([
        'url_panel' => $base,
        'username_panel' => $username,
        'password_panel' => $password,
    ]);
    if (empty($customer['ok'])) {
        return ['ok' => false, 'msg' => 'ورود با اطلاعات نماینده برای خواندن کانفیگ‌ها ناموفق بود: ' . (string) ($customer['msg'] ?? '')];
    }

    try {
        $accounts = yazidVpnUiRequest($customer, 'GET', '/panel/api/clients/list', ['page' => 1, 'size' => 500]);
        if (empty($accounts['ok']) || !is_array($accounts['data'])) {
            return ['ok' => false, 'msg' => $accounts['msg'] ?? 'دریافت فهرست کانفیگ‌های نماینده ناموفق بود.'];
        }
        $rows = $accounts['data']['rows'] ?? [];
        if (!is_array($rows)) {
            return ['ok' => false, 'msg' => 'ساختار فهرست کانفیگ‌های VPN-UI معتبر نیست.'];
        }

        $used = 0;
        $quota = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $used += max(0, (int) ($row['up'] ?? 0)) + max(0, (int) ($row['down'] ?? 0));
            $quota += max(0, (int) ($row['totalGB'] ?? 0));
        }

        return [
            'ok' => true,
            'reseller' => ['username' => $username, 'enable' => true],
            'accounts' => $rows,
            'usage' => [
                'clients' => count($rows),
                'used_bytes' => $used,
                'quota_bytes' => $quota,
                'remaining_bytes' => max(0, $quota - $used),
            ],
        ];
    } finally {
        yazidVpnUiLogout($customer);
    }
}

/** Update only the selected reseller's own panel credentials/settings. */
function yazidVpnUiUpdateReseller(array $session, int $id, array $spec): array
{
    if ($id < 1) return ['ok'=>false,'msg'=>'شناسه نماینده نامعتبر است.'];
    $fields = [
        'username'=>(string)($spec['username'] ?? ''),
        'password'=>(string)($spec['password'] ?? ''),
        'nickname'=>(string)($spec['nickname'] ?? ''),
        'enable'=>!empty($spec['enable'])?'true':'false',
        'unlimited'=>!empty($spec['unlimited'])?'true':'false',
        'allowanceGb'=>(string)max(0,(int)($spec['allowance_gb'] ?? 0)),
        'daysPerGb'=>(string)max(0,(int)($spec['days_per_gb'] ?? 0)),
        'minCreateGb'=>(string)max(0,(int)($spec['min_create_gb'] ?? 0)),
        'minAddGb'=>(string)max(0,(int)($spec['min_add_gb'] ?? 0)),
        'allowExternalProxy'=>!empty($spec['allow_external_proxy'])?'true':'false',
        'allowOverview'=>'false','allowOverviewManage'=>'false',
    ];
    $body = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    foreach (array_values(array_unique(array_filter(array_map('intval',(array)($spec['inbound_ids'] ?? [])),static fn($v)=>$v>0))) as $inboundId) $body .= '&inboundIds='.rawurlencode((string)$inboundId);
    $url=rtrim((string)($session['base']??''),'/').'/panel/resellers/update/'.$id;
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_COOKIEJAR=>(string)($session['cookie']??''),CURLOPT_COOKIEFILE=>(string)($session['cookie']??''),CURLOPT_HTTPHEADER=>['X-Requested-With: XMLHttpRequest','Accept: application/json','Content-Type: application/x-www-form-urlencoded'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30]);
    $raw=curl_exec($ch);$err=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$json=is_string($raw)?json_decode($raw,true):null;
    if($raw===false||$code<200||$code>=300||!is_array($json)||empty($json['success']))return ['ok'=>false,'msg'=>(string)($json['msg']??($err?:'ویرایش نماینده ناموفق بود.'))];
    return ['ok'=>true];
}

/** Cascade delete is explicitly requested: VPN-UI removes only accounts owned by this reseller. */
function yazidVpnUiDeleteReseller(array $session, int $id, bool $deleteOwnedAccounts): array
{
    if ($id < 1) return ['ok'=>false,'msg'=>'شناسه نماینده نامعتبر است.'];
    $url=rtrim((string)($session['base']??''),'/').'/panel/resellers/del/'.$id;
    $payload=http_build_query(['mode'=>$deleteOwnedAccounts?'cascade':'keep']);
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_COOKIEJAR=>(string)($session['cookie']??''),CURLOPT_COOKIEFILE=>(string)($session['cookie']??''),CURLOPT_HTTPHEADER=>['X-Requested-With: XMLHttpRequest','Accept: application/json','Content-Type: application/x-www-form-urlencoded'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45]);
    $raw=curl_exec($ch);$err=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$json=is_string($raw)?json_decode($raw,true):null;
    if($raw===false||$code<200||$code>=300||!is_array($json)||empty($json['success']))return ['ok'=>false,'msg'=>(string)($json['msg']??($err?:'حذف نماینده ناموفق بود.'))];
    return ['ok'=>true];
}


/** Change the credentials of one purchased reseller, preserving its grants. */
function yazidVpnUiChangeResellerCredentials(array $session, string $oldUsername, string $oldPassword, string $newUsername, string $newPassword): array
{
    $listed = yazidVpnUiRequest($session, 'GET', '/panel/resellers/list');
    if (empty($listed['ok']) || !is_array($listed['data'])) return ['ok'=>false,'msg'=>$listed['msg'] ?? 'فهرست نمایندگان VPN-UI دریافت نشد.'];
    $target = null;
    foreach ($listed['data'] as $row) {
        if (is_array($row) && strcasecmp((string)($row['username'] ?? ''), $oldUsername) === 0) { $target = $row; break; }
    }
    if (!$target) return ['ok'=>false,'msg'=>'نماینده فعلی در VPN-UI پیدا نشد.'];
    $rawInbounds = $target['inboundIds'] ?? $target['inbound_ids'] ?? [];
    if (is_string($rawInbounds)) {
        $decoded = json_decode($rawInbounds, true);
        $rawInbounds = is_array($decoded) ? $decoded : preg_split('/[,;\\s]+/', trim($rawInbounds));
    }
    if (is_array($rawInbounds) && isset($rawInbounds[0]) && is_array($rawInbounds[0])) {
        $rawInbounds = array_map(static fn($v)=>(int)($v['id'] ?? $v['inboundId'] ?? 0), $rawInbounds);
    }
    $spec = [
        'username'=>$newUsername,
        'password'=>$newPassword,
        'nickname'=>(string)($target['nickname'] ?? $newUsername),
        'enable'=>filter_var($target['enable'] ?? true, FILTER_VALIDATE_BOOLEAN),
        'unlimited'=>filter_var($target['unlimited'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'allowance_gb'=>(int)($target['allowanceGb'] ?? $target['allowance_gb'] ?? 0),
        'days_per_gb'=>(int)($target['daysPerGb'] ?? $target['days_per_gb'] ?? 0),
        'min_create_gb'=>(int)($target['minCreateGb'] ?? $target['min_create_gb'] ?? 0),
        'min_add_gb'=>(int)($target['minAddGb'] ?? $target['min_add_gb'] ?? 0),
        'allow_external_proxy'=>filter_var($target['allowExternalProxy'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'inbound_ids'=>array_values(array_filter(array_map('intval', (array)$rawInbounds), static fn($v)=>$v>0)),
    ];
    $updated = yazidVpnUiUpdateReseller($session, (int)($target['id'] ?? 0), $spec);
    if (empty($updated['ok'])) return $updated;
    $probe = yazidVpnUiLogin(['url_panel'=>$session['base'],'username_panel'=>$newUsername,'password_panel'=>$newPassword]);
    if (empty($probe['ok'])) {
        $spec['username']=$oldUsername;$spec['password']=$oldPassword;
        $rollback=yazidVpnUiUpdateReseller($session,(int)($target['id'] ?? 0),$spec);
        return ['ok'=>false,'msg'=>'ورود با اطلاعات جدید تأیید نشد؛ '.(!empty($rollback['ok'])?'اطلاعات قبلی به‌صورت خودکار بازگردانده شد.':'بازگردانی خودکار کامل نشد؛ مدیر باید حساب را بررسی کند.')];
    }
    yazidVpnUiLogout($probe);
    return ['ok'=>true,'username'=>$newUsername];
}
