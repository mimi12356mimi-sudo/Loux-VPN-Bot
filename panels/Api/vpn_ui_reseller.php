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
    $result = yazidVpnUiRequest($session, 'GET', '/panel/api/resellers/inbounds');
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
 * Create a real VPN-UI reseller using its native /panel/api/resellers/add route.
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

    $url = rtrim((string) ($session['base'] ?? ''), '/') . '/panel/api/resellers/add';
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
    $listed = yazidVpnUiRequest($session, 'GET', '/panel/api/resellers/list');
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
