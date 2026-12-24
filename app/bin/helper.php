<?php
/**
 * RadiusAdmin privileged helper.
 *
 * systemd starts one instance per connection to /run/radiusadmin/helper.sock
 * (group apache only). It reads one JSON request, runs one operation from the
 * fixed list below and writes one JSON line. No operation takes a command.
 */
declare(strict_types=1);

namespace RadiusAdmin;

require dirname(__DIR__) . '/src/Core.php';
require dirname(__DIR__) . '/src/Update.php';

if (preg_match('#zoneinfo/(.+)$#', (string) @readlink('/etc/localtime'), $m)) {
    @date_default_timezone_set($m[1]);
}
umask(077);

const RADDB = '/etc/raddb';
const RADLOG = '/var/log/radius/radius.log';
const SOCK = '/var/run/radiusd/radiusadmin.sock';
const BACKUPS = App::STATE . '/backups';

function sh(array $cmd, string $in = '', int $limit = 60): array
{
    return Update::exec($cmd, $in, null, $limit);
}

function radmin(string $cmd): string
{
    [$code, $out, $err] = sh(['radmin', '-f', SOCK, '-e', $cmd], '', 5);
    if ($code !== 0) {
        throw new ApiError('radius.control', 503, null, trim($err));
    }
    return $out;
}

/** Value of "name = value" from a FreeRADIUS file, without comments and quotes. */
function conf(string $file, string $name): string
{
    return preg_match('/^\s*' . preg_quote($name, '/') . '\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^#\s]+))/m', (string) @file_get_contents($file), $m) ? (isset($m[2]) ? $m[2] : stripslashes($m[1])) : '';
}

function check_config(): array
{
    [$code, $out, $err] = sh(['radiusd', '-C', '-l', 'stdout'], '', 60);
    if ($code === 0) {
        return ['valid' => true, 'output' => ''];
    }
    $lines = array_values(array_filter(explode("\n", $out . "\n" . $err), fn ($l) => trim($l) !== '' && !preg_match('/: (?:Info|Debug|Warning): |^\s*!!/', $l)));
    if (!$lines) {
        [, $out, $err] = sh(['radiusd', '-XC'], '', 60);
        $lines = array_values(array_filter(explode("\n", $out . "\n" . $err), fn ($l) => trim($l) !== ''));
    }
    return ['valid' => false, 'output' => implode("\n", array_map(fn ($l) => mask_log(preg_replace('/^\w{3} \w{3}\s+\d+ [\d:]+ \d{4} : /', '', $l)), array_slice($lines, -12)))];
}

function restart(): void
{
    [$code, , $err] = sh(['systemctl', 'restart', 'radiusd'], '', 60);
    usleep(400000);
    [, $state] = sh(['systemctl', 'is-active', 'radiusd']);
    if ($code !== 0 || trim($state) !== 'active') {
        throw new ApiError('radius.restart', 500, null, trim($err));
    }
}

/** Overwrites a file in place, keeping owner and mode. */
function put(string $file, string $content): void
{
    $s = stat($file);
    $tmp = "$file.radiusadmin-tmp";
    if (file_put_contents($tmp, $content) !== strlen($content)) {
        throw new ApiError('file.write', 500);
    }
    chown($tmp, $s['uid']);
    chgrp($tmp, $s['gid']);
    chmod($tmp, $s['mode'] & 07777);
    rename($tmp, $file);
}

/** Changes files, checks the whole configuration, restarts; undoes everything on failure. */
function apply_files(array $files): void
{
    $old = [];
    foreach ($files as $f => $c) {
        $old[$f] = (string) file_get_contents($f);
    }
    $undo = function () use ($old) {
        foreach ($old as $f => $c) {
            put($f, $c);
        }
    };
    $keep = App::STATE . '/file-history/' . date('Ymd-His') . '-' . bin2hex(random_bytes(2));
    mkdir($keep, 0700, true);
    foreach ($files as $f => $c) {
        file_put_contents("$keep/" . str_replace('/', '_', ltrim($f, '/')), $old[$f]);
        put($f, $c);
    }
    $r = check_config();
    if (!$r['valid']) {
        $undo();
        throw new ApiError('config.invalid', 422, null, $r['output']);
    }
    try {
        restart();
    } catch (ApiError $e) {
        $undo();
        sh(['systemctl', 'restart', 'radiusd']);
        throw $e;
    }
}

