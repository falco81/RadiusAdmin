<?php
declare(strict_types=1);

namespace RadiusAdmin\Api;

use RadiusAdmin\{App, ApiError, Auth, Helper, Totp, Update};

/** Settings, operators, own account, audit trail and updates. */
final class Admin
{
    private const EDITABLE = [
        'default_lang' => '/^(en|cs)$/', 'online_hours' => '/^([1-9]|[1-9]\d|[1-6]\d\d|7[01]\d|720)$/', 'backup_enabled' => '/^[01]$/', 'backup_keep' => '/^([1-9]|[1-9]\d|[12]\d\d|3[0-5]\d|36[0-5])$/',
        'autoclose' => '/^[01]$/', 'keep_signins_days' => '/^\d{1,5}$/', 'keep_sessions_days' => '/^\d{1,5}$/', 'coa_port' => '/^\d{1,5}$/',
        'update_repo' => '#^([A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9._-]{1,100})?$#', 'update_branch' => '#^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$#', 'update_auto_check' => '/^[01]$/',
    ];

    public static function settings(): array
    {
        return array_intersect_key(App::settings(), self::EDITABLE);
    }

    public static function settingsSave(array $in, string $actor): array
    {
        $changed = [];
        foreach (array_intersect_key($in, self::EDITABLE) as $k => $v) {
            $v = trim((string) $v);
            if (!preg_match(self::EDITABLE[$k], $v) || str_contains($v, '..')) {
                throw new ApiError('setting.invalid', 400, $k);
            }
            if ($v !== App::setting($k)) {
                $changed[$k] = $v;
            }
        }
        foreach ($changed as $k => $v) {
            App::set($k, $v);
        }
        if (array_intersect(['update_repo', 'update_branch'], array_keys($changed))) {
            App::set('update_available', '');
        }
        if ($changed) {
            App::audit($actor, 'settings.update', implode(', ', array_keys($changed)));
        }
        return self::settings();
    }

    public static function operators(): array
    {
        return ['rows' => array_map(fn ($r) => ['id' => (int) $r['id'], 'username' => $r['username'], 'name' => trim($r['firstname'] . ' ' . $r['lastname']), 'email' => $r['email1'], 'role' => $r['role'], 'totp' => (bool) $r['totp_enabled'], 'last' => str_starts_with((string) $r['lastlogin'], '0000') ? null : $r['lastlogin']],
            App::all("SELECT o.id, o.username, o.firstname, o.lastname, o.email1, o.totp_enabled, o.lastlogin, COALESCE(p.role, 'viewer') role FROM operators o LEFT JOIN rd_operators p ON p.operator_id = o.id ORDER BY o.username"))];
    }

    private static function keepOneAdmin(int $except): void
    {
        if (!(int) App::value("SELECT COUNT(*) FROM operators o JOIN rd_operators p ON p.operator_id = o.id WHERE p.role = 'admin' AND o.id <> ?", [$except])) {
            throw new ApiError('operator.last_admin', 409, 'role');
        }
    }

