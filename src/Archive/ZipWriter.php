<?php

declare(strict_types=1);

namespace App\Archive;

/**
 * Builds minimal ZIP archives with stored (uncompressed) entries, in
 * memory. The php image has no ext-zip, and the files handled here
 * (account.json / account key) are tiny, so no compression or
 * temporary file is needed.
 */
final class ZipWriter
{
    /** Fixed DOS date (1980-01-01, time 00:00:00) for deterministic output. */
    private const DOS_DATE = 33; // ((1980-1980) << 9) | (1 << 5) | 1

    private const UTF8_FLAG = 0x0800;

    /**
     * @param array<string, string> $files entry name => entry content
     */
    public static function create(array $files): string
    {
        $localEntries = '';
        $centralDirectory = '';

        foreach ($files as $name => $content) {
            $crc = (int) sprintf('%u', crc32($content));
            $size = \strlen($content);
            $offset = \strlen($localEntries);

            $localEntries .= pack(
                'VvvvvvVVVvv',
                0x04034b50, // local file header signature
                20, // version needed to extract
                self::UTF8_FLAG,
                0, // method: stored
                0, // modification time
                self::DOS_DATE,
                $crc,
                $size, // compressed size
                $size, // uncompressed size
                \strlen($name),
                0, // extra field length
            ).$name.$content;

            $centralDirectory .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, // central directory signature
                20, // version made by
                20, // version needed to extract
                self::UTF8_FLAG,
                0, // method: stored
                0, // modification time
                self::DOS_DATE,
                $crc,
                $size,
                $size,
                \strlen($name),
                0, // extra field length
                0, // comment length
                0, // disk number start
                0, // internal attributes
                0o100644 << 16, // external attributes: regular file 0644
                $offset,
            ).$name;
        }

        return $localEntries.$centralDirectory.pack(
            'VvvvvVVv',
            0x06054b50, // end of central directory signature
            0,
            0,
            \count($files),
            \count($files),
            \strlen($centralDirectory),
            \strlen($localEntries),
            0, // comment length
        );
    }
}