/** Resolves an editable file and refuses anything outside the allowed places. */
function conf_path(string $rel): string
{
    $p = realpath(RADDB . '/' . $rel);
    if (!$p || !in_array($rel, array_column(op_files([])['rows'], 'path'), true) || !str_starts_with($p, RADDB . '/')) {
        throw new ApiError('file.unknown', 404);
    }
    return $p;
}

function op_files(array $a): array
{
    $rows = [];
    $add = function (string $rel, string $group) use (&$rows) {
        $f = RADDB . "/$rel";
        if (is_file($f) && !preg_match('/\.(rpmnew|rpmsave|bak|orig)$|~$|radiusadmin-tmp$/', $rel)) {
            $rows[] = ['path' => $rel, 'group' => $group, 'readonly' => str_contains($rel, 'radiusadmin'), 'size' => filesize($f), 'modified' => date('Y-m-d H:i:s', (int) filemtime($f))];
        }
    };
    foreach (['radiusd.conf', 'clients.conf', 'proxy.conf', 'dictionary'] as $f) {
        $add($f, 'main');
    }
    foreach (['sites', 'mods'] as $g) {
        foreach (glob(RADDB . "/$g-enabled/*") ?: [] as $f) {
            $r = realpath($f);
            if ($r && str_starts_with($r, RADDB . "/$g-available/")) {
                $add(substr($r, strlen(RADDB) + 1), $g);
            }
        }
    }
    foreach (glob(RADDB . '/policy.d/*') ?: [] as $f) {
        $add('policy.d/' . basename($f), 'policy');
    }
    foreach (['mods-config/files/authorize', 'mods-config/files/accounting', 'mods-config/preprocess/huntgroups', 'mods-config/preprocess/hints'] as $f) {
        $add($f, 'data');
    }
    return ['rows' => $rows];
}

function op_file_read(array $a): array
{
    $c = (string) file_get_contents(conf_path($a['path']));
    return ['path' => $a['path'], 'content' => mb_check_encoding($c, 'UTF-8') ? $c : mb_convert_encoding($c, 'UTF-8', 'ISO-8859-1'), 'hash' => hash('sha256', $c), 'readonly' => str_contains($a['path'], 'radiusadmin')];
}

function op_file_write(array $a): array
{
    $f = conf_path($a['path']);
    if (str_contains($a['path'], 'radiusadmin')) {
        throw new ApiError('file.readonly', 403);
    }
    if (strlen($a['content']) > 1024 * 1024) {
        throw new ApiError('text.long');
    }
    $old = (string) file_get_contents($f);
    if (!hash_equals(hash('sha256', $old), $a['hash'])) {
        throw new ApiError('file.conflict', 409);
    }
    $new = str_replace("\r\n", "\n", $a['content']);
    // The web UI must not be a way to run FreeRADIUS as another user.
    if ($a['path'] === 'radiusd.conf' && preg_match_all('/^\s*(?:user|group)\s*=.*$/m', $old, $x) !== preg_match_all('/^\s*(?:user|group)\s*=.*$/m', $new, $y) || (isset($x, $y) && array_map('trim', $x[0]) !== array_map('trim', $y[0]))) {
        throw new ApiError('file.user', 403);
    }
    apply_files([$f => $new]);
    return op_file_read($a);
}

