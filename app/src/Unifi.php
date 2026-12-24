<?php
declare(strict_types=1);

namespace RadiusAdmin;

/**
 * Optional UniFi Network integration (UniFi OS console or UniFi OS Server).
 * Adds what RADIUS cannot know: device names, signal, band, live traffic.
 */
final class Unifi
{
    private const CACHE = App::STATE . '/cache/unifi.json';
    private const TTL = 8;
    private const BANDS = ['ng' => '2.4 GHz', 'na' => '5 GHz', '6e' => '6 GHz'];

    public static function enabled(): bool
    {
        return App::setting('unifi_url') !== '' && App::setting('unifi_key') !== '';
    }

    public static function config(): array
    {
        return ['url' => App::setting('unifi_url'), 'site' => App::setting('unifi_site') ?: 'default', 'has_key' => App::setting('unifi_key') !== '', 'tls' => App::setting('unifi_tls') ?: 'system', 'ca' => App::setting('unifi_ca')];
    }

    private static function request(string $path, ?array $body = null): array
    {
        $c = self::config();
        $ssl = match ($c['tls']) {
            'off' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
            default => ['verify_peer' => true, 'verify_peer_name' => true],
        };
        $ca = null;
        if ($c['tls'] === 'ca') {
            $ca = tempnam(sys_get_temp_dir(), 'rdca');
            file_put_contents($ca, $c['ca']);
            $ssl['cafile'] = $ca;
        }
        $warn = '';
        set_error_handler(function ($n, $m) use (&$warn) {
            $warn .= $m . "\n";
            return true;
        });
        try {
            $r = file_get_contents($c['url'] . '/proxy/network/api/s/' . rawurlencode($c['site']) . $path, false, stream_context_create(['ssl' => $ssl, 'http' => [
                'method' => $body === null ? 'GET' : 'POST', 'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0,
                'header' => ['X-API-KEY: ' . App::setting('unifi_key'), 'Accept: application/json', 'Content-Type: application/json'],
                'content' => $body === null ? '' : json_encode($body),
            ]]));
            $head = $http_response_header ?? [];
        } finally {
            restore_error_handler();
            if ($ca) {
                unlink($ca);
            }
        }
        if ($r === false) {
            throw new ApiError(preg_match('/certificate|SSL|crypto/i', $warn) ? 'unifi.tls' : 'unifi.unreachable', 502);
        }
        preg_match('#^HTTP/\S+ (\d+)#', $head[0] ?? '', $m);
        $status = (int) ($m[1] ?? 0);
        $j = json_decode($r, true);
        if ($status === 401 || $status === 403) {
            throw new ApiError('unifi.key', 502);
        }
        if ($status !== 200 || !is_array($j) || ($j['meta']['rc'] ?? '') !== 'ok') {
            throw new ApiError(($j['meta']['msg'] ?? '') === 'api.err.NoSiteContext' ? 'unifi.site' : 'unifi.answer', 502, null, "HTTP $status " . ($j['meta']['msg'] ?? ''));
        }
        return $j['data'] ?? [];
    }

