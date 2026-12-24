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

    public static function certInstall(array $in, string $actor): array
    {
        foreach (['certificate', 'key', 'ca'] as $k) {
            if (strlen((string) ($in[$k] ?? '')) > 200000) {
                throw new ApiError('text.long', 400, $k);
            }
        }
        return self::act('cert_install', array_map('strval', array_intersect_key($in, ['certificate' => 1, 'key' => 1, 'ca' => 1, 'passphrase' => 1])), $actor, 'server.certificate');
    }
}
