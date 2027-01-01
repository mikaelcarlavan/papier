<?php

declare(strict_types=1);

namespace Papier\AcroForm;

use Papier\Elements\Color;
use Papier\Objects\{PdfArray, PdfBoolean, PdfDictionary, PdfInteger, PdfName, PdfObject, PdfReal, PdfString};
use Papier\Ui\Layout\Context;
use Papier\Ui\Theme;

/**
 * Abstract base class for all AcroForm field types (ISO 32000-1 §12.7.3).
 *
 * Field types defined by the `/FT` entry:
 *   - `Btn` — button (push button, check box, radio button)
 *   - `Tx`  — text field
 *   - `Ch`  — choice (combo box, list box)
 *   - `Sig` — digital signature
 *
 * A field may be terminal (has a widget annotation and appears on the page)
 * or non-terminal (has child fields, no visual representation of its own).
 * Terminal fields are placed by calling {@see self::setRect()}, which merges
 * the field dictionary with a widget annotation dictionary (§12.7.3.3).
 *
 * Field flags (§12.7.3.1 Table 221) are the `FLAG_*` constants below; each
 * field class publishes the flags of its own type next to them.
 *
 * When the document has a theme ({@see \Papier\PdfDocument::theme()}), a
 * field takes from it, as it is added to its page, what it was not given
 * itself: background, border colour, border width and style, and the font,
 * size and colour of its text.  {@see self::variant()} picks a variant of the
 * theme; a push button reads the theme's buttons, every other field its
 * fields.
 *
 * What the theme gives is written on the field itself.  The text style of a
 * themed field therefore takes the place of the default appearance of the
 * form ({@see AcroForm::setDefaultAppearance()}), which only a field that has
 * none of its own inherits.  The other settings of a field variant — corner
 * radius, height, label and help styles — have no entry in a field
 * dictionary: they are kept in the theme and change nothing here.
 */
abstract class FormField
{
    /** The user may not change the value (bit 1). */
    public const FLAG_READ_ONLY = 1 << 0;
    /** The field must have a value when the form is submitted (bit 2). */
    public const FLAG_REQUIRED  = 1 << 1;
    /** The field is left out of submitted form data (bit 3). */
    public const FLAG_NO_EXPORT = 1 << 2;

    /** Annotation flag of the field's widget (`/F`): the field is printed with the page. */
    public const WIDGET_PRINT = 1 << 2;

    protected PdfDictionary $dict;

    /** @var FormField[]  Child fields (for non-terminal nodes). */
    private array $kids = [];

    /** Whether this field has been merged with a widget annotation via setRect(). */
    private bool $widgetMode = false;

    /** Object number allocated by PdfWriter for indirect-reference resolution. */
    private ?int $allocatedObjNum = null;

    /** Name of the theme variant asked for with variant(). */
    private ?string $variant = null;

    /** Whether the field has been added to a page, and the theme that page had then. */
    private bool     $placed = false;
    private ?Context $theme  = null;

    /**
     * The entries the theme wrote — `BG`, `BC`, `BS`, `DA`.  It may rewrite
     * them for another variant; an explicit call takes an entry back.
     *
     * @var array<string, true>
     */
    private array $themed = [];

    /**
     * Colours given by their name in a theme before the field had one:
     * `BG` or `BC` => name.
     *
     * @var array<string, string>
     */
    private array $named = [];

    /**
     * @param string $fullyQualifiedName  Dot-separated full field name (e.g. `Person.Name`).
     * @param string $partialName         The `/T` (partial) name of this field node.
     */
    public function __construct(
        protected string $fullyQualifiedName,
        protected string $partialName,
    ) {
        $this->dict = new PdfDictionary();
        $this->dict->set('T', PdfString::text($partialName));
    }

    /**
     * Return the PDF field type string (`Tx`, `Btn`, `Ch`, or `Sig`).
     */
    abstract public function getFieldType(): string;

    /** Return the partial name (`/T`). */
    public function getPartialName(): string { return $this->partialName; }

    /** Return the fully-qualified name. */
    public function getFullyQualifiedName(): string { return $this->fullyQualifiedName; }

    /**
     * Set the field flags bitfield (`/Ff`).
     *
     * Setting this replaces the flags set so far, with one exception: the bit
     * that makes the field what it is — Combo for a combo box, Pushbutton for
     * a push button, Radio for a radio button — stays set whatever is passed,
     * so that `$combo->setFlags(ComboBoxField::FLAG_EDIT)` is still a combo
     * box.  To change one flag and keep the others, use the helpers:
     * {@see self::setReadOnly()}, {@see self::setRequired()} and those of the
     * field classes.
     *
     * @param int $flags  Bitfield value (Table 221 + type-specific tables).
     */
    public function setFlags(int $flags): static
    {
        $this->dict->set('Ff', new PdfInteger($flags | $this->kindFlags()));
        return $this;
    }