function op_status(array $a): array
{
    [, $o] = sh(['systemctl', 'show', 'radiusd', '-p', 'ActiveState', '-p', 'ActiveEnterTimestamp', '--timestamp=unix']);
    preg_match('/ActiveState=(\w+)/', $o, $s);
    preg_match('/ActiveEnterTimestamp=@?(\d+)/', $o, $t);
    [, $v] = sh(['radiusd', '-v']);
    preg_match('/Version ([\d.]+)/', $v, $ver);
    $r = ['radius' => ['active' => ($s[1] ?? '') === 'active', 'since' => isset($t[1]) ? date('Y-m-d H:i:s', (int) $t[1]) : null, 'version' => $ver[1] ?? '', 'live' => false, 'stats' => null], 'services' => []];
    try {
        preg_match_all('/^(\w+)\s+(\d+)$/m', radmin('stats client auth'), $m, PREG_SET_ORDER);
        $r['radius']['stats'] = array_column(array_map(fn ($x) => [$x[1], (int) $x[2]], $m), 1, 0);
        $r['radius']['live'] = true;
    } catch (ApiError) {
    }
    foreach (['mariadb', 'httpd', 'php-fpm', 'rsyslog', 'iptables'] as $u) {
        [, $st] = sh(['systemctl', 'is-active', $u]);
        $r['services'][] = ['name' => $u, 'active' => trim($st) === 'active'];
    }
    $r['disk'] = ['free' => (int) disk_free_space('/var'), 'total' => (int) disk_total_space('/var')];
    $r['os'] = trim((string) @file_get_contents('/etc/redhat-release'));
    $r['certificate'] = op_certs([])['server'] ?? null;
    $b = op_backups([])['rows'];
    $r['backup'] = $b[0]['at'] ?? null;
    return $r;
}

function op_restart(array $a): array
{
    $r = check_config();
    if (!$r['valid']) {
        throw new ApiError('config.invalid', 422, null, $r['output']);
    }
    restart();
    return [];
}

function op_check(array $a): array
{
    return check_config();
}

/** Makes the running server forget cached clients, so the next packet reads the database. */
function op_clients_flush(array $a): array
{
    $n = 0;
    foreach (explode("\n", radmin('show client list')) as $l) {
        $ip = trim($l);
        if ($ip !== '' && !str_contains($ip, '/') && filter_var($ip, FILTER_VALIDATE_IP)) {
            // Clients from clients.conf refuse this on purpose; that is fine.
            [$code] = sh(['radmin', '-f', SOCK, '-e', "del client ipaddr $ip"], '', 5);
            $n += $code === 0 ? 1 : 0;
        }
    }
    return ['flushed' => $n];
}

function tail(string $file, int $bytes): array
{
    $f = @fopen($file, 'r');
    if (!$f) {
        return [];
    }
    $size = (int) fstat($f)['size'];
    fseek($f, max(0, $size - $bytes));
    $lines = explode("\n", rtrim((string) stream_get_contents($f)));
    if ($size > $bytes) {
        array_shift($lines);
    }
    return $lines === [''] ? [] : $lines;
}

function op_log(array $a): array
{
    $lines = array_slice(tail(RADLOG, 512 * 1024), -min(2000, max(10, (int) ($a['lines'] ?? 300))));
    return ['lines' => array_map(fn ($l) => mask_log(mb_check_encoding($l, 'UTF-8') ? $l : mb_convert_encoding($l, 'UTF-8', 'ISO-8859-1')), $lines)];
}

function op_unknown_clients(array $a): array
{
    $seen = [];
    foreach (tail(RADLOG, 1024 * 1024) as $l) {
        if (preg_match('/^(\w{3} \w{3}\s+\d+ [\d:]+ \d{4}) : Error: Ignoring request to .* from unknown client ([0-9a-fA-F.:]+) port/', $l, $m) && ($t = strtotime($m[1])) && $t > time() - 86400) {
            $seen[$m[2]] = ['ip' => $m[2], 'last' => date('Y-m-d H:i:s', $t), 'count' => ($seen[$m[2]]['count'] ?? 0) + 1];
        }
    }
    return ['rows' => array_values($seen)];
}

