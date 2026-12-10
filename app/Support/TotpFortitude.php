<?php
declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** RFC 6238 : TOTP HMAC-SHA1, 6 chiffres, 30 secondes. */
final class TotpFortitude
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function genererSecret(): string
    {
        return self::encoderBase32(random_bytes(20));
    }

    private static function encoderBase32(string $raw): string
    {
        $bits = '';
        foreach (unpack('C*', $raw) as $byte) {
            $bits .= str_pad(decbin($byte), 8, '0', STR_PAD_LEFT);
        }
        $bits = str_pad($bits, (int) (ceil(strlen($bits) / 5) * 5), '0');
        $output = '';
        foreach (str_split($bits, 5) as $part) {
            $output .= self::ALPHABET[bindec($part)];
        }
        return $output;
    }

    private static function decoderBase32(string $secret): string
    {
        $secret = strtoupper(str_replace([' ', '-'], '', $secret));
        if ($secret === '' || preg_match('/[^A-Z2-7]/', $secret)) {
            throw new InvalidArgumentException('Secret TOTP invalide.');
        }
        $bits = '';
        foreach (str_split($secret) as $char) {
            $pos = strpos(self::ALPHABET, $char);
            if ($pos === false) {
                throw new InvalidArgumentException('Secret TOTP invalide.');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $raw = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $octet) {
            $raw .= chr(bindec($octet));
        }
        return $raw;
    }

    public static function code(string $secret, int $counter): string
    {
        if ($counter < 0) {
            throw new InvalidArgumentException('Compteur invalide.');
        }
        $key = self::decoderBase32($secret);
        $message = pack('N2', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff);
        $hmac = hash_hmac('sha1', $message, $key, true);
        $offset = ord($hmac[19]) & 15;
        $binary = ((ord($hmac[$offset]) & 127) << 24)
            | ((ord($hmac[$offset + 1]) & 255) << 16)
            | ((ord($hmac[$offset + 2]) & 255) << 8)
            | (ord($hmac[$offset + 3]) & 255);
        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function compteurValide(string $secret, string $code, int $timestamp, ?int $dernier): ?int
    {
        if (! preg_match('/^\d{6}$/D', $code)) {
            return null;
        }
        $compteur = intdiv($timestamp, 30);
        foreach ([-1, 0, 1] as $offset) {
            $candidat = $compteur + $offset;
            if ($candidat < 0 || ($dernier !== null && $candidat <= $dernier)) {
                continue;
            }
            if (hash_equals(self::code($secret, $candidat), $code)) {
                return $candidat;
            }
        }
        return null;
    }
}
