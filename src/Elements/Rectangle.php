<?php

declare(strict_types=1);

namespace Papier\Elements;

use Papier\Content\ContentStream;
use Papier\Objects\{PdfDictionary, PdfName, PdfReal};
use Papier\Structure\PdfResources;
use Papier\Ui\Layout\Context;
use Papier\Ui\{Shadow, Theme};

/**
 * Filled and/or stroked rectangle element.
 *
 * Draws an axis-aligned rectangle.  Both fill and stroke are optional —
 * supply at least one for the element to be visible.
 *
 *   Rectangle::create(72, 700, 200, 50)
 *       ->fill(Color::hex('#e8f0fe'))
 *       ->stroke(Color::hex('#4a6fa5'), 1.5);
 *
 *   Rectangle::create(0, 780, 595, 61)
 *       ->fill(Color::rgb(0.2, 0.3, 0.6));
 *
 * Coordinates follow the standard PDF convention: `x` and `y` are the
 * lower-left corner; width and height extend right and upward.
 *
 * The corners may be rounded and the rectangle may cast a shadow:
 *
 *   Rectangle::create(72, 640, 220, 96)
 *       ->fill(Color::white())
 *       ->radius(6)
 *       ->shadow(Shadow::soft(dy: 2, blur: 6, color: Color::black()));
 *
 * When the document has a theme ({@see \Papier\PdfDocument::theme()}),
 * colours, radius and shadow may be given by their name in the theme, and
 * {@see self::variant()} applies a whole box variant at once:
 *
 *   Rectangle::create(72, 640, 220, 96)->variant('card');
 *   Rectangle::create(312, 640, 211, 96)->fill('subtle')->stroke('line', 0.5)->radius('md');
 */
final class Rectangle implements Element, Themable
{
    private float             $x           = 0;
    private float             $y           = 0;
    private float             $w           = 100;
    private float             $h           = 50;
    private Color|string|null $fillColor   = null;
    private Color|string|null $strokeColor = null;
    private float             $lineWidth   = 1.0;
    private float             $opacity     = 1.0;

    /** Corner radius: points, or the name of a radius of the theme. */
    private float|string $radius = 0.0;

    /** The shadow, or the name of a shadow of the theme. */
    private Shadow|string|null $shadow = null;

    /** Which settings were given explicitly: what they set is not the theme's to change. */
    private bool $fillSet   = false;
    private bool $strokeSet = false;
    private bool $radiusSet = false;
    private bool $shadowSet = false;

    /** Name of the box variant asked for with variant(). */
    private ?string $variant = null;

    /** The theme to draw the next render() with: set by applyTheme(), used once. */
    private ?Context $theme = null;

    private function __construct() {}

    /**
     * Create a rectangle with an initial position and size.
     *
     * @param float $x  Lower-left X position in points.
     * @param float $y  Lower-left Y position in points.
     * @param float $w  Width in points.
     * @param float $h  Height in points.
     */
    public static function create(
        float $x = 0, float $y = 0, float $w = 100, float $h = 50
    ): self {
        $r    = new self();
        $r->x = $x;
        $r->y = $y;
        $r->w = $w;
        $r->h = $h;
        return $r;
    }

    /**
     * Reposition the rectangle's lower-left corner.
     *
     * @param float $x  Horizontal position in points.
     * @param float $y  Vertical position in points.
     */
    public function at(float $x, float $y): self
    {
        $this->x = $x;
        $this->y = $y;
        return $this;
    }

    /**
     * Set the dimensions of the rectangle.
     *
     * @param float $w  Width in points.
     * @param float $h  Height in points.
     */
    public function size(float $w, float $h): self
    {
        $this->w = $w;
        $this->h = $h;
        return $this;
    }

    /**
     * Set the fill colour.
     *
     * @param Color|string $color  Interior fill colour: a {@see Color}, `'#rrggbb'`,
     *                             or the name of a colour of the document's theme.
     */
    public function fill(Color|string $color): self
    {
        $this->fillColor = $color;
        $this->fillSet   = true;
        return $this;
    }

    /**
     * Set the stroke (border) colour and line width.
     *
     * @param Color|string $color      Border colour: a {@see Color}, `'#rrggbb'`, or
     *                                 the name of a colour of the document's theme.
     * @param float        $lineWidth  Border line width in points (default 1.0).
     */
    public function stroke(Color|string $color, float $lineWidth = 1.0): self
    {
        $this->strokeColor = $color;
        $this->lineWidth   = $lineWidth;
        $this->strokeSet   = true;
        return $this;
    }

    /** Remove any fill colour (makes the rectangle transparent inside). */
    public function noFill(): self  { $this->fillColor  = null; $this->fillSet = true; return $this; }

