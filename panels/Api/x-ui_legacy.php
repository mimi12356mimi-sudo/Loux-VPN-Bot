<?php
function yazidXuiLegacyBaseUrl(array $panel): string
{
    return rtrim(trim((string) ($panel['url_panel'] ?? '')), '/');
}

function yazidXuiLegacyLogin(array $panel): array
{
    $base = yazidXuiLegacyBaseUrl($panel);
    $username = trim((string) ($panel['username_panel'] ?? ''));
    $password = (string) ($panel['password_panel'] ?? '');
    if ($base === '' || $username === '' || $password === '') {
        return ['ok' => false, 'msg' => '3x-ui legacy URL or username/password is missing'];
    }
    $testTransport = $GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT'] ?? null;
    if (!is_callable($testTransport) && !function_exists('curl_init')) {
        return ['ok' => false, 'msg' => 'PHP cURL extension is required for 3x-ui legacy'];
    }
    $cookie = tempnam(sys_get_temp_dir(), 'yazid-xui-');
    if ($cookie === false) return ['ok' => false, 'msg' => 'Could not create 3x-ui session storage'];

    $loginPath = (string) ($panel['login_path'] ?? '/login');
    if ($loginPath === '' || $loginPath[0] !== '/' || strpos($loginPath, "\n") !== false || strpos($loginPath, "\r") !== false) {
        @unlink($cookie);
        return ['ok' => false, 'msg' => 'Invalid legacy 3x-ui login path'];
    }
    if (is_callable($testTransport)) {
        $response = $testTransport('POST', $base . $loginPath, ['username' => $username, 'password' => $password], '');
        $body = $response['body'] ?? false;
        $error = (string)($response['error'] ?? '');
        $code = (int)($response['http_code'] ?? 0);
        if (!empty($response['cookie'])) file_put_contents($cookie, (string)$response['cookie'], LOCK_EX);
    } else {
        $ch = curl_init($base . $loginPath);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['username' => $username, 'password' => $password]),
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
        ]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    $decoded = is_string($body) ? json_decode($body, true) : null;
    if ($body === false || $code < 200 || $code >= 300 || !is_array($decoded) || empty($decoded['success'])) {
        @unlink($cookie);
        return ['ok' => false, 'msg' => (string) ($decoded['msg'] ?? ($error !== '' ? $error : '3x-ui legacy login failed'))];
    }
    return ['ok' => true, 'base' => $base, 'cookie' => $cookie];
}

function yazidXuiLegacyLogout(array $session): void
{
    if (!empty($session['cookie']) && is_file($session['cookie'])) @unlink($session['cookie']);
}

function yazidXuiLegacyRequest(array $session, string $method, string $path, array $data = []): array
{
    $url = rtrim((string) ($session['base'] ?? ''), '/') . '/' . ltrim($path, '/');
    if ($method === 'GET' && $data) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($data);
    $testTransport = $GLOBALS['YAZID_XUI_LEGACY_HTTP_TRANSPORT'] ?? null;
    if (is_callable($testTransport)) {
        $cookieContents = !empty($session['cookie']) && is_file($session['cookie']) ? (string)file_get_contents($session['cookie']) : '';
        $response = $testTransport($method, $url, $data, $cookieContents);
        $body = $response['body'] ?? false;
        $error = (string)($response['error'] ?? '');
        $code = (int)($response['http_code'] ?? 0);
    } else {
        $ch = curl_init($url);
        $headers = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => (string) ($session['cookie'] ?? ''),
        CURLOPT_COOKIEFILE => (string) ($session['cookie'] ?? ''),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($data);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options[CURLOPT_HTTPHEADER] = $headers;
    } elseif ($method !== 'GET') {
        $options[CURLOPT_CUSTOMREQUEST] = $method;
        if ($data) $options[CURLOPT_POSTFIELDS] = http_build_query($data);
    }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    if ($body === false || $code < 200 || $code >= 300) {
        return ['ok' => false, 'msg' => $error !== '' ? $error : '3x-ui HTTP ' . $code, 'http_code' => $code];
    }
    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded) || empty($decoded['success'])) {
        return ['ok' => false, 'msg' => (string) ($decoded['msg'] ?? 'Invalid or unsuccessful 3x-ui API response'), 'response' => $decoded];
    }
    return ['ok' => true, 'data' => $decoded['obj'] ?? null, 'response' => $decoded];
}

function yazidXuiLegacyInbounds(array $session): array
{
    $result = yazidXuiLegacyRequest($session, 'GET', '/panel/api/inbounds/list');
    if (empty($result['ok']) || !is_array($result['data'])) {
        return ['ok' => false, 'msg' => $result['msg'] ?? 'Could not list 3x-ui inbounds'];
    }
    return ['ok' => true, 'inbounds' => $result['data']];
}

function yazidXuiLegacyNormalizeInbound(array $inbound): array
{
    $settings = $inbound['settings'] ?? [];
    if (is_string($settings)) $settings = json_decode($settings, true) ?: [];
    $inbound['settings'] = is_array($settings) ? $settings : [];
    return $inbound;
}

function yazidXuiLegacyFindClient(array $inbound, string $email): array
{
    $inbound = yazidXuiLegacyNormalizeInbound($inbound);
    foreach (($inbound['settings']['clients'] ?? []) as $client) {
        if (is_array($client) && (string) ($client['email'] ?? '') === $email) return $client;
    }
    return [];
}