    /**
     * Mark the field as read-only (bit 1 of `/Ff`).
     *
     * A read-only field cannot be modified by the user.  The other flags are
     * left as they are.
     *
     * @param bool $ro  true to set read-only, false to clear.
     */
    public function setReadOnly(bool $ro = true): static
    {
        return $this->toggleFlags(self::FLAG_READ_ONLY, $ro);
    }

    /**
     * Mark the field as required (bit 2 of `/Ff`).
     *
     * A required field must have a non-empty value before the form can be
     * submitted.  The other flags are left as they are.
     *
     * @param bool $req  true to require, false to make optional.
     */
    public function setRequired(bool $req = true): static
    {
        return $this->toggleFlags(self::FLAG_REQUIRED, $req);
    }

    /**
     * Set or clear the bits of $mask in `/Ff`, leaving every other flag as it
     * is.
     *
     * @param int  $mask  The bits to change.
     * @param bool $on    true to set them, false to clear them.
     */
    protected function toggleFlags(int $mask, bool $on): static
    {
        $current = $this->dict->get('Ff');
        $flags   = $current instanceof PdfInteger ? $current->getValue() : 0;
        $this->dict->set('Ff', new PdfInteger($on ? ($flags | $mask) : ($flags & ~$mask)));
        return $this;
    }

    /**
     * The bits of `/Ff` that tell this kind of field from the others of the
     * same `/FT`.  {@see self::setFlags()} never clears them.
     */
    protected function kindFlags(): int
    {
        return 0;
    }

    /**
     * Set the default field value (`/DV`).
     *
     * This value is used when the form is reset.
     *
     * @param PdfObject $value  A PdfString, PdfName, or PdfArray depending
     *                          on the field type.
     */
    public function setDefaultValue(PdfObject $value): static
    {
        $this->dict->set('DV', $value);
        return $this;
    }

    /**
     * Set the current field value (`/V`).
     *
     * @param PdfObject $value  Current value; type depends on the field.
     */
    public function setValue(PdfObject $value): static
    {
        $this->dict->set('V', $value);
        return $this;
    }

    /**
     * Set the tooltip (`/TU`) shown on mouse-over.
     *
     * @param string $tip  Tooltip text (UTF-8).
     */
    public function setToolTip(string $tip): static
    {
        $this->dict->set('TU', PdfString::text($tip));
        return $this;
    }

    /**
     * Set the mapping name (`/TM`) used in export formats.
     *
     * @param string $name  Mapping name (e.g. for FDF export).
     */
    public function setMappingName(string $name): static
    {
        $this->dict->set('TM', PdfString::text($name));
        return $this;
    }

    /**
     * Add a child field (for non-terminal fields only).
     *
     * The writer links the two: the kid is listed in this field's `/Kids` and
     * gets a `/Parent` entry that refers back to it.  A kid that has a
     * rectangle still has to be registered with its page
     * ({@see \Papier\Structure\PdfPage::addFormField()}).
     *
     * @param FormField $kid  Child field to append.
     */
    public function addKid(FormField $kid): static
    {
        $this->kids[] = $kid;
        $kid->attachedTo($this);
        return $this;
    }

    /**
     * Called when this field has just been added to $parent with
     * {@see self::addKid()}.  The field classes use it to adapt a kid to the
     * kind of parent it got.
     */
    protected function attachedTo(FormField $parent): void
    {
    }

    /**
     * Return all child fields.
     *
     * @return FormField[]
     */
    public function getKids(): array { return $this->kids; }

