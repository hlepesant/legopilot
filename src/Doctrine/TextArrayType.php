<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * PostgreSQL `text[]` <-> PHP array of strings.
 */
final class TextArrayType extends Type
{
    public const NAME = 'text_array';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'TEXT[]';
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!\is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Expected an array, got "%s".', get_debug_type($value)));
        }

        if ([] === $value) {
            return '{}';
        }

        $items = [];
        foreach ($value as $item) {
            if (null === $item) {
                $items[] = 'NULL';
                continue;
            }
            $items[] = '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $item).'"';
        }

        return '{'.implode(',', $items).'}';
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        if (null === $value || \is_array($value)) {
            return $value;
        }

        return self::parse((string) $value);
    }

    /**
     * @return list<string|null>
     */
    private static function parse(string $input): array
    {
        $input = trim($input);
        if (!str_starts_with($input, '{') || !str_ends_with($input, '}')) {
            throw new \UnexpectedValueException(sprintf('Invalid PostgreSQL array literal: %s', $input));
        }

        $content = substr($input, 1, -1);
        if ('' === $content) {
            return [];
        }

        $result = [];
        $length = \strlen($content);
        $i = 0;

        while ($i < $length) {
            while ($i < $length && (',' === $content[$i] || ctype_space($content[$i]))) {
                ++$i;
            }
            if ($i >= $length) {
                break;
            }

            if ('"' === $content[$i]) {
                ++$i;
                $item = '';
                while ($i < $length) {
                    if ('\\' === $content[$i] && $i + 1 < $length) {
                        $item .= $content[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ('"' === $content[$i]) {
                        ++$i;
                        break;
                    }
                    $item .= $content[$i];
                    ++$i;
                }
                $result[] = $item;
            } else {
                $start = $i;
                while ($i < $length && ',' !== $content[$i]) {
                    ++$i;
                }
                $raw = trim(substr($content, $start, $i - $start));
                $result[] = 'NULL' === strtoupper($raw) ? null : $raw;
            }
        }

        return $result;
    }
}
