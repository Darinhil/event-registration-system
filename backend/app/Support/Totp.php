<?php

namespace App\Support;

/**
 * The 6-digit codes authenticator apps show (Google Authenticator, Microsoft Authenticator…):
 * RFC 6238 time-based codes, SHA-1, a new code every 30 seconds.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const PERIOD = 30;

    /** A new random key, in the base32 form apps accept when typed in by hand. */
    public static function secret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** The code for one 30-second step. */
    public static function code(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('N2', 0, $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = (unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF) % 1_000_000;

        return str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    public static function currentStep(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /**
     * The step a code belongs to, allowing one step either side for a phone clock that is slightly
     * off; null when it matches none.
     */
    public static function match(string $secret, string $code, ?int $time = null): ?int
    {
        if (! preg_match('/^\d{6}$/', $code)) return null;
        $now = self::currentStep($time);
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if (hash_equals(self::code($secret, $step), $code)) return $step;
        }

        return null;
    }

    /** What the setup QR code holds: apps read the key, the account and who it is for from it. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/'.rawurlencode("{$issuer}:{$account}").'?'.http_build_query(['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => self::PERIOD], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);

        return implode('', array_map(fn (string $chunk) => self::ALPHABET[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));
    }

    public static function base32Decode(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[\s=]/', '', $text))) as $char) {
            $value = strpos(self::ALPHABET, $char);
            if ($value === false) throw new \InvalidArgumentException('Not a base32 key.');
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn (string $byte) => chr(bindec($byte)), array_filter(str_split($bits, 8), fn (string $byte) => strlen($byte) === 8)));
    }
}