    /**
     * Enable merged field+widget mode and set the annotation rectangle
     * (ISO 32000-1 §12.7.3.3).
     *
     * When a field has exactly one widget annotation, the field and widget
     * dictionaries may be merged into a single object for compactness.
     * After calling this method, the field dictionary carries `/Type /Annot`,
     * `/Subtype /Widget`, and `/Rect`, and the writer includes it in both
     * the page `/Annots` array and the AcroForm `/Fields` array.
     *
     * The widget is given the Print flag, so that the field is on the printed
     * page as it is on the screen; {@see self::setWidgetFlags()} changes that.
     *
     * @param float $x1  Lower-left X in points.
     * @param float $y1  Lower-left Y in points.
     * @param float $x2  Upper-right X in points.
     * @param float $y2  Upper-right Y in points.
     */
    public function setRect(float $x1, float $y1, float $x2, float $y2): static
    {
        $this->widgetMode = true;
        $this->dict->set('Type',    new PdfName('Annot'));
        $this->dict->set('Subtype', new PdfName('Widget'));
        $rect = new PdfArray();
        $rect->add(new PdfReal($x1));
        $rect->add(new PdfReal($y1));
        $rect->add(new PdfReal($x2));
        $rect->add(new PdfReal($y2));
        $this->dict->set('Rect', $rect);
        if (!$this->dict->has('F')) {
            $this->dict->set('F', new PdfInteger(self::WIDGET_PRINT));
        }
        return $this;
    }

    /**
     * Set the annotation flags of the field's widget (`/F`, ISO 32000-1
     * §12.5.3) — not to be confused with the field flags of
     * {@see self::setFlags()}.
     *
     * The flags are those of any annotation: 2 hides the widget, 4 prints it,
     * 32 prints it without showing it on the screen.  A widget has the Print
     * flag ({@see self::WIDGET_PRINT}) unless this method says otherwise:
     * without it, a viewer leaves the field off the printed page, and some
     * converters leave it out of the image they make.
     *
     * Example — a button that shows on the screen and is not printed:
     *
     *   $button->setWidgetFlags(0);
     *
     * @param int $flags  Bitfield value.
     */
    public function setWidgetFlags(int $flags): static
    {
        $this->dict->set('F', new PdfInteger($flags));
        return $this;
    }

    /**
     * Return true if this field has been merged with a widget annotation via
     * {@see self::setRect()}.
     */
    public function isWidget(): bool { return $this->widgetMode; }

    /**
     * Set the default appearance for this field (`/DA`).
     *
     * Controls the font, size, and colour used to render the field value.
     * Pass the font resource name (e.g. the string returned by
     * {@see \Papier\PdfDocument::addFont()}), the point size, and an optional
     * RGB text colour (each component in [0, 1]; defaults to black).
     *
     * Example:
     *
     *   $regular = $doc->addFont('Helvetica');      // returns e.g. 'F1'
     *   $field->setDefaultAppearance($regular, 10);
     *   $field->setDefaultAppearance($regular, 11, 0.2, 0.2, 0.8); // blue text
     *
     * @param string $fontName  Font resource name (e.g. `'F1'`).
     * @param float  $fontSize  Font size in points.
     * @param float  $r         Red component   [0, 1] (default 0).
     * @param float  $g         Green component [0, 1] (default 0).
     * @param float  $b         Blue component  [0, 1] (default 0).
     */
    public function setDefaultAppearance(
        string $fontName,
        float  $fontSize,
        float  $r = 0.0,
        float  $g = 0.0,
        float  $b = 0.0,
    ): static {
        $fmt = static fn(float $v): string => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        $colorOp = ($r === 0.0 && $g === 0.0 && $b === 0.0)
            ? '0 g'
            : "{$fmt($r)} {$fmt($g)} {$fmt($b)} rg";
        $this->dict->set('DA', new PdfString("/{$fontName} {$fmt($fontSize)} Tf {$colorOp}"));
        unset($this->themed['DA']);
        return $this;
    }

    /**
     * Set a raw default appearance string (`/DA`) for advanced use.
     *
     * Use this only when you need to produce a non-standard DA string.
     * For normal cases prefer {@see self::setDefaultAppearance()}.
     *
     * @param string $da  PDF content-stream fragment, e.g. `/F1 10 Tf 0 g`.
     */
    public function setDefaultAppearanceRaw(string $da): static
    {
        $this->dict->set('DA', new PdfString($da));
        unset($this->themed['DA']);
        return $this;
    }

    /**
     * Set the widget highlight mode (`/H`).
     *
     * Controls the visual feedback when the field's widget is activated.
     *
     * @param string $h  `N` = none, `I` = invert, `O` = outline,
     *                   `P` = push (default), `T` = toggle.
     */
    public function setHighlightMode(string $h): static
    {
        $this->dict->set('H', new PdfName($h));
        return $this;
    }

    /**
     * Set the widget background colour (`/MK/BG`).
     *
     * Accepts a {@see Color} object, three RGB floats, or a string:
     * `'#rrggbb'`, or the name of a colour of the document's theme.
     *
     * @param Color|string|float $colorOrR  Color object, colour string, or the red component [0, 1].
     * @param float|null         $g         Green component (only when passing raw floats).
     * @param float|null         $b         Blue  component (only when passing raw floats).
     */
    public function setBackgroundColor(Color|string|float $colorOrR, ?float $g = null, ?float $b = null): static
    {
        return $this->setCharacteristicColor('BG', $colorOrR, $g, $b);
    }

