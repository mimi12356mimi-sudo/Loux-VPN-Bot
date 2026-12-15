<?php

class VpnUiPanelDriver extends BasePanelDriver
{
    public function supportsIpLimit(): bool { return true; }
    public function supportsHwidLimit(): bool { return false; }

    private function session(array $panel): array
    {
        return yazidVpnUiLogin($panel);
    }

    private function inboundId(array $panel): int
    {
        return (int) ($panel['inboundid'] ?? 0);
    }

    private function loadInbound(array $panel, array $session): array
    {
        $id = $this->inboundId($panel);
        if ($id < 1) {
            return ['ok' => false, 'msg' => 'Set the VPN-UI inbound ID in YAZID panel settings first'];
        }
        $result = yazidVpnUiInbound($session, $id);
        if (empty($result['ok'])) {
            return $result;
        }
        return $result;
    }

    private function profiles(array $session, array $inbound): array
    {
        $settings = $inbound['settings'] ?? [];
        $profiles = [];
        foreach (['udp', 'tcp'] as $protocol) {
            $enabledKey = $protocol . 'Enable';
            if (array_key_exists($enabledKey, $settings) && empty($settings[$enabledKey])) {
                continue;
            }
            $profile = yazidVpnUiOpenVpnProfile($session, $inbound, $protocol);
            if (!empty($profile['ok']) && !empty($profile['raw'])) {
                $profiles[$protocol] = $profile['raw'];
            }
        }
        return $profiles;
    }

    private function subscriptionUrl(array $panel, string $subId): string
    {
        $base = trim((string) ($panel['linksubx'] ?? ''));
        if ($base === '' || $subId === '') {
            return '';
        }
        return rtrim($base, '/') . '/' . rawurlencode($subId);
    }

