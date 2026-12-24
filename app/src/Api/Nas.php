<?php
declare(strict_types=1);

namespace RadiusAdmin\Api;

use RadiusAdmin\{App, ApiError, Helper};

/** Access points and other RADIUS clients. Changes are live, see deploy/freeradius. */
final class Nas
{
    public static function list(): array
    {
        $online = $day = $last = [];
        foreach (Wifi::open() as $s) {
            if ($s['state'] === 'online') {
                $online[$s['nas_ip']] = ($online[$s['nas_ip']] ?? 0) + 1;
            }
        }
        foreach (App::all('SELECT nasipaddress ip, MAX(COALESCE(acctstoptime, acctupdatetime, acctstarttime)) t FROM radacct GROUP BY nasipaddress') as $r) {
            $last[$r['ip']] = $r['t'];
        }
        foreach (App::all("SELECT nas_ip ip, MAX(at) t, SUM(at >= NOW() - INTERVAL 1 DAY AND reply = 'Access-Accept') ok, SUM(at >= NOW() - INTERVAL 1 DAY AND reply <> 'Access-Accept') failed FROM rd_signins WHERE nas_ip <> '' GROUP BY nas_ip") as $r) {
            $day[$r['ip']] = $r;
            $last[$r['ip']] = max($last[$r['ip']] ?? '', $r['t']);
        }
        $rows = App::all('SELECT id, nasname, shortname, type, description, require_ma FROM nas ORDER BY shortname, nasname');
        return ['rows' => array_map(function ($r) use ($online, $day, $last) {
            $o = ['id' => (int) $r['id'], 'address' => $r['nasname'], 'name' => (string) $r['shortname'], 'type' => (string) $r['type'], 'description' => (string) $r['description'], 'require_ma' => $r['require_ma'] === 'yes', 'online' => 0, 'ok' => 0, 'failed' => 0, 'last' => null];
            foreach ($last as $ip => $t) {
                if (self::covers($r['nasname'], (string) $ip)) {
                    $o['last'] = max($o['last'] ?? '', $t);
                    $o['online'] += $online[$ip] ?? 0;
                    $o['ok'] += (int) ($day[$ip]['ok'] ?? 0);
                    $o['failed'] += (int) ($day[$ip]['failed'] ?? 0);
                }
            }
            return $o;
        }, $rows), 'unknown' => self::unknown(array_column($rows, 'nasname'))];
    }

    private static function covers(string $net, string $ip): bool
    {
        if (!str_contains($net, '/')) {
            return $net === $ip;
        }
        [$n, $l] = explode('/', $net);
        $a = ip2long($ip);
        $b = ip2long($n);
        return $a !== false && $b !== false && ($a >> (32 - (int) $l)) === ($b >> (32 - (int) $l));
    }

    /** Addresses that FreeRADIUS turned away because it does not know them. */
    private static function unknown(array $known): array
    {
        $out = [];
        foreach (Helper::soft('unknown_clients')['rows'] ?? [] as $u) {
            foreach ($known as $k) {
                if (self::covers($k, $u['ip'])) {
                    continue 2;
                }
            }
            $out[] = $u;
        }
        return $out;
    }

    public static function secret(int $id, string $actor): array
    {
        $r = App::one('SELECT secret, shortname FROM nas WHERE id = ?', [$id]) ?? throw new ApiError('notfound', 404);
        App::audit($actor, 'nas.reveal', (string) $r['shortname']);
        return ['secret' => $r['secret']];
    }

    private static function address(string $a): string
    {
        $a = trim($a);
        if (preg_match('#^([\d.]+)/(\d{1,2})$#', $a, $m) && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (int) $m[2] >= 8 && (int) $m[2] <= 32) {
            $l = (int) $m[2];
            return $l === 32 ? $m[1] : long2ip((ip2long($m[1]) >> (32 - $l)) << (32 - $l)) . "/$l";
        }
        if (filter_var($a, FILTER_VALIDATE_IP)) {
            return inet_ntop(inet_pton($a));
        }
        throw new ApiError('nas.address', 400, 'address');
    }

    public static function save(?int $id, array $in, string $actor): array
    {
        $addr = self::address((string) ($in['address'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,31}$/', $name)) {
            throw new ApiError('nas.name', 400, 'name');
        }
        $secret = (string) ($in['secret'] ?? '');
        if ($secret === '' && $id !== null) {
            $secret = (string) App::value('SELECT secret FROM nas WHERE id = ?', [$id]);
        } elseif (!preg_match('/^[\x21-\x7e]{8,60}$/', $secret)) {
            throw new ApiError('nas.secret', 400, 'secret');
        }
        if (App::value('SELECT 1 FROM nas WHERE nasname = ? AND id <> ?', [$addr, $id ?? 0])) {
            throw new ApiError('nas.exists', 409, 'address');
        }
        $v = [$addr, $name, preg_match('/^[a-z0-9_-]{1,30}$/', (string) ($in['type'] ?? '')) ? $in['type'] : 'other', $secret, mb_substr(trim((string) ($in['description'] ?? '')), 0, 200), empty($in['require_ma']) ? 'auto' : 'yes'];
        if ($id === null) {
            App::run('INSERT INTO nas (nasname, shortname, type, secret, description, require_ma) VALUES (?, ?, ?, ?, ?, ?)', $v);
            $id = (int) App::db()->lastInsertId();
            App::audit($actor, 'nas.create', "$name ($addr)");
        } else {
            App::value('SELECT 1 FROM nas WHERE id = ?', [$id]) ?? throw new ApiError('notfound', 404);
            App::run('UPDATE nas SET nasname = ?, shortname = ?, type = ?, secret = ?, description = ?, require_ma = ? WHERE id = ?', [...$v, $id]);
            App::audit($actor, 'nas.update', "$name ($addr)");
        }
        return ['id' => $id, 'live' => self::flush()];
    }

    public static function delete(int $id, string $actor): array
    {
        $r = App::one('SELECT nasname, shortname FROM nas WHERE id = ?', [$id]) ?? throw new ApiError('notfound', 404);
        App::run('DELETE FROM nas WHERE id = ?', [$id]);
        App::audit($actor, 'nas.delete', "{$r['shortname']} ({$r['nasname']})");
        return ['live' => self::flush()];
    }

    /** True when the running server has dropped its cached copy already. */
    private static function flush(): bool
    {
        return Helper::soft('clients_flush') !== null;
    }
}