    /**
     * Set the widget border colour (`/MK/BC`).
     *
     * Accepts a {@see Color} object, three RGB floats, or a string:
     * `'#rrggbb'`, or the name of a colour of the document's theme.
     *
     * @param Color|string|float $colorOrR  Color object, colour string, or the red component [0, 1].
     * @param float|null         $g         Green component (only when passing raw floats).
     * @param float|null         $b         Blue  component (only when passing raw floats).
     */
    public function setBorderColor(Color|string|float $colorOrR, ?float $g = null, ?float $b = null): static
    {
        return $this->setCharacteristicColor('BC', $colorOrR, $g, $b);
    }

    /**
     * Set a colour of the appearance characteristics (`/MK`): `BG` or `BC`.
     *
     * The name of a theme colour is looked up in the theme the field was
     * placed with; given before the field is on a page, it waits for one.
     */
    private function setCharacteristicColor(string $key, Color|string|float $colorOrR, ?float $g, ?float $b): static
    {
        unset($this->themed[$key], $this->named[$key]);

        if (is_string($colorOrR)) {
            $color = Theme::literalColor($colorOrR) ?? $this->theme?->color($colorOrR);
            if ($color === null) {
                if ($this->placed) {
                    Theme::plainColor($colorOrR); // throws: the page has no theme
                }
                $this->named[$key] = $colorOrR;
                return $this;
            }
            $colorOrR = $color;
        }

        [$r, $gv, $bv] = $colorOrR instanceof Color
            ? $colorOrR->toRgb()
            : [$colorOrR, $g ?? 0.0, $b ?? 0.0];
        $arr = new PdfArray();
        $arr->add(new PdfReal($r)); $arr->add(new PdfReal($gv)); $arr->add(new PdfReal($bv));
        $this->getOrCreateMK()->set($key, $arr);
        return $this;
    }

    /**
     * Set the width and the style of the widget's border (`/BS`).
     *
     * The border is drawn in the colour given to
     * {@see self::setBorderColor()}; without a colour there is no border.
     * It is 1 point wide and solid unless this method says otherwise.
     *
     * A check box or a radio button is the exception: one that was given
     * neither a border colour nor a background is drawn with a black border
     * of this width, so that it can be seen while it is off.  A width of 0
     * leaves it without one.
     *
     * @param float   $width  Border line width in points; 0 for no border.
     * @param string  $style  `S` solid, `D` dashed, `U` underline.  The
     *                        bevelled (`B`) and inset (`I`) styles are
     *                        written as given and drawn as a solid line.
     * @param float[] $dash   Dash array used when $style is `D`
     *                        (e.g. `[3, 2]` → 3-on, 2-off).
     */
    public function setBorderStyle(float $width, string $style = 'S', array $dash = []): static
    {
        $bs = new PdfDictionary();
        $bs->set('Type', new PdfName('Border'));
        $bs->set('W', new PdfReal($width));
        $bs->set('S', new PdfName($style));
        if ($style === 'D' && !empty($dash)) {
            $array = new PdfArray();
            foreach ($dash as $length) {
                $array->add(new PdfReal($length));
            }
            $bs->set('D', $array);
        }
        $this->dict->set('BS', $bs);
        unset($this->themed['BS']);
        return $this;
    }

    // ── Theme ─────────────────────────────────────────────────────────────────

    /**
     * Give the field the look of a variant of the document's theme — a field
     * variant, or a button variant for a push button.  What the field was
     * given itself (`setBackgroundColor()`, `setBorderColor()`,
     * `setBorderStyle()`, `setDefaultAppearance()`) wins over the variant.
     *
     *   $code = (new TextField('Code'))->setRect(200, 656, 360, 678)->variant('underline');
     *
     * The document needs a theme by the time the field is added to its page.
     * Without this call, a themed field takes the theme's default variant
     * when it has one.
     *
     * @param string $name  Name of a variant of the theme (e.g. `'underline'`).
     */
    public function variant(string $name): static
    {
        $this->variant = $name;
        if ($this->placed) {
            if ($this->theme === null) {
                Theme::needed($this->themeKind() === 'button' ? 'button variant' : 'field variant', $name);
            }
            $this->decorate($this->theme);
        }
        return $this;
    }

