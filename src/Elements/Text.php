<?php

declare(strict_types=1);

namespace Papier\Elements;

use Papier\Content\ContentStream;
use Papier\Objects\{PdfDictionary, PdfName, PdfReal};
use Papier\Structure\PdfResources;
use Papier\Ui\Layout\Context;
use Papier\Ui\Theme;

/**
 * Single-line text element.
 *
 * Renders a single string of text at a fixed position using a registered
 * font.  For automatic word-wrapping across multiple lines, use
 * {@see TextBox} instead.
 *
 *   Text::write('Hello, World!')
 *       ->at(72, 720)
 *       ->font($fontName, 24)
 *       ->color(Color::hex('#1a1a1a'));
 *
 * The `$fontName` parameter must be a resource name returned by
 * {@see \Papier\PdfDocument::addFont()} (e.g. `'F1'`).
 *
 * Coordinates are in user-space points with the origin at the lower-left
 * corner of the page (default PDF coordinate system).
 *
 * When the document has a theme ({@see \Papier\PdfDocument::theme()}), the
 * text takes its font, size and colour from a text style of the theme — the
 * one named with {@see self::style()}, or `body` — and no font has to be
 * registered by hand:
 *
 *   Text::write('Quarterly sales')->at(72, 720)->style('h2');
 *
 * What `font()` and `color()` set always wins over the style.
 */
final class Text implements Element, Themable
{
    private float        $x        = 0;
    private float        $y        = 0;
    private string       $fontName = 'F1';
    private float        $fontSize = 12;
    private Color|string $color;
    private float        $opacity  = 1.0;

    /** Whether font() and color() were called: what they set is not the theme's to change. */
    private bool $fontSet  = false;
    private bool $colorSet = false;

    /** Name of the text style asked for with style(). */
    private ?string $style = null;

    /** Space added after each character, in points: from the text style. */
    private float $tracking = 0.0;

    /** The text as a style writes it (in capitals), when it differs from the text given. */
    private ?string $shown = null;

    /** The theme to draw the next render() with: set by applyTheme(), used once. */
    private ?Context $theme = null;

    private function __construct(private readonly string $text)
    {
        $this->color = Color::black();
    }

    /**
     * Create a text element with the given string content.
     *
     * @param string $text  The text to display.  Special PDF characters
     *                      `(`, `)`, and `\` are automatically escaped.
     */
    public static function write(string $text): self
    {
        return new self($text);
    }

    /**
     * Set the baseline anchor point in user-space points.
     *
     * The text baseline starts at (x, y).  The default origin is the
     * lower-left corner of the page.
     *
     * @param float $x  Horizontal position.
     * @param float $y  Vertical position (baseline).
     */
    public function at(float $x, float $y): self
    {
        $this->x = $x;
        $this->y = $y;
        return $this;
    }

    /**
     * Set the font resource name and size.
     *
     * @param string $fontName  Resource name returned by
     *                          {@see \Papier\PdfDocument::addFont()} (e.g. `'F1'`).
     * @param float  $size      Font size in points.
     */
    public function font(string $fontName, float $size): self
    {
        $this->fontName = $fontName;
        $this->fontSize = $size;
        $this->fontSet  = true;
        return $this;
    }

    /**
     * Write the text in a text style of the document's theme: its font, size
     * and colour, in capitals and with letter spacing when the style has them.
     *
     *   Text::write('Total due')->at(88, 708)->style('label');
     *
     * The document needs a theme by the time the element is added to its
     * page.  Without this call, a themed text is written in the `body` style
     * when the theme has one.
     *
     * @param string $name  Name of a text style of the theme (e.g. `'h1'`).
     */
    public function style(string $name): self
    {
        $this->style = $name;
        return $this;
    }

