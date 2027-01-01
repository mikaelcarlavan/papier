<?php

declare(strict_types=1);

namespace Papier\Ui;

use Papier\Elements\Color;

/**
 * A theme: named values (colours, fonts, scales), text styles, and the default
 * appearance of each kind of element.
 *
 * A theme is put on a document and applies to what is added afterwards:
 *
 *   $doc  = PdfDocument::create()->theme(Theme::default());
 *   $page = $doc->addPage();
 *   $page->add(
 *       Text::write('Sales')->at(36, 790)->style('h2'),
 *       Rectangle::create(36, 640, 220, 96)->variant('card'),
 *   );
 *
 * Nothing is themed without one: a document that has no theme is written as
 * before.
 *
 * Three rules hold throughout:
 *   - a number is a length in points, a string is a name of the theme
 *     (`size: 12` or `size: 'lg'`);
 *   - a colour is a {@see Color}, `'#rrggbb'`, or the name of a colour of the
 *     theme; in a variant, `'none'` stands for no colour at all;
 *   - what an element was told explicitly always wins over its variant or
 *     style, which wins over the theme's default for that kind of element.
 *
 * A theme is data: it is read from an array or a file, merged with another
 * one ({@see self::extend()}) and written back ({@see self::toArray()}).
 */
final class Theme
{
    /** The scales: name => length in points. */
    private const SCALES = ['sizes', 'spacing', 'radii', 'borders'];

    /** The sections made of named variants, with the variant used when none is named. */
    private const VARIANTS = [
        'text' => 'body', 'table' => 'default', 'field' => 'default',
        'button' => 'solid', 'box' => 'default', 'rule' => 'default',
    ];

    /** The sections made of one group of settings. */
    private const GROUPS = ['page', 'formats', 'link', 'header', 'footer'];

    /** What a section is called in an error message. */
    private const NOUNS = [
        'text' => 'text style', 'table' => 'table variant', 'field' => 'field variant',
        'button' => 'button variant', 'box' => 'box variant', 'rule' => 'rule variant',
    ];

    /** The settings of each section, and the kind of value each one takes. */
    private const SETTINGS = [
        'text' => [
            'font' => 'name', 'weight' => 'weight', 'italic' => 'bool', 'size' => 'length',
            'lineHeight' => 'number', 'color' => 'color', 'align' => 'align',
            'spaceBefore' => 'length', 'spaceAfter' => 'length', 'tracking' => 'number',
            'uppercase' => 'bool', 'extends' => 'name',
        ],
        'table' => [
            'text' => 'name', 'headerText' => 'name', 'headerBg' => 'color', 'headerColor' => 'color',
            'footerText' => 'name', 'footerBg' => 'color', 'rowBg' => 'color', 'altRowBg' => 'color',
            'border' => 'color', 'borderWidth' => 'length', 'innerBorder' => 'color',
            'innerBorderWidth' => 'length', 'paddingX' => 'length', 'paddingY' => 'length', 'extends' => 'name',
        ],
        'field' => [
            'text' => 'name', 'label' => 'name', 'help' => 'name', 'background' => 'color',
            'border' => 'color', 'borderWidth' => 'length', 'borderStyle' => 'borderStyle',
            'radius' => 'length', 'height' => 'length', 'paddingX' => 'length', 'check' => 'color',
            'extends' => 'name',
        ],
        'button' => [
            'text' => 'name', 'background' => 'color', 'color' => 'color', 'border' => 'color',
            'radius' => 'length', 'paddingX' => 'length', 'paddingY' => 'length', 'extends' => 'name',
        ],
        'box' => [
            'background' => 'color', 'border' => 'color', 'borderWidth' => 'length', 'radius' => 'length',
            'shadow' => 'name', 'padding' => 'length', 'extends' => 'name',
        ],
        'rule' => ['color' => 'color', 'width' => 'length', 'dash' => 'numbers', 'extends' => 'name'],
        'link' => ['color' => 'color', 'underline' => 'bool'],
        'header' => ['text' => 'name', 'rule' => 'color', 'height' => 'length'],
        'footer' => ['text' => 'name', 'rule' => 'color', 'height' => 'length'],
        'page' => ['size' => 'numbers', 'landscape' => 'bool', 'margins' => 'margins'],
        'formats' => [
            'decimal' => 'text', 'thousands' => 'text', 'currency' => 'text',
            'currencyAfter' => 'bool', 'date' => 'text',
        ],
    ];

    /** @var array<string, Color|string>  Name => colour, or name of another colour. */
    private array $colors = [];

    /** @var array<string, FontFamily>  Role => family. */
    private array $fonts = [];

    /** @var array<string, array<string, float>>  Scale => name => points. */
    private array $scales = ['sizes' => [], 'spacing' => [], 'radii' => [], 'borders' => []];

    /** @var array<string, Shadow> */
    private array $shadows = [];

    /** @var array<string, array<string, array<string, mixed>>>  Section => variant => settings. */
    private array $variants = ['text' => [], 'table' => [], 'field' => [], 'button' => [], 'box' => [], 'rule' => []];

    /** @var array<string, array<string, mixed>>  Section => settings. */
    private array $groups = ['page' => [], 'formats' => [], 'link' => [], 'header' => [], 'footer' => []];

    /** @var array<string, array<string, mixed>>  Component class => settings. */
    private array $components = [];

    private function __construct()
    {
    }

    // ── Factories ─────────────────────────────────────────────────────────────

    /**
     * An empty theme: no value, no style, no default.  A document that is
     * given this theme is written as a document that has none.
     */
    public static function create(): self
    {
        return new self();
    }