    /**
     * Take note that the field is on a page, and of the theme in force there
     * (null when the document has none): the field takes from it what it was
     * not given itself.
     *
     * @internal  Called by {@see \Papier\Structure\PdfPage::addFormField()}.
     *
     * @throws \LogicException  If the field was given a name of a theme and the page has none.
     */
    public function applyTheme(?Context $context): void
    {
        $this->placed = true;
        $this->theme  = $context;

        if ($context === null) {
            foreach ($this->named as $name) {
                Theme::plainColor($name); // throws: the page has no theme
            }
            if ($this->variant !== null) {
                Theme::needed($this->themeKind() === 'button' ? 'button variant' : 'field variant', $this->variant);
            }
            return;
        }

        foreach ($this->named as $key => $name) {
            $this->setCharacteristicColor($key, $context->color($name), null, null);
        }
        $this->decorate($context);
    }

    /**
     * What the field is to a theme: `field`, `toggle` (a check box or a radio
     * button, whose mark has a colour of its own) or `button`.
     */
    protected function themeKind(): string
    {
        return 'field';
    }

    /** Write what the theme gives the field, in place of what it wrote before. */
    private function decorate(Context $context): void
    {
        $characteristics = $this->dict->get('MK');
        foreach (array_keys($this->themed) as $key) {
            if ($key === 'BG' || $key === 'BC') {
                if ($characteristics instanceof PdfDictionary) {
                    $characteristics->remove($key);
                    if ($characteristics->count() === 0) {
                        $this->dict->remove('MK');
                    }
                }
            } else {
                $this->dict->remove($key);
            }
        }
        $this->themed = [];

        $kind    = $this->themeKind();
        $variant = $context->variant($kind === 'button' ? 'button' : 'field', $this->variant);
        $given   = function (string $key): bool {
            $characteristics = $this->dict->get('MK');
            return $characteristics instanceof PdfDictionary && $characteristics->has($key);
        };

        foreach (['BG' => 'background', 'BC' => 'border'] as $key => $setting) {
            $color = $context->paint($variant[$setting] ?? null);
            if ($color !== null && !$given($key)) {
                $this->setCharacteristicColor($key, $color, null, null);
                $this->themed[$key] = true;
            }
        }

        if (!$this->dict->has('BS') && (isset($variant['borderWidth']) || isset($variant['borderStyle']))) {
            $this->setBorderStyle(
                isset($variant['borderWidth']) ? $context->border($variant['borderWidth']) : 1.0,
                ['solid' => 'S', 'dashed' => 'D', 'underline' => 'U'][$variant['borderStyle'] ?? 'solid'],
            );
            $this->themed['BS'] = true;
        }

        if (!$this->dict->has('DA') && isset($variant['text'])) {
            $style = $context->style($variant['text']);
            $color = $context->paint(match ($kind) {
                'button' => $variant['color'] ?? null,
                'toggle' => $variant['check'] ?? null,
                default  => null,
            }) ?? $style->color;
            [$r, $g, $b] = $color->toRgb();
            $this->setDefaultAppearance($context->fontName($style), $style->size, $r, $g, $b);
            $this->themed['DA'] = true;
        }
    }

    /**
     * Set the parent field reference (`/Parent`).
     *
     * Not needed for a kid added with {@see self::addKid()}: the writer sets
     * its `/Parent` itself, and that reference replaces the one given here.
     *
     * @param PdfObject $parentRef  Indirect reference to the parent field.
     */
    public function setParent(PdfObject $parentRef): static
    {
        $this->dict->set('Parent', $parentRef);
        return $this;
    }

    /** Return the underlying field dictionary. */
    public function getDictionary(): PdfDictionary { return $this->dict; }

    /**
     * Record the indirect-object number allocated for this field.
     *
     * @internal  Called by PdfWriter during serialisation.
     * @param int $num  Object number.
     */
    public function setAllocatedObjNum(int $num): void { $this->allocatedObjNum = $num; }

    /**
     * Return the allocated object number, or null before serialisation.
     *
     * @internal  Used by PdfWriter to build parent references.
     */
    public function getAllocatedObjNum(): ?int { return $this->allocatedObjNum; }

    /** @deprecated Use setRect() for the merged field+widget approach. */
    public function setWidget(PdfObject $widgetRef): static
    {
        return $this;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Return or create the appearance characteristics dictionary (`/MK`). */
    protected function getOrCreateMK(): PdfDictionary
    {
        $mk = $this->dict->get('MK');
        if (!($mk instanceof PdfDictionary)) {
            $mk = new PdfDictionary();
            $this->dict->set('MK', $mk);
        }
        return $mk;
    }
}