    /** Remove any stroke colour (makes the rectangle borderless). */
    public function noStroke(): self { $this->strokeColor = null; $this->strokeSet = true; return $this; }

    /**
     * Round the corners.
     *
     * A radius larger than half the shorter side is brought back to it: a
     * square then becomes a circle, a wide rectangle a pill.
     *
     * @param float|string $radius  Radius in points, or the name of a radius
     *                              of the document's theme (e.g. `'md'`).
     */
    public function radius(float|string $radius): self
    {
        $this->radius    = $radius;
        $this->radiusSet = true;
        return $this;
    }

    /**
     * Cast a drop shadow, drawn under the rectangle.
     *
     * A shadow is made of translucent layers: it needs a PDF version that has
     * transparency (1.4 or later), which PDF/A-1 does not allow.
     *
     * @param Shadow|string $shadow  A {@see Shadow}, or the name of a shadow
     *                               of the document's theme (e.g. `'sm'`;
     *                               `'none'` for no shadow).
     */
    public function shadow(Shadow|string $shadow): self
    {
        $this->shadow    = $shadow;
        $this->shadowSet = true;
        return $this;
    }

    /**
     * Draw the rectangle as a box of the document's theme: its background,
     * border, corner radius and shadow.  What `fill()`, `stroke()`,
     * `radius()` and `shadow()` set wins over the variant.
     *
     * The document needs a theme by the time the element is added to its page.
     *
     * @param string $name  Name of a box variant of the theme (e.g. `'card'`).
     */
    public function variant(string $name): self
    {
        $this->variant = $name;
        return $this;
    }

    /**
     * Set the overall opacity of both fill and stroke.
     *
     * Implemented via a named ExtGState.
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

        if ($this->variant !== null) {
            Theme::needed('box variant', $this->variant);
        }
        $fill   = $this->fillColor   instanceof Color || $this->fillColor   === null ? $this->fillColor   : Theme::plainColor($this->fillColor);
        $stroke = $this->strokeColor instanceof Color || $this->strokeColor === null ? $this->strokeColor : Theme::plainColor($this->strokeColor);
        $radius = $this->radius === 0.0 ? 0.0 : min(max(0.0, Theme::plainLength($this->radius, 'radius')), abs($this->w) / 2, abs($this->h) / 2);

        if ($this->shadow !== null) {
            $this->drawShadow($cs, $resources, $radius, $fill !== null && $this->opacity >= 1.0);
        }

        $cs->save();
        if ($this->opacity < 1.0) {
            Text::registerOpacity($this->opacity, $cs, $resources);
        }

        $hasFill   = $fill   !== null;
        $hasStroke = $stroke !== null;

        if ($hasFill)   { $fill->applyFill($cs); }
        if ($hasStroke) {
            $stroke->applyStroke($cs);
            $cs->setLineWidth($this->lineWidth);
        }

        if ($radius > 0.0) {
            self::roundedPath(
                $cs,
                min($this->x, $this->x + $this->w),
                min($this->y, $this->y + $this->h),
                abs($this->w),
                abs($this->h),
                $radius,
            );
            if ($hasFill && $hasStroke) {
                $cs->fillStroke();
            } elseif ($hasFill) {
                $cs->fill();
            } elseif ($hasStroke) {
                $cs->stroke();
            } else {
                $cs->endPath();
            }
        } else {
            $cs->drawRect($this->x, $this->y, $this->w, $this->h, $hasFill, $hasStroke);
        }
        $cs->restore();
    }

    /**
     * This rectangle with what the theme gives it: a copy in which every name
     * is replaced by its value, so that the element itself stays as it was
     * set.
     */
    private function themed(Context $context): self
    {
        $copy = clone $this;
        if ($this->variant !== null) {
            $box = $context->variant('box', $this->variant);
            if (!$this->fillSet && isset($box['background'])) {
                $copy->fillColor = $box['background'];
            }
            if (!$this->strokeSet && isset($box['border'])) {
                $copy->strokeColor = $box['border'];
                if (isset($box['borderWidth'])) {
                    $copy->lineWidth = $context->border($box['borderWidth']);
                }
            }
            if (!$this->radiusSet && isset($box['radius'])) {
                $copy->radius = $box['radius'];
            }
            if (!$this->shadowSet && isset($box['shadow'])) {
                $copy->shadow = $box['shadow'];
            }
        }

        $copy->variant     = null;
        $copy->fillColor   = $context->paint($copy->fillColor);
        $copy->strokeColor = $context->paint($copy->strokeColor);
        if ($copy->strokeColor !== null && $copy->lineWidth <= 0.0) {
            $copy->strokeColor = null;
        }
        $copy->radius = $context->radius($copy->radius);
        if ($copy->shadow !== null) {
            $copy->shadow = self::withColors($context->shadow($copy->shadow), $context);
        }
        return $copy;
    }

