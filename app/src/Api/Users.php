<?php
declare(strict_types=1);

namespace RadiusAdmin\Api;

use RadiusAdmin\{App, ApiError};

/** RADIUS users and groups (radcheck, radreply, radusergroup, radgroup*, userinfo). */
final class Users
{
    private const OPS = ['=', ':=', '==', '+=', '!=', '>', '>=', '<', '<=', '=~', '!~', '=*', '!*'];
    private const PASSWORDS = ['Cleartext-Password', 'User-Password', 'NT-Password', 'Crypt-Password', 'MD5-Password', 'SMD5-Password', 'SHA-Password', 'SSHA-Password', 'SHA2-Password'];
    private const VLAN = ['Tunnel-Type', 'Tunnel-Medium-Type', 'Tunnel-Private-Group-Id', 'Tunnel-Private-Group-ID'];

    public static function names(): array
    {
        return array_map('strval', array_column(App::all('SELECT DISTINCT username FROM (SELECT username FROM radcheck UNION SELECT username FROM radreply UNION SELECT username FROM radusergroup UNION SELECT username FROM userinfo) u WHERE username IS NOT NULL AND username <> "" ORDER BY username'), 'username'));
    }

    /** Splits raw attributes into the fields of the form and an "advanced" rest. */
    private static function split(array $check, array $reply): array
    {
        $o = ['password_type' => '', 'blocked' => false, 'expires' => '', 'vlan' => '', 'timeout' => '', 'check' => [], 'reply' => []];
        foreach ($check as $r) {
            if (in_array($r['attribute'], self::PASSWORDS, true)) {
                $o['password_type'] = $r['attribute'];
            } elseif ($r['attribute'] === 'Auth-Type' && $r['value'] === 'Reject') {
                $o['blocked'] = true;
            } elseif ($r['attribute'] === 'Expiration' && ($t = strtotime($r['value']))) {
                $o['expires'] = date('Y-m-d H:i', $t);
            } elseif ($r['attribute'] !== 'User-Name' || $r['op'] !== '=*') {
                $o['check'][] = ['attribute' => $r['attribute'], 'op' => $r['op'], 'value' => $r['value']];
            }
        }
        foreach ($reply as $r) {
            if (in_array($r['attribute'], self::VLAN, true)) {
                if (str_starts_with($r['attribute'], 'Tunnel-Private')) {
                    $o['vlan'] = $r['value'];
                }
            } elseif ($r['attribute'] === 'Session-Timeout') {
                $o['timeout'] = $r['value'];
            } else {
                $o['reply'][] = ['attribute' => $r['attribute'], 'op' => $r['op'], 'value' => $r['value']];
            }
        }
        return $o;
    }

    private static function rows(string $table, string $key): array
    {
        $out = [];
        foreach (App::all("SELECT $key k, attribute, op, value FROM $table ORDER BY id") as $r) {
            $out[mb_strtolower((string) $r['k'])][] = $r;
        }
        return $out;
    }

    public static function list(): array
    {
        $check = self::rows('radcheck', 'username');
        $reply = self::rows('radreply', 'username');
        $gcheck = self::rows('radgroupcheck', 'groupname');
        $groups = $info = $seen = [];
        foreach (App::all('SELECT username, groupname FROM radusergroup ORDER BY priority, groupname') as $r) {
            $groups[mb_strtolower($r['username'])][] = $r['groupname'];
        }
        foreach (App::all('SELECT username, firstname, lastname, email, notes FROM userinfo ORDER BY id') as $r) {
            $info[mb_strtolower((string) $r['username'])] = $r;
        }
        foreach (App::all('SELECT username, MAX(acctstarttime) last, COUNT(DISTINCT callingstationid) devices FROM radacct GROUP BY username') as $r) {
            $seen[mb_strtolower($r['username'])] = $r;
        }
        $online = [];
        foreach (Wifi::open() as $s) {
            if ($s['state'] === 'online') {
                $online[mb_strtolower($s['user'])] = true;
            }
        }
        $out = [];
        $known = [];
        foreach (self::names() as $n) {
            $k = mb_strtolower($n);
            if (isset($known[$k])) {
                continue;
            }
            $known[$k] = true;
            $s = self::split($check[$k] ?? [], $reply[$k] ?? []);
            $viaGroup = '';
            foreach ($groups[$k] ?? [] as $g) {
                if (self::split($gcheck[mb_strtolower($g)] ?? [], [])['blocked']) {
                    $viaGroup = $g;
                }
            }
            $i = $info[$k] ?? [];
            $out[] = ['username' => $n, 'name' => trim(($i['firstname'] ?? '') . ' ' . ($i['lastname'] ?? '')), 'email' => $i['email'] ?? '', 'notes' => $i['notes'] ?? '', 'groups' => $groups[$k] ?? [], 'blocked_by_group' => $viaGroup,
                'last' => $seen[$k]['last'] ?? null, 'devices' => (int) ($seen[$k]['devices'] ?? 0), 'online' => isset($online[$k])] + $s;
        }
        // Certificate users that connect without having an entry here.
        $unlisted = [];
        foreach ($seen as $k => $r) {
            if (!isset($known[$k]) && $k !== '' && strtotime((string) $r['last']) > time() - 90 * 86400) {
                $unlisted[] = ['username' => $r['username'], 'last' => $r['last'], 'online' => isset($online[$k])];
            }
        }
        return ['rows' => $out, 'unlisted' => $unlisted, 'groups' => self::groupNames()];
    }

