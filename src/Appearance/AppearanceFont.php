<?php

declare(strict_types=1);

namespace Papier\Appearance;

use Papier\Font\Font;
use Papier\Objects\PdfObject;

/**
 * A font as an appearance stream uses it: the name it has in the stream's
 * resources, the font that encodes and measures the text, and what the
 * resource dictionary holds for that name.
 *
 * @internal
 */
final class AppearanceFont
{
    /**
     * @param string    $name       Resource name, without the leading slash.
     * @param Font      $font       Encodes the text and gives its width.
     * @param PdfObject $reference  The font dictionary, or an indirect
     *                              reference to it.
     */
    public function __construct(
        public readonly string $name,
        public readonly Font $font,
        public readonly PdfObject $reference,
    ) {
    }

    /** Width of $text at $size, in points. */
    public function width(string $text, float $size): float
    {
        return $this->font->stringWidth($text, $size);
    }
}
