<?php
declare(strict_types=1);

namespace RadiusAdmin\Api;

use RadiusAdmin\{App, ApiError, Helper, Unifi};
use function RadiusAdmin\{like, radius_unescape};

/** Accounting, sign-ins, timeline and overview: everything that is read-mostly. */
final class Wifi
{
    private const PAGE = 50;
    private const LAST = 'COALESCE(a.acctupdatetime, a.acctstarttime)';
    // The newest session of a device. A later start means the device has moved on.
    private const SUPERSEDED = "EXISTS (SELECT 1 FROM radacct n WHERE n.callingstationid = a.callingstationid AND a.callingstationid <> '' AND n.acctstarttime > a.acctstarttime)";
    private const COLS = 'a.radacctid, a.acctsessionid, a.username, a.nasipaddress, a.nasporttype, a.acctstarttime, a.acctupdatetime, a.acctstoptime, a.acctsessiontime, '
        . 'a.acctinputoctets, a.acctoutputoctets, a.calledstationid, a.callingstationid, a.acctterminatecause, a.framedipaddress, a.connectinfo_start, a.connectinfo_stop';

    private static ?array $nas = null;

    public static function nasName(string $ip): string
    {
        if (self::$nas === null) {
            self::$nas = App::all('SELECT nasname, shortname FROM nas');
        }
        $best = '';
        $bits = -1;
        foreach (self::$nas as $n) {
            [$net, $len] = array_pad(explode('/', $n['nasname'], 2), 2, null);
            if ($net === $ip && $len === null) {
                return $n['shortname'] ?: $ip;
            }
            if ($len !== null && ($a = ip2long($ip)) !== false && ($b = ip2long($net)) !== false && (int) $len > $bits && ($a >> (32 - (int) $len)) === ($b >> (32 - (int) $len))) {
                $best = (string) $n['shortname'];
                $bits = (int) $len;
            }
        }
        return $best ?: $ip;
    }

    /** "AA-BB-CC-DD-EE-FF:My Wi-Fi" => ["AA:BB:CC:DD:EE:FF", "My Wi-Fi"] */
    public static function called(string $s): array
    {
        if (preg_match('/^([0-9A-Fa-f]{2}(?:[-:.]?[0-9A-Fa-f]{2}){5})(?::(.*))?$/', $s, $m)) {
            return [self::mac($m[1]), radius_unescape($m[2] ?? '')];
        }
        return ['', $s];
    }

