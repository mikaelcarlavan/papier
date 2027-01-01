<?php

declare(strict_types=1);

namespace Papier\Ui;

use Papier\Elements\Color;

/**
 * A text style of a {@see Theme}, resolved: every named value replaced by what
 * it stands for.  It is what an element reads to write its text.
 *
 * Get one from the rendering context: `$context->style('h1')`.
 */
final class TextStyle
{
    /**
     * @param string $font         Role of the font family in the theme (`body`, `heading`, `mono`…).
     * @param string $weight       `normal` or `bold`.
     * @param bool   $italic       Slanted face.
     * @param float  $size         Font size in points.
     * @param float  $lineHeight   Line height, as a multiple of the font size.
     * @param Color  $color        Text colour.
     * @param string $align        `left`, `center` or `right`.
     * @param float  $spaceBefore  Space above a block of this text, in points.
     * @param float  $spaceAfter   Space below it, in points.
     * @param float  $tracking     Space added after each character, in points.
     * @param bool   $uppercase    Whether the text is written in capitals.
     */
    public function __construct(
        public readonly string $font,
        public readonly string $weight,
        public readonly bool $italic,
        public readonly float $size,
        public readonly float $lineHeight,
        public readonly Color $color,
        public readonly string $align,
        public readonly float $spaceBefore,
        public readonly float $spaceAfter,
        public readonly float $tracking,
        public readonly bool $uppercase,
    ) {
    }

    /** The text as this style writes it: in capitals when the style says so. */
    public function transform(string $text): string
    {
        return $this->uppercase ? mb_strtoupper($text, 'UTF-8') : $text;
    }
}
