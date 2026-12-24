<?php
declare(strict_types=1);

namespace RadiusAdmin;

/** Operator sessions. Accounts live in the existing "operators" table. */
final class Auth
{
    private const IDLE = 8 * 3600;
    private static ?array $me = null;

    public static function start(): void
    {
        session_name('radiusadmin');
        session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => ($_SERVER['HTTPS'] ?? '') === 'on']);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE);
        session_start();
        if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > self::IDLE) {
            session_unset();
        }
        $_SESSION['seen'] = time();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    }

    public static function csrf(): string
    {
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            throw new ApiError('auth.csrf', 419);
        }
    }

    private static function load(int $id): ?array
    {
        return App::one('SELECT o.id, o.username, o.password, o.firstname, o.lastname, o.email1 AS email, o.totp_enabled, o.totp_secret, o.totp_last_counter, '
            . "COALESCE(p.role, 'viewer') AS role, p.lang, p.theme FROM operators o LEFT JOIN rd_operators p ON p.operator_id = o.id WHERE o.id = ?", [$id]);
    }

    public static function me(): ?array
    {
        if (self::$me === null && !empty($_SESSION['uid'])) {
            $row = self::load((int) $_SESSION['uid']);
            // A changed password signs out every other session.
            if ($row && hash_equals((string) ($_SESSION['stamp'] ?? ''), self::stamp($row))) {
                self::$me = $row;
            } else {
                unset($_SESSION['uid']);
            }
        }
        return self::$me;
    }

    private static function stamp(array $row): string
    {
        return hash('sha256', $row['id'] . '|' . $row['password']);
    }

    public static function publicMe(array $m): array
    {
        return ['id' => (int) $m['id'], 'username' => $m['username'], 'name' => trim($m['firstname'] . ' ' . $m['lastname']), 'email' => $m['email'],
            'role' => $m['role'], 'lang' => $m['lang'], 'theme' => $m['theme'], 'totp' => (bool) $m['totp_enabled']];
    }

    public static function need(bool $admin = false): array
    {
        $me = self::me() ?? throw new ApiError('auth.required', 401);
        if ($admin && $me['role'] !== 'admin') {
            throw new ApiError('auth.forbidden', 403);
        }
        return $me;
    }

    private static function throttle(string $user): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        App::run('DELETE FROM rd_login_failures WHERE at < NOW() - INTERVAL 15 MINUTE');
        $n = (int) App::value('SELECT GREATEST((SELECT COUNT(*) FROM rd_login_failures WHERE ip = ?), (SELECT COUNT(*) FROM rd_login_failures WHERE username = ?) - 10)', [$ip, $user]);
        if ($n >= 8) {
            throw new ApiError('auth.throttled', 429);
        }
    }

    private static function failed(string $user, string $code): never
    {
        App::run('INSERT INTO rd_login_failures (at, ip, username) VALUES (NOW(), ?, ?)', [$_SERVER['REMOTE_ADDR'] ?? '', mb_substr($user, 0, 64)]);
        error_log('RadiusAdmin: failed operator login from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        throw new ApiError($code, 401);
    }

    public static function login(string $user, string $password): array
    {
        self::throttle($user);
        $rows = App::all("SELECT id, password FROM operators WHERE username = ? AND COALESCE(auth_source, 'local') = 'local' LIMIT 2", [$user]);
        $hash = count($rows) === 1 ? (string) $rows[0]['password'] : '$2y$10$0000000000000000000000000000000000000000000000000000.';
        $ok = str_starts_with($hash, '$') ? password_verify($password, $hash)
            : ($hash !== '' && (hash_equals($hash, $password) || (strlen($hash) === 32 && hash_equals($hash, md5($password)))));
        if (count($rows) !== 1 || !$ok || $password === '') {
            self::failed($user, 'auth.invalid');
        }
        $id = (int) $rows[0]['id'];
        if (!str_starts_with($hash, '$') || password_needs_rehash($hash, PASSWORD_BCRYPT)) {
            App::run('UPDATE operators SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_BCRYPT), $id]);
        }
        $row = self::load($id);
        if ($row['totp_enabled'] && $row['totp_secret']) {
            $_SESSION['pending'] = $id;
            return ['totp' => true];
        }
        return self::enter($row);
    }

    public static function totp(string $code): array
    {
        $id = (int) ($_SESSION['pending'] ?? 0);
        $row = $id ? self::load($id) : null;
        if (!$row) {
            throw new ApiError('auth.required', 401);
        }
        self::throttle($row['username']);
        $counter = Totp::verify((string) $row['totp_secret'], $code, $row['totp_last_counter'] === null ? null : (int) $row['totp_last_counter']);
        if ($counter === null) {
            self::failed($row['username'], 'auth.totp_invalid');
        }
        App::run('UPDATE operators SET totp_last_counter = ? WHERE id = ?', [$counter, $id]);
        return self::enter($row);
    }

    private static function enter(array $row): array
    {
        session_regenerate_id(true);
        unset($_SESSION['pending']);
        $_SESSION['uid'] = (int) $row['id'];
        $_SESSION['stamp'] = self::stamp($row);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        App::run('DELETE FROM rd_login_failures WHERE username = ?', [$row['username']]);
        App::run('UPDATE operators SET lastlogin = NOW() WHERE id = ?', [$row['id']]);
        App::audit($row['username'], 'login', '', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return ['me' => self::publicMe($row), 'csrf' => self::csrf()];
    }

    public static function setPassword(int $id, string $new): void
    {
        if (strlen($new) < 10 || strlen($new) > 72) {
            throw new ApiError('password.length', 400, 'password');
        }
        App::run('UPDATE operators SET password = ?, updatedate = NOW() WHERE id = ?', [password_hash($new, PASSWORD_BCRYPT), $id]);
        if ((int) ($_SESSION['uid'] ?? 0) === $id) {
            $_SESSION['stamp'] = self::stamp(self::load($id));
        }
    }

    public static function logout(): void
    {
        session_unset();
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}
