<?php
declare(strict_types=1);

namespace RadiusAdmin;

/**
 * Signed online updates. Runs only in the root helper and in cron.
 *
 * Trust chain: the public key installed on this server signs
 * release/releases.json, which lists every version with the SHA-256 of its
 * package; each package has its own signature, checked before it is unpacked,
 * and carries a signed MANIFEST with the hash of every file in it.
 * Manual upgrades with install.sh do not come through here and check nothing.
 */
final class Update
{
    public const KEY = '/etc/radiusadmin/release.pub';
    public const STATUS = App::STATE . '/update-status.json';
    private const MAX = 50 * 1024 * 1024;

    /** @return array{int, string, string} */
    public static function exec(array $cmd, string $stdin = '', ?array $env = null, int $limit = 0): array
    {
        if ($limit) {
            array_unshift($cmd, 'timeout', (string) $limit);
        }
        $err = tmpfile();
        $in = tmpfile();
        fwrite($in, $stdin);
        rewind($in);
        $p = proc_open($cmd, [0 => $in, 1 => ['pipe', 'w'], 2 => $err], $pipes, '/', $env ?? ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C.UTF-8', 'HOME' => '/root']);
        if (!$p) {
            return [127, '', 'cannot start ' . $cmd[0]];
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($p);
        rewind($err);
        return [$code, $out, (string) stream_get_contents($err)];
    }

    public static function verify(string $file, string $sig, string $key = self::KEY): bool
    {
        if (!is_file($key) || !is_file($file) || !is_file($sig)) {
            return false;
        }
        $raw = base64_decode(trim((string) file_get_contents($sig)), true);
        if ($raw === false || strlen($raw) !== 64) {
            return false;
        }
        $tmp = tempnam('/tmp', 'rdsig');
        file_put_contents($tmp, $raw);
        [$code] = self::exec(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', $key, '-rawin', '-in', $file, '-sigfile', $tmp]);
        unlink($tmp);
        return $code === 0;
    }

    /** Where the release folder is, resolved once per run. */
    private static function base(): string
    {
        static $base = null;
        if ($base !== null) {
            return $base;
        }
        // Root-only override for mirrors and tests; the UI can only choose a GitHub repository.
        $override = App::config()['update_base_url'] ?? '';
        if ($override !== '') {
            return $base = rtrim($override, '/');
        }
        $repo = App::setting('update_repo');
        if ($repo === '') {
            throw new ApiError('update.no_repo');
        }
        // Pin one commit: branch URLs are cached for minutes, so right after a
        // release the list and its signature could come from different commits.
        $ref = App::setting('update_branch');
        [$code, $out] = self::curl("https://api.github.com/repos/$repo/commits/$ref", ['--max-time', '15', '-H', 'Accept: application/vnd.github.sha']);
        if ($code === 0 && preg_match('/^[0-9a-f]{40}$/', trim($out))) {
            $ref = trim($out);
        }
        return $base = "https://raw.githubusercontent.com/$repo/$ref/release";
    }

    /** @return array{int, string, string} */
    private static function curl(string $url, array $options): array
    {
        $proto = str_starts_with($url, 'https://') ? '=https' : '=http,https';
        $proxy = App::config()['proxy'] ?? '';
        return self::exec(['curl', '-fsSL', '--proto', $proto, '--proto-redir', $proto, '--connect-timeout', '10', ...($proxy !== '' ? ['--proxy', $proxy] : []), ...$options, $url]);
    }

    private static function fetch(string $name, string $to): void
    {
        [$code, , $err] = self::curl(self::base() . '/' . $name, ['--max-time', '300', '--max-filesize', (string) self::MAX, '-H', 'Cache-Control: no-cache', '-o', $to]);
        if ($code !== 0) {
            throw new ApiError('update.download', 502, null, trim($err));
        }
    }

    /** Downloads a file with its signature and refuses it unless the installed key signed it. */
    private static function fetchSigned(string $name, string $to): void
    {
        self::fetch($name, $to);
        self::fetch("$name.sig", "$to.sig");
        if (!self::verify($to, "$to.sig")) {
            throw new ApiError('update.signature', 400, null, $name);
        }
    }

    /** Published releases, newest first, from the verified list. */
    public static function releases(string $dir): array
    {
        self::fetchSigned('releases.json', "$dir/releases.json");
        $i = json_decode((string) file_get_contents("$dir/releases.json"), true);
        if (!is_array($i) || ($i['product'] ?? '') !== 'radiusadmin' || !is_array($i['releases'] ?? null) || !$i['releases']) {
            throw new ApiError('update.index');
        }
        foreach ($i['releases'] as $r) {
            if (!is_array($r) || !preg_match('/^\d+\.\d+\.\d+$/D', $r['version'] ?? '') || !preg_match('/^[0-9a-f]{64}$/D', $r['sha256'] ?? '') || ($r['file'] ?? '') !== "radiusadmin-{$r['version']}.tar.gz") {
                throw new ApiError('update.index');
            }
        }
        usort($i['releases'], fn ($a, $b) => version_compare($b['version'], $a['version']));
        return $i['releases'];
    }

    /** The releases a server may move to; online updates never go back. */
    public static function newer(array $releases): array
    {
        return array_values(array_filter($releases, fn ($r) => version_compare($r['version'] ?? '0', App::version(), '>')));
    }

    public static function temp(): string
    {
        $d = App::STATE . '/tmp-' . bin2hex(random_bytes(6));
        mkdir($d, 0700, true);
        return $d;
    }

    public static function wipe(string $dir): void
    {
        if (str_starts_with($dir, App::STATE . '/tmp-')) {
            self::exec(['rm', '-rf', '--', $dir]);
        }
    }

    public static function check(): array
    {
        $d = self::temp();
        try {
            $new = self::newer(self::releases($d));
        } finally {
            self::wipe($d);
        }
        App::set('update_available', json_encode(['checked' => date('Y-m-d H:i:s'), 'releases' => array_slice($new, 0, 30)], JSON_UNESCAPED_UNICODE));
        return $new;
    }

    /** Verifies an unpacked package: signature, every hash, no extra files. */
    public static function verifyTree(string $root, string $key = self::KEY): void
    {
        if (!self::verify("$root/MANIFEST", "$root/MANIFEST.sig", $key)) {
            throw new ApiError('update.signature');
        }
        $want = [];
        foreach (file("$root/MANIFEST", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
            if (!preg_match('/^([0-9a-f]{64})  (.+)$/', $l, $m) || str_contains($m[2], '..')) {
                throw new ApiError('update.manifest');
            }
            $want[$m[2]] = $m[1];
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($root) + 1);
            if ($f->isLink()) {
                throw new ApiError('update.manifest', 400, null, $rel);
            }
            if ($f->isDir() || $rel === 'MANIFEST' || $rel === 'MANIFEST.sig') {
                continue;
            }
            if (!isset($want[$rel]) || !hash_equals($want[$rel], (string) hash_file('sha256', $f->getPathname()))) {
                throw new ApiError('update.manifest', 400, null, $rel);
            }
            unset($want[$rel]);
        }
        if ($want) {
            throw new ApiError('update.manifest', 400, null, (string) array_key_first($want));
        }
    }

    public static function status(string $state, string $step = '', string $detail = ''): void
    {
        file_put_contents(self::STATUS . '.new', json_encode(['state' => $state, 'step' => $step, 'detail' => mb_substr($detail, -4000), 'at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        rename(self::STATUS . '.new', self::STATUS);
    }

    /** Whole online update to one published version; started by the helper as a separate systemd unit. */
    public static function install(string $version): void
    {
        $d = self::temp();
        try {
            self::status('running', 'download');
            $i = array_column(self::releases($d), null, 'version')[$version] ?? throw new ApiError('update.unknown');
            if (!self::newer([$i])) {
                throw new ApiError('update.not_newer');
            }
            $pkg = "$d/{$i['file']}";
            self::fetchSigned($i['file'], $pkg);
            self::status('running', 'verify');
            if (!hash_equals($i['sha256'], (string) hash_file('sha256', $pkg))) {
                throw new ApiError('update.hash');
            }
            mkdir("$d/x", 0700);
            [$code, , $err] = self::exec(['tar', '-xzf', $pkg, '-C', "$d/x", '--no-same-owner', '--no-same-permissions']);
            $root = "$d/x/radiusadmin-{$i['version']}";
            if ($code !== 0 || !is_dir($root) || count(glob("$d/x/{*,.[!.]*}", GLOB_BRACE)) !== 1) {
                throw new ApiError('update.package', 400, null, $err);
            }
            self::verifyTree($root);
            if (trim((string) file_get_contents("$root/VERSION")) !== $i['version']) {
                throw new ApiError('update.package');
            }
            self::status('running', 'install');
            [$code, $out, $err] = self::exec(['bash', "$root/install.sh", '--upgrade', '--yes']);
            if ($code !== 0) {
                throw new ApiError('update.install', 500, null, trim("$out\n$err"));
            }
            self::status('done', $i['version'], $out);
        } catch (ApiError $e) {
            self::status('failed', $e->errorCode, (string) $e->detail);
        } catch (\Throwable $e) {
            self::status('failed', 'internal', $e->getMessage());
        } finally {
            self::wipe($d);
        }
    }
}
