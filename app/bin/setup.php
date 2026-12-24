<?php
/** RadiusAdmin setup tasks used by install.sh. Runs as root on the command line. */
declare(strict_types=1);

namespace RadiusAdmin;

define('RADIUSADMIN_LIB', true);
require __DIR__ . '/helper.php';
require dirname(__DIR__) . '/src/Auth.php';

const DEPLOY = __DIR__ . '/../../deploy/freeradius';
const FILES = ['sites-available/radiusadmin-clients' => 'radiusadmin-clients', 'sites-available/radiusadmin-control' => 'radiusadmin-control', 'policy.d/radiusadmin' => 'radiusadmin-policy'];
const LINKS = ['sites-enabled/radiusadmin-clients' => '../sites-available/radiusadmin-clients', 'sites-enabled/radiusadmin-control' => '../sites-available/radiusadmin-control'];
const MARK = "\t# RadiusAdmin";

function fail(string $m): never
{
    fwrite(STDERR, "ERROR: $m\n");
    exit(1);
}

/** Adds our two policies in front of "sql" in post-auth of the default site. */
function hook(string $text): ?string
{
    $out = [];
    $in = $reject = $a = $b = false;
    foreach (explode("\n", $text) as $l) {
        if (str_contains($l, MARK)) {
            continue;
        }
        $c = explode('#', $l)[0];
        if (preg_match('/^post-auth\s*\{/', $c)) {
            $in = true;
        }
        if ($in && preg_match('/^\s*Post-Auth-Type\s+REJECT\b/i', $c)) {
            $reject = true;
        }
        if ($in && preg_match('/^(\s*)-?sql\s*$/', $c, $m)) {
            if ($reject && !$b) {
                $out[] = $m[1] . 'radiusadmin_signin' . MARK;
                $b = true;
            } elseif (!$reject && !$a) {
                array_push($out, $m[1] . 'radiusadmin_reply' . MARK, $m[1] . 'radiusadmin_signin' . MARK);
                $a = true;
            }
        }
        if ($in && preg_match('/^\}/', $c)) {
            $in = false;
        }
        $out[] = $l;
    }
    return $a && $b ? implode("\n", $out) : null;
}

function unhook(string $text): string
{
    return implode("\n", array_filter(explode("\n", $text), fn ($l) => !str_contains($l, MARK)));
}

/** Installs or refreshes the FreeRADIUS integration. Restores everything if the check fails. */
function radius_apply(): void
{
    $sql = realpath(RADDB . '/mods-enabled/sql') ?: fail('The FreeRADIUS sql module is not enabled.');
    $site = realpath(RADDB . '/sites-enabled/default') ?: fail('The virtual server sites-enabled/default was not found.');
    if (!preg_match('/^\s*sql\s*\{/m', (string) file_get_contents($sql))) {
        fail('The SQL module instance must be called "sql".');
    }
    $odd = array_filter(array_column(App::all('SELECT nasname FROM nas'), 'nasname'), fn ($n) => !preg_match('#^(?:[0-9a-fA-F:]+|[\d.]+)$|^[\d.]+/\d+$#', $n));
    if ($odd) {
        fail('These access points are stored by host name, which live updates cannot use: ' . implode(', ', $odd) . '. Replace them by IP addresses in the "nas" table and run the installer again.');
    }
    $before = [];
    $changed = false;
    $write = function (string $f, string $c) use (&$before, &$changed) {
        $old = is_file($f) ? (string) file_get_contents($f) : null;
        if ($old === $c) {
            return;
        }
        $before[$f] = $old;
        $changed = true;
        if ($old === null) {
            file_put_contents($f, $c);
            chown($f, 'root');
            chgrp($f, (int) filegroup(RADDB . '/radiusd.conf'));
            chmod($f, 0640);
        } else {
            put($f, $c);
        }
    };
    $keep = App::STATE . '/original';
    if (!is_dir($keep)) {
        mkdir($keep, 0700, true);
        copy($sql, "$keep/sql");
        copy($site, "$keep/site-default");
    }
    foreach (FILES as $to => $from) {
        $write(RADDB . "/$to", (string) file_get_contents(DEPLOY . "/$from"));
    }
    $s = (string) file_get_contents($sql);
    $n = preg_replace('/^(\s*read_clients\s*=\s*)(?:yes|true|1)\b/m', '${1}no', $s);
    $write($sql, $n);
    $hooked = hook((string) file_get_contents($site));
    if ($hooked !== null) {
        $write($site, $hooked);
    } else {
        echo "WARNING: could not extend sites-available/default; sign-ins will show fewer details.\n";
    }
    $links = [];
    foreach (LINKS as $l => $t) {
        if (!is_link(RADDB . "/$l")) {
            symlink($t, RADDB . "/$l");
            $links[] = RADDB . "/$l";
            $changed = true;
        }
    }
    $undo = function () use (&$before, $links) {
        foreach ($links as $l) {
            unlink($l);
        }
        foreach ($before as $f => $c) {
            $c === null ? unlink($f) : put($f, $c);
        }
    };
    if ($changed) {
        $r = check_config();
        if (!$r['valid']) {
            $undo();
            fail("FreeRADIUS does not accept the new configuration. Nothing was changed.\n" . $r['output']);
        }
        try {
            restart();
        } catch (ApiError $e) {
            $undo();
            sh(['systemctl', 'restart', 'radiusd']);
            fail('FreeRADIUS did not start with the new configuration. The previous one was restored. ' . $e->detail);
        }
    }
    App::set('signin_source', $hooked !== null ? 'rd_signins' : 'radpostauth');
    echo $changed ? "FreeRADIUS integration installed, service restarted.\n" : "FreeRADIUS integration is up to date.\n";
}

