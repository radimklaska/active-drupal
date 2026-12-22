<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

/**
 * Release identifiers: UTC build time plus the short commit hash.
 *
 * Example: 20260131-235959-0a1b2c3. They sort chronologically as strings.
 */
final class ReleaseId
{
    private const PATTERN = '/^[0-9]{8}-[0-9]{6}-[0-9a-f]{7,40}$/D';

    public static function isValid(string $id): bool
    {
        return preg_match(self::PATTERN, $id) === 1;
    }

    public static function assertValid(string $id): string
    {
        if (!self::isValid($id)) {
            throw new \InvalidArgumentException('Invalid release id. Expected the form YYYYMMDD-HHMMSS-<commit>, e.g. 20260131-235959-0a1b2c3.');
        }

        return $id;
    }

    public static function create(string $commit, ?\DateTimeImmutable $now = null): string
    {
        if (preg_match('/^[0-9a-f]{7,40}$/D', $commit) !== 1) {
            throw new \InvalidArgumentException('The commit must be a hexadecimal Git hash of at least 7 characters.');
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His') . '-' . substr($commit, 0, 7);
    }
}