function op_logging(array $a): array
{
    $o = [];
    foreach (['auth', 'auth_badpass', 'auth_goodpass'] as $k) {
        $o[$k] = conf(RADDB . '/radiusd.conf', $k) === 'yes';
    }
    return $o;
}

function op_logging_set(array $a): array
{
    $c = (string) file_get_contents(RADDB . '/radiusd.conf');
    foreach (['auth', 'auth_badpass', 'auth_goodpass'] as $k) {
        if (array_key_exists($k, $a)) {
            $c = preg_replace('/^(\s*' . $k . '\s*=\s*)(yes|no)\b/m', '${1}' . ($a[$k] ? 'yes' : 'no'), $c);
        }
    }
    apply_files([RADDB . '/radiusd.conf' => $c]);
    return op_logging([]);
}

function cert_paths(): array
{
    $eap = RADDB . '/mods-available/eap';
    $dir = conf(RADDB . '/radiusd.conf', 'certdir') ?: '${confdir}/certs';
    $fix = fn ($p) => strtr($p, ['${certdir}' => strtr($dir, ['${confdir}' => RADDB, '${raddbdir}' => RADDB]), '${cadir}' => strtr($dir, ['${confdir}' => RADDB, '${raddbdir}' => RADDB]), '${confdir}' => RADDB, '${raddbdir}' => RADDB]);
    return ['certificate' => $fix(conf($eap, 'certificate_file')), 'key' => $fix(conf($eap, 'private_key_file')), 'ca' => $fix(conf($eap, 'ca_file')), 'password' => conf($eap, 'private_key_password')];
}

function cert_info(string $pem): ?array
{
    $c = @openssl_x509_parse($pem);
    if (!$c) {
        return null;
    }
    $dn = fn ($x) => is_array($x['CN'] ?? '') ? end($x['CN']) : ($x['CN'] ?? ($x['O'] ?? ''));
    return ['subject' => $dn($c['subject']), 'issuer' => $dn($c['issuer']), 'from' => date('Y-m-d H:i:s', $c['validFrom_time_t']), 'to' => date('Y-m-d H:i:s', $c['validTo_time_t']),
        'days' => (int) floor(($c['validTo_time_t'] - time()) / 86400), 'sans' => $c['extensions']['subjectAltName'] ?? '', 'fingerprint' => strtoupper(implode(':', str_split((string) openssl_x509_fingerprint($pem, 'sha256'), 2)))];
}

/** Certificates in a PEM text, by fingerprint; anything else in it (keys, comments) is left out. */
function pem_certs(string $text): array
{
    preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $text, $m);
    $o = [];
    foreach ($m[0] as $pem) {
        $i = cert_info($pem) ?? throw new ApiError('cert.invalid', 400, 'ca');
        $o[$i['fingerprint']] = $i + ['pem' => $pem];
    }
    return $o;
}

function op_certs(array $a): array
{
    $p = cert_paths();
    $o = [];
    foreach (['server' => 'certificate', 'ca' => 'ca'] as $k => $f) {
        $i = $p[$f] !== '' ? cert_info((string) @file_get_contents($p[$f])) : null;
        $o[$k] = $i ? $i + ['file' => $p[$f]] : null;
    }
    // Every authority in the file may issue client certificates, not only the first one.
    try {
        $o['cas'] = array_values(array_map(fn ($i) => array_diff_key($i, ['pem' => 1]), pem_certs($p['ca'] !== '' ? (string) @file_get_contents($p['ca']) : '')));
    } catch (ApiError) {
        $o['cas'] = $o['ca'] ? [$o['ca']] : [];
    }
    $o['tls_min'] = conf(RADDB . '/mods-available/eap', 'tls_min_version');
    $o['tls_max'] = conf(RADDB . '/mods-available/eap', 'tls_max_version');
    return $o;
}