    public static function password(string $name, string $actor): array
    {
        $r = App::one("SELECT value FROM radcheck WHERE username = ? AND attribute = 'Cleartext-Password' LIMIT 1", [$name]) ?? throw new ApiError('user.no_password', 404);
        App::audit($actor, 'user.reveal', $name);
        return ['password' => $r['value']];
    }

    private static function attributes(mixed $list, string $field): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $r) {
            $a = trim((string) ($r['attribute'] ?? ''));
            $v = (string) ($r['value'] ?? '');
            if ($a === '' && $v === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $a) || !in_array($r['op'] ?? '', self::OPS, true) || mb_strlen($v) > 253) {
                throw new ApiError('attribute.invalid', 400, $field, $a);
            }
            $out[] = [$a, $r['op'], $v];
        }
        return $out;
    }

    private static function name(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if ($v === '' || mb_strlen($v) > 64 || preg_match('/[\x00-\x1f]/', $v)) {
            throw new ApiError('name.invalid', 400, $field);
        }
        return $v;
    }

    /** Form fields => attribute rows shared by users and groups. */
    private static function build(array $in): array
    {
        $check = self::attributes($in['check'] ?? [], 'check');
        $reply = self::attributes($in['reply'] ?? [], 'reply');
        if (!empty($in['blocked'])) {
            $check[] = ['Auth-Type', ':=', 'Reject'];
        }
        if (($e = trim((string) ($in['expires'] ?? ''))) !== '') {
            $t = strtotime($e) ?: throw new ApiError('date.invalid', 400, 'expires');
            $check[] = ['Expiration', ':=', date('d M Y H:i:s', $t)];
        }
        if (($v = trim((string) ($in['vlan'] ?? ''))) !== '') {
            if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $v) || (ctype_digit($v) && ((int) $v < 1 || (int) $v > 4094))) {
                throw new ApiError('vlan.invalid', 400, 'vlan');
            }
            array_push($reply, ['Tunnel-Type', ':=', 'VLAN'], ['Tunnel-Medium-Type', ':=', 'IEEE-802'], ['Tunnel-Private-Group-Id', ':=', $v]);
        }
        if (($v = trim((string) ($in['timeout'] ?? ''))) !== '') {
            if (!ctype_digit($v) || (int) $v < 60) {
                throw new ApiError('timeout.invalid', 400, 'timeout');
            }
            $reply[] = ['Session-Timeout', ':=', $v];
        }
        return [$check, $reply];
    }

    private static function insert(string $table, string $key, string $name, array $rows): void
    {
        foreach ($rows as [$a, $op, $v]) {
            App::run("INSERT INTO $table ($key, attribute, op, value) VALUES (?, ?, ?, ?)", [$name, $a, $op, $v]);
        }
    }

    public static function save(?string $old, array $in, string $actor): array
    {
        $name = self::name($in['username'] ?? '', 'username');
        $taken = array_map('mb_strtolower', self::names());
        if (($old === null || mb_strtolower($old) !== mb_strtolower($name)) && in_array(mb_strtolower($name), $taken, true)) {
            throw new ApiError('user.exists', 409, 'username');
        }
        if ($old !== null && !in_array(mb_strtolower($old), $taken, true)) {
            throw new ApiError('notfound', 404);
        }
        [$check, $reply] = self::build($in);
        $current = $old === null ? [] : App::all('SELECT attribute, op, value FROM radcheck WHERE username = ? AND attribute IN (' . implode(',', array_fill(0, count(self::PASSWORDS), '?')) . ')', [$old, ...self::PASSWORDS]);
        $pw = (string) ($in['password'] ?? '');
        if (($in['method'] ?? '') === 'password') {
            if ($pw !== '') {
                if (mb_strlen($pw) < 8 || mb_strlen($pw) > 128) {
                    throw new ApiError('user.password_length', 400, 'password');
                }
                $check[] = ['Cleartext-Password', ':=', $pw];
            } elseif ($current) {
                foreach ($current as $c) {
                    $check[] = [$c['attribute'], $c['op'], $c['value']];
                }
            } else {
                throw new ApiError('user.password_required', 400, 'password');
            }
        }
        // FreeRADIUS returns reply attributes only for users with at least one
        // check item. This one always matches and changes nothing.
        $check[] = ['User-Name', '=*', 'ANY'];
        $groups = array_values(array_unique(array_filter(array_map(fn ($g) => trim((string) $g), (array) ($in['groups'] ?? [])))));
        $valid = self::groupNames();
        foreach ($groups as $g) {
            if (!in_array($g, $valid, true)) {
                throw new ApiError('group.unknown', 400, 'groups', $g);
            }
        }
        App::atomic(function () use ($old, $name, $check, $reply, $groups, $in, $actor) {
            foreach (['radcheck', 'radreply', 'radusergroup'] as $t) {
                App::run("DELETE FROM $t WHERE username = ?", [$old ?? $name]);
            }
            self::insert('radcheck', 'username', $name, $check);
            self::insert('radreply', 'username', $name, $reply);
            foreach ($groups as $i => $g) {
                App::run('INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, ?)', [$name, $g, $i + 1]);
            }
            [$first, $last] = array_pad(explode(' ', trim((string) ($in['name'] ?? '')), 2), 2, '');
            $vals = [$name, $first, $last, trim((string) ($in['email'] ?? '')), mb_substr(trim((string) ($in['notes'] ?? '')), 0, 200), $actor];
            if ($old !== null && App::value('SELECT 1 FROM userinfo WHERE username = ? LIMIT 1', [$old])) {
                App::run('UPDATE userinfo SET username = ?, firstname = ?, lastname = ?, email = ?, notes = ?, updateby = ?, updatedate = NOW() WHERE username = ?', [...$vals, $old]);
            } else {
                App::run('INSERT INTO userinfo (username, firstname, lastname, email, notes, creationby, creationdate) VALUES (?, ?, ?, ?, ?, ?, NOW())', $vals);
            }
            if ($old !== null && $old !== $name) {
                App::run('UPDATE userbillinfo SET username = ? WHERE username = ?', [$name, $old]);
            }
        });
        App::audit($actor, $old === null ? 'user.create' : 'user.update', $name, $old !== null && $old !== $name ? "was $old" : '');
        return ['username' => $name];
    }

    public static function block(string $name, bool $on, string $actor): array
    {
        App::atomic(function () use ($name, $on) {
            App::run("DELETE FROM radcheck WHERE username = ? AND attribute = 'Auth-Type' AND value = 'Reject'", [$name]);
            if ($on) {
                self::insert('radcheck', 'username', $name, [['Auth-Type', ':=', 'Reject']]);
            }
        });
        App::audit($actor, $on ? 'user.block' : 'user.unblock', $name);
        return ['blocked' => $on];
    }

    public static function delete(string $name, string $actor): array
    {
        App::atomic(function () use ($name) {
            foreach (['radcheck', 'radreply', 'radusergroup', 'userinfo', 'userbillinfo'] as $t) {
                App::run("DELETE FROM $t WHERE username = ?", [$name]);
            }
        });
        App::audit($actor, 'user.delete', $name);
        return [];
    }

    // ---- groups ---------------------------------------------------------

    public static function groupNames(): array
    {
        return array_map('strval', array_column(App::all("SELECT DISTINCT groupname FROM (SELECT groupname FROM radgroupcheck UNION SELECT groupname FROM radgroupreply UNION SELECT groupname FROM radusergroup) g WHERE groupname <> '' ORDER BY groupname"), 'groupname'));
    }

    public static function groups(): array
    {
        $check = self::rows('radgroupcheck', 'groupname');
        $reply = self::rows('radgroupreply', 'groupname');
        $members = [];
        foreach (App::all('SELECT username, groupname FROM radusergroup ORDER BY username') as $r) {
            $members[mb_strtolower($r['groupname'])][] = $r['username'];
        }
        return ['rows' => array_map(function ($n) use ($check, $reply, $members) {
            $k = mb_strtolower($n);
            return ['name' => $n, 'members' => $members[$k] ?? []] + self::split($check[$k] ?? [], $reply[$k] ?? []);
        }, self::groupNames())];
    }

    public static function groupSave(?string $old, array $in, string $actor): array
    {
        $name = self::name($in['name'] ?? '', 'name');
        $taken = array_map('mb_strtolower', self::groupNames());
        if (($old === null || mb_strtolower($old) !== mb_strtolower($name)) && in_array(mb_strtolower($name), $taken, true)) {
            throw new ApiError('group.exists', 409, 'name');
        }
        [$check, $reply] = self::build($in);
        // A group exists only through its rows, so an empty one needs a neutral item.
        $check[] = ['User-Name', '=*', 'ANY'];
        App::atomic(function () use ($old, $name, $check, $reply) {
            foreach (['radgroupcheck', 'radgroupreply'] as $t) {
                App::run("DELETE FROM $t WHERE groupname = ?", [$old ?? $name]);
            }
            self::insert('radgroupcheck', 'groupname', $name, $check);
            self::insert('radgroupreply', 'groupname', $name, $reply);
            if ($old !== null && $old !== $name) {
                App::run('UPDATE radusergroup SET groupname = ? WHERE groupname = ?', [$name, $old]);
            }
        });
        App::audit($actor, $old === null ? 'group.create' : 'group.update', $name);
        return ['name' => $name];
    }

    public static function groupDelete(string $name, string $actor): array
    {
        App::atomic(function () use ($name) {
            foreach (['radgroupcheck', 'radgroupreply', 'radusergroup'] as $t) {
                App::run("DELETE FROM $t WHERE groupname = ?", [$name]);
            }
        });
        App::audit($actor, 'group.delete', $name);
        return [];
    }
}
