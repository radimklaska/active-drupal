<?php

declare(strict_types=1);

namespace ActiveDrupal\Service;

/**
 * Generates random values for passwords, salts and tokens.
 */
final class Secrets
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    /**
     * A random string of letters and digits without look-alike characters.
     */
    public static function token(int $length = 32): string
    {
        $token = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $token .= self::ALPHABET[random_int(0, $max)];
        }

        return $token;
    }

    /**
     * A value suitable for Drupal's hash salt.
     */
    public static function salt(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(55)), '+/', '-_'), '=');
    }
}