    /** Current Wi-Fi clients and access points, cached for a few seconds. */
    public static function snapshot(bool $fresh = false): array
    {
        if (!self::enabled()) {
            return ['enabled' => false, 'clients' => [], 'aps' => []];
        }
        $old = $fresh ? null : json_decode((string) @file_get_contents(self::CACHE), true);
        if (is_array($old) && time() - ($old['t'] ?? 0) < self::TTL) {
            return $old['d'];
        }
        try {
            $aps = $clients = [];
            foreach (self::request('/stat/device') as $d) {
                if (($d['type'] ?? '') !== 'uap') {
                    continue;
                }
                $radios = [];
                foreach ($d['radio_table_stats'] ?? [] as $r) {
                    $radios[] = ['band' => self::BANDS[$r['radio'] ?? ''] ?? ($r['radio'] ?? ''), 'channel' => $r['channel'] ?? null, 'use' => $r['cu_total'] ?? null, 'clients' => $r['num_sta'] ?? 0];
                }
                $aps[strtoupper($d['mac'])] = ['mac' => strtoupper($d['mac']), 'name' => $d['name'] ?? $d['mac'], 'ip' => $d['ip'] ?? '', 'model' => $d['shortname'] ?? $d['model'] ?? '', 'version' => $d['displayable_version'] ?? $d['version'] ?? '',
                    'online' => ($d['state'] ?? 0) === 1, 'uptime' => (int) ($d['uptime'] ?? 0), 'clients' => (int) ($d['num_sta'] ?? 0), 'upgradable' => !empty($d['upgradable']), 'radios' => $radios];
            }
            foreach (self::request('/stat/sta') as $s) {
                if (!empty($s['is_wired'])) {
                    continue;
                }
                $ap = strtoupper($s['ap_mac'] ?? '');
                $clients[] = ['mac' => strtoupper($s['mac']), 'name' => $s['name'] ?? $s['hostname'] ?? '', 'host' => $s['hostname'] ?? '', 'vendor' => $s['oui'] ?? '', 'ip' => $s['ip'] ?? '', 'ap' => $aps[$ap]['name'] ?? $ap, 'ssid' => $s['essid'] ?? '',
                    'user' => $s['1x_identity'] ?? '', 'band' => self::BANDS[$s['radio'] ?? ''] ?? '', 'channel' => $s['channel'] ?? null, 'signal' => $s['signal'] ?? null, 'experience' => $s['satisfaction'] ?? null,
                    'standard' => strtoupper((string) ($s['radio_proto'] ?? '')), 'up_rate' => (int) (($s['rx_rate'] ?? 0) / 1000), 'down_rate' => (int) (($s['tx_rate'] ?? 0) / 1000), 'uptime' => (int) ($s['uptime'] ?? 0),
                    // From the access point's side: rx is the device's upload.
                    'up' => (int) ($s['rx_bytes'] ?? 0), 'down' => (int) ($s['tx_bytes'] ?? 0), 'up_now' => (int) ($s['rx_bytes-r'] ?? 0), 'down_now' => (int) ($s['tx_bytes-r'] ?? 0)];
            }
            $d = ['enabled' => true, 'error' => null, 'clients' => $clients, 'aps' => array_values($aps)];
        } catch (ApiError $e) {
            if ($fresh) {
                throw $e;
            }
            $d = ['enabled' => true, 'error' => $e->errorCode, 'clients' => [], 'aps' => []];
        }
        @file_put_contents(self::CACHE, json_encode(['t' => time(), 'd' => $d], JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        return $d;
    }

    public static function kick(string $mac): void
    {
        self::request('/cmd/stamgr', ['cmd' => 'kick-sta', 'mac' => strtolower($mac)]);
        @unlink(self::CACHE);
    }

    public static function save(array $in, string $actor): array
    {
        $url = rtrim(trim((string) ($in['url'] ?? '')), '/');
        if ($url !== '' && !preg_match('#^https://[A-Za-z0-9.-]+(:\d{1,5})?$#', $url)) {
            throw new ApiError('unifi.url', 400, 'url');
        }
        $tls = in_array($in['tls'] ?? '', ['system', 'ca', 'off'], true) ? $in['tls'] : 'system';
        $ca = trim((string) ($in['ca'] ?? ''));
        if ($tls === 'ca' && !@openssl_x509_parse($ca)) {
            throw new ApiError('cert.invalid', 400, 'ca');
        }
        $key = trim((string) ($in['key'] ?? ''));
        // The stored key must not be sent to a different address than it was entered for.
        if ($url !== App::setting('unifi_url') && $key === '' && $url !== '') {
            throw new ApiError('unifi.key_again', 400, 'key');
        }
        if ($key !== '' && !preg_match('/^[\x21-\x7e]{8,256}$/', $key)) {
            throw new ApiError('unifi.key', 400, 'key');
        }
        $before = [App::setting('unifi_url'), App::setting('unifi_key'), App::setting('unifi_site'), App::setting('unifi_tls'), App::setting('unifi_ca')];
        $set = function (array $v) {
            foreach (['unifi_url', 'unifi_key', 'unifi_site', 'unifi_tls', 'unifi_ca'] as $i => $k) {
                App::set($k, $v[$i]);
            }
            @unlink(self::CACHE);
        };
        $site = preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) ($in['site'] ?? '')) ? $in['site'] : 'default';
        $set([$url, $url === '' ? '' : ($key ?: $before[1]), $site, $tls, $ca]);
        if ($url !== '') {
            try {
                self::snapshot(true);
            } catch (ApiError $e) {
                $set($before);
                throw $e;
            }
        }
        App::audit($actor, $url === '' ? 'unifi.off' : 'unifi.save', $url);
        return self::config() + ['snapshot' => self::snapshot()];
    }
}
