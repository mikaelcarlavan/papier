<?php

declare(strict_types=1);

namespace Papier\Appearance;

use Papier\Content\ContentStream;
use Papier\Objects\{PdfDictionary, PdfName};

/**
 * An appearance stream being drawn: its content, the resources the content
 * names, and the area it covers.
 *
 * @internal
 */
final class Drawing
{
    public readonly ContentStream $cs;

    /** @var array<string, AppearanceFont>  Fonts by resource name. */
    public array $fonts = [];

    /** @var array<string, PdfDictionary>  Graphics state dictionaries by resource name. */
    public array $states = [];

    /** @var array{0: float, 1: float, 2: float, 3: float}|null  Extent of what was drawn. */
    public ?array $bounds = null;

    public function __construct()
    {
        $this->cs = new ContentStream(false);
    }

    /** Record that the drawing reaches ($x, $y), give or take $margin. */
    public function cover(float $x, float $y, float $margin = 0.0): void
    {
        $box = [$x - $margin, $y - $margin, $x + $margin, $y + $margin];
        $this->bounds = $this->bounds === null
            ? $box
            : [
                min($this->bounds[0], $box[0]), min($this->bounds[1], $box[1]),
                max($this->bounds[2], $box[2]), max($this->bounds[3], $box[3]),
            ];
    }

    /** Select $font at $size (Tf); the text shown next is encoded for it. */
    public function selectFont(AppearanceFont $font, float $size): void
    {
        $this->fonts[$font->name] = $font;
        $this->cs->raw((new PdfName($font->name))->toString() . ' ' . self::number($size) . " Tf\n");
        $this->cs->setActiveFont($font->font);
    }

    /** Apply a graphics state dictionary (gs), registering it as a resource. */
    public function graphicsState(PdfDictionary $state): void
    {
        $name = 'GS' . count($this->states);
        $this->states[$name] = $state;
        $this->cs->setExtGState($name);
    }

    /** A number as content streams write it: at most four decimals, no exponent. */
    public static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        return ($text === '' || $text === '-0') ? '0' : $text;
    }
}
