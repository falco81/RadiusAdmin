<?php
/** RadiusAdmin background jobs: "nightly" (systemd timer) and "update". Runs as root. */
declare(strict_types=1);

namespace RadiusAdmin;

define('RADIUSADMIN_LIB', true);
require __DIR__ . '/helper.php';
require dirname(__DIR__) . '/src/Api/Wifi.php';

switch ($argv[1] ?? '') {
    case 'update':
        Update::install((string) ($argv[2] ?? ''));
        exit(0);
    case 'nightly':
        $failed = 0;
        $job = function (string $name, callable $fn) use (&$failed) {
            try {
                echo "$name: ", $fn(), "\n";
            } catch (\Throwable $e) {
                $failed = 1;
                echo "$name: FAILED ", $e->getMessage(), ' ', $e instanceof ApiError ? json_encode($e->detail) : '', "\n";
            }
        };
        if (App::setting('backup_enabled') === '1') {
            $job('backup', function () {
                $n = op_backup_create([])['name'];
                foreach (array_slice(op_backups([])['rows'], max(1, (int) App::setting('backup_keep'))) as $old) {
                    unlink(BACKUPS . '/' . $old['name']);
                }
                return $n;
            });
        }
        if (App::setting('autoclose') === '1') {
            $job('close replaced sessions', fn () => Api\Wifi::closeStale('system')['closed']);
        }
        $job('purge', function () {
            $n = 0;
            if (($d = (int) App::setting('keep_signins_days')) > 0) {
                $n += App::run('DELETE FROM rd_signins WHERE at < NOW() - INTERVAL ' . $d . ' DAY');
                $n += App::run('DELETE FROM radpostauth WHERE authdate < NOW() - INTERVAL ' . $d . ' DAY');
            }
            if (($d = (int) App::setting('keep_sessions_days')) > 0) {
                $n += App::run('DELETE FROM radacct WHERE acctstoptime IS NOT NULL AND acctstoptime < NOW() - INTERVAL ' . $d . ' DAY');
            }
            return $n;
        });
        if (App::setting('update_auto_check') === '1' && App::setting('update_repo') !== '') {
            $job('update check', fn () => count(Update::check()) . ' newer');
        }
        exit($failed);
    default:
        fwrite(STDERR, "usage: cron.php nightly|update VERSION\n");
        exit(2);
}
