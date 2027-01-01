<?php

declare(strict_types=1);

namespace Papier\Appearance;

/**
 * A default appearance string (`/DA`, ISO 32000-1 §12.7.3.3) taken apart: the
 * font it selects, its size, and the colour it sets for the text.
 *
 * @internal
 */
final class DefaultAppearance
{
    private const NUMBER = '[+-]?(?:\d+\.?\d*|\.\d+)';

    /**
     * @param string|null $fontName  Font resource name, null when the string
     *                               selects no font.
     * @param float       $fontSize  Size in points; 0 means "fit the field".
     * @param float[]     $color     Text colour: 1 (grey), 3 (RGB) or 4 (CMYK)
     *                               components.  Black when the string sets none.
     */
    public function __construct(
        public readonly ?string $fontName,
        public readonly float $fontSize,
        public readonly array $color,
    ) {
    }

    public static function parse(string $da): self
    {
        $fontName = null;
        $fontSize = 0.0;
        if (preg_match('~/([^\s/\[\]<>(){}%]+)\s+(' . self::NUMBER . ')\s+Tf~', $da, $m) === 1) {
            // A name is written with #xx for the characters it cannot hold as they are.
            $fontName = (string) preg_replace_callback(
                '/#([0-9A-Fa-f]{2})/',
                static fn(array $hex): string => chr((int) hexdec($hex[1])),
                $m[1],
            );
            $fontSize = max(0.0, (float) $m[2]);
        }

        // The last non-stroking colour operator wins, as it would in a content stream.
        $color = [0.0];
        $found = preg_match_all(
            '~((?:' . self::NUMBER . '\s+){1,4})(g|rg|k)(?![A-Za-z*])~',
            $da,
            $all,
            PREG_SET_ORDER,
        );
        if ($found) {
            foreach ($all as $match) {
                $components = array_map('floatval', preg_split('/\s+/', trim($match[1])) ?: []);
                $expected   = ['g' => 1, 'rg' => 3, 'k' => 4][$match[2]];
                if (count($components) >= $expected) {
                    $color = array_map(
                        static fn(float $v): float => max(0.0, min(1.0, $v)),
                        array_slice($components, -$expected),
                    );
                }
            }
        }

        return new self($fontName, $fontSize, $color);
    }
}
