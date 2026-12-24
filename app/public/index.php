<?php
declare(strict_types=1);

namespace RadiusAdmin;

use RadiusAdmin\Api\{Admin, Nas, Server, Users, Wifi};

$src = dirname(__DIR__) . '/src';
foreach (['Core', 'Update', 'Totp', 'Auth', 'Unifi', 'Api/Wifi', 'Api/Users', 'Api/Nas', 'Api/Admin', 'Api/Server'] as $f) {
    require "$src/$f.php";
}
ini_set('display_errors', '0');
if (preg_match('#zoneinfo/(.+)$#', (string) @readlink('/etc/localtime'), $m)) {
    @date_default_timezone_set($m[1]);
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; manifest-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$path = trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if (!str_starts_with($path, 'api/')) {
    if ($path !== '' && $path !== 'index.php') {
        http_response_code(404);
        header('Content-Type: text/plain');
        exit("Not found\n");
    }
    header('Cache-Control: no-cache');
    header('Content-Type: text/html; charset=utf-8');
    // The version in the path makes browsers load new files after an upgrade.
    exit(str_replace('{v}', rawurlencode(App::version()), (string) file_get_contents(__DIR__ . '/shell.html')));
}

function send(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
}

function route(string $method, array $p): mixed
{
    $q = $_GET;
    $in = [];
    if ($method !== 'GET') {
        Auth::checkCsrf();
        $in = json_decode((string) file_get_contents('php://input'), true) ?? [];
        if (!is_array($in)) {
            throw new ApiError('request.invalid');
        }
    }
    $k = $method . ' ' . $p[0] . (isset($p[1]) && !in_array($p[0], ['users', 'groups', 'nas', 'sessions', 'operators', 'backups'], true) ? '/' . $p[1] : '');

    // Public
    switch ($k) {
        case 'GET me':
            $me = Auth::me();
            return ['me' => $me ? Auth::publicMe($me) : null, 'csrf' => Auth::csrf(), 'version' => App::version(), 'default_lang' => App::setting('default_lang'), 'host' => gethostname()];
        case 'POST auth/login':
            return Auth::login(trim((string) ($in['username'] ?? '')), (string) ($in['password'] ?? ''));
        case 'POST auth/totp':
            return Auth::totp((string) ($in['code'] ?? ''));
        case 'POST auth/logout':
            Auth::logout();
            return ['csrf' => Auth::csrf()];
    }

    $me = Auth::need();
    $who = $me['username'];
    if ($k === 'PUT me') {
        return Admin::meSave($me, $in);
    }
    if ($p[0] === 'totp' && $method === 'POST') {
        return match ($p[1] ?? '') {
            'start' => Admin::totpStart($me),
            'enable' => Admin::totpEnable($me, $in),
            'disable' => Admin::totpDisable($me, $in),
        };
    }
    // Page data does not need the session any more; let other requests run.
    session_write_close();

    if ($method === 'GET') {
        $id = $p[1] ?? null;
        switch ($p[0]) {
            case 'overview':
                return Wifi::overview();
            case 'health':
                return Server::health();
            case 'search':
                return Wifi::search((string) ($q['q'] ?? ''));
            case 'open':
                return ['rows' => Wifi::open()];
            case 'sessions':
                return $id === null ? Wifi::sessions($q) : ($id === 'csv' ? Wifi::sessionsCsv($q) : Wifi::sessionById((int) $id));
            case 'timeline':
                return Wifi::timeline($q);
            case 'devices':
                return Wifi::devices($q);
            case 'usage':
                return Wifi::usage($q);
            case 'signins':
                return Wifi::signins($q);
            case 'users':
                if ($id !== null && ($p[2] ?? '') === 'password') {
                    Auth::need(true);
                    return Users::password($id, $who);
                }
                return Users::list();
            case 'groups':
                return Users::groups();
            case 'nas':
                if ($id !== null && ($p[2] ?? '') === 'secret') {
                    Auth::need(true);
                    return Nas::secret((int) $id, $who);
                }
                return Nas::list();
            case 'unifi':
                return $id === 'config' ? Unifi::config() : Unifi::snapshot();
            case 'updates':
                return ($id === 'status') ? Helper::call('update_status') + ['version' => App::version()] : Admin::updates();
        }
    }

    // Everything below changes something or shows sensitive data.
    Auth::need(true);
    $id = $p[1] ?? null;
    $sub = $p[2] ?? '';
    switch ($p[0]) {
        case 'users':
            return match (true) {
                $method === 'POST' && $id === null => Users::save(null, $in, $who),
                $method === 'PUT' && $sub === 'block' => Users::block($id, !empty($in['blocked']), $who),
                $method === 'PUT' => Users::save($id, $in, $who),
                $method === 'DELETE' => Users::delete($id, $who),
            };
        case 'groups':
            return match ($method) {
                'POST' => Users::groupSave(null, $in, $who),
                'PUT' => Users::groupSave($id, $in, $who),
                'DELETE' => Users::groupDelete($id, $who),
            };
        case 'nas':
            return match ($method) {
                'POST' => Nas::save(null, $in, $who),
                'PUT' => Nas::save((int) $id, $in, $who),
                'DELETE' => Nas::delete((int) $id, $who),
            };
        case 'sessions':
            return match (in_array($id, ['close-stale', 'close-silent'], true) ? $id : $sub) {
                'close-stale' => Wifi::closeStale($who),
                'close-silent' => Wifi::closeSilent((array) ($in['ids'] ?? []), $who),
                'close' => Wifi::close((int) $id, $who),
                'disconnect' => Wifi::disconnect((int) $id, $who),
            };
        case 'server':
            return match ("$method $id") {
                'POST restart' => Server::act('restart', [], $who, 'server.restart'),
                'POST check' => Helper::call('check'),
                'POST test' => Server::act('auth_test', ['user' => (string) ($in['username'] ?? ''), 'password' => (string) ($in['password'] ?? '')], $who, 'server.test', (string) ($in['username'] ?? '')),
                'GET log' => Helper::call('log', ['lines' => (int) ($q['lines'] ?? 300)]),
                'GET logging' => Helper::call('logging'),
                'PUT logging' => Server::act('logging_set', array_intersect_key($in, ['auth' => 1, 'auth_badpass' => 1, 'auth_goodpass' => 1]), $who, 'server.logging'),
                'GET files' => Helper::call('files'),
                'GET file' => Helper::call('file_read', ['path' => (string) ($q['path'] ?? '')]),
                'PUT file' => Server::act('file_write', ['path' => (string) ($in['path'] ?? ''), 'content' => (string) ($in['content'] ?? ''), 'hash' => (string) ($in['hash'] ?? '')], $who, 'server.file', (string) ($in['path'] ?? '')),
                'GET certificates' => Helper::call('certs'),
                'POST certificates' => Server::certInstall($in, $who),
            };
        case 'backups':
            if ($method === 'GET' && $id !== null) {
                App::audit($who, 'backup.download', $id);
                Helper::stream('backup_read', ['name' => $id], $id);
            }
            return match ($method) {
                'GET' => Helper::call('backups'),
                'POST' => Server::act('backup_create', [], $who, 'backup.create', '', 300),
                'DELETE' => Server::act('backup_delete', ['name' => (string) $id], $who, 'backup.delete', (string) $id),
            };
        case 'settings':
            return $method === 'GET' ? Admin::settings() : Admin::settingsSave($in, $who);
        case 'operators':
            return match ($method) {
                'GET' => Admin::operators(),
                'POST' => Admin::operatorSave(null, $in, $who),
                'PUT' => Admin::operatorSave((int) $id, $in, $who),
                'DELETE' => Admin::operatorDelete((int) $id, $me),
            };
        case 'unifi':
            return Unifi::save($in, $who);
        case 'audit':
            return Admin::audit($q);
        case 'updates':
            return match ($id) {
                'check' => Admin::updateCheck($who),
                'install' => Admin::updateInstall((string) ($in['version'] ?? ''), $who),
            };
    }
    throw new ApiError('notfound', 404);
}

try {
    Auth::start();
    // Path segments are encoded twice, so names may contain any character.
    $parts = array_map(fn ($s) => rawurldecode(rawurldecode($s)), explode('/', substr($path, 4)));
    $data = route($_SERVER['REQUEST_METHOD'], $parts);
    send(['data' => $data, 'now' => date('Y-m-d H:i:s')]);
} catch (ApiError $e) {
    send(['error' => ['code' => $e->errorCode, 'field' => $e->field, 'detail' => $e->detail]], $e->status);
} catch (\UnhandledMatchError) {
    send(['error' => ['code' => 'notfound']], 404);
} catch (\Throwable $e) {
    error_log('RadiusAdmin: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    send(['error' => ['code' => 'internal']], 500);
}
