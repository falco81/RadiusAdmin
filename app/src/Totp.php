<?php
declare(strict_types=1);

namespace RadiusAdmin;

/** RFC 6238 time-based one-time passwords (SHA-1, 6 digits, 30 seconds). */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(): string
    {
        $s = '';
        foreach (str_split(random_bytes(32)) as $b) {
            $s .= self::ALPHABET[ord($b) & 31];
        }
        return $s;
    }

    public static function code(string $secret, int $counter): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret))) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) {
            $key .= chr((int) bindec($byte));
        }
        $h = hash_hmac('sha1', pack('J', $counter), $key, true);
        $o = ord($h[19]) & 15;
        $n = unpack('N', substr($h, $o, 4))[1] & 0x7fffffff;
        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Returns the matching counter, or null. A counter can be used only once. */
    public static function verify(string $secret, string $code, ?int $last): ?int
    {
        $code = preg_replace('/\D/', '', $code);
        $now = intdiv(time(), 30);
        foreach ([$now, $now - 1, $now + 1] as $c) {
            if (($last === null || $c > $last) && hash_equals(self::code($secret, $c), $code)) {
                return $c;
            }
        }
        return null;
    }
}