    public static function operatorSave(?int $id, array $in, string $actor): array
    {
        $u = trim((string) ($in['username'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{1,31}$/', $u)) {
            throw new ApiError('name.invalid', 400, 'username');
        }
        if (App::value('SELECT 1 FROM operators WHERE username = ? AND id <> ?', [$u, $id ?? 0])) {
            throw new ApiError('user.exists', 409, 'username');
        }
        $role = ($in['role'] ?? '') === 'admin' ? 'admin' : 'viewer';
        [$first, $last] = array_pad(explode(' ', trim((string) ($in['name'] ?? '')), 2), 2, '');
        $mail = trim((string) ($in['email'] ?? ''));
        if (mb_strlen($first) > 32 || mb_strlen($last) > 32 || strlen($mail) > 32) {
            throw new ApiError('text.long', 400, 'name');
        }
        $pw = (string) ($in['password'] ?? '');
        if ($id === null) {
            if (strlen($pw) < 10) {
                throw new ApiError('password.length', 400, 'password');
            }
            App::run("INSERT INTO operators (username, password, firstname, lastname, title, department, company, phone1, phone2, email1, email2, messenger1, messenger2, notes, creationdate, creationby) VALUES (?, '!', ?, ?, '', '', '', '', '', ?, '', '', '', '', NOW(), ?)", [$u, $first, $last, $mail, $actor]);
            $id = (int) App::db()->lastInsertId();
            App::audit($actor, 'operator.create', $u);
        } else {
            if ($role !== 'admin') {
                self::keepOneAdmin($id);
            }
            App::run('UPDATE operators SET username = ?, firstname = ?, lastname = ?, email1 = ?, updatedate = NOW(), updateby = ? WHERE id = ?', [$u, $first, $last, $mail, $actor, $id]);
            if (!empty($in['reset_totp'])) {
                App::run('UPDATE operators SET totp_enabled = 0, totp_secret = NULL, totp_last_counter = NULL WHERE id = ?', [$id]);
            }
            App::audit($actor, 'operator.update', $u);
        }
        App::run('INSERT INTO rd_operators (operator_id, role) VALUES (?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)', [$id, $role]);
        if ($pw !== '') {
            Auth::setPassword($id, $pw);
        }
        return ['id' => $id];
    }

    public static function operatorDelete(int $id, array $me): array
    {
        if ($id === (int) $me['id']) {
            throw new ApiError('operator.self', 409);
        }
        self::keepOneAdmin($id);
        $u = App::value('SELECT username FROM operators WHERE id = ?', [$id]) ?? throw new ApiError('notfound', 404);
        foreach (['operators' => 'id', 'rd_operators' => 'operator_id', 'operators_acl' => 'operator_id'] as $t => $c) {
            if ($t !== 'operators_acl' || App::value("SHOW TABLES LIKE 'operators_acl'")) {
                App::run("DELETE FROM $t WHERE $c = ?", [$id]);
            }
        }
        App::audit($me['username'], 'operator.delete', (string) $u);
        return [];
    }

    public static function meSave(array $me, array $in): array
    {
        $id = (int) $me['id'];
        foreach (['lang' => ['en', 'cs'], 'theme' => ['light', 'dark', 'auto']] as $k => $allowed) {
            if (in_array($in[$k] ?? null, $allowed, true)) {
                App::run("INSERT INTO rd_operators (operator_id, role, $k) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE $k = VALUES($k)", [$id, $me['role'], $in[$k]]);
            }
        }
        if (isset($in['new_password'])) {
            self::confirm($me, $in);
            Auth::setPassword($id, (string) $in['new_password']);
            App::audit($me['username'], 'account.password');
        }
        return [];
    }

    private static function confirm(array $me, array $in): void
    {
        if (!password_verify((string) ($in['password'] ?? ''), (string) $me['password'])) {
            throw new ApiError('password.wrong', 400, 'password');
        }
    }

    public static function totpStart(array $me): array
    {
        $_SESSION['totp_new'] = Totp::secret();
        return ['secret' => $_SESSION['totp_new'], 'uri' => 'otpauth://totp/' . rawurlencode('RadiusAdmin:' . $me['username'] . '@' . ($_SERVER['HTTP_HOST'] ?? 'radius')) . '?secret=' . $_SESSION['totp_new'] . '&issuer=RadiusAdmin'];
    }

    public static function totpEnable(array $me, array $in): array
    {
        $c = Totp::verify((string) ($_SESSION['totp_new'] ?? ''), (string) ($in['code'] ?? ''), null);
        if (empty($_SESSION['totp_new']) || $c === null) {
            throw new ApiError('auth.totp_invalid', 400, 'code');
        }
        App::run('UPDATE operators SET totp_enabled = 1, totp_secret = ?, totp_last_counter = ? WHERE id = ?', [$_SESSION['totp_new'], $c, $me['id']]);
        unset($_SESSION['totp_new']);
        App::audit($me['username'], 'account.totp_on');
        return [];
    }

    public static function totpDisable(array $me, array $in): array
    {
        self::confirm($me, $in);
        App::run('UPDATE operators SET totp_enabled = 0, totp_secret = NULL, totp_last_counter = NULL WHERE id = ?', [$me['id']]);
        App::audit($me['username'], 'account.totp_off');
        return [];
    }

    public static function audit(array $q): array
    {
        $page = max(1, (int) ($q['page'] ?? 1));
        $n = (int) App::value('SELECT COUNT(*) FROM rd_audit');
        return ['rows' => App::all('SELECT at, actor, action, target, detail FROM rd_audit ORDER BY id DESC LIMIT 50 OFFSET ' . ($page - 1) * 50), 'total' => $n, 'page' => $page, 'pages' => max(1, (int) ceil($n / 50))];
    }

    public static function updates(): array
    {
        $a = json_decode(App::setting('update_available'), true);
        $new = Update::newer(is_array($a['releases'] ?? null) ? $a['releases'] : []);
        return ['version' => App::version(), 'repo' => App::setting('update_repo'), 'branch' => App::setting('update_branch'),
            'available' => $new[0] ?? null, 'releases' => $new, 'checked' => $a['checked'] ?? null];
    }

    public static function updateCheck(string $actor): array
    {
        Helper::call('update_check', [], 60);
        App::audit($actor, 'update.check');
        return self::updates();
    }

    public static function updateInstall(string $version, string $actor): array
    {
        App::audit($actor, 'update.install', $version);
        return Helper::call('update_install', ['version' => $version], 30);
    }
}
