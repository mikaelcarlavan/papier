<?php

declare(strict_types=1);

namespace Papier\Tests;

/**
 * Tiny image fixtures built in memory, so the tests depend neither on GD nor
 * on binary files in the repository.
 */
final class Fixtures
{
    /**
     * An 8-bit RGBA PNG (colour type 6, non-interlaced) whose pixels are given
     * by {@see self::rgbSamples()} and {@see self::alphaSamples()}.
     */
    public static function rgbaPng(int $width = 4, int $height = 3): string
    {
        $rgb   = self::rgbSamples($width, $height);
        $alpha = self::alphaSamples($width, $height);

        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\x00"; // filter type 0 (None)
            for ($x = 0; $x < $width; $x++) {
                $i    = $y * $width + $x;
                $raw .= substr($rgb, $i * 3, 3) . $alpha[$i];
            }
        }

        return "\x89PNG\r\n\x1A\n"
            . self::pngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            . self::pngChunk('IDAT', (string) gzcompress($raw))
            . self::pngChunk('IEND', '');
    }

    /** Colour samples of {@see self::rgbaPng()}: 3 bytes per pixel, row by row. */
    public static function rgbSamples(int $width = 4, int $height = 3): string
    {
        $out = '';
        for ($i = 0; $i < $width * $height; $i++) {
            $out .= chr(($i * 37 + 11) % 256) . chr(($i * 59 + 23) % 256) . chr(($i * 83 + 5) % 256);
        }
        return $out;
    }

    /** Alpha samples of {@see self::rgbaPng()}: 1 byte per pixel, row by row. */
    public static function alphaSamples(int $width = 4, int $height = 3): string
    {
        $out = '';
        for ($i = 0; $i < $width * $height; $i++) {
            $out .= chr(($i * 21 + 40) % 256);
        }
        return $out;
    }

    /** A valid 8×8 baseline JPEG. */
    public static function jpeg(): string
    {
        return (string) base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcg'
            . 'SlBFRyB2NjIpLCBxdWFsaXR5ID0gNjAK/9sAQwANCQoLCggNCwoLDg4NDxMgFRMSEhMnHB4XIC4p'
            . 'MTAuKS0sMzpKPjM2RjcsLUBXQUZMTlJTUjI+WmFaUGBKUVJP/9sAQwEODg4TERMmFRUmTzUtNU9P'
            . 'T09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09P/8AAEQgACAAI'
            . 'AwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMF'
            . 'BQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkq'
            . 'NDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqi'
            . 'o6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/E'
            . 'AB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMR'
            . 'BAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVG'
            . 'R0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKz'
            . 'tLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A'
            . '5uiiivsTzz//2Q==',
            true,
        );
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
