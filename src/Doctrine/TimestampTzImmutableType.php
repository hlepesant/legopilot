<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;

/**
 * PostgreSQL `timestamptz` (with microseconds) to DateTimeImmutable.
 *
 * The default DBAL type only accepts "Y-m-d H:i:sO" and fails on values
 * such as "2026-12-06 08:03:34.301093+00" returned by PostgreSQL.
 */
final class TimestampTzImmutableType extends DateTimeTzImmutableType
{
    public const NAME = 'timestamptz_immutable';

    public function getName(): string
    {
        return self::NAME;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if (null === $value || $value instanceof \DateTimeImmutable) {
            return $value;
        }

        foreach (['Y-m-d H:i:s.uP', 'Y-m-d H:i:sP', 'Y-m-d H:i:s.uO', 'Y-m-d H:i:sO'] as $format) {
            $dateTime = \DateTimeImmutable::createFromFormat($format, (string) $value);
            if (false !== $dateTime) {
                return $dateTime;
            }
        }

        return parent::convertToPHPValue($value, $platform);
    }
}