function radius_revert(): void
{
    if ($sql = realpath(RADDB . '/mods-enabled/sql')) {
        put($sql, preg_replace('/^(\s*read_clients\s*=\s*)no\b/m', '${1}yes', (string) file_get_contents($sql)));
    }
    if ($site = realpath(RADDB . '/sites-enabled/default')) {
        put($site, unhook((string) file_get_contents($site)));
    }
    foreach ([...array_keys(LINKS), ...array_keys(FILES)] as $f) {
        @unlink(RADDB . "/$f");
    }
    $r = check_config();
    if (!$r['valid']) {
        fail("FreeRADIUS configuration is not valid after removal:\n" . $r['output']);
    }
    restart();
    echo "FreeRADIUS integration removed. Access points are read at start-up again.\n";
}

/** Database access is taken over from the FreeRADIUS SQL module. */
function db_config(): void
{
    if (is_file(App::CONFIG)) {
        echo 'Keeping ' . App::CONFIG . "\n";
        return;
    }
    $sql = realpath(RADDB . '/mods-enabled/sql') ?: fail('The FreeRADIUS sql module is not enabled.');
    if (conf($sql, 'dialect') !== 'mysql') {
        fail('Only MariaDB/MySQL databases are supported.');
    }
    $host = conf($sql, 'server') ?: 'localhost';
    $cfg = ['db' => ['host' => $host, 'port' => (int) (conf($sql, 'port') ?: 3306), 'socket' => $host === 'localhost' ? (getenv('RADIUSADMIN_DB_SOCKET') ?: '/var/lib/mysql/mysql.sock') : '', 'name' => conf($sql, 'radius_db') ?: 'radius', 'user' => conf($sql, 'login'), 'password' => conf($sql, 'password')]];
    file_put_contents(App::CONFIG, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    chmod(App::CONFIG, 0640);
    chgrp(App::CONFIG, 'apache');
    echo "Database access taken over from FreeRADIUS (user {$cfg['db']['user']}, database {$cfg['db']['name']}).\n";
}

function migrate(): void
{
    App::db()->exec('CREATE TABLE IF NOT EXISTS rd_migrations (name VARCHAR(120) NOT NULL PRIMARY KEY, at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $done = array_column(App::all('SELECT name FROM rd_migrations'), 'name');
    foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $f) {
        $n = basename($f);
        if (in_array($n, $done, true)) {
            continue;
        }
        // Statements end with ";" at the end of a line; migrations are written that way.
        foreach (preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', (string) file_get_contents($f))) as $q) {
            if (trim($q) !== '') {
                App::db()->exec($q);
            }
        }
        App::run('INSERT INTO rd_migrations (name, at) VALUES (?, NOW())', [$n]);
        echo "Database migration $n applied.\n";
    }
}

function ask(string $q, bool $hidden = false): string
{
    fwrite(STDERR, $q);
    if ($hidden) {
        shell_exec('stty -echo 2>/dev/null </dev/tty');
    }
    $r = rtrim((string) fgets(STDIN), "\r\n");
    if ($hidden) {
        shell_exec('stty echo 2>/dev/null </dev/tty');
        fwrite(STDERR, "\n");
    }
    return $r;
}

try {
    switch ($argv[1] ?? '') {
        case 'db-config':
            db_config();
            break;
        case 'db-check':
            // The FreeRADIUS account must be allowed to create the rd_ tables.
            App::db()->exec('CREATE TABLE IF NOT EXISTS rd_check (id INT)');
            App::db()->exec('ALTER TABLE rd_check ADD COLUMN IF NOT EXISTS b INT, ADD INDEX IF NOT EXISTS b (b)');
            App::db()->exec('DROP TABLE rd_check');
            break;
        case 'db-grant':
            $c = App::config()['db'];
            [$u, $h] = explode('@', (string) App::value('SELECT CURRENT_USER()'), 2);
            echo 'GRANT ALL PRIVILEGES ON `' . str_replace('`', '``', $c['name']) . '`.* TO ' . App::db()->quote($u) . '@' . App::db()->quote($h) . ";\n";
            break;
        case 'migrate':
            migrate();
            break;
        case 'radius-apply':
            radius_apply();
            break;
        case 'radius-revert':
            radius_revert();
            break;
        case 'reset-password':
            $u = $argv[2] ?? '';
            $id = App::value('SELECT id FROM operators WHERE username = ?', [$u]) ?? fail("Operator \"$u\" does not exist. Operators: " . implode(', ', array_column(App::all('SELECT username FROM operators'), 'username')));
            $p = ask("New password for $u (at least 10 characters): ", true);
            if (strlen($p) < 10 || strlen($p) > 72 || $p !== ask('Repeat the password: ', true)) {
                fail('The passwords differ or the length is not 10 to 72 characters.');
            }
            App::run("UPDATE operators SET password = ?, auth_source = 'local', totp_enabled = 0, totp_secret = NULL, totp_last_counter = NULL WHERE id = ?", [password_hash($p, PASSWORD_BCRYPT), $id]);
            App::run("INSERT INTO rd_operators (operator_id, role) VALUES (?, 'admin') ON DUPLICATE KEY UPDATE role = 'admin'", [$id]);
            App::audit('console', 'account.password', $u);
            echo "Password changed. $u is an administrator, two-step sign-in is off.\n";
            break;
        case 'restore':
            $f = realpath($argv[2] ?? '') ?: fail('File not found.');
            $d = Update::temp();
            try {
                [$code, , $err] = sh(['tar', '-xzf', $f, '-C', $d, 'database.sql'], '', 600);
                if ($code !== 0) {
                    fail("Not a RadiusAdmin backup: $err");
                }
                echo 'Safety copy of the current state: ' . op_backup_create([])['name'] . "\n";
                $c = App::config()['db'];
                file_put_contents("$d/my.cnf", "[client]\nuser=\"" . addcslashes($c['user'], '\\"') . "\"\npassword=\"" . addcslashes($c['password'], '\\"') . "\"\n" . (!empty($c['socket']) ? "socket={$c['socket']}\n" : "host={$c['host']}\nport={$c['port']}\n"));
                sh(['systemctl', 'stop', 'radiusd']);
                passthru('mariadb ' . escapeshellarg("--defaults-extra-file=$d/my.cnf") . ' ' . escapeshellarg($c['name']) . ' < ' . escapeshellarg("$d/database.sql"), $code);
                sh(['systemctl', 'start', 'radiusd']);
                if ($code !== 0) {
                    fail('The database import failed. Restore the safety copy above.');
                }
                echo "Database restored. The configuration from that time is in config.tar inside the backup and was not changed.\n";
            } finally {
                Update::wipe($d);
            }
            break;
        default:
            fail('unknown task');
    }
} catch (ApiError $e) {
    fail($e->errorCode . ($e->detail ? ': ' . (is_string($e->detail) ? $e->detail : json_encode($e->detail)) : ''));
} catch (\Throwable $e) {
    fail($e->getMessage());
}
