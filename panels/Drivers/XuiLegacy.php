<?php

class XuiLegacyPanelDriver extends BasePanelDriver
{
    public function supportsIpLimit(): bool { return true; }
    public function supportsHwidLimit(): bool { return true; }

    private function inboundId(array $panel): int
    {
        return max(0, (int) ($panel['inboundid'] ?? 0));
    }

    private function loadInbound(array $session, array $panel): array
    {
        $id = $this->inboundId($panel);
        if ($id < 1) return ['ok' => false, 'msg' => 'Set the legacy 3x-ui inbound ID in panel settings'];
        $list = yazidXuiLegacyInbounds($session);
        if (empty($list['ok'])) return $list;
        foreach ($list['inbounds'] as $inbound) {
            if ((int) ($inbound['id'] ?? 0) === $id) {
                return ['ok' => true, 'inbound' => yazidXuiLegacyNormalizeInbound($inbound)];
            }
        }
        return ['ok' => false, 'msg' => 'Configured legacy 3x-ui inbound was not found'];
    }

    private function subUrl(array $panel, string $subId): string
    {
        $base = rtrim(trim((string) ($panel['linksubx'] ?? '')), '/');
        return ($base !== '' && $subId !== '') ? $base . '/' . rawurlencode($subId) : '';
    }