function op_cert_install(array $a): array
{
    $p = cert_paths();
    $files = [];
    if (($a['certificate'] ?? '') !== '' || ($a['key'] ?? '') !== '') {
        if (!cert_info($a['certificate'] ?? '')) {
            throw new ApiError('cert.invalid', 400, 'certificate');
        }
        $key = @openssl_pkey_get_private($a['key'] ?? '', $a['passphrase'] ?? '') ?: @openssl_pkey_get_private($a['key'] ?? '', $p['password']);
        if (!$key) {
            throw new ApiError('cert.key', 400, 'key');
        }
        if (!openssl_x509_check_private_key($a['certificate'], $key)) {
            throw new ApiError('cert.mismatch', 400, 'key');
        }
        if (openssl_x509_parse($a['certificate'])['validTo_time_t'] < time()) {
            throw new ApiError('cert.expired', 400, 'certificate');
        }
        // Stored with the passphrase FreeRADIUS is already configured to use.
        openssl_pkey_export($key, $pem, $p['password'] !== '' ? $p['password'] : null, ['encrypt_key_cipher' => OPENSSL_CIPHER_AES_256_CBC]);
        $files[$p['certificate']] = rtrim($a['certificate']) . "\n";
        // Certificate and key may share one file.
        $files[$p['key']] = ($p['key'] === $p['certificate'] ? $files[$p['certificate']] : '') . $pem;
    }
    if (($a['ca'] ?? '') !== '') {
        $new = pem_certs($a['ca']);
        if (!$new) {
            throw new ApiError('cert.invalid', 400, 'ca');
        }
        foreach ($new as $i) {
            if (str_contains((string) (openssl_x509_parse($i['pem'])['extensions']['basicConstraints'] ?? ''), 'CA:FALSE')) {
                throw new ApiError('cert.not_ca', 400, 'ca');
            }
            if ($i['days'] < 0) {
                throw new ApiError('cert.expired', 400, 'ca');
            }
        }
        $cas = ($a['ca_mode'] ?? '') === 'add' ? pem_certs((string) @file_get_contents($p['ca'])) + $new : $new;
    } elseif (($a['ca_remove'] ?? '') !== '') {
        $cas = pem_certs((string) @file_get_contents($p['ca']));
        if (!isset($cas[$a['ca_remove']])) {
            throw new ApiError('notfound', 404);
        }
        unset($cas[$a['ca_remove']]);
        if (!$cas) {
            throw new ApiError('cert.last_ca', 409);
        }
    }
    if (isset($cas)) {
        $files[$p['ca']] = implode("\n", array_column($cas, 'pem')) . "\n";
    }
    foreach ($files as $f => $c) {
        if (!is_file($f)) {
            throw new ApiError('file.unknown', 404, null, $f);
        }
    }
    if (!$files) {
        throw new ApiError('cert.invalid', 400, 'certificate');
    }
    apply_files($files);
    return op_certs([]);
}

function radius_value(string $s): string
{
    return '"' . addcslashes($s, "\\\"\n\r") . '"';
}

function op_auth_test(array $a): array
{
    if (!preg_match('/client\s+\S+\s*\{[^{}]*?ipaddr\s*=\s*127\.0\.0\.1\b.*?^\s*secret\s*=\s*("?)([^"\s#]+)\1/ms', (string) file_get_contents(RADDB . '/clients.conf'), $m)) {
        throw new ApiError('test.no_localhost');
    }
    $sec = tempnam('/tmp', 'rd');
    file_put_contents($sec, $m[2] . "\n");
    $t = microtime(true);
    [$code, $out, $err] = sh(['radclient', '-x', '-t', '3', '-r', '1', '-S', $sec, '127.0.0.1:1812', 'auth'], 'User-Name = ' . radius_value($a['user']) . "\nUser-Password = " . radius_value($a['password']) . "\nNAS-Port-Type = Virtual\n", 10);
    unlink($sec);
    $ok = str_contains($out, 'Received Access-Accept');
    $reply = preg_match('/Received Access-.*?\n(.*)/s', $out, $r) ? array_values(array_filter(array_map('trim', explode("\n", $r[1])), fn ($l) => preg_match('/^[A-Z][\w-]+(?::\d+)? = /', $l) && !str_starts_with($l, 'Message-Auth'))) : [];
    return ['accepted' => $ok, 'answered' => str_contains($out, 'Received Access-'), 'ms' => (int) round((microtime(true) - $t) * 1000), 'reply' => $reply];
}

