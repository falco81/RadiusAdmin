<?php
declare(strict_types=1);

namespace RadiusAdmin;

use PDO;

/** Error that is safe to show; the UI translates "code". */
final class ApiError extends \RuntimeException
{
    public function __construct(public string $errorCode, public int $status = 400, public ?string $field = null, public mixed $detail = null)
    {
        parent::__construct($errorCode);
    }
}

/** Configuration, database handle and settings shared by web, helper and CLI. */
final class App
{
    public const CONFIG = '/etc/radiusadmin/config.json';
    public const STATE = '/var/lib/radiusadmin';
    public const DEFAULTS = [
        'default_lang' => 'en',
        'online_hours' => '24',
        'backup_enabled' => '1',
        'backup_keep' => '14',
        'autoclose' => '1',
        'keep_signins_days' => '0',
        'keep_sessions_days' => '0',
        'signin_source' => 'rd_signins',
        'coa_port' => '3799',
        'update_repo' => 'falco81/RadiusAdmin',
        'update_branch' => 'main',
        'update_auto_check' => '1',
        'update_available' => '',
    ];
    private static ?array $config = null;
    private static ?PDO $pdo = null;
    private static ?array $settings = null;

    public static function config(): array
    {
        if (self::$config === null) {
            $raw = @file_get_contents(self::CONFIG);
            $cfg = $raw === false ? null : json_decode($raw, true);
            if (!is_array($cfg) || !isset($cfg['db'])) {
                throw new ApiError('config.missing', 500);
            }
            self::$config = $cfg;
        }
        return self::$config;
    }

    public static function db(): PDO
    {
        if (self::$pdo === null) {
            $c = self::config()['db'];
            $dsn = !empty($c['socket']) ? "mysql:unix_socket={$c['socket']}" : "mysql:host={$c['host']};port=" . (int) ($c['port'] ?? 3306);
            try {
                self::$pdo = new PDO("$dsn;dbname={$c['name']};charset=utf8mb4", $c['user'], $c['password'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (\PDOException $e) {
                error_log('RadiusAdmin: database connection failed: ' . $e->getMessage());
                throw new ApiError('db.unavailable', 503);
            }
        }
        return self::$pdo;
    }

    public static function all(string $sql, array $args = []): array
    {
        $s = self::db()->prepare($sql);
        $s->execute($args);
        return $s->fetchAll();
    }

    public static function one(string $sql, array $args = []): ?array
    {
        return self::all($sql, $args)[0] ?? null;
    }

    public static function value(string $sql, array $args = []): mixed
    {
        $s = self::db()->prepare($sql);
        $s->execute($args);
        $v = $s->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function run(string $sql, array $args = []): int
    {
        $s = self::db()->prepare($sql);
        $s->execute($args);
        return $s->rowCount();
    }

    /** Runs $fn in a transaction, so FreeRADIUS never sees half of a change. */
    public static function atomic(callable $fn): mixed
    {
        self::db()->beginTransaction();
        try {
            $r = $fn();
            self::db()->commit();
            return $r;
        } catch (\Throwable $e) {
            if (self::db()->inTransaction()) {
                self::db()->rollBack();
            }
            throw $e;
        }
    }

    public static function settings(): array
    {
        if (self::$settings === null) {
            self::$settings = self::DEFAULTS;
            foreach (self::all('SELECT name, value FROM rd_settings') as $r) {
                self::$settings[$r['name']] = $r['value'];
            }
        }
        return self::$settings;
    }

    public static function setting(string $name): string
    {
        return (string) (self::settings()[$name] ?? '');
    }

    public static function set(string $name, string $value): void
    {
        self::run('INSERT INTO rd_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
        self::$settings = null;
    }

    public static function audit(string $actor, string $action, string $target = '', string $detail = ''): void
    {
        self::run('INSERT INTO rd_audit (at, actor, action, target, detail) VALUES (NOW(), ?, ?, ?, ?)', [$actor, $action, mb_substr($target, 0, 190), mb_substr($detail, 0, 500)]);
    }

    public static function version(): string
    {
        return trim((string) @file_get_contents(dirname(__DIR__, 2) . '/VERSION')) ?: '0.0.0';
    }
}

/** Client for the privileged helper. The web server itself never runs as root. */
final class Helper
{
    public const SOCKET = '/run/radiusadmin/helper.sock';

    /** @return resource */
    private static function open(string $op, array $args, int $timeout)
    {
        $s = @stream_socket_client('unix://' . self::SOCKET, $no, $err, 3);
        if (!$s) {
            throw new ApiError('helper.unavailable', 503);
        }
        stream_set_timeout($s, $timeout);
        fwrite($s, json_encode(['op' => $op, 'args' => $args], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        return $s;
    }

    private static function reply(mixed $line): array
    {
        $r = is_string($line) ? json_decode($line, true) : null;
        if (!is_array($r)) {
            throw new ApiError('helper.timeout', 504);
        }
        if (empty($r['ok'])) {
            throw new ApiError($r['error'] ?? 'helper.failed', 422, $r['field'] ?? null, $r['detail'] ?? null);
        }
        return $r['data'] ?? [];
    }

    public static function call(string $op, array $args = [], int $timeout = 60): array
    {
        $s = self::open($op, $args, $timeout);
        $line = stream_get_line($s, 64 * 1024 * 1024, "\n");
        fclose($s);
        return self::reply($line);
    }

    /** Same call, but a failure is reported as null instead of breaking the page. */
    public static function soft(string $op, array $args = [], int $timeout = 8): ?array
    {
        try {
            return self::call($op, $args, $timeout);
        } catch (ApiError) {
            return null;
        }
    }

    /** Sends a file produced by the helper straight to the browser. */
    public static function stream(string $op, array $args, string $name): never
    {
        $s = self::open($op, $args, 300);
        $info = self::reply(stream_get_line($s, 1024 * 1024, "\n"));
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (int) $info['size']);
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . '"');
        session_write_close();
        while (ob_get_level()) {
            ob_end_clean();
        }
        fpassthru($s);
        exit;
    }
}

/** FreeRADIUS escapes unsafe characters as =XX before they reach SQL. */
function radius_unescape(string $s): string
{
    for ($i = 0; $i < 4 && preg_match('/=[0-9A-F]{2}/', $s); $i++) {
        $s = preg_replace_callback('/=([0-9A-F]{2})/', fn ($m) => chr((int) hexdec($m[1])), $s);
    }
    return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-2');
}

/** Hides passwords that FreeRADIUS may write into its log as [user/password]. */
function mask_log(string $line): string
{
    $line = preg_replace('#\[([^\]/]*)/(?!<via)[^\]]*\]#', '[$1/•••]', $line);
    return preg_replace('/((?:secret|password)\s*[=:]\s*)\S.*/i', '$1•••', $line);
}

function like(string $q): string
{
    return '%' . addcslashes($q, '%_\\') . '%';
}