    private function updateClient(array $session, array $panel, array $client): array
    {
        $clientId = (string) ($client['id'] ?? '');
        if ($clientId === '') return ['ok' => false, 'msg' => 'Legacy 3x-ui client UUID is missing'];
        return yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/updateClient/' . rawurlencode($clientId), [
            'id' => $this->inboundId($panel),
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function create(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $product = is_array($vars['Get_Data_Product'] ?? null) ? $vars['Get_Data_Product'] : [];
        $username = trim((string) $vars['usernameC']);
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            return ['status' => 'Unsuccessful', 'msg' => '3x-ui username must be 3-64 letters, numbers, dot, underscore or dash'];
        }
        $session = yazidXuiLegacyLogin($panel);
        if (empty($session['ok'])) return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? '3x-ui login failed'];
        try {
            $loaded = $this->loadInbound($session, $panel);
            if (empty($loaded['ok'])) return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            $inbound = $loaded['inbound'];
            if (yazidXuiLegacyFindClient($inbound, $username)) return ['status' => 'Unsuccessful', 'msg' => 'This username already exists in the selected inbound'];

            $subId = bin2hex(random_bytes(8));
            $client = [
                'id' => generateUUID(),
                'email' => $username,
                'enable' => true,
                'limitIp' => max(0, (int) ($product['limit_ip'] ?? 0)),
                'limitHwid' => max(0, (int) ($product['limit_hwid'] ?? 0)),
                'totalGB' => max(0, (int) $vars['data_limit']),
                'expiryTime' => !empty($vars['expire']) ? (int) $vars['expire'] * 1000 : 0,
                'tgId' => (string) ($vars['Data_Config']['from_id'] ?? ''),
                'subId' => $subId,
                'comment' => (string) ($vars['note'] ?? ''),
                'reset' => 0,
            ];
            $added = yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/addClient', [
                'id' => $this->inboundId($panel),
                'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            if (empty($added['ok'])) return ['status' => 'Unsuccessful', 'msg' => $added['msg'] ?? 'Legacy 3x-ui could not create the client'];

            $verifyInbound = $this->loadInbound($session, $panel);
            $verified = !empty($verifyInbound['ok']) ? yazidXuiLegacyFindClient($verifyInbound['inbound'], $username) : [];
            $ipLimit = max(0, (int) ($product['limit_ip'] ?? 0));
            $hwidLimit = max(0, (int) ($product['limit_hwid'] ?? 0));
            if (!is_array($verified) || !$verified || ($ipLimit > 0 && (int) ($verified['limitIp'] ?? 0) !== $ipLimit) || ($hwidLimit > 0 && (int) ($verified['limitHwid'] ?? 0) !== $hwidLimit)) {
                yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClient/' . rawurlencode((string) $client['id']));
                return ['status' => 'Unsuccessful', 'msg' => 'Legacy 3x-ui did not confirm the requested IP/device limits; created client was rolled back.'];
            }

            $subUrl = $this->subUrl($panel, $subId);
            if ($subUrl === '') {
                yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClient/' . rawurlencode((string) $client['id']));
                return ['status' => 'Unsuccessful', 'msg' => 'Set the 3x-ui subscription base URL before creating clients'];
            }
            $links = outputlink($subUrl);
            if (isBase64($links)) $links = base64_decode($links);
            $configs = array_values(array_filter(array_map('trim', explode("\n", trim((string) $links)))));
            if (!$configs) {
                yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClient/' . rawurlencode((string) $client['id']));
                return ['status' => 'Unsuccessful', 'msg' => '3x-ui subscription returned no client links; created client was rolled back'];
            }
            return [
                'status' => 'successful',
                'username' => $username,
                'subscription_url' => $subUrl,
                'configs' => $configs,
                'links' => $configs,
                'wireguard' => array_values(array_filter($configs, static fn($link) => stripos($link, 'wireguard://') === 0)),
            ];
        } finally {
            yazidXuiLegacyLogout($session);
        }
    }

    public function read(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $session = yazidXuiLegacyLogin($panel);
        if (empty($session['ok'])) return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? '3x-ui login failed'];
        try {
            $loaded = $this->loadInbound($session, $panel);
            if (empty($loaded['ok'])) return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            $inbound = $loaded['inbound'];
            $client = yazidXuiLegacyFindClient($inbound, $username);
            if (!$client) return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
            $stats = [];
            foreach (($inbound['clientStats'] ?? []) as $row) {
                if (is_array($row) && (string) ($row['email'] ?? '') === $username) {$stats = $row; break;}
            }
            $used = max(0, (int) ($stats['up'] ?? 0)) + max(0, (int) ($stats['down'] ?? 0));
            $total = max(0, (int) ($client['totalGB'] ?? 0));
            $expiryMs = (int) ($client['expiryTime'] ?? 0);
            $expiry = $expiryMs > 0 ? (int) floor($expiryMs / 1000) : 0;
            $status = !empty($client['enable']) ? 'active' : 'disabled';
            if ($total > 0 && $used >= $total) $status = 'limited';
            elseif ($expiry > 0 && $expiry <= time()) $status = 'expired';
            $subUrl = $this->subUrl($panel, (string) ($client['subId'] ?? ''));
            $links = $subUrl !== '' ? outputlink($subUrl) : '';
            if (isBase64($links)) $links = base64_decode($links);
            $configs = array_values(array_filter(array_map('trim', explode("\n", trim((string) $links)))));
            return [
                'status' => $status,
                'username' => $username,
                'data_limit' => $total,
                'expire' => $expiry,
                'expiry_time' => $expiryMs,
                'used_traffic' => $used,
                'online_at' => !empty($stats['lastOnline']) ? date('Y-m-d H:i:s', (int) floor(((int) $stats['lastOnline']) / 1000)) : 'offline',
                'data_limit_reset' => 'no_reset',
                'links' => $configs,
                'configs' => $configs,
                'wireguard' => array_values(array_filter($configs, static fn($link) => stripos($link, 'wireguard://') === 0)),
                'subscription_url' => $subUrl,
            ];
        } finally {
            yazidXuiLegacyLogout($session);
        }
    }

    public function remove(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $session = yazidXuiLegacyLogin($panel);
        if (empty($session['ok'])) return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? '3x-ui login failed'];
        try {
            $loaded = $this->loadInbound($session, $panel);
            if (empty($loaded['ok'])) return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            $client = yazidXuiLegacyFindClient($loaded['inbound'], $username);
            if (!$client) return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
            $result = yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/delClient/' . rawurlencode((string) $client['id']));
            return !empty($result['ok']) ? ['status' => 'successful', 'username' => $username] : ['status' => 'Unsuccessful', 'msg' => $result['msg'] ?? 'Could not remove legacy 3x-ui client'];
        } finally {
            yazidXuiLegacyLogout($session);
        }
    }

    public function modify(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $config = is_array($vars['config'] ?? null) ? $vars['config'] : [];
        $session = yazidXuiLegacyLogin($panel);
        if (empty($session['ok'])) return ['status' => false, 'msg' => $session['msg'] ?? '3x-ui login failed'];
        try {
            $loaded = $this->loadInbound($session, $panel);
            if (empty($loaded['ok'])) return ['status' => false, 'msg' => $loaded['msg']];
            $client = yazidXuiLegacyFindClient($loaded['inbound'], $username);
            if (!$client) return ['status' => false, 'msg' => 'User not found'];
            foreach (['totalGB' => 'totalGB', 'expiryTime' => 'expiryTime', 'enable' => 'enable', 'limitIp' => 'limitIp', 'limitHwid' => 'limitHwid'] as $source => $target) {
                if (array_key_exists($source, $config)) $client[$target] = $source === 'enable' ? (bool) $config[$source] : max(0, (int) $config[$source]);
            }
            $original = $client;
            $updated = $this->updateClient($session, $panel, $client);
            if (empty($updated['ok'])) {
                return ['status' => false, 'msg' => $updated['msg'] ?? 'Could not update legacy 3x-ui client'];
            }
            $verifyInbound = $this->loadInbound($session, $panel);
            $verified = !empty($verifyInbound['ok']) ? yazidXuiLegacyFindClient($verifyInbound['inbound'], $username) : [];
            $matches = is_array($verified) && !empty($verified);
            foreach ($config as $key => $expected) {
                if (!in_array($key, ['totalGB','expiryTime','enable','limitIp','limitHwid'], true)) continue;
                if ($key === 'enable') $matches = $matches && (bool)($verified[$key] ?? false) === (bool)$expected;
                else $matches = $matches && (int)($verified[$key] ?? -1) === (int)$expected;
            }
            if (!$matches) {
                $rollback = $this->updateClient($session, $panel, $original);
                return ['status' => false, 'msg' => !empty($rollback['ok'])
                    ? 'Legacy 3x-ui did not confirm the requested update; previous client settings were restored.'
                    : 'Legacy 3x-ui update could not be verified and rollback also failed; inspect the client in the panel immediately.'];
            }
            return ['status' => true, 'data' => $verified];
        } finally {
            yazidXuiLegacyLogout($session);
        }
    }

    public function changeStatus(array $vars)
    {
        return $this->modify([
            'Get_Data_Panel' => $vars['Get_Data_Panel'],
            'username' => $vars['username'],
            'config' => ['enable' => (($vars['DataUserOut']['status'] ?? '') !== 'active')],
        ]);
    }

    public function resetUsage(array $vars)
    {
        $panel = $vars['panel'];
        $username = (string) $vars['username'];
        $session = yazidXuiLegacyLogin($panel);
        if (empty($session['ok'])) return ['status' => false, 'msg' => $session['msg'] ?? '3x-ui login failed'];
        try {
            $loaded = $this->loadInbound($session, $panel);
            if (empty($loaded['ok'])) return ['status' => false, 'msg' => $loaded['msg']];
            $client = yazidXuiLegacyFindClient($loaded['inbound'], $username);
            if (!$client) return ['status' => false, 'msg' => 'User not found'];
            $result = yazidXuiLegacyRequest($session, 'POST', '/panel/api/inbounds/' . $this->inboundId($panel) . '/resetClientTraffic/' . rawurlencode($username));
            return !empty($result['ok']) ? ['status' => true, 'msg' => 'successful'] : ['status' => false, 'msg' => $result['msg'] ?? 'Could not reset legacy 3x-ui traffic'];
        } finally {
            yazidXuiLegacyLogout($session);
        }
    }

    public function revokeSub(array $vars)
    {
        $panel = $vars['Get_Data_Panel'];
        $username = (string) $vars['username'];
        $session = yazidXuiLegacyLogin($panel);
        if (empty($session['ok'])) return ['status' => 'Unsuccessful', 'msg' => $session['msg'] ?? '3x-ui login failed'];
        try {
            $loaded = $this->loadInbound($session, $panel);
            if (empty($loaded['ok'])) return ['status' => 'Unsuccessful', 'msg' => $loaded['msg']];
            $client = yazidXuiLegacyFindClient($loaded['inbound'], $username);
            if (!$client) return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
            if ($this->subUrl($panel, 'probe') === '') return ['status' => 'Unsuccessful', 'msg' => 'Set the 3x-ui subscription base URL before revoking subscriptions'];
            $client['subId'] = bin2hex(random_bytes(8));
            $updated = $this->updateClient($session, $panel, $client);
            if (empty($updated['ok'])) return ['status' => 'Unsuccessful', 'msg' => $updated['msg'] ?? 'Could not revoke subscription'];
            $subUrl = $this->subUrl($panel, (string) $client['subId']);
            $links = outputlink($subUrl);
            if (isBase64($links)) $links = base64_decode($links);
            $configs = array_values(array_filter(array_map('trim', explode("\n", trim((string) $links)))));
            return ['status' => 'successful', 'configs' => $configs, 'subscription_url' => $subUrl];
        } finally {
            yazidXuiLegacyLogout($session);
        }
    }

    public function extendService(array $vars)
    {
        return $this->modify([
            'Get_Data_Panel' => $vars['panel'],
            'username' => (string) $vars['username'],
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
            'Get_Data_Panel' => $vars['panel'],
            'username' => (string) $vars['username_account'],
            'config' => ['totalGB' => (int) $vars['new_limit']],
        ]);
    }

    public function extraTime(array $vars)
    {
        return $this->modify([
            'Get_Data_Panel' => $vars['panel'],
            'username' => (string) $vars['username_account'],
            'config' => ['expiryTime' => (int) $vars['new_limit'] * 1000],
        ]);
    }
}