    /** The shadow with the names of its colours replaced by the colours of the theme. */
    private static function withColors(Shadow $shadow, Context $context): Shadow
    {
        $resolved = Shadow::none();
        foreach ($shadow->layers() as $layer) {
            $resolved = $resolved->plus(Shadow::layer(
                $layer['dx'], $layer['dy'], $layer['spread'], $context->color($layer['color']), $layer['opacity'],
            ));
        }
        return $resolved;
    }

    /**
     * Paint the layers of the shadow, each one the shape of the rectangle,
     * shifted and grown.
     *
     * Under an opaque rectangle the layers are painted whole.  Under one that
     * lets them show — no fill, or an opacity below 1 — they are kept outside
     * its outline, as a shadow falls around a sheet and not through it.
     */
    private function drawShadow(ContentStream $cs, PdfResources $resources, float $radius, bool $covered): void
    {
        if (is_string($this->shadow)) {
            throw new \LogicException(
                "The shadow \"{$this->shadow}\" is a name of a theme, and the page has none."
                . ' Give the document a theme ($doc->theme(…)) before adding the element, or pass a Shadow.'
            );
        }
        $layers = $this->shadow?->layers() ?? [];
        if ($layers === []) {
            return;
        }

        // Normalise a rectangle given with a negative width or height.
        $x = min($this->x, $this->x + $this->w);
        $y = min($this->y, $this->y + $this->h);
        $w = abs($this->w);
        $h = abs($this->h);

        $cs->save();
        if (!$covered) {
            $reach = 0.0;
            foreach ($layers as $layer) {
                $reach = max($reach, abs($layer['dx']) + abs($layer['dy']) + max(0.0, $layer['spread']));
            }
            $cs->rectangle($x - $reach - 1, $y - $reach - 1, $w + 2 * $reach + 2, $h + 2 * $reach + 2);
            self::roundedPath($cs, $x, $y, $w, $h, $radius);
            $cs->clipEvenOdd()->endPath();
        }
        foreach ($layers as $layer) {
            $grow   = $layer['spread'];
            $alpha  = $layer['opacity'] * $this->opacity;
            $width  = $w + 2 * $grow;
            $height = $h + 2 * $grow;
            if ($alpha <= 0.0 || $width <= 0.0 || $height <= 0.0) {
                continue;
            }
            self::registerShadowOpacity($alpha, $cs, $resources);
            Theme::plainColor($layer['color'])->applyFill($cs);
            self::roundedPath(
                $cs,
                $x - $grow + $layer['dx'],
                $y - $grow - $layer['dy'],
                $width,
                $height,
                min(max(0.0, $radius + $grow), $width / 2, $height / 2),
            );
            $cs->fill();
        }
        $cs->restore();
    }

    /**
     * Select the fill opacity of a shadow layer.  The layers of a soft shadow
     * are a few percent each: their graphics states are named to a hundredth
     * of a percent, where {@see Text::registerOpacity()} rounds to a percent.
     */
    private static function registerShadowOpacity(float $opacity, ContentStream $cs, PdfResources $resources): void
    {
        $steps = (int) round($opacity * 10000);
        $name  = 'GS_sh_' . $steps;
        if (!$resources->getExtGStates()->has($name)) {
            $gs = new PdfDictionary();
            $gs->set('Type', new PdfName('ExtGState'));
            $gs->set('ca',   new PdfReal($steps / 10000));
            $resources->addExtGState($name, $gs);
        }
        $cs->setExtGState($name);
    }

    /**
     * Append the outline of a rectangle with rounded corners to the current
     * path, as a closed subpath: four lines joined by four quarter circles,
     * each approximated by a Bézier curve.  A radius of 0 gives a plain
     * rectangle.
     */
    private static function roundedPath(ContentStream $cs, float $x, float $y, float $w, float $h, float $r): void
    {
        if ($r <= 0.0) {
            $cs->rectangle($x, $y, $w, $h);
            return;
        }
        $k = $r * (1 - 0.5523); // distance from a corner to the control points
        $cs->moveTo($x + $r, $y)
           ->lineTo($x + $w - $r, $y)
           ->curveTo($x + $w - $k, $y, $x + $w, $y + $k, $x + $w, $y + $r)
           ->lineTo($x + $w, $y + $h - $r)
           ->curveTo($x + $w, $y + $h - $k, $x + $w - $k, $y + $h, $x + $w - $r, $y + $h)
           ->lineTo($x + $r, $y + $h)
           ->curveTo($x + $k, $y + $h, $x, $y + $h - $k, $x, $y + $h - $r)
           ->lineTo($x, $y + $r)
           ->curveTo($x, $y + $k, $x + $k, $y, $x + $r, $y)
           ->closePath();
    }
}