function op_disconnect(array $a): array
{
    if (!filter_var($a['ip'], FILTER_VALIDATE_IP) || $a['port'] < 1 || $a['port'] > 65535) {
        throw new ApiError('nas.address');
    }
    $sec = tempnam('/tmp', 'rd');
    file_put_contents($sec, $a['secret'] . "\n");
    $host = str_contains($a['ip'], ':') ? "[{$a['ip']}]" : $a['ip'];
    [, $out] = sh(['radclient', '-x', '-t', '2', '-r', '2', '-S', $sec, "$host:{$a['port']}", 'disconnect'],
        'User-Name = ' . radius_value($a['user']) . "\nCalling-Station-Id = " . radius_value($a['mac']) . "\nAcct-Session-Id = " . radius_value($a['session']) . "\n", 12);
    unlink($sec);
    return ['result' => str_contains($out, 'Received Disconnect-ACK') ? 'done' : (str_contains($out, 'Received Disconnect-NAK') ? 'refused' : 'silent')];
}

function backup_path(string $name): string
{
    if (!preg_match('/^radius-\d{8}-\d{6}\.tar\.gz$/', $name) || !is_file(BACKUPS . "/$name")) {
        throw new ApiError('notfound', 404);
    }
    return BACKUPS . "/$name";
}

function op_backups(array $a): array
{
    $rows = [];
    foreach (array_reverse(glob(BACKUPS . '/radius-*.tar.gz') ?: []) as $f) {
        $rows[] = ['name' => basename($f), 'size' => filesize($f), 'at' => date('Y-m-d H:i:s', (int) filemtime($f))];
    }
    return ['rows' => $rows];
}

/** Database dump plus /etc/raddb and the EAP certificates in one archive. */
function op_backup_create(array $a): array
{
    @mkdir(BACKUPS, 0700, true);
    $d = Update::temp();
    try {
        $c = App::config()['db'];
        file_put_contents("$d/my.cnf", "[client]\nuser=\"" . addcslashes($c['user'], '\\"') . "\"\npassword=\"" . addcslashes($c['password'], '\\"') . "\"\n" . (!empty($c['socket']) ? "socket={$c['socket']}\n" : "host={$c['host']}\nport=" . (int) ($c['port'] ?? 3306) . "\n"));
        mkdir("$d/b");
        [$code, , $err] = sh(['mariadb-dump', "--defaults-extra-file=$d/my.cnf", '--single-transaction', '--skip-lock-tables', '--no-tablespaces', "--result-file=$d/b/database.sql", $c['name']], '', 600);
        if ($code !== 0 || !str_contains((string) shell_exec('tail -c 200 ' . escapeshellarg("$d/b/database.sql")), 'Dump completed')) {
            throw new ApiError('backup.dump', 500, null, trim($err));
        }
        $paths = array_filter(cert_paths(), fn ($p, $k) => $k !== 'password' && is_file($p), ARRAY_FILTER_USE_BOTH);
        $extra = array_values(array_unique(array_map(fn ($p) => ltrim($p, '/'), $paths)));
        [$code, , $err] = sh(['tar', '-chf', "$d/b/config.tar", '--ignore-failed-read', '-C', '/', 'etc/raddb', 'etc/radiusadmin', ...$extra]);
        if ($code > 1) {
            throw new ApiError('backup.config', 500, null, trim($err));
        }
        $name = 'radius-' . date('Ymd-His') . '.tar.gz';
        [$code, , $err] = sh(['tar', '-czf', BACKUPS . "/$name.part", '-C', "$d/b", 'database.sql', 'config.tar'], '', 600);
        if ($code !== 0) {
            @unlink(BACKUPS . "/$name.part");
            throw new ApiError('backup.write', 500, null, trim($err));
        }
        rename(BACKUPS . "/$name.part", BACKUPS . "/$name");
    } finally {
        Update::wipe($d);
    }
    return ['name' => $name];
}

