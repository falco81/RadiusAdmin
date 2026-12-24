<?php
declare(strict_types=1);

namespace RadiusAdmin\Api;

use RadiusAdmin\{App, ApiError, Helper};

/** FreeRADIUS service, configuration, certificates, log and backups. */
final class Server
{
    public static function health(): array
    {
        return Helper::soft('status') ?? ['radius' => ['active' => null]];
    }

    /** Passes a request to the helper and records who asked for it. */
    public static function act(string $op, array $args, string $actor, string $action, string $target = '', int $timeout = 90): array
    {
        $r = Helper::call($op, $args, $timeout);
        App::audit($actor, $action, $target);
        return $r;
    }

    /** Test sign-in with the reason of a refusal, taken from the server's own record and the user's entry. */
    public static function authTest(string $user, string $password, string $actor): array
    {
        $after = Wifi::lastSigninId();
        $r = self::act('auth_test', ['user' => $user, 'password' => $password], $actor, 'server.test', $user);
        $entry = null;
        foreach (Users::list()['rows'] as $u) {
            if (mb_strtolower($u['username']) === mb_strtolower($user)) {
                $entry = $u;
            }
        }
        $r['groups'] = $entry['groups'] ?? [];
        $r['expires'] = $entry['expires'] ?? '';
        if ($r['answered'] && !$r['accepted']) {
            $r['message'] = Wifi::testSignin($after, $user)['reason'] ?? '';
            $r['reason'] = self::why($r['message'], $entry);
        }
        return $r;
    }

    /** @return array{code: string, detail: string} */
    private static function why(string $message, ?array $u): array
    {
        $is = fn (string $code, string $detail = '') => ['code' => $code, 'detail' => $detail];
        $rejected = $message === 'blocked' || $message === '';
        return match (true) {
            $rejected && $u && $u['blocked'] => $is('blocked'),
            $rejected && $u && $u['blocked_by_group'] !== '' => $is('group', $u['blocked_by_group']),
            $message === 'blocked' => $is('rule'),
            stripos($message, 'expired') !== false => $is('expired', $u['expires'] ?? ''),
            (bool) preg_match('/does not match|incorrect/i', $message) => $is('password'),
            $u === null => $is('missing'),
            $u['password_type'] === '' => $is('certificate'),
            // The entry applies only when all its check attributes match the request.
            str_contains($message, 'No Auth-Type found') && $u['check'] !== [] => $is('conditions', implode(', ', array_map(fn ($c) => "{$c['attribute']} {$c['op']} {$c['value']}", $u['check']))),
            default => $is('other'),
        };
    }

    public static function certInstall(array $in, string $actor): array
    {
        foreach (['certificate', 'key', 'ca'] as $k) {
            if (strlen((string) ($in[$k] ?? '')) > 200000) {
                throw new ApiError('text.long', 400, $k);
            }
        }
        return self::act('cert_install', array_map('strval', array_intersect_key($in, ['certificate' => 1, 'key' => 1, 'ca' => 1, 'ca_mode' => 1, 'ca_remove' => 1, 'passphrase' => 1])), $actor, 'server.certificate', ($in['ca'] ?? '') . ($in['ca_remove'] ?? '') !== '' ? 'CA' : 'server');
    }
}
