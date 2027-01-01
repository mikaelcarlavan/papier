<?php

declare(strict_types=1);

namespace Papier\Ui\Layout;

use Papier\Elements\Color;
use Papier\Font\Font;
use Papier\PdfDocument;
use Papier\Ui\{Shadow, TextStyle, Theme};

/**
 * What an element is handed to read the theme with while it is drawn: the
 * theme of the document, and the document to register fonts with.
 *
 * Every method takes either a value or a name of the theme, and gives the
 * value back:
 *
 *   $context->color('primary');    // a Color
 *   $context->space('md');         // 12.0
 *   $context->style('h1')->size;   // 26.0
 *   $context->fontName('h1');      // 'F2' — registered on first use
 *
 * A context is built by the document; an element receives it through
 * {@see \Papier\Elements\Themable::applyTheme()}.
 */
final class Context
{
    /**
     * @internal  Built by {@see PdfDocument}.
     *
     * @param \Closure(string, bool): string $registerFont  Standard font name or file path, and whether to
     *                                                      subset it => resource name.
     * @param \Closure(): int                $pageNumber    Number of the page being drawn, from 1.
     */
    public function __construct(
        private readonly PdfDocument $document,
        private readonly Theme $theme,
        private readonly \Closure $registerFont,
        private readonly \Closure $pageNumber,
    ) {
    }

    /** The theme in force. */
    public function theme(): Theme
    {
        return $this->theme;
    }

    /** The document being written. */
    public function document(): PdfDocument
    {
        return $this->document;
    }

    /** Number of the page being drawn, from 1. */
    public function pageNumber(): int
    {
        return ($this->pageNumber)();
    }

    // ── Named values ──────────────────────────────────────────────────────────

    /**
     * A colour of the theme by its name, the colour `'#rrggbb'` writes, or
     * the colour given.
     *
     * @throws \InvalidArgumentException  For a name the theme does not define.
     */
    public function color(Color|string $color): Color
    {
        return $this->theme->resolveColor($color);
    }

    /** As {@see self::color()}, for a setting that may say "no colour": null and `'none'` give null. */
    public function paint(Color|string|null $color): ?Color
    {
        return $this->theme->resolvePaint($color);
    }

    /** A font size: a number is in points, a string names a step of the scale of sizes. */
    public function size(float|string $size): float
    {
        return $this->theme->resolveLength('sizes', $size);
    }

    /** A spacing: a number is in points, a string names a step of the scale of spacings. */
    public function space(float|string $step): float
    {
        return $this->theme->resolveLength('spacing', $step);
    }

    /** A corner radius: a number is in points, a string names a radius of the theme. */
    public function radius(float|string $radius): float
    {
        return $this->theme->resolveLength('radii', $radius);
    }

    /** A line width: a number is in points, a string names a width of the theme. */
    public function border(float|string $width): float
    {
        return $this->theme->resolveLength('borders', $width);
    }

    /** A shadow of the theme by its name (`none` for no shadow), or the shadow given. */
    public function shadow(Shadow|string $shadow): Shadow
    {
        return $this->theme->resolveShadow($shadow);
    }

    /**
     * The settings of a variant of `table`, `field`, `button`, `box` or
     * `rule`, with those of the variants it extends; without a name, those of
     * the variant the theme uses by default, or nothing when it has none.
     * Names are left as they are: resolve them with the methods above.
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException  For a variant the theme does not define.
     */
    public function variant(string $section, ?string $name = null): array
    {
        return $this->theme->resolveVariant($section, $name);
    }

    // ── Text ──────────────────────────────────────────────────────────────────

    /**
     * A text style of the theme.
     *
     * @throws \InvalidArgumentException  For a style the theme does not define.
     */
    public function style(string $name): TextStyle
    {
        return $this->theme->resolveText($name);
    }

    /**
     * Resource name of the font of a style.  The font is registered with the
     * document the first time it is asked for, and only then.
     */
    public function fontName(TextStyle|string $style): string
    {
        $style = $this->styleOf($style);
        $face  = $this->theme->resolveFont($style->font)->face($style->weight === 'bold', $style->italic);
        return ($this->registerFont)($face['font'], $face['subset']);
    }

    /** The font of a style: what measures its text. */
    public function font(TextStyle|string $style): Font
    {
        $name = $this->fontName($style);
        return $this->document->getWriter()->getFontMetrics($name)
            ?? throw new \LogicException("The font \"$name\" is not registered with the document.");
    }

    /**
     * Width of a text on one line, in points, as the style writes it: in
     * capitals and with its letter spacing when the style has them.
     */
    public function textWidth(string $text, TextStyle|string $style): float
    {
        $style = $this->styleOf($style);
        $text  = $style->transform($text);
        return $this->font($style)->stringWidth($text, $style->size)
            + $style->tracking * max(0, mb_strlen($text, 'UTF-8') - 1);
    }

    /** Height of one line, in points. */
    public function lineHeight(TextStyle|string $style): float
    {
        $style = $this->styleOf($style);
        return $style->size * $style->lineHeight;
    }

    /**
     * Break a text into the lines that fit a width.  A line break in the text
     * starts a new line; a word wider than the width gets a line of its own.
     * The lines are as the style writes them: in capitals when it says so.
     *
     * @return string[]
     */
    public function wrap(string $text, TextStyle|string $style, float $width): array
    {
        $style = $this->styleOf($style);
        $font  = $this->font($style);
        $fits  = static fn(string $line): bool => $font->stringWidth($line, $style->size)
            + $style->tracking * max(0, mb_strlen($line, 'UTF-8') - 1) <= $width;

        $lines = [];
        foreach (explode("\n", $style->transform($text)) as $paragraph) {
            $current = '';
            foreach (preg_split('/\s+/', trim($paragraph)) ?: [] as $word) {
                $candidate = $current === '' ? $word : "$current $word";
                if ($current === '' || $fits($candidate)) {
                    $current = $candidate;
                } else {
                    $lines[] = $current;
                    $current = $word;
                }
            }
            $lines[] = $current;
        }
        return $lines;
    }

    /** Height of a text set on a width, in points. */
    public function textHeight(string $text, TextStyle|string $style, float $width): float
    {
        return count($this->wrap($text, $style, $width)) * $this->lineHeight($style);
    }

    private function styleOf(TextStyle|string $style): TextStyle
    {
        return $style instanceof TextStyle ? $style : $this->theme->resolveText($style);
    }
}