function op_backup_delete(array $a): array
{
    unlink(backup_path($a['name']));
    return [];
}

function op_update_check(array $a): array
{
    return ['newer' => count(Update::check())];
}

function op_update_install(array $a): array
{
    if (!preg_match('/^\d+\.\d+\.\d+$/D', (string) ($a['version'] ?? ''))) {
        throw new ApiError('update.unknown');
    }
    $cur = json_decode((string) @file_get_contents(Update::STATUS), true);
    [, $st] = sh(['systemctl', 'is-active', 'radiusadmin-update']);
    if (($cur['state'] ?? '') === 'running' && in_array(trim($st), ['active', 'activating'], true)) {
        throw new ApiError('update.running', 409);
    }
    Update::status('running', 'download');
    sh(['systemctl', 'reset-failed', 'radiusadmin-update']);
    // A separate unit, because the upgrade replaces the helper itself.
    [$code, , $err] = sh(['systemd-run', '--unit=radiusadmin-update', '--collect', PHP_BINARY, __DIR__ . '/cron.php', 'update', $a['version']]);
    if ($code !== 0) {
        Update::status('failed', 'update.start', $err);
        throw new ApiError('update.start', 500, null, trim($err));
    }
    return [];
}

function op_update_status(array $a): array
{
    $read = fn () => json_decode((string) @file_get_contents(Update::STATUS), true) ?: ['state' => 'idle', 'step' => '', 'detail' => ''];
    $s = $read();
    if ($s['state'] === 'running') {
        [, $st] = sh(['systemctl', 'is-active', 'radiusadmin-update']);
        // Read again: it may have finished between the two steps.
        if (!in_array(trim($st), ['active', 'activating'], true) && ($s = $read())['state'] === 'running') {
            $s = ['state' => 'failed', 'step' => 'update.interrupted'] + $s;
        }
    }
    return $s;
}

const OPS = ['status', 'restart', 'check', 'clients_flush', 'unknown_clients', 'log', 'logging', 'logging_set', 'files', 'file_read', 'file_write', 'certs', 'cert_install', 'auth_test', 'disconnect',
    'backups', 'backup_create', 'backup_delete', 'update_check', 'update_install', 'update_status'];

if (!defined('RADIUSADMIN_LIB')) {
    ini_set('display_errors', 'stderr');
    $out = STDOUT;
    try {
        $req = json_decode((string) stream_get_line(STDIN, 8 * 1024 * 1024, "\n"), true);
        $op = $req['op'] ?? '';
        $args = is_array($req['args'] ?? null) ? $req['args'] : [];
        if ($op === 'backup_read') {
            $f = backup_path((string) ($args['name'] ?? ''));
            fwrite($out, json_encode(['ok' => true, 'data' => ['size' => filesize($f)]]) . "\n");
            $h = fopen($f, 'r');
            stream_copy_to_stream($h, $out);
            exit(0);
        }
        if (!in_array($op, OPS, true)) {
            throw new ApiError('helper.unknown');
        }
        $r = ['ok' => true, 'data' => ('RadiusAdmin\\op_' . $op)($args)];
    } catch (ApiError $e) {
        $r = ['ok' => false, 'error' => $e->errorCode, 'field' => $e->field, 'detail' => $e->detail];
    } catch (\Throwable $e) {
        fwrite(STDERR, $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n");
        $r = ['ok' => false, 'error' => 'internal'];
    }
    fwrite($out, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}