    private function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
            . '-' . dechex((hexdec($hex[16]) & 3) | 8) . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
    }

    private function subscriptionConfigs(array $panel, string $subId): array
    {
        $url = $this->subscriptionUrl($panel, $subId);
        if ($url === '') return ['ok' => false, 'msg' => 'ابتدا لینک Subscription پنل را تنظیم کن.'];
        $raw = outputlink($url);
        if (!is_string($raw) || trim($raw) === '') return ['ok' => false, 'msg' => 'VPN-UI برای کاربر ساخته‌شده Subscription خالی برگرداند.'];
        $decoded = base64_decode(trim($raw), true);
        if ($decoded !== false && trim($decoded) !== '') $raw = $decoded;
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', trim($raw)) ?: [])));
        $configs = [];
        $wireguard = [];
        foreach ($lines as $line) {
            if (preg_match('~^(?:vless|vmess|trojan|ss|ssr|socks|wireguard|hysteria|hysteria2|tuic|hy2)://~i', $line)) {
                if (stripos($line, 'wireguard://') === 0) $wireguard[] = $line;
                else $configs[] = $line;
            }
        }
        if (!$configs && !$wireguard) return ['ok' => false, 'msg' => 'Subscription کانفیگ قابل‌استفاده نداشت.'];
        return ['ok' => true, 'url' => $url, 'configs' => $configs, 'wireguard' => $wireguard];
    }

    private function createGenericClient(array $vars, array $panel, array $session, array $inbound, string $username): array
    {
        $protocol = strtolower((string) ($inbound['protocol'] ?? ''));
        if ($protocol === '') {
            return ['status' => 'Unsuccessful', 'msg' => 'پروتکل Inbound از VPN-UI دریافت نشد؛ سرویس ساخته نشد.'];
        }
        if (trim((string) ($panel['linksubx'] ?? '')) === '') {
            return ['status' => 'Unsuccessful', 'msg' => 'ابتدا لینک Subscription پنل VPN-UI را از تنظیمات پنل ثبت کن.'];
        }
        if (max(0, (int) ($vars['Get_Data_Product']['limit_hwid'] ?? 0)) > 0) {
            return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI در این مسیر محدودیت دستگاه را تأیید نمی‌کند؛ سرویس با محدودیت جعلی ساخته نشد.'];
        }
        if (yazidVpnUiFindClient($inbound, $username)) return ['status' => 'Unsuccessful', 'msg' => 'این نام کاربری از قبل در Inbound انتخاب‌شده وجود دارد.'];
        $secret = bin2hex(random_bytes(16));
        $subId = bin2hex(random_bytes(8));
        $client = [
            'id' => $this->uuid(), 'password' => $secret, 'email' => $username, 'username' => $username,
            'enable' => true, 'limitIp' => max(0, (int) ($vars['Get_Data_Product']['limit_ip'] ?? 0)),
            'totalGB' => max(0, (int) ($vars['data_limit'] ?? 0)),
            'expiryTime' => !empty($vars['expire']) ? ((int) $vars['expire'] * 1000) : 0,
            'tgId' => (string) ($vars['Data_Config']['from_id'] ?? ''), 'subId' => $subId,
            'comment' => (string) ($vars['note'] ?? ''), 'reset' => 0,
        ];
        if ($protocol === 'shadowsocks') $client['method'] = (string) ($inbound['settings']['method'] ?? 'chacha20-ietf-poly1305');
        $added = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/addClient', [
            'id' => $this->inboundId($panel),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (empty($added['ok'])) return ['status' => 'Unsuccessful', 'msg' => $added['msg'] ?? 'VPN-UI client creation failed'];
        $verified = $this->loadInbound($panel, $session);
        $verifiedClient = !empty($verified['ok']) ? yazidVpnUiFindClient($verified['inbound'], $username) : [];
        $expectedIpLimit = max(0, (int) ($vars['Get_Data_Product']['limit_ip'] ?? 0));
        $expectedTraffic = max(0, (int) ($vars['data_limit'] ?? 0));
        $expectedExpiry = !empty($vars['expire']) ? ((int) $vars['expire'] * 1000) : 0;
        $clientVerified = is_array($verifiedClient)
            && (string) ($verifiedClient['subId'] ?? '') === $subId
            && ($expectedIpLimit === 0 || (int) ($verifiedClient['limitIp'] ?? 0) === $expectedIpLimit)
            && ($expectedTraffic === 0 || (int) ($verifiedClient['totalGB'] ?? 0) === $expectedTraffic)
            && ($expectedExpiry === 0 || (int) ($verifiedClient['expiryTime'] ?? 0) === $expectedExpiry);
        if (!$clientVerified) {
            yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClientByEmail/' . rawurlencode($username));
            return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI ساخت کلاینت یا محدودیت‌های سرویس را تأیید نکرد؛ عملیات Rollback شد.'];
        }
        $payload = $this->subscriptionConfigs($panel, $subId);
        if (empty($payload['ok'])) {
            yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClientByEmail/' . rawurlencode($username));
            return ['status' => 'Unsuccessful', 'msg' => $payload['msg'] . ' کلاینت ساخته‌شده حذف شد.'];
        }
        return ['status' => 'successful', 'username' => $username, 'password' => $secret,
            'configs' => $payload['configs'], 'wireguard' => $payload['wireguard'], 'links' => $payload['configs'],
            'subscription_url' => $payload['url'], 'vpn_ui_protocol' => $protocol];
    }

    private function clientStats(array $inbound, string $email): array
    {
        foreach (($inbound['clientStats'] ?? []) as $stats) {
            if (is_array($stats) && (string) ($stats['email'] ?? '') === $email) {
                return $stats;
            }
        }
        return [];
    }

    public function create(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = trim((string) $vars['usernameC']);
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            return ['status' => 'Unsuccessful', 'msg' => 'نام کاربری باید ۳ تا ۶۴ کاراکتر و فقط شامل حروف انگلیسی، عدد، نقطه، خط تیره یا زیرخط باشد.'];
        }
        $session = $this->session($panel);
        if (empty($session['ok'])) {
            return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? 'VPN-UI login failed'];
        }
        try {
            $loaded = $this->loadInbound($panel, $session);
            if (empty($loaded['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            }
            $inbound = $loaded['inbound'];
            if (strtolower((string) ($inbound['protocol'] ?? '')) !== 'openvpn') {
                return $this->createGenericClient($vars, $panel, $session, $inbound, $username);
            }
            if (yazidVpnUiFindClient($inbound, $username)) {
                return ['status' => 'Unsuccessful', 'msg' => 'This OpenVPN username already exists on the selected inbound'];
            }

            $requestedHwidLimit = max(0, (int) ($vars['Get_Data_Product']['limit_hwid'] ?? 0));
            if ($requestedHwidLimit > 0) {
                return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI/OpenVPN does not expose verified HWID enforcement; account creation was stopped rather than applying a false device limit.'];
            }
            $password = bin2hex(random_bytes(12));
            $client = [
                'id' => $username,
                'password' => $password,
                'email' => $username,
                'enable' => true,
                'limitIp' => max(0, (int) ($vars['Get_Data_Product']['limit_ip'] ?? 0)),
                'totalGB' => max(0, (int) $vars['data_limit']),
                'expiryTime' => !empty($vars['expire']) ? ((int) $vars['expire'] * 1000) : 0,
                'tgId' => (string) ($vars['Data_Config']['from_id'] ?? ''),
                'subId' => bin2hex(random_bytes(8)),
                'comment' => (string) ($vars['note'] ?? ''),
                'reset' => 0,
            ];
            $added = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/addClient', [
                'id' => $this->inboundId($panel),
                'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            if (empty($added['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => $added['msg'] ?? 'VPN-UI could not create the OpenVPN account'];
            }

            $expectedIpLimit = max(0, (int) ($vars['Get_Data_Product']['limit_ip'] ?? 0));
            if ($expectedIpLimit > 0) {
                $verifyInbound = $this->loadInbound($panel, $session);
                $verifiedClient = !empty($verifyInbound['ok'])
                    ? yazidVpnUiFindClient($verifyInbound['inbound'], $username)
                    : [];
                if (!is_array($verifiedClient) || (int) ($verifiedClient['limitIp'] ?? 0) !== $expectedIpLimit) {
                    yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClientByEmail/' . rawurlencode($username));
                    return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI did not confirm the requested simultaneous-IP limit. The newly created OpenVPN account was rolled back.'];
                }
            }

            $profiles = $this->profiles($session, $inbound);
            if (empty($profiles)) {
                yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClientByEmail/' . rawurlencode($username));
                return ['status' => 'Unsuccessful', 'msg' => 'هیچ‌کدام از پروفایل‌های UDP/TCP از VPN-UI دریافت نشد؛ حساب ساخته‌شده حذف و Rollback شد.'];
            }
            $defaultProtocol = isset($profiles['udp']) ? 'udp' : 'tcp';

            return [
                'status' => 'successful',
                'username' => $username,
                'password' => $password,
                'configs' => ['OpenVPN'],
                'links' => [],
                'wireguard' => [],
                'subscription_url' => $this->subscriptionUrl($panel, (string) $client['subId']),
                'openvpn' => [
                    'content' => $profiles[$defaultProtocol],
                    'protocol' => $defaultProtocol,
                    'profiles' => $profiles,
                    'username' => $username,
                    'password' => $password,
                ],
            ];
        } finally {
            yazidVpnUiLogout($session);
        }
    }

    public function read(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $session = $this->session($panel);
        if (empty($session['ok'])) {
            return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? 'VPN-UI login failed'];
        }
        try {
            $loaded = $this->loadInbound($panel, $session);
            if (empty($loaded['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            }
            $inbound = $loaded['inbound'];
            if (strtolower((string) ($inbound['protocol'] ?? '')) !== 'openvpn') {
                $client = yazidVpnUiFindClient($inbound, $username);
                if (!$client) return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
                $payload = $this->subscriptionConfigs($panel, (string) ($client['subId'] ?? ''));
                if (empty($payload['ok'])) return ['status' => 'Unsuccessful', 'msg' => $payload['msg']];
                $stats = $this->clientStats($inbound, (string) ($client['email'] ?? $username));
                $used = max(0, (int) ($stats['up'] ?? 0)) + max(0, (int) ($stats['down'] ?? 0));
                $limit = max(0, (int) ($client['totalGB'] ?? 0));
                $expiryMs = (int) ($client['expiryTime'] ?? 0);
                $expiry = $expiryMs > 0 ? (int) floor($expiryMs / 1000) : 0;
                $status = !empty($client['enable']) ? 'active' : 'disabled';
                if ($limit > 0 && $used >= $limit) $status = 'limited';
                elseif ($expiry > 0 && $expiry <= time()) $status = 'expired';
                $lastOnline = (int) ($stats['lastOnline'] ?? 0);
                if ($lastOnline > 1000000000000) $lastOnline = (int) floor($lastOnline / 1000);
                return ['status' => $status, 'username' => (string) ($client['email'] ?? $username),
                    'password' => (string) ($client['password'] ?? ''), 'data_limit' => $limit, 'expire' => $expiry,
                    'used_traffic' => $used, 'online_at' => $lastOnline > 0 && (time() - $lastOnline) <= 120 ? 'online' : 'offline',
                    'data_limit_reset' => 'no_reset', 'links' => $payload['configs'], 'configs' => $payload['configs'],
                    'wireguard' => $payload['wireguard'], 'subscription_url' => $payload['url'],
                    'vpn_ui_protocol' => strtolower((string) ($inbound['protocol'] ?? ''))];
            }
            $client = yazidVpnUiFindClient($inbound, $username);
            if (!$client) {
                return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
            }

            $email = (string) ($client['email'] ?? $username);
            $stats = $this->clientStats($inbound, $email);
            $used = max(0, (int) ($stats['up'] ?? 0)) + max(0, (int) ($stats['down'] ?? 0));
            $limit = max(0, (int) ($client['totalGB'] ?? 0));
            $expiryMs = (int) ($client['expiryTime'] ?? 0);
            $expiry = $expiryMs > 0 ? (int) floor($expiryMs / 1000) : 0;
            $enabled = !empty($client['enable']) && (!array_key_exists('enable', $stats) || !empty($stats['enable']));
            $status = $enabled ? 'active' : 'disabled';
            if ($limit > 0 && $used >= $limit) {
                $status = 'limited';
            } elseif ($expiry > 0 && $expiry <= time()) {
                $status = 'expired';
            }

            $profiles = $this->profiles($session, $inbound);
            if (empty($profiles)) {
                return ['status' => 'Unsuccessful', 'msg' => 'Could not download UDP or TCP OpenVPN profile from VPN-UI'];
            }
            $defaultProtocol = isset($profiles['udp']) ? 'udp' : 'tcp';

            $lastOnline = (int) ($stats['lastOnline'] ?? 0);
            if ($lastOnline > 1000000000000) {
                $lastOnline = (int) floor($lastOnline / 1000);
            }
            $onlineAt = $lastOnline > 0 && (time() - $lastOnline) <= 120 ? 'online' : 'offline';

            return [
                'status' => $status,
                'username' => (string) ($client['id'] ?? $username),
                'password' => (string) ($client['password'] ?? ''),
                'data_limit' => $limit,
                'expire' => $expiry,
                'used_traffic' => $used,
                'online_at' => $onlineAt,
                'data_limit_reset' => 'no_reset',
                'links' => [],
                'configs' => ['OpenVPN'],
                'wireguard' => [],
                'subscription_url' => $this->subscriptionUrl($panel, (string) ($client['subId'] ?? '')),
                'openvpn' => [
                    'content' => $profiles[$defaultProtocol],
                    'protocol' => $defaultProtocol,
                    'profiles' => $profiles,
                    'username' => (string) ($client['id'] ?? $username),
                    'password' => (string) ($client['password'] ?? ''),
                ],
            ];
        } finally {
            yazidVpnUiLogout($session);
        }
    }

    public function remove(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $session = $this->session($panel);
        if (empty($session['ok'])) {
            return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? 'VPN-UI login failed'];
        }
        try {
            $loaded = $this->loadInbound($panel, $session);
            if (empty($loaded['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            }
            $client = yazidVpnUiFindClient($loaded['inbound'], $username);
            if (!$client) {
                return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
            }
            $email = (string) ($client['email'] ?? $username);
            $removed = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClientByEmail/' . rawurlencode($email));
            return !empty($removed['ok'])
                ? ['status' => 'successful', 'username' => $username]
                : ['status' => 'Unsuccessful', 'msg' => $removed['msg'] ?? 'Could not delete VPN-UI account'];
        } finally {
            yazidVpnUiLogout($session);
        }
    }

    /**
     * Rotate the actual OpenVPN identity and subscription token.
     * The old username/password and old subscription URL are invalidated by
     * updating the existing client in-place, preserving its quota and expiry.
     */
    public function revokeSub(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $session = $this->session($panel);
        if (empty($session['ok'])) {
            return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? 'VPN-UI login failed'];
        }
        try {
            $loaded = $this->loadInbound($panel, $session);
            if (empty($loaded['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            }
            $client = yazidVpnUiFindClient($loaded['inbound'], $username);
            if (!$client) return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
            if (strtolower((string) ($loaded['inbound']['protocol'] ?? '')) !== 'openvpn') {
                $clientId = trim((string) ($client['id'] ?? ''));
                if ($clientId === '') return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI client ID is missing'];
                $newSubId = bin2hex(random_bytes(16));
                $client['subId'] = $newSubId;
                $updated = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/updateClient/' . rawurlencode($clientId), [
                    'id' => $this->inboundId($panel),
                    'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                if (empty($updated['ok'])) return ['status' => 'Unsuccessful', 'msg' => $updated['msg'] ?? 'Could not rotate subscription ID'];
                $payload = $this->subscriptionConfigs($panel, $newSubId);
                if (empty($payload['ok'])) return ['status' => 'Unsuccessful', 'msg' => 'Subscription ID was rotated, but no valid config was returned: ' . $payload['msg']];
                return ['status' => 'successful', 'username' => $username, 'subscription_url' => $payload['url'],
                    'configs' => $payload['configs'], 'links' => $payload['configs'], 'wireguard' => $payload['wireguard']];
            }
            if (empty($client['password'])) return ['status' => 'Unsuccessful', 'msg' => 'OpenVPN account has no password identity'];
            $newUsername = substr($username, 0, 48) . '_' . bin2hex(random_bytes(3));
            $newPassword = bin2hex(random_bytes(16));
            $newSubId = bin2hex(random_bytes(16));
            $oldPassword = (string) $client['password'];
            $client['id'] = $newUsername;
            // Keep the email stable so VPN-UI traffic statistics remain attached
            // to this client while its login username and password are rotated.
            $client['password'] = $newPassword;
            $client['subId'] = $newSubId;
            $client['enable'] = true;

            $updated = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/updateClient/' . rawurlencode($oldPassword), [
                'id' => $this->inboundId($panel),
                'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            if (empty($updated['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => $updated['msg'] ?? 'Could not rotate OpenVPN credentials'];
            }

            $verified = $this->loadInbound($panel, $session);
            if (empty($verified['ok'])) {
                return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI credential rotation was submitted but could not be verified'];
            }
            $newClient = yazidVpnUiFindClient($verified['inbound'], $newUsername);
            if (!$newClient || (string) ($newClient['password'] ?? '') !== $newPassword) {
                return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI did not confirm the new OpenVPN credentials'];
            }
            // The email field intentionally remains stable for VPN-UI traffic
            // accounting, so check the old login ID directly rather than using
            // the helper that also matches email.
            foreach (($verified['inbound']['settings']['clients'] ?? []) as $remainingClient) {
                if (is_array($remainingClient) && (string) ($remainingClient['id'] ?? '') === $username) {
                    return ['status' => 'Unsuccessful', 'msg' => 'VPN-UI did not revoke the previous OpenVPN username'];
                }
            }

            $profiles = $this->profiles($session, $verified['inbound']);
            if (empty($profiles)) {
                return ['status' => 'Unsuccessful', 'msg' => 'New OpenVPN credentials are active, but no UDP/TCP profile could be downloaded'];
            }
            $defaultProtocol = isset($profiles['udp']) ? 'udp' : 'tcp';
            return [
                'status' => 'successful',
                'username' => $newUsername,
                'subscription_url' => $this->subscriptionUrl($panel, $newSubId),
                'configs' => ['OpenVPN'],
                'links' => [],
                'wireguard' => [],
                'openvpn' => [
                    'content' => $profiles[$defaultProtocol],
                    'protocol' => $defaultProtocol,
                    'profiles' => $profiles,
                    'username' => $newUsername,
                    'password' => $newPassword,
                ],
            ];
        } finally {
            yazidVpnUiLogout($session);
        }
    }

    public function modify(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $config = is_array($vars['config'] ?? null) ? $vars['config'] : [];
        $session = $this->session($panel);
        if (empty($session['ok'])) {
            return ['status' => false, 'msg' => $session['msg'] ?? 'VPN-UI login failed'];
        }
        try {
            $loaded = $this->loadInbound($panel, $session);
            if (empty($loaded['ok'])) {
                return ['status' => false, 'msg' => $loaded['msg']];
            }
            $client = yazidVpnUiFindClient($loaded['inbound'], $username);
            if (!$client) return ['status' => false, 'msg' => 'User not found'];
            $isOpenVpn = strtolower((string) ($loaded['inbound']['protocol'] ?? '')) === 'openvpn';
            $updateIdentity = $isOpenVpn ? (string) ($client['password'] ?? '') : (string) ($client['id'] ?? '');
            if ($updateIdentity === '') return ['status' => false, 'msg' => 'VPN-UI client identity is missing'];
            if (array_key_exists('totalGB', $config)) {
                $client['totalGB'] = max(0, (int) $config['totalGB']);
            }
            if (array_key_exists('expiryTime', $config)) {
                $client['expiryTime'] = (int) $config['expiryTime'];
            }
            if (array_key_exists('enable', $config)) {
                $client['enable'] = (bool) $config['enable'];
            }
            $updated = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/updateClient/' . rawurlencode($updateIdentity), [
                'id' => $this->inboundId($panel),
                'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            return !empty($updated['ok'])
                ? ['status' => true, 'data' => $updated['data']]
                : ['status' => false, 'msg' => $updated['msg'] ?? 'Could not update VPN-UI account'];
        } finally {
            yazidVpnUiLogout($session);
        }
    }

    public function changeStatus(array $vars)
    {
        $username = (string) $vars['username'];
        $currentlyActive = ($vars['DataUserOut']['status'] ?? '') === 'active';
        return $this->modify([
            'username' => $username,
            'config' => ['enable' => !$currentlyActive],
            'Get_Data_Panel' => $vars['Get_Data_Panel'],
        ]);
    }

    public function resetUsage(array $vars)
    {
        $panel = $vars['panel'];
        $username = (string) $vars['username'];
        $session = $this->session($panel);
        if (empty($session['ok'])) {
            return ['status' => false, 'msg' => $session['msg'] ?? 'VPN-UI login failed'];
        }
        try {
            $loaded = $this->loadInbound($panel, $session);
            if (empty($loaded['ok'])) {
                return ['status' => false, 'msg' => $loaded['msg']];
            }
            $client = yazidVpnUiFindClient($loaded['inbound'], $username);
            if (!$client) {
                return ['status' => false, 'msg' => 'User not found'];
            }
            $email = (string) ($client['email'] ?? $username);
            $reset = yazidVpnUiRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/resetClientTraffic/' . rawurlencode($email));
            return !empty($reset['ok'])
                ? ['status' => true, 'msg' => 'successful']
                : ['status' => false, 'msg' => $reset['msg'] ?? 'Could not reset OpenVPN traffic'];
        } finally {
            yazidVpnUiLogout($session);
        }
    }

    public function extendService(array $vars)
    {
        return $this->modify([
            'username' => (string) $vars['username'],
            'Get_Data_Panel' => $vars['panel'],
            'config' => [
                'totalGB' => (int) $vars['data_limit_new'],
                'expiryTime' => (int) $vars['time_new'] * 1000,
                'enable' => true,
            ],
        ]);
    }

    public function extraVolume(array $vars)
    {
        return $this->modify([
            'username' => (string) $vars['username_account'],
            'Get_Data_Panel' => $vars['panel'],
            'config' => ['totalGB' => (int) $vars['new_limit']],
        ]);
    }

    public function extraTime(array $vars)
    {
        return $this->modify([
            'username' => (string) $vars['username_account'],
            'Get_Data_Panel' => $vars['panel'],
            'config' => ['expiryTime' => (int) $vars['new_limit'] * 1000],
        ]);
    }
}