    /** The theme that ships with the library, ready to be changed. */
    public static function default(): self
    {
        return self::preset('default');
    }

    /**
     * One of the themes that ship with the library: `default`, `slate` or
     * `editorial`.  Each call gives a theme of its own, free to be changed.
     *
     * @throws \InvalidArgumentException  For any other name.
     */
    public static function preset(string $name): self
    {
        $presets = self::presets();
        if (!isset($presets[$name])) {
            throw new \InvalidArgumentException(self::unknown('preset', $name, array_keys($presets)));
        }
        $theme = self::fromArray($presets['default']);
        return $name === 'default' ? $theme : $theme->extend($presets[$name]);
    }

    /**
     * A theme described by an array, of the shape {@see self::toArray()} gives.
     *
     * @param array<mixed> $tokens
     *
     * @throws \InvalidArgumentException  If a section, a setting or a value is not one a theme has.
     */
    public static function fromArray(array $tokens): self
    {
        $theme = new self();
        $theme->merge($tokens);
        return $theme;
    }

    /**
     * A theme read from a `.json` file, or from a `.php` file that returns an
     * array.  A PHP file is run: read only files you trust.
     *
     * The relative paths of font files are read from the directory of the
     * theme file.
     *
     * @throws \RuntimeException          If the file cannot be read.
     * @throws \InvalidArgumentException  If it does not hold a theme.
     */
    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException("Cannot read the theme file: $path");
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === 'php') {
            $tokens = require $path;
        } elseif ($extension === 'json') {
            try {
                $tokens = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \InvalidArgumentException("The theme file $path is not valid JSON: " . $e->getMessage(), 0, $e);
            }
        } else {
            throw new \InvalidArgumentException("A theme file is a .json or a .php file, got: $path");
        }
        if (!is_array($tokens)) {
            throw new \InvalidArgumentException("The theme file $path does not hold an array.");
        }

        $theme     = self::fromArray($tokens);
        $directory = dirname($path);
        foreach ($theme->fonts as $role => $family) {
            $theme->fonts[$role] = $family->relativeTo($directory);
        }
        return $theme;
    }

    /**
     * The theme as plain data, ready for `json_encode()`.  Sections that hold
     * nothing are left out.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [];
        if ($this->colors !== []) {
            $out['colors'] = array_map(self::colorToData(...), $this->colors);
        }
        if ($this->fonts !== []) {
            $out['fonts'] = array_map(static fn(FontFamily $family): array => $family->toArray(), $this->fonts);
        }
        foreach (self::SCALES as $scale) {
            if ($this->scales[$scale] !== []) {
                $out[$scale] = $this->scales[$scale];
            }
        }
        if ($this->shadows !== []) {
            $out['shadows'] = array_map(static fn(Shadow $shadow): array => $shadow->toArray(), $this->shadows);
        }
        foreach (['page', 'formats'] as $group) {
            if ($this->groups[$group] !== []) {
                $out[$group] = self::export($this->groups[$group]);
            }
        }
        foreach (array_keys(self::VARIANTS) as $section) {
            if ($this->variants[$section] !== []) {
                $out[$section] = array_map(self::export(...), $this->variants[$section]);
            }
        }
        foreach (['link', 'header', 'footer'] as $group) {
            if ($this->groups[$group] !== []) {
                $out[$group] = self::export($this->groups[$group]);
            }
        }
        if ($this->components !== []) {
            $out['components'] = array_map(self::export(...), $this->components);
        }
        return $out;
    }

    /**
     * A new theme: this one with $overrides on top.  This theme is left as it
     * is.
     *
     * Values of the same name are replaced; a style or a variant of the same
     * name keeps the settings that $overrides does not mention.
     *
     *   $client = $house->extend([
     *       'colors' => ['primary' => '#9d174d'],
     *       'text'   => ['h1' => ['size' => 30]],
     *   ]);
     *
     * @param self|array<mixed> $overrides  Another theme, or an array of the shape of {@see self::toArray()}.
     */
    public function extend(self|array $overrides): self
    {
        $copy = clone $this;
        $copy->merge($overrides instanceof self ? $overrides->toArray() : $overrides);
        return $copy;
    }

    // ── Named values ──────────────────────────────────────────────────────────

    /**
     * Name a colour.
     *
     * @param Color|string $value  A {@see Color}, `'#rrggbb'`, or the name of another colour of the theme.
     */
    public function color(string $name, Color|string $value): static
    {
        return $this->colors([$name => $value]);
    }

    /**
     * Name several colours at once.
     *
     * @param array<string, mixed> $colors  Name => colour.
     */
    public function colors(array $colors): static
    {
        foreach ($colors as $name => $value) {
            $name = (string) $name;
            if ($name === '' || $name === 'none' || str_starts_with($name, '#')) {
                throw new \InvalidArgumentException("\"$name\" cannot be the name of a colour.");
            }
            $this->colors[$name] = self::colorFromData($value, "colors.$name");
        }
        return $this;
    }

    /**
     * Give a font family to a role: `body`, `heading`, `mono`, or a role of
     * your own.  A text style names the role, not the font.
     */
    public function font(string $role, FontFamily $family): static
    {
        $this->fonts[$role] = $family;
        return $this;
    }

    /**
     * The scale of font sizes, in points.
     *
     * @param array<string, int|float> $sizes  Name => size.
     */
    public function sizes(array $sizes): static
    {
        return $this->scale('sizes', $sizes);
    }

    /**
     * The scale of spacings, in points: what margins and paddings name.
     *
     * @param array<string, int|float> $steps  Name => length.
     */
    public function spacing(array $steps): static
    {
        return $this->scale('spacing', $steps);
    }

    /**
     * The scale of corner radii, in points.
     *
     * @param array<string, int|float> $radii  Name => radius.
     */
    public function radii(array $radii): static
    {
        return $this->scale('radii', $radii);
    }

    /**
     * The scale of line widths, in points.
     *
     * @param array<string, int|float> $widths  Name => width.
     */
    public function borders(array $widths): static
    {
        return $this->scale('borders', $widths);
    }

    /** Name a shadow. */
    public function shadow(string $name, Shadow $shadow): static
    {
        if ($name === '' || $name === 'none') {
            throw new \InvalidArgumentException("\"$name\" cannot be the name of a shadow.");
        }
        $this->shadows[$name] = $shadow;
        return $this;
    }

    /**
     * Size, orientation and margins of the pages a layout creates.  Pages
     * added with {@see \Papier\PdfDocument::addPage()} keep the size they are
     * given.
     *
     * @param float[]|null     $size     Width and height in points, e.g. `PdfPage::SIZE_A4`.
     * @param float|float[]|null $margins  One value, or top, right, bottom, left.
     */
    public function page(?array $size = null, ?bool $landscape = null, float|array|null $margins = null): static
    {
        return $this->group('page', compact('size', 'landscape', 'margins'));
    }

    /** How numbers, amounts and dates are written by the components that show data. */
    public function formats(
        ?string $decimal = null,
        ?string $thousands = null,
        ?string $currency = null,
        ?bool $currencyAfter = null,
        ?string $date = null,
    ): static {
        return $this->group('formats', compact('decimal', 'thousands', 'currency', 'currencyAfter', 'date'));
    }

    // ── Text styles ───────────────────────────────────────────────────────────

    /**
     * Define a text style, or add to one.  Only the arguments that are given
     * change; `extends` starts from another style.
     *
     *   $theme->text('h1', font: 'heading', weight: 'bold', size: '3xl', color: 'ink')
     *         ->text('h2', extends: 'h1', size: '2xl');
     *
     * A setting that neither the style nor the styles it extends give has a
     * plain value: the `body` font, regular, 12 points, black, aligned left.
     *
     * @param string|null $font    Role of a font family of the theme.
     * @param string|null $weight  `normal` or `bold`.
     * @param float|null  $lineHeight  As a multiple of the font size.
     * @param string|null $align   `left`, `center` or `right`.
     * @param float|null  $tracking  Space added after each character, in points.
     */
    public function text(
        string $name,
        ?string $font = null,
        ?string $weight = null,
        ?bool $italic = null,
        float|string|null $size = null,
        ?float $lineHeight = null,
        Color|string|null $color = null,
        ?string $align = null,
        float|string|null $spaceBefore = null,
        float|string|null $spaceAfter = null,
        ?float $tracking = null,
        ?bool $uppercase = null,
        ?string $extends = null,
    ): static {
        return $this->define('text', $name, compact(
            'font', 'weight', 'italic', 'size', 'lineHeight', 'color', 'align',
            'spaceBefore', 'spaceAfter', 'tracking', 'uppercase', 'extends',
        ));
    }

    // ── Element defaults ──────────────────────────────────────────────────────

    /**
     * Appearance of tables.  Without a first argument this sets the default
     * one; with a name it defines a variant, used with `->variant('name')`.
     *
     * `text`, `headerText` and `footerText` name text styles.
     */
    public function table(
        string $variant = 'default',
        ?string $text = null,
        ?string $headerText = null,
        Color|string|null $headerBg = null,
        Color|string|null $headerColor = null,
        ?string $footerText = null,
        Color|string|null $footerBg = null,
        Color|string|null $rowBg = null,
        Color|string|null $altRowBg = null,
        Color|string|null $border = null,
        float|string|null $borderWidth = null,
        Color|string|null $innerBorder = null,
        float|string|null $innerBorderWidth = null,
        float|string|null $paddingX = null,
        float|string|null $paddingY = null,
        ?string $extends = null,
    ): static {
        return $this->define('table', $variant, compact(
            'text', 'headerText', 'headerBg', 'headerColor', 'footerText', 'footerBg', 'rowBg', 'altRowBg',
            'border', 'borderWidth', 'innerBorder', 'innerBorderWidth', 'paddingX', 'paddingY', 'extends',
        ));
    }

    /**
     * Appearance of form fields, and of what goes with them: label, help text.
     *
     * Give the border of a field a whole number of points.  A viewer draws a
     * field again once the user has typed in it, from the entries of the
     * field.  In the viewer of Chromium, as tried in January 2027, a border
     * of 0.5 or 0.75 point was gone after that, and one of 1.5 points came
     * back one point wide; borders of 1 and 2 points were kept.
     *
     * @param float|string|null $borderWidth  Width of the border, in points or by the name of a border of the theme.
     * @param string|null $borderStyle  `solid`, `dashed` or `underline`.
     * @param Color|string|null $check  Colour of the mark of a check box or a radio button.
     */
    public function field(
        string $variant = 'default',
        ?string $text = null,
        ?string $label = null,
        ?string $help = null,
        Color|string|null $background = null,
        Color|string|null $border = null,
        float|string|null $borderWidth = null,
        ?string $borderStyle = null,
        float|string|null $radius = null,
        float|string|null $height = null,
        float|string|null $paddingX = null,
        Color|string|null $check = null,
        ?string $extends = null,
    ): static {
        return $this->define('field', $variant, compact(
            'text', 'label', 'help', 'background', 'border', 'borderWidth', 'borderStyle',
            'radius', 'height', 'paddingX', 'check', 'extends',
        ));
    }

    /** Appearance of buttons: drawn links and form buttons. */
    public function button(
        string $variant = 'solid',
        ?string $text = null,
        Color|string|null $background = null,
        Color|string|null $color = null,
        Color|string|null $border = null,
        float|string|null $radius = null,
        float|string|null $paddingX = null,
        float|string|null $paddingY = null,
        ?string $extends = null,
    ): static {
        return $this->define('button', $variant, compact(
            'text', 'background', 'color', 'border', 'radius', 'paddingX', 'paddingY', 'extends',
        ));
    }

    /**
     * Appearance of boxes: background, border, corner radius, shadow, padding.
     *
     * @param string|null $shadow  Name of a shadow of the theme, or `none`.
     */
    public function box(
        string $variant = 'default',
        Color|string|null $background = null,
        Color|string|null $border = null,
        float|string|null $borderWidth = null,
        float|string|null $radius = null,
        ?string $shadow = null,
        float|string|null $padding = null,
        ?string $extends = null,
    ): static {
        return $this->define('box', $variant, compact(
            'background', 'border', 'borderWidth', 'radius', 'shadow', 'padding', 'extends',
        ));
    }

    /**
     * Appearance of rules (lines).
     *
     * @param float[]|null $dash  Lengths of the dashes and of the gaps, in points; empty for a solid line.
     */
    public function rule(
        string $variant = 'default',
        Color|string|null $color = null,
        float|string|null $width = null,
        ?array $dash = null,
        ?string $extends = null,
    ): static {
        return $this->define('rule', $variant, compact('color', 'width', 'dash', 'extends'));
    }

    /** Appearance of links. */
    public function link(Color|string|null $color = null, ?bool $underline = null): static
    {
        return $this->group('link', compact('color', 'underline'));
    }

    /** Appearance of the running header: text style, rule, height kept at the top of each page. */
    public function header(?string $text = null, Color|string|null $rule = null, float|string|null $height = null): static
    {
        return $this->group('header', compact('text', 'rule', 'height'));
    }

    /** Appearance of the running footer. */
    public function footer(?string $text = null, Color|string|null $rule = null, float|string|null $height = null): static
    {
        return $this->group('footer', compact('text', 'rule', 'height'));
    }

    /**
     * Default settings of a component, by its class name: setting => value.
     *
     * @param array<string, mixed> $defaults
     */
    public function component(string $class, array $defaults): static
    {
        $this->components[$class] = self::import($defaults) + ($this->components[$class] ?? []);
        return $this;
    }

    // ── Reading a theme ───────────────────────────────────────────────────────
    //
    // Elements read a theme through the rendering context
    // (Papier\Ui\Layout\Context), which calls the methods below.

    /** Whether the theme has a text style of this name. */
    public function hasText(string $name): bool
    {
        return isset($this->variants['text'][$name]);
    }

    /**
     * The colour a value stands for: the colour itself, the one `'#rrggbb'`
     * writes, or the colour of the theme that has this name.
     *
     * @internal  Use {@see \Papier\Ui\Layout\Context::color()}.
     *
     * @throws \InvalidArgumentException  For a name the theme does not define.
     */
    public function resolveColor(Color|string $value): Color
    {
        $seen = [];
        while (is_string($value)) {
            $literal = self::literalColor($value);
            if ($literal !== null) {
                return $literal;
            }
            if (isset($seen[$value])) {
                throw new \LogicException("The theme colour \"$value\" is defined by itself.");
            }
            $seen[$value] = true;
            if (!isset($this->colors[$value])) {
                throw new \InvalidArgumentException(self::unknown('colour', $value, array_keys($this->colors)));
            }
            $value = $this->colors[$value];
        }
        return $value;
    }

    /**
     * As {@see self::resolveColor()}, for a setting that may say "no colour":
     * null and `'none'` give null.
     *
     * @internal
     */
    public function resolvePaint(Color|string|null $value): ?Color
    {
        return ($value === null || $value === 'none') ? null : $this->resolveColor($value);
    }

    /**
     * A length in points: the number itself, or the value a name has in a
     * scale (`sizes`, `spacing`, `radii`, `borders`).
     *
     * @internal
     *
     * @throws \InvalidArgumentException  For a name the scale does not define.
     */
    public function resolveLength(string $scale, float|int|string $value): float
    {
        if (!is_string($value)) {
            return (float) $value;
        }
        if (isset($this->scales[$scale][$value])) {
            return $this->scales[$scale][$value];
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $what = ['sizes' => 'size', 'spacing' => 'spacing', 'radii' => 'radius', 'borders' => 'border width'][$scale];
        throw new \InvalidArgumentException(
            self::unknown($what, $value, array_map('strval', array_keys($this->scales[$scale])))
        );
    }

    /**
     * A text style with every name replaced by its value.
     *
     * @internal  Use {@see \Papier\Ui\Layout\Context::style()}.
     *
     * @throws \InvalidArgumentException  For a style the theme does not define.
     */
    public function resolveText(string $name): TextStyle
    {
        $settings = $this->chain('text', $name);
        return new TextStyle(
            font:        $settings['font'] ?? 'body',
            weight:      $settings['weight'] ?? 'normal',
            italic:      $settings['italic'] ?? false,
            size:        $this->resolveLength('sizes', $settings['size'] ?? 12.0),
            lineHeight:  $settings['lineHeight'] ?? 1.2,
            color:       isset($settings['color']) ? $this->resolveColor($settings['color']) : Color::black(),
            align:       $settings['align'] ?? 'left',
            spaceBefore: $this->resolveLength('spacing', $settings['spaceBefore'] ?? 0.0),
            spaceAfter:  $this->resolveLength('spacing', $settings['spaceAfter'] ?? 0.0),
            tracking:    $settings['tracking'] ?? 0.0,
            uppercase:   $settings['uppercase'] ?? false,
        );
    }

    /**
     * The settings of a variant of `table`, `field`, `button`, `box` or
     * `rule`, with those of the variants it extends.  Names are left as they
     * are.
     *
     * Without a name this is the variant the section uses by default, and
     * nothing when the theme does not define it.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException  For a variant the theme does not define.
     */
    public function resolveVariant(string $section, ?string $name = null): array
    {
        if ($name === null) {
            $name = self::VARIANTS[$section];
            if (!isset($this->variants[$section][$name])) {
                return [];
            }
        }
        return $this->chain($section, $name);
    }

    /**
     * The font family of a role.  A role the theme gives no family to falls
     * back: `heading` on `body`, `body` on Helvetica, `mono` on Courier.
     *
     * @internal
     *
     * @throws \InvalidArgumentException  For any other role the theme does not define.
     */
    public function resolveFont(string $role): FontFamily
    {
        if (isset($this->fonts[$role])) {
            return $this->fonts[$role];
        }
        return match ($role) {
            'heading' => $this->fonts['body'] ?? FontFamily::standard('Helvetica'),
            'body'    => FontFamily::standard('Helvetica'),
            'mono'    => FontFamily::standard('Courier'),
            default   => throw new \InvalidArgumentException(self::unknown('font role', $role, array_keys($this->fonts))),
        };
    }

    /**
     * A shadow: the one given, or the shadow of the theme that has this name
     * (`none` for no shadow).
     *
     * @internal
     *
     * @throws \InvalidArgumentException  For a name the theme does not define.
     */
    public function resolveShadow(Shadow|string $shadow): Shadow
    {
        if ($shadow instanceof Shadow) {
            return $shadow;
        }
        if ($shadow === 'none') {
            return Shadow::none();
        }
        if (!isset($this->shadows[$shadow])) {
            throw new \InvalidArgumentException(self::unknown('shadow', $shadow, array_keys($this->shadows)));
        }
        return $this->shadows[$shadow];
    }

    // ── Values written without a theme ────────────────────────────────────────

    /**
     * The colour `'#rgb'` or `'#rrggbb'` writes; null for a string that does
     * not start with `#`, which is then a name.
     *
     * @internal
     *
     * @throws \InvalidArgumentException  For a string that starts with `#` and is not a colour.
     */
    public static function literalColor(string $value): ?Color
    {
        if (!str_starts_with($value, '#')) {
            return null;
        }
        if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', $value) !== 1) {
            throw new \InvalidArgumentException("\"$value\" is not a colour: expected #rgb or #rrggbb.");
        }
        return Color::hex($value);
    }

    /**
     * The colour an element was given, when there is no theme to look a name
     * up in.
     *
     * @internal
     *
     * @throws \LogicException  For a name: it needs a theme.
     */
    public static function plainColor(Color|string $value): Color
    {
        if ($value instanceof Color) {
            return $value;
        }
        return self::literalColor($value) ?? throw new \LogicException(
            "The colour \"$value\" is a name of a theme, and the page has none."
            . ' Give the document a theme ($doc->theme(…)) before adding the element, or pass a Color or \'#rrggbb\'.'
        );
    }

    /**
     * The length an element was given, when there is no theme to look a name
     * up in.
     *
     * @internal
     *
     * @throws \LogicException  For a name: it needs a theme.
     */
    public static function plainLength(float|string $value, string $what): float
    {
        if (is_string($value)) {
            throw new \LogicException(
                "The $what \"$value\" is a name of a theme, and the page has none."
                . ' Give the document a theme ($doc->theme(…)) before adding the element, or pass a number of points.'
            );
        }
        return $value;
    }

    /**
     * Refuse a style or a variant that is named while there is no theme to
     * look it up in.
     *
     * @internal
     *
     * @throws \LogicException  Always.
     */
    public static function needed(string $what, string $name): never
    {
        throw new \LogicException(
            "The $what \"$name\" is a name of a theme, and the page has none."
            . ' Give the document a theme ($doc->theme(…)) before adding the element.'
        );
    }

    // ── Colours as data ───────────────────────────────────────────────────────

    /**
     * A colour as plain data: a string as it is, an RGB colour as `'#rrggbb'`
     * when that is exact, any other one as `['rgb' => […]]`, `['gray' => …]`
     * or `['cmyk' => […]]`.
     *
     * @internal
     *
     * @return string|array<string, mixed>
     */
    public static function colorToData(Color|string $color): string|array
    {
        if (is_string($color)) {
            return $color;
        }
        $components = $color->toArray();
        if (count($components) === 1) {
            return ['gray' => $components[0]];
        }
        if (count($components) === 4) {
            return ['cmyk' => $components];
        }
        $hex = '#';
        foreach ($components as $component) {
            $byte = $component * 255;
            if ($byte < 0 || $byte > 255 || abs($byte - round($byte)) > 1e-9) {
                return ['rgb' => $components];
            }
            $hex .= sprintf('%02x', (int) round($byte));
        }
        return $hex;
    }

    /**
     * A colour from what {@see self::colorToData()} gives; a {@see Color} is
     * taken as it is.
     *
     * @internal
     *
     * @throws \InvalidArgumentException  If the value describes no colour.
     */
    public static function colorFromData(mixed $value, string $where = 'colour'): Color|string
    {
        if ($value instanceof Color) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            self::literalColor($value); // refuses a malformed '#…'
            return $value;
        }
        if (is_array($value) && count($value) === 1) {
            $model   = array_key_first($value);
            $numbers = is_array($value[$model]) ? array_values($value[$model]) : [$value[$model]];
            $numeric = $numbers === array_filter($numbers, static fn(mixed $n): bool => is_int($n) || is_float($n));
            $floats  = $numeric ? array_map('floatval', $numbers) : [];
            if ($model === 'rgb' && count($floats) === 3) {
                return Color::rgb($floats[0], $floats[1], $floats[2]);
            }
            if ($model === 'gray' && count($floats) === 1) {
                return Color::gray($floats[0]);
            }
            if ($model === 'cmyk' && count($floats) === 4) {
                return Color::cmyk($floats[0], $floats[1], $floats[2], $floats[3]);
            }
        }
        throw new \InvalidArgumentException(
            "The theme value \"$where\" is not a colour: expected a Color, '#rrggbb', the name of a colour,"
            . " or ['rgb' => [r, g, b]], ['gray' => g], ['cmyk' => [c, m, y, k]]."
        );
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Put the sections of $tokens on top of this theme.
     *
     * @param array<mixed> $tokens
     */
    private function merge(array $tokens): void
    {
        foreach ($tokens as $section => $value) {
            $section = (string) $section;
            if (!is_array($value)) {
                throw new \InvalidArgumentException("The theme section \"$section\" must be an array.");
            }
            if ($section === 'colors') {
                $this->colors($value);
            } elseif ($section === 'fonts') {
                foreach ($value as $role => $family) {
                    if (!$family instanceof FontFamily && !is_array($family)) {
                        throw new \InvalidArgumentException("The theme font \"$role\" must be a font family.");
                    }
                    $this->font((string) $role, $family instanceof FontFamily ? $family : FontFamily::fromArray($family));
                }
            } elseif (in_array($section, self::SCALES, true)) {
                $this->scale($section, $value);
            } elseif ($section === 'shadows') {
                foreach ($value as $name => $shadow) {
                    if (!$shadow instanceof Shadow && !is_array($shadow)) {
                        throw new \InvalidArgumentException("The theme shadow \"$name\" must be a shadow.");
                    }
                    $this->shadow((string) $name, $shadow instanceof Shadow ? $shadow : Shadow::fromArray($shadow));
                }
            } elseif (isset(self::VARIANTS[$section])) {
                foreach ($value as $name => $settings) {
                    if (!is_array($settings)) {
                        throw new \InvalidArgumentException("The theme entry \"$section.$name\" must be an array of settings.");
                    }
                    $this->define($section, (string) $name, $settings);
                }
            } elseif (in_array($section, self::GROUPS, true)) {
                $this->group($section, $value);
            } elseif ($section === 'components') {
                foreach ($value as $class => $defaults) {
                    if (!is_array($defaults)) {
                        throw new \InvalidArgumentException("The theme entry \"components.$class\" must be an array of settings.");
                    }
                    $this->component((string) $class, $defaults);
                }
            } else {
                throw new \InvalidArgumentException(self::unknown('theme section', $section, [
                    'colors', 'fonts', ...self::SCALES, 'shadows', ...array_keys(self::VARIANTS), ...self::GROUPS, 'components',
                ]));
            }
        }
    }

    /**
     * @param array<mixed> $values  Name => length in points.
     */
    private function scale(string $scale, array $values): static
    {
        foreach ($values as $name => $value) {
            if (!is_int($value) && !is_float($value)) {
                throw new \InvalidArgumentException("The theme value \"$scale.$name\" must be a number of points.");
            }
            $this->scales[$scale][(string) $name] = (float) $value;
        }
        return $this;
    }

    /**
     * Add settings to a variant of a section.
     *
     * @param array<mixed> $settings  Setting => value; null for a setting that is not given.
     */
    private function define(string $section, string $name, array $settings): static
    {
        if ($name === '') {
            throw new \InvalidArgumentException('A ' . self::NOUNS[$section] . ' needs a name.');
        }
        $this->variants[$section][$name] = self::checked($section, $settings) + ($this->variants[$section][$name] ?? []);
        return $this;
    }

    /**
     * Add settings to a section that has one group of them.
     *
     * @param array<mixed> $settings  Setting => value; null for a setting that is not given.
     */
    private function group(string $section, array $settings): static
    {
        $this->groups[$section] = self::checked($section, $settings) + $this->groups[$section];
        return $this;
    }

    /**
     * The settings of $section that $settings gives, each in its stored form.
     *
     * @param array<mixed> $settings
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException  For a setting the section does not have, or a value of the wrong kind.
     */
    private static function checked(string $section, array $settings): array
    {
        $checked = [];
        foreach ($settings as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$section][$key])) {
                throw new \InvalidArgumentException(
                    self::unknown("setting of \"$section\"", $key, array_keys(self::SETTINGS[$section]))
                );
            }
            if ($value !== null) {
                $checked[$key] = self::stored(self::SETTINGS[$section][$key], $value, "$section.$key");
            }
        }
        return $checked;
    }

    /**
     * A value in the form the theme keeps it in.
     *
     * @throws \InvalidArgumentException  If the value is not of the kind the setting takes.
     */
    private static function stored(string $kind, mixed $value, string $where): mixed
    {
        $refuse = static fn(string $expected): \InvalidArgumentException => new \InvalidArgumentException(
            "The theme value \"$where\" must be $expected, got " . get_debug_type($value) . '.'
        );
        $oneOf = static function (array $choices) use ($value, $where): string {
            if (!is_string($value) || !in_array($value, $choices, true)) {
                throw new \InvalidArgumentException(
                    "The theme value \"$where\" must be one of " . implode(', ', $choices)
                    . ', got ' . (is_string($value) ? "\"$value\"" : get_debug_type($value)) . '.'
                );
            }
            return $value;
        };
        $numbers = static function (mixed $list) use ($refuse): array {
            if (!is_array($list)) {
                throw $refuse('a list of numbers');
            }
            foreach ($list as $number) {
                if (!is_int($number) && !is_float($number)) {
                    throw $refuse('a list of numbers');
                }
            }
            return array_map('floatval', array_values($list));
        };

        switch ($kind) {
            case 'color':
                return self::colorFromData($value, $where);
            case 'name':
                return (is_string($value) && $value !== '') ? $value : throw $refuse('a name');
            case 'text':
                return is_string($value) ? $value : throw $refuse('a string');
            case 'bool':
                return is_bool($value) ? $value : throw $refuse('true or false');
            case 'number':
                return (is_int($value) || is_float($value)) ? (float) $value : throw $refuse('a number');
            case 'length':
                if (is_int($value) || is_float($value)) {
                    return (float) $value;
                }
                return (is_string($value) && $value !== '') ? $value : throw $refuse('a number of points or a name');
            case 'weight':
                return $oneOf(['normal', 'bold']);
            case 'align':
                return $oneOf(['left', 'center', 'right']);
            case 'borderStyle':
                return $oneOf(['solid', 'dashed', 'underline']);
            case 'numbers':
                return $numbers($value);
            case 'margins':
                if (is_int($value) || is_float($value)) {
                    return array_fill(0, 4, (float) $value);
                }
                $sides = $numbers($value);
                return count($sides) === 4 ? $sides : throw $refuse('one number, or four: top, right, bottom, left');
        }
        throw new \LogicException("Unknown kind of theme value: $kind"); // @codeCoverageIgnore
    }

    /**
     * The settings of a variant, with those of the variants it extends: the
     * nearest definition of a setting wins.
     *
     * @return array<string, mixed>
     */
    private function chain(string $section, string $name): array
    {
        $merged  = [];
        $seen    = [];
        $current = $name;
        while (true) {
            if (isset($seen[$current])) {
                throw new \LogicException('The ' . self::NOUNS[$section] . " \"$current\" extends itself.");
            }
            $seen[$current] = true;
            if (!isset($this->variants[$section][$current])) {
                throw new \InvalidArgumentException(
                    self::unknown(self::NOUNS[$section], $current, array_map('strval', array_keys($this->variants[$section])))
                );
            }
            $settings = $this->variants[$section][$current];
            $merged  += $settings;
            if (!isset($settings['extends'])) {
                break;
            }
            $current = $settings['extends'];
        }
        unset($merged['extends']);
        return $merged;
    }

    /**
     * Settings as plain data: colours as {@see self::colorToData()} gives them.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private static function export(array $settings): array
    {
        return array_map(
            static fn(mixed $value): mixed => $value instanceof Color ? self::colorToData($value) : $value,
            $settings,
        );
    }

    /**
     * Settings of a component, from plain data: a colour written as an array
     * becomes a {@see Color}.
     *
     * @param array<mixed> $settings
     *
     * @return array<string, mixed>
     */
    private static function import(array $settings): array
    {
        $imported = [];
        foreach ($settings as $key => $value) {
            $isColour = is_array($value) && count($value) === 1
                && in_array(array_key_first($value), ['rgb', 'gray', 'cmyk'], true);
            $imported[(string) $key] = $isColour ? self::colorFromData($value, "components.$key") : $value;
        }
        return $imported;
    }

    /**
     * The message for a name the theme does not know, with the closest name
     * it does know.
     *
     * @param array<int|string> $known
     */
    private static function unknown(string $what, string $name, array $known): string
    {
        $known = array_map('strval', $known);
        $hint  = null;
        $best  = 3;
        foreach ($known as $candidate) {
            $distance = levenshtein(strtolower($name), strtolower($candidate));
            if ($distance < $best) {
                $best = $distance;
                $hint = $candidate;
            }
        }
        return "Unknown $what \"$name\"."
            . ($hint !== null ? " Did you mean \"$hint\"?" : '')
            . ($known === [] ? ' None is defined.' : ' Defined: ' . implode(', ', $known) . '.');
    }

    /**
     * The themes that ship with the library.  `default` is complete; the
     * others say what they change.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function presets(): array
    {
        return [
            'default' => [
                'colors' => [
                    'primary' => '#1d4ed8', 'ink' => '#0f172a', 'muted' => '#64748b',
                    'line' => '#cbd5e1', 'subtle' => '#f1f5f9', 'surface' => '#ffffff',
                    'info' => '#0369a1', 'success' => '#15803d', 'warning' => '#b45309', 'danger' => '#b91c1c',
                ],
                'fonts' => [
                    'body'    => ['standard' => 'Helvetica'],
                    'heading' => ['standard' => 'Helvetica'],
                    'mono'    => ['standard' => 'Courier'],
                ],
                'sizes'   => ['xs' => 7.5, 'sm' => 9, 'base' => 10.5, 'lg' => 12, 'xl' => 15, '2xl' => 19, '3xl' => 26],
                'spacing' => ['xs' => 4, 'sm' => 8, 'md' => 12, 'lg' => 18, 'xl' => 28, '2xl' => 42],
                'radii'   => ['none' => 0, 'sm' => 2, 'md' => 4, 'lg' => 8],
                'borders' => ['hairline' => 0.25, 'thin' => 0.5, 'base' => 1, 'thick' => 2],
                'shadows' => [
                    'sm' => [['soft' => ['dy' => 1, 'blur' => 3, 'opacity' => 0.10]]],
                    'md' => [['soft' => ['dy' => 3, 'blur' => 8, 'opacity' => 0.14]]],
                ],
                'page' => ['size' => [595.28, 841.89], 'landscape' => false, 'margins' => [64, 56, 64, 56]],
                'formats' => [
                    'decimal' => ',', 'thousands' => "\u{00A0}", 'currency' => '€',
                    'currencyAfter' => true, 'date' => 'd/m/Y',
                ],
                'text' => [
                    'body'    => ['font' => 'body', 'size' => 'base', 'lineHeight' => 1.45, 'color' => 'ink', 'spaceAfter' => 'sm'],
                    'lead'    => ['extends' => 'body', 'size' => 'lg', 'color' => 'muted'],
                    'small'   => ['extends' => 'body', 'size' => 'sm'],
                    'strong'  => ['extends' => 'small', 'weight' => 'bold'],
                    'caption' => ['extends' => 'body', 'size' => 'xs', 'color' => 'muted'],
                    'label'   => ['extends' => 'caption', 'weight' => 'bold', 'uppercase' => true, 'tracking' => 0.4],
                    'code'    => ['extends' => 'small', 'font' => 'mono'],
                    'h1'      => [
                        'font' => 'heading', 'weight' => 'bold', 'size' => '3xl', 'lineHeight' => 1.1,
                        'color' => 'ink', 'spaceAfter' => 'md',
                    ],
                    'h2' => ['extends' => 'h1', 'size' => '2xl', 'spaceBefore' => 'lg', 'spaceAfter' => 'sm'],
                    'h3' => ['extends' => 'h1', 'size' => 'xl', 'spaceBefore' => 'md', 'spaceAfter' => 'xs'],
                ],
                'table' => [
                    'default' => [
                        'text' => 'small', 'headerText' => 'label', 'headerBg' => 'primary', 'headerColor' => 'surface',
                        'border' => 'line', 'borderWidth' => 'thin', 'innerBorder' => 'line',
                        'innerBorderWidth' => 'hairline', 'paddingX' => 'sm', 'paddingY' => 5,
                    ],
                    'striped' => ['extends' => 'default', 'altRowBg' => 'subtle', 'innerBorderWidth' => 0],
                ],
                'field' => [
                    // One point, not the thin width: see field() on the borders of fields.
                    'default' => [
                        'text' => 'small', 'label' => 'label', 'help' => 'caption', 'background' => 'surface',
                        'border' => 'line', 'borderWidth' => 'base', 'radius' => 'sm', 'height' => 22,
                        'check' => 'primary',
                    ],
                    'underline' => [
                        'extends' => 'default', 'background' => 'subtle', 'borderStyle' => 'underline', 'radius' => 0,
                    ],
                ],
                'button' => [
                    'solid' => [
                        'text' => 'strong', 'background' => 'primary', 'color' => 'surface',
                        'radius' => 'md', 'paddingX' => 'md', 'paddingY' => 'xs',
                    ],
                    'outline' => [
                        'extends' => 'solid', 'background' => 'surface', 'color' => 'primary', 'border' => 'primary',
                    ],
                ],
                'box' => [
                    'default' => ['background' => 'surface', 'border' => 'line', 'borderWidth' => 'thin'],
                    'card'    => [
                        'extends' => 'default', 'radius' => 'md', 'shadow' => 'sm', 'padding' => 'md',
                    ],
                    'panel' => ['background' => 'subtle', 'radius' => 'md', 'padding' => 'md'],
                ],
                'rule'   => ['default' => ['color' => 'line', 'width' => 'thin']],
                'link'   => ['color' => 'primary', 'underline' => true],
                'header' => ['text' => 'caption', 'rule' => 'line', 'height' => 32],
                'footer' => ['text' => 'caption', 'height' => 28],
            ],
            'slate' => [
                'colors' => [
                    'primary' => '#1f2937', 'ink' => '#111827', 'muted' => '#6b7280', 'line' => '#9ca3af',
                    'subtle' => '#f3f4f6', 'info' => '#1d4ed8', 'success' => '#166534', 'warning' => '#92400e',
                ],
                'radii'   => ['none' => 0, 'sm' => 0, 'md' => 0, 'lg' => 0],
                'shadows' => ['sm' => [], 'md' => []],
            ],
            'editorial' => [
                'colors' => [
                    'primary' => '#14532d', 'ink' => '#1c1917', 'muted' => '#57534e', 'line' => '#a8a29e',
                    'subtle' => '#f5f5f4', 'info' => '#075985', 'success' => '#166534', 'warning' => '#854d0e',
                    'danger' => '#9f1239',
                ],
                'fonts'   => ['body' => ['standard' => 'Times'], 'heading' => ['standard' => 'Times']],
                'radii'   => ['none' => 0, 'sm' => 0, 'md' => 0, 'lg' => 0],
                'shadows' => ['sm' => [], 'md' => []],
                'table'   => ['default' => ['headerBg' => 'none', 'headerColor' => 'ink']],
            ],
        ];
    }
}