    public static function mac(string $s): string
    {
        $h = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $s));
        return strlen($h) === 12 ? implode(':', str_split($h, 2)) : $s;
    }

    private static function session(array $r): array
    {
        [$bssid, $ssid] = self::called((string) $r['calledstationid']);
        $info = (string) ($r['connectinfo_stop'] ?: $r['connectinfo_start']);
        $radio = [];
        foreach (['speed' => '/([\d.]+\s*[MG]bps)/i', 'phy' => '/(802\.11\w+)/i', 'rssi' => '/RSSI:\s*(-?\d+)/i', 'channel' => '/Channel:\s*(\d+)/i'] as $k => $re) {
            if (preg_match($re, $info, $m)) {
                $radio[$k] = $m[1];
            }
        }
        $wifi = stripos((string) $r['nasporttype'], 'wireless') !== false || $ssid !== '';
        return [
            'id' => (int) $r['radacctid'], 'session' => $r['acctsessionid'], 'user' => radius_unescape((string) $r['username']), 'mac' => self::mac((string) $r['callingstationid']),
            'nas_ip' => $r['nasipaddress'], 'nas' => self::nasName((string) $r['nasipaddress']), 'ssid' => $ssid, 'bssid' => $bssid, 'ip' => $r['framedipaddress'],
            'start' => $r['acctstarttime'], 'last' => $r['acctupdatetime'] ?? $r['acctstarttime'], 'stop' => $r['acctstoptime'], 'seconds' => (int) ($r['secs'] ?? $r['acctsessiontime'] ?? 0),
            // RADIUS counts from the access point's side: its input is the device's upload.
            'up' => (int) $r['acctinputoctets'], 'down' => (int) $r['acctoutputoctets'],
            'cause' => $r['acctterminatecause'], 'radio' => $radio, 'wifi' => $wifi, 'state' => $r['state'] ?? ($r['acctstoptime'] ? 'ended' : 'online'),
        ];
    }

    private static function stateSql(): string
    {
        $h = max(1, (int) App::setting('online_hours'));
        return "CASE WHEN a.acctstoptime IS NOT NULL THEN 'ended' WHEN " . self::SUPERSEDED . " THEN 'stale' WHEN " . self::LAST . " < NOW() - INTERVAL $h HOUR THEN 'unconfirmed' ELSE 'online' END";
    }

    private static function secsSql(): string
    {
        $h = max(1, (int) App::setting('online_hours'));
        return 'CASE WHEN a.acctstoptime IS NULL AND ' . self::LAST . " >= NOW() - INTERVAL $h HOUR AND NOT " . self::SUPERSEDED . ' THEN TIMESTAMPDIFF(SECOND, a.acctstarttime, NOW()) '
            . 'ELSE COALESCE(NULLIF(a.acctsessiontime, 0), TIMESTAMPDIFF(SECOND, a.acctstarttime, COALESCE(a.acctstoptime, ' . self::LAST . '))) END';
    }

    public static function open(): array
    {
        return array_map(self::session(...), App::all('SELECT ' . self::COLS . ', ' . self::stateSql() . ' AS state, ' . self::secsSql() . ' AS secs FROM radacct a WHERE a.acctstoptime IS NULL ORDER BY a.acctstarttime DESC LIMIT 500'));
    }

    private static function filter(array $q): array
    {
        $w = ['1 = 1'];
        $args = [];
        if (($t = trim((string) ($q['q'] ?? ''))) !== '') {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $t);
            $w[] = "(a.username LIKE ? OR a.framedipaddress LIKE ? OR a.calledstationid LIKE ?" . (strlen($hex) >= 4 && preg_match('/^[0-9A-Fa-f:.\-]+$/', $t) ? " OR REPLACE(REPLACE(REPLACE(a.callingstationid, '-', ''), ':', ''), '.', '') LIKE ?" : '') . ')';
            array_push($args, like($t), like($t), like($t));
            if (str_contains(end($w), 'callingstationid')) {
                $args[] = like($hex);
            }
        }
        foreach (['user' => 'a.username', 'nas' => 'a.nasipaddress'] as $k => $col) {
            if (($q[$k] ?? '') !== '') {
                $w[] = "$col = ?";
                $args[] = $q[$k];
            }
        }
        if (($q['mac'] ?? '') !== '') {
            $w[] = 'a.callingstationid IN (?, ?, ?, ?)';
            $m = self::mac((string) $q['mac']);
            array_push($args, $m, str_replace(':', '-', $m), str_replace(':', '', $m), strtolower($m));
        }
        if (($q['ssid'] ?? '') !== '') {
            $w[] = 'a.calledstationid LIKE ?';
            $args[] = '%:' . addcslashes((string) $q['ssid'], '%_\\');
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($q[$k] ?? ''))) {
                $w[] = $k === 'from' ? 'COALESCE(a.acctstoptime, ' . self::LAST . ') >= ?' : 'a.acctstarttime <= ?';
                $args[] = $q[$k] . ($k === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        return [implode(' AND ', $w), $args];
    }

    public static function sessions(array $q): array
    {
        [$w, $args] = self::filter($q);
        $sort = ['start' => 'a.acctstarttime', 'user' => 'a.username', 'nas' => 'a.nasipaddress', 'time' => 'secs', 'up' => 'a.acctinputoctets', 'down' => 'a.acctoutputoctets'][$q['sort'] ?? ''] ?? 'a.acctstarttime';
        $dir = ($q['dir'] ?? '') === 'asc' ? 'ASC' : 'DESC';
        $page = max(1, (int) ($q['page'] ?? 1));
        $total = App::one("SELECT COUNT(*) n, COALESCE(SUM(a.acctinputoctets), 0) up, COALESCE(SUM(a.acctoutputoctets), 0) down FROM radacct a WHERE $w", $args);
        $rows = App::all('SELECT ' . self::COLS . ', ' . self::stateSql() . ' AS state, ' . self::secsSql() . " AS secs FROM radacct a WHERE $w ORDER BY $sort $dir, a.radacctid DESC LIMIT " . self::PAGE . ' OFFSET ' . ($page - 1) * self::PAGE, $args);
        return ['rows' => array_map(self::session(...), $rows), 'total' => (int) $total['n'], 'up' => (int) $total['up'], 'down' => (int) $total['down'], 'page' => $page, 'pages' => max(1, (int) ceil($total['n'] / self::PAGE))];
    }

    public static function sessionsCsv(array $q): never
    {
        [$w, $args] = self::filter($q);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sessions-' . date('Y-m-d') . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF");
        fputcsv($o, ['User', 'Device', 'Access point', 'Access point IP', 'SSID', 'IP address', 'Start', 'Stop', 'Seconds', 'Upload bytes', 'Download bytes', 'End reason'], ',', '"', '');
        $s = App::db()->prepare('SELECT ' . self::COLS . " FROM radacct a WHERE $w ORDER BY a.acctstarttime DESC LIMIT 200000");
        $s->execute($args);
        while ($r = $s->fetch()) {
            $x = self::session($r);
            // Values that a spreadsheet could take for a formula are quoted.
            fputcsv($o, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t]/', $v) ? "'$v" : $v, [$x['user'], $x['mac'], $x['nas'], $x['nas_ip'], $x['ssid'], $x['ip'], $x['start'], $x['stop'], $x['seconds'], $x['up'], $x['down'], $x['cause']]), ',', '"', '');
        }
        exit;
    }

    public static function sessionById(int $id): array
    {
        $r = App::one('SELECT ' . self::COLS . ', ' . self::stateSql() . ' AS state, ' . self::secsSql() . ' AS secs FROM radacct a WHERE a.radacctid = ?', [$id]) ?? throw new ApiError('notfound', 404);
        return self::session($r) + ['raw' => $r];
    }

    /** Ends an open record at the moment it was last known to be alive. */
    private const CLOSE = "UPDATE radacct SET acctstoptime = COALESCE(acctupdatetime, acctstarttime), acctsessiontime = GREATEST(COALESCE(acctsessiontime, 0), TIMESTAMPDIFF(SECOND, acctstarttime, COALESCE(acctupdatetime, acctstarttime))), acctterminatecause = 'Admin-Reset' WHERE radacctid = ? AND acctstoptime IS NULL";

    public static function close(int $id, string $actor): array
    {
        $n = App::run(self::CLOSE, [$id]);
        App::audit($actor, 'session.close', (string) $id);
        return ['closed' => $n];
    }

    /** Closes records whose device has already started a newer session. */
    public static function closeStale(string $actor): array
    {
        $rows = App::all('SELECT a.radacctid id, (SELECT MIN(n.acctstarttime) FROM radacct n WHERE n.callingstationid = a.callingstationid AND n.acctstarttime > a.acctstarttime) next, ' . self::LAST . " last FROM radacct a WHERE a.acctstoptime IS NULL AND a.callingstationid <> '' HAVING next IS NOT NULL");
        foreach ($rows as $r) {
            // No updates were received: the best estimate is the start of the next session, at most one day later.
            App::run("UPDATE radacct SET acctstoptime = LEAST(?, ? + INTERVAL 1 DAY), acctsessiontime = GREATEST(COALESCE(acctsessiontime, 0), TIMESTAMPDIFF(SECOND, acctstarttime, LEAST(?, ? + INTERVAL 1 DAY))), acctterminatecause = 'Lost-Carrier' WHERE radacctid = ? AND acctstoptime IS NULL", [$r['next'], $r['last'], $r['next'], $r['last'], $r['id']]);
        }
        if ($rows) {
            App::audit($actor, 'session.close_stale', '', (string) count($rows));
        }
        return ['closed' => count($rows)];
    }

    /** Closes the given records at their last report, but only those without a current one. */
    public static function closeSilent(array $ids, string $actor): array
    {
        $ids = array_slice(array_values(array_filter(array_map(fn ($i) => is_scalar($i) ? (int) $i : 0, $ids))), 0, 500);
        $n = 0;
        if ($ids) {
            $in = implode(',', $ids);
            $rows = App::all("SELECT a.radacctid id FROM radacct a WHERE a.radacctid IN ($in) AND a.acctstoptime IS NULL AND " . self::stateSql() . " <> 'online'");
            foreach ($rows as $r) {
                $n += App::run(self::CLOSE, [$r['id']]);
            }
        }
        if ($n) {
            App::audit($actor, 'session.close_silent', '', (string) $n);
        }
        return ['closed' => $n];
    }

    /** Asks the access point to drop the device through the UniFi controller, or directly by an RFC 5176 Disconnect-Message. */
    public static function disconnect(int $id, string $actor): array
    {
        $s = self::sessionById($id);
        if (Unifi::enabled()) {
            Unifi::kick($s['mac']);
            App::audit($actor, 'session.disconnect', $s['user'] . ' ' . $s['mac'], 'UniFi');
            return ['result' => 'done'];
        }
        $nas = null;
        foreach (App::all('SELECT nasname, secret FROM nas') as $n) {
            if ($n['nasname'] === $s['nas_ip'] || (str_contains($n['nasname'], '/') && self::nasName($s['nas_ip']) !== $s['nas_ip'])) {
                $nas = $n;
                if ($n['nasname'] === $s['nas_ip']) {
                    break;
                }
            }
        }
        if (!$nas) {
            throw new ApiError('session.no_nas', 404);
        }
        $r = Helper::call('disconnect', ['ip' => $s['nas_ip'], 'port' => (int) App::setting('coa_port'), 'secret' => $nas['secret'], 'user' => $s['raw']['username'],
            'mac' => $s['raw']['callingstationid'], 'session' => $s['raw']['acctsessionid']], 15);
        App::audit($actor, 'session.disconnect', $s['user'] . ' ' . $s['mac'], $r['result']);
        return $r;
    }

    public static function timeline(array $q): array
    {
        $from = preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($q['from'] ?? '')) ? $q['from'] : (string) App::value('SELECT CURDATE()');
        $days = min(31, max(1, (int) ($q['days'] ?? 1)));
        $to = (new \DateTimeImmutable($from))->modify("+$days day")->format('Y-m-d');
        $rows = App::all('SELECT ' . self::COLS . ', ' . self::stateSql() . ' AS state, ' . self::secsSql() . ' AS secs FROM radacct a WHERE a.acctstarttime < ? AND (a.acctstoptime >= ? OR (a.acctstoptime IS NULL AND ' . self::LAST . ' >= ? - INTERVAL 1 DAY)) ORDER BY a.acctstarttime LIMIT 5000', [$to, $from, $from]);
        return ['from' => "$from 00:00:00", 'to' => "$to 00:00:00", 'rows' => array_map(self::session(...), $rows)];
    }

    /** Traffic per day. A session that crosses midnight is split by time. */
    public static function daily(int $days, array $where = []): array
    {
        $days = min(366, max(1, $days));
        $today = new \DateTimeImmutable((string) App::value('SELECT CURDATE()'));
        $first = $today->modify('-' . ($days - 1) . ' day');
        $out = [];
        for ($d = $first; $d <= $today; $d = $d->modify('+1 day')) {
            $out[$d->format('Y-m-d')] = ['day' => $d->format('Y-m-d'), 'up' => 0.0, 'down' => 0.0, 'seconds' => 0, 'devices' => []];
        }
        [$w, $args] = self::filter($where);
        $rows = App::all('SELECT a.acctstarttime s, COALESCE(a.acctstoptime, ' . self::LAST . ") e, a.acctinputoctets i, a.acctoutputoctets o, a.callingstationid m FROM radacct a WHERE $w AND COALESCE(a.acctstoptime, " . self::LAST . ') >= ?', [...$args, $first->format('Y-m-d')]);
        foreach ($rows as $r) {
            $s = strtotime((string) $r['s']);
            $e = max($s + 1, strtotime((string) $r['e']));
            for ($t = $s; $t < $e; $t = $n) {
                $day = date('Y-m-d', $t);
                $n = min($e, strtotime("$day +1 day"));
                if (isset($out[$day])) {
                    $share = ($n - $t) / ($e - $s);
                    $out[$day]['up'] += $r['i'] * $share;
                    $out[$day]['down'] += $r['o'] * $share;
                    $out[$day]['seconds'] += $n - $t;
                    $out[$day]['devices'][$r['m']] = 1;
                }
            }
        }
        return array_values(array_map(fn ($d) => ['up' => (int) $d['up'], 'down' => (int) $d['down'], 'devices' => count($d['devices'])] + $d, $out));
    }

    public static function usage(array $q): array
    {
        $days = min(366, max(1, (int) ($q['days'] ?? 30)));
        $since = 'a.acctstarttime >= CURDATE() - INTERVAL ' . ($days - 1) . ' DAY';
        $sum = 'COUNT(*) sessions, COALESCE(SUM(a.acctinputoctets), 0) up, COALESCE(SUM(a.acctoutputoctets), 0) down, COALESCE(SUM(a.acctsessiontime), 0) seconds';
        $num = fn ($r) => ['sessions' => (int) $r['sessions'], 'up' => (int) $r['up'], 'down' => (int) $r['down'], 'seconds' => (int) $r['seconds']];
        $ssids = [];
        foreach (App::all("SELECT a.calledstationid c, $sum FROM radacct a WHERE $since GROUP BY a.calledstationid") as $r) {
            $name = self::called((string) $r['c'])[1];
            foreach ($num($r) as $k => $v) {
                $ssids[$name][$k] = ($ssids[$name][$k] ?? 0) + $v;
            }
        }
        uasort($ssids, fn ($a, $b) => $b['down'] + $b['up'] <=> $a['down'] + $a['up']);
        return [
            'days' => self::daily($days),
            'users' => array_map(fn ($r) => ['name' => radius_unescape((string) $r['username'])] + $num($r), App::all("SELECT a.username, $sum FROM radacct a WHERE $since GROUP BY a.username ORDER BY SUM(a.acctinputoctets) + SUM(a.acctoutputoctets) DESC LIMIT 50")),
            'nas' => array_map(fn ($r) => ['name' => self::nasName((string) $r['ip']), 'ip' => $r['ip']] + $num($r), App::all("SELECT a.nasipaddress ip, $sum FROM radacct a WHERE $since GROUP BY a.nasipaddress ORDER BY SUM(a.acctinputoctets) + SUM(a.acctoutputoctets) DESC LIMIT 50")),
            'ssids' => array_map(fn ($n, $v) => ['name' => (string) $n] + $v, array_keys($ssids), $ssids),
        ];
    }

    public static function devices(array $q): array
    {
        $w = "a.callingstationid <> ''";
        $args = [];
        if (($t = trim((string) ($q['q'] ?? ''))) !== '') {
            $w .= " AND (a.username LIKE ? OR REPLACE(REPLACE(a.callingstationid, '-', ''), ':', '') LIKE ? OR a.framedipaddress LIKE ?)";
            array_push($args, like($t), like(preg_replace('/[-:.]/', '', $t)), like($t));
        }
        $rows = App::all("SELECT a.callingstationid mac, COUNT(*) sessions, MIN(a.acctstarttime) first, CAST(SUBSTRING(MAX(CONCAT(a.acctstarttime, LPAD(a.radacctid, 20, '0'))), 20) AS UNSIGNED) lastid, SUM(a.acctinputoctets) up, SUM(a.acctoutputoctets) down, SUM(a.acctsessiontime) seconds FROM radacct a WHERE $w GROUP BY a.callingstationid ORDER BY MAX(a.acctstarttime) DESC LIMIT 300", $args);
        if (!$rows) {
            return ['rows' => []];
        }
        $ids = array_column($rows, 'lastid');
        $last = [];
        foreach (App::all('SELECT ' . self::COLS . ', ' . self::stateSql() . ' AS state, ' . self::secsSql() . ' AS secs FROM radacct a WHERE a.radacctid IN (' . implode(',', array_map('intval', $ids)) . ')') as $r) {
            $last[$r['radacctid']] = self::session($r);
        }
        $certs = [];
        foreach (App::all("SELECT mac, cert_cn, cert_expires, eap_type FROM rd_signins WHERE id IN (SELECT MAX(id) FROM rd_signins WHERE mac <> '' AND reply = 'Access-Accept' GROUP BY mac)") as $r) {
            $certs[self::mac($r['mac'])] = $r;
        }
        return ['rows' => array_map(function ($r) use ($last, $certs) {
            $mac = self::mac((string) $r['mac']);
            $c = $certs[$mac] ?? null;
            return ['mac' => $mac, 'random' => (bool) preg_match('/^.[26AE]/', $mac), 'sessions' => (int) $r['sessions'], 'first' => $r['first'], 'up' => (int) $r['up'], 'down' => (int) $r['down'], 'seconds' => (int) $r['seconds'],
                'last' => $last[$r['lastid']], 'method' => $c['eap_type'] ?? '', 'cert' => self::cert($c)];
        }, $rows)];
    }

    private static function cert(?array $c): ?array
    {
        if (!$c || !preg_match('/^(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', (string) $c['cert_expires'], $m)) {
            return null;
        }
        $t = gmmktime((int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[3], 2000 + (int) $m[1]);
        return ['cn' => radius_unescape((string) $c['cert_cn']), 'expires' => date('Y-m-d H:i:s', $t), 'days' => (int) floor(($t - time()) / 86400)];
    }

    /** Table with the richest sign-in data that this installation writes. */
    private static function signinTable(): string
    {
        return App::setting('signin_source') === 'radpostauth'
            ? "(SELECT id, authdate AS at, username, '' AS mac, '' AS nas_ip, '' AS called, reply, '' AS eap_type, '' AS auth_type, '' AS reason, '' AS cert_cn, '' AS cert_expires, '' AS connect_info FROM radpostauth)"
            : 'rd_signins';
    }

    private static function signin(array $r): array
    {
        [$bssid, $ssid] = self::called((string) $r['called']);
        $ok = $r['reply'] === 'Access-Accept';
        return ['id' => (int) $r['id'], 'at' => $r['at'], 'user' => radius_unescape((string) $r['username']), 'mac' => self::mac((string) $r['mac']), 'nas_ip' => $r['nas_ip'], 'nas' => $r['nas_ip'] === '' ? '' : self::nasName($r['nas_ip']),
            'ssid' => $ssid, 'bssid' => $bssid, 'ok' => $ok, 'method' => $r['eap_type'], 'reason' => $ok ? '' : ($r['auth_type'] === 'Reject' ? 'blocked' : radius_unescape((string) $r['reason'])), 'cert' => self::cert($r)];
    }

    public static function lastSigninId(): int
    {
        return (int) App::value('SELECT MAX(s.id) FROM ' . self::signinTable() . ' s');
    }

    /** The sign-in this server recorded for a test it has just sent to itself. */
    public static function testSignin(int $after, string $user): ?array
    {
        foreach (App::all('SELECT s.* FROM ' . self::signinTable() . " s WHERE s.id > ? AND s.nas_ip IN ('', '127.0.0.1') ORDER BY s.id DESC LIMIT 50", [$after]) as $r) {
            $s = self::signin($r);
            if ($s['user'] === $user) {
                return $s;
            }
        }
        return null;
    }

    public static function signins(array $q): array
    {
        $t = self::signinTable();
        $w = ['1 = 1'];
        $args = [];
        if (($s = trim((string) ($q['q'] ?? ''))) !== '') {
            $w[] = '(s.username LIKE ? OR s.mac LIKE ? OR s.nas_ip LIKE ? OR s.reason LIKE ?)';
            array_push($args, like($s), like(str_replace(':', '-', $s)), like($s), like($s));
        }
        if (in_array($q['result'] ?? '', ['ok', 'failed'], true)) {
            $w[] = $q['result'] === 'ok' ? "s.reply = 'Access-Accept'" : "s.reply <> 'Access-Accept'";
        }
        foreach (['from' => ['>=', ' 00:00:00'], 'to' => ['<=', ' 23:59:59']] as $k => [$op, $time]) {
            if (preg_match('/^\d{4}-\d\d-\d\d$/', (string) ($q[$k] ?? ''))) {
                $w[] = "s.at $op ?";
                $args[] = $q[$k] . $time;
            }
        }
        $w = implode(' AND ', $w);
        $page = max(1, (int) ($q['page'] ?? 1));
        $n = (int) App::value("SELECT COUNT(*) FROM $t s WHERE $w", $args);
        return ['rows' => array_map(self::signin(...), App::all("SELECT s.* FROM $t s WHERE $w ORDER BY s.id DESC LIMIT " . self::PAGE . ' OFFSET ' . ($page - 1) * self::PAGE, $args)), 'total' => $n, 'page' => $page, 'pages' => max(1, (int) ceil($n / self::PAGE))];
    }

    public static function overview(): array
    {
        $t = self::signinTable();
        $hours = [];
        $now = strtotime((string) App::value('SELECT NOW()'));
        for ($i = 23; $i >= 0; $i--) {
            $hours[date('Y-m-d H:00:00', $now - $i * 3600)] = ['ok' => 0, 'failed' => 0];
        }
        foreach (App::all("SELECT DATE_FORMAT(s.at, '%Y-%m-%d %H:00:00') h, SUM(s.reply = 'Access-Accept') ok, SUM(s.reply <> 'Access-Accept') failed FROM $t s WHERE s.at >= ? GROUP BY h", [array_key_first($hours)]) as $r) {
            if (isset($hours[$r['h']])) {
                $hours[$r['h']] = ['ok' => (int) $r['ok'], 'failed' => (int) $r['failed']];
            }
        }
        $open = self::open();
        return [
            'online' => array_values(array_filter($open, fn ($s) => $s['state'] === 'online')),
            'unconfirmed' => count(array_filter($open, fn ($s) => $s['state'] === 'unconfirmed')),
            'stale' => count(array_filter($open, fn ($s) => $s['state'] === 'stale')),
            'hours' => array_map(fn ($h, $v) => ['at' => $h] + $v, array_keys($hours), $hours),
            'days' => self::daily(14),
            'failures' => array_map(self::signin(...), App::all("SELECT s.* FROM $t s WHERE s.reply <> 'Access-Accept' AND s.at >= NOW() - INTERVAL 7 DAY ORDER BY s.id DESC LIMIT 6")),
            'expiring' => array_values(array_filter(self::devices([])['rows'], fn ($d) => $d['cert'] && $d['cert']['days'] < 30)),
            'timeline' => self::timeline([]),
        ];
    }

    public static function search(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['users' => [], 'devices' => [], 'nas' => []];
        }
        return [
            'users' => array_slice(array_values(array_filter(Users::names(), fn ($u) => mb_stripos($u, $q) !== false)), 0, 6),
            'devices' => array_map(fn ($d) => ['mac' => $d['mac'], 'user' => $d['last']['user'], 'ip' => $d['last']['ip']], array_slice(self::devices(['q' => $q])['rows'], 0, 6)),
            'nas' => App::all('SELECT id, nasname address, shortname name FROM nas WHERE nasname LIKE ? OR shortname LIKE ? OR description LIKE ? LIMIT 6', [like($q), like($q), like($q)]),
        ];
    }
}