    /**
     * Set the text colour.
     *
     * @param Color|string $color  A {@see Color} instance — use {@see Color::rgb()},
     *                             {@see Color::hex()}, {@see Color::gray()}, etc. —
     *                             or a string: `'#rrggbb'`, or the name of a colour
     *                             of the document's theme.
     */
    public function color(Color|string $color): self
    {
        $this->color    = $color;
        $this->colorSet = true;
        return $this;
    }

    /**
     * Shorthand for setting an RGB colour without constructing a Color object.
     *
     * @param float $r Red   [0, 1].
     * @param float $g Green [0, 1].
     * @param float $b Blue  [0, 1].
     */
    public function rgb(float $r, float $g, float $b): self
    {
        $this->color    = Color::rgb($r, $g, $b);
        $this->colorSet = true;
        return $this;
    }

    /**
     * Set the fill opacity of the text.
     *
     * Implemented via an ExtGState (`/ca` parameter) registered in the page
     * resources.  Values outside [0, 1] are clamped.
     *
     * @param float $opacity  0.0 = fully transparent, 1.0 = fully opaque.
     */
    public function opacity(float $opacity): self
    {
        $this->opacity = max(0.0, min(1.0, $opacity));
        return $this;
    }

    public function applyTheme(Context $context): void
    {
        $this->theme = $context;
    }

    public function render(ContentStream $cs, PdfResources $resources): void
    {
        $context     = $this->theme;
        $this->theme = null;
        if ($context !== null) {
            $this->themed($context)->render($cs, $resources);
            return;
        }

        if ($this->style !== null) {
            Theme::needed('text style', $this->style);
        }
        if ($this->opacity < 1.0) {
            self::registerOpacity($this->opacity, $cs, $resources);
        }
        $cs->beginText();
        ($this->color instanceof Color ? $this->color : Theme::plainColor($this->color))->applyFill($cs);
        $cs->setFont($this->fontName, $this->fontSize);
        if ($this->tracking !== 0.0) {
            $cs->setCharSpacing($this->tracking);
        }
        $cs->setTextPosition($this->x, $this->y)
           ->showText($this->shown ?? $this->text);
        if ($this->tracking !== 0.0) {
            // The text state outlives the text object: leave none of it behind.
            $cs->setCharSpacing(0.0);
        }
        $cs->endText();
    }

    /**
     * This text with what the theme gives it: a copy in which every name is
     * replaced by its value, so that the element itself stays as it was set.
     */
    private function themed(Context $context): self
    {
        $copy  = clone $this;
        $style = $this->style !== null
            ? $context->style($this->style)
            : ($context->theme()->hasText('body') ? $context->style('body') : null);

        if ($style !== null) {
            if (!$this->fontSet) {
                $copy->fontName = $context->fontName($style);
                $copy->fontSize = $style->size;
            }
            if (!$this->colorSet) {
                $copy->color = $style->color;
            }
            $copy->tracking = $style->tracking;
            $copy->shown    = $style->uppercase ? $style->transform($this->text) : null;
        }
        $copy->style = null;
        $copy->color = $context->color($copy->color);
        return $copy;
    }

    /**
     * Register an opacity ExtGState and apply it via the `gs` operator.
     *
     * The ExtGState resource name follows the convention `GS_op_NN` where NN
     * is the opacity percentage (0–100).  Once registered it is reused across
     * all elements on the same page.
     *
     * @internal  Shared by all elements that support opacity.
     */
    static function registerOpacity(float $opacity, ContentStream $cs, PdfResources $resources): void
    {
        $name = 'GS_op_' . (int) round($opacity * 100);
        if (!$resources->getExtGStates()->has($name)) {
            $gs = new PdfDictionary();
            $gs->set('Type', new PdfName('ExtGState'));
            $gs->set('ca',   new PdfReal($opacity)); // fill opacity
            $gs->set('CA',   new PdfReal($opacity)); // stroke opacity
            $resources->addExtGState($name, $gs);
        }
        $cs->setExtGState($name);
    }
}
