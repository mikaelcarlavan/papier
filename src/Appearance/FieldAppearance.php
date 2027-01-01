<?php

declare(strict_types=1);

namespace Papier\Appearance;

use Papier\Objects\{PdfArray, PdfDictionary, PdfName, PdfObject, PdfReal, PdfStream, PdfString};

/**
 * Builds the appearance of a form field's widget (ISO 32000-1 §12.5.5 and
 * §12.7.3.3) from what its dictionary says: the background and the border of
 * `/MK`, the value, and the font, size and colour of the default appearance.
 *
 * A viewer draws a widget from its appearance stream.  Without one, it either
 * draws nothing or makes up an appearance of its own.
 *
 * @internal
 */
final class FieldAppearance extends AppearanceBuilder
{
    /**
     * Entries a widget takes from the field it belongs to — or from the form —
     * when it does not have them itself.
     */
    public const INHERITED = ['FT', 'Ff', 'V', 'DA', 'Q', 'Opt', 'MaxLen', 'TI', 'I'];

    private const FLAG_MULTILINE   = 1 << 12;
    private const FLAG_PASSWORD    = 1 << 13;
    private const FLAG_RADIO       = 1 << 15;
    private const FLAG_PUSH_BUTTON = 1 << 16;
    private const FLAG_COMBO       = 1 << 17;
    private const FLAG_COMB        = 1 << 24;

    /** Background of the selected lines of a list box. */
    private const SELECTION = [0.6, 0.757, 0.855];

    /** How far the widget being drawn is turned, counter-clockwise: 0, 90, 180 or 270 degrees. */
    private int $rotation = 0;

    /** @var array{0: float, 1: float}  Width and height of the rectangle of the widget being drawn. */
    private array $size = [0.0, 0.0];

    /**
     * @param PdfDictionary             $widget     The widget annotation, merged with its field or not.
     * @param array<string, PdfObject>  $inherited  The {@see self::INHERITED} entries of the fields above
     *                                              the widget, the nearest one winning, then of the form.
     * @param string|null               $onState    For a check box or a radio button: the name of its
     *                                              "on" appearance, which is its export value.
     *
     * @return array<string, PdfObject>|null  The entries to write in the widget (`AP`, and `AS` for a
     *                                        check box or a radio button), or null when the widget
     *                                        gets no appearance: it has no rectangle, its field type
     *                                        is unknown, or its text needs a font that is not available.
     */
    public function build(PdfDictionary $widget, array $inherited = [], ?string $onState = null): ?array
    {
        $rect = $this->rectangle($widget);
        if ($rect === null) {
            return null;
        }
        $width  = $rect[2] - $rect[0];
        $height = $rect[3] - $rect[1];

        // A widget turned a quarter turn (/MK /R) is drawn lying down, in a
        // box as wide as its rectangle is high, and the form is turned.
        $mk             = $this->dictionary($widget->get('MK'));
        $this->rotation = ((int) round(($mk !== null ? $this->number($mk->get('R')) : null) ?? 0.0) % 360 + 360) % 360;
        if ($this->rotation % 90 !== 0) {
            $this->rotation = 0;
        }
        $this->size = [$width, $height];
        if ($this->rotation === 90 || $this->rotation === 270) {
            [$width, $height] = [$height, $width];
        }

        $entry = fn(string $key): ?PdfObject => $this->context->resolve($widget->get($key) ?? $inherited[$key] ?? null);
        $type  = $this->name($entry('FT'));
        $flags = (int) ($this->number($entry('Ff')) ?? 0.0);
        $box   = $this->decoration($widget);

        if ($type === 'Btn' && ($flags & self::FLAG_PUSH_BUTTON) === 0) {
            $box = $this->withABox($widget, $box);
            return $this->toggle($entry, $box, $width, $height, ($flags & self::FLAG_RADIO) !== 0, $onState);
        }

        $drawing = new Drawing();
        $this->drawBox($drawing, $box, $width, $height, false);

        $drawn = match ($type) {
            'Tx'    => $this->textField($drawing, $entry, $box, $width, $height, $flags),
            'Ch'    => $this->choiceField($drawing, $entry, $box, $width, $height, $flags),
            'Btn'   => $this->caption($drawing, $widget, $entry, $box, $width, $height),
            'Sig'   => true,
            default => false,
        };
        if (!$drawn) {
            return null;
        }

        return ['AP' => $this->normalAppearance($this->form($drawing, $width, $height))];
    }

    /**
     * The form XObject of what was drawn in a box of $width by $height, turned
     * as the widget is.
     */
    private function form(Drawing $drawing, float $width, float $height): PdfStream
    {
        $stream = $this->formXObject($drawing, [0.0, 0.0, $width, $height]);
        // The matrix turns the box about the origin and brings it back over
        // the rectangle of the widget (ISO 32000-1 §12.5.5, Algorithm 8.1).
        [$w, $h] = $this->size;
        $matrix  = match ($this->rotation) {
            90      => [0.0, 1.0, -1.0, 0.0, $w, 0.0],
            180     => [-1.0, 0.0, 0.0, -1.0, $w, $h],
            270     => [0.0, -1.0, 1.0, 0.0, 0.0, $h],
            default => null,
        };
        if ($matrix !== null) {
            $array = new PdfArray();
            foreach ($matrix as $value) {
                $array->add(new PdfReal($value));
            }
            $stream->getDictionary()->set('Matrix', $array);
        }
        return $stream;
    }

    // ── Decoration ────────────────────────────────────────────────────────────

    /**
     * What `/MK` and `/BS` say about the widget's box.
     *
     * @return array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]}
     */
    private function decoration(PdfDictionary $widget): array
    {
        $mk         = $this->dictionary($widget->get('MK'));
        $background = $mk !== null ? $this->color($mk->get('BG')) : null;
        $color      = $mk !== null ? $this->color($mk->get('BC')) : null;
        $border     = $this->border($widget);

        $hasBorder = $color !== null && $color !== [] && $border['width'] > 0.0;

        return [
            'background' => ($background !== null && $background !== []) ? $background : null,
            'border'     => $hasBorder ? $color : null,
            'width'      => $hasBorder ? $border['width'] : 0.0,
            'style'      => $border['style'],
            'dash'       => $border['dash'],
        ];
    }

    /**
     * The decoration of a check box or a radio button, which is never left
     * without a box.
     *
     * A widget that says nothing of how it looks — no border colour, no
     * background — would be a mark that comes from nowhere when it is on, and
     * nothing at all when it is off.  Apple's PDFKit, which draws such a
     * widget itself when the file holds no appearance for it, gives it a box;
     * so is it drawn here, with a black line of the width of its border.  A
     * border of width 0 says "no box".
     *
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     *
     * @return array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]}
     */
    private function withABox(PdfDictionary $widget, array $box): array
    {
        $mk = $this->dictionary($widget->get('MK'));
        if ($mk !== null && ($mk->has('BC') || $mk->has('BG'))) {
            return $box;
        }
        $border = $this->border($widget);
        if ($border['width'] <= 0.0) {
            return $box;
        }
        $box['border'] = [0.0];
        $box['width']  = $border['width'];
        return $box;
    }

    /**
     * Paint the background and the border: a rectangle, or — for a radio
     * button — a circle.
     *
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     */
    private function drawBox(Drawing $drawing, array $box, float $width, float $height, bool $round): void
    {
        $cs = $drawing->cs;
        $cx = $width / 2;
        $cy = $height / 2;
        $r  = min($width, $height) / 2;

        if ($box['background'] !== null) {
            $cs->raw($this->paint($box['background'], false));
            if ($round) {
                $this->ellipse($drawing, $cx, $cy, $r, $r);
            } else {
                $cs->rectangle(0.0, 0.0, $width, $height);
            }
            $cs->fill();
        }

        if ($box['border'] === null) {
            return;
        }
        $w = $box['width'];
        $cs->save();
        $cs->raw($this->paint($box['border'], true));
        $cs->setLineWidth($w);
        if ($box['dash'] !== []) {
            $cs->setDash($box['dash']);
        }
        if ($round) {
            $this->ellipse($drawing, $cx, $cy, max(0.0, $r - $w / 2), max(0.0, $r - $w / 2));
        } elseif ($box['style'] === 'U') {
            $cs->moveTo(0.0, $w / 2)->lineTo($width, $w / 2);
        } else {
            $cs->rectangle($w / 2, $w / 2, max(0.0, $width - $w), max(0.0, $height - $w));
        }
        $cs->stroke();
        $cs->restore();
    }

    // ── Check boxes and radio buttons ─────────────────────────────────────────

    /**
     * A check box or a radio button has one appearance per state, and `/AS`
     * names the one that shows.
     *
     * @param \Closure(string): ?PdfObject $entry
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     *
     * @return array<string, PdfObject>
     */
    private function toggle(\Closure $entry, array $box, float $width, float $height, bool $radio, ?string $onState): array
    {
        $value = $this->name($entry('V'));
        if ($onState === null || $onState === '' || $onState === 'Off') {
            $onState = ($value !== null && $value !== 'Off') ? $value : 'Yes';
        }
        $mark = DefaultAppearance::parse($this->defaultAppearance($entry))->color;

        $off = new Drawing();
        $this->drawBox($off, $box, $width, $height, $radio);

        $on = new Drawing();
        $this->drawBox($on, $box, $width, $height, $radio);
        $side = min($width, $height) - 2 * $box['width'];
        if ($side > 0.0) {
            $cx = $width / 2;
            $cy = $height / 2;
            $on->cs->save();
            if ($radio) {
                $on->cs->raw($this->paint($mark, false));
                $this->ellipse($on, $cx, $cy, $side * 0.25, $side * 0.25);
                $on->cs->fill();
            } else {
                // A check mark, stroked: no font is needed for it.
                $x = $cx - $side / 2;
                $y = $cy - $side / 2;
                $on->cs->raw($this->paint($mark, true));
                $on->cs->setLineWidth($side * 0.12)->setLineCap(1)->setLineJoin(1);
                $on->cs
                    ->moveTo($x + $side * 0.22, $y + $side * 0.52)
                    ->lineTo($x + $side * 0.42, $y + $side * 0.28)
                    ->lineTo($x + $side * 0.78, $y + $side * 0.76)
                    ->stroke();
            }
            $on->cs->restore();
        }

        $states = new PdfDictionary();
        $states->set($onState, $this->form($on, $width, $height));
        $states->set('Off', $this->form($off, $width, $height));

        $ap = new PdfDictionary();
        $ap->set('N', $states);

        return ['AP' => $ap, 'AS' => new PdfName($value === $onState ? $onState : 'Off')];
    }

    // ── Text fields ───────────────────────────────────────────────────────────

    /**
     * @param \Closure(string): ?PdfObject $entry
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     */
    private function textField(Drawing $drawing, \Closure $entry, array $box, float $width, float $height, int $flags): bool
    {
        $value = $this->text($entry('V')) ?? '';
        if (($flags & self::FLAG_PASSWORD) !== 0) {
            $value = str_repeat('*', mb_strlen($value, 'UTF-8'));
        }

        $maxLength = (int) ($this->number($entry('MaxLen')) ?? 0.0);
        $layout    = match (true) {
            ($flags & self::FLAG_MULTILINE) !== 0                => 'lines',
            ($flags & self::FLAG_COMB) !== 0 && $maxLength > 0
                && ($flags & self::FLAG_PASSWORD) === 0          => 'comb',
            default                                              => 'line',
        };

        return $this->variableText($drawing, $entry, $box, $width, $height, $value, $layout, $maxLength);
    }

    /**
     * Write the value of a field: the part of the appearance a viewer replaces
     * when the value changes, which is why it sits between `/Tx BMC` and `EMC`.
     *
     * @param \Closure(string): ?PdfObject $entry
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     * @param string $layout  `line`, `lines` (wrapped) or `comb` (one character per cell).
     */
    private function variableText(
        Drawing $drawing,
        \Closure $entry,
        array $box,
        float $width,
        float $height,
        string $value,
        string $layout,
        int $maxLength = 0,
    ): bool {
        $cs = $drawing->cs;
        $cs->beginMarkedContent('Tx');
        if ($value !== '') {
            $da   = DefaultAppearance::parse($this->defaultAppearance($entry));
            $font = $this->context->font($da->fontName);
            if ($font === null) {
                return false;
            }
            $inset   = max(1.0, $box['width']);
            $padding = max(2.0, 2 * $box['width']);
            $align   = (int) ($this->number($entry('Q')) ?? 0.0);

            $cs->save();
            $cs->rectangle($inset, $inset, max(0.0, $width - 2 * $inset), max(0.0, $height - 2 * $inset))
               ->clip()->endPath();
            $cs->beginText();
            $cs->raw($this->paint($da->color, false));
            match ($layout) {
                'lines' => $this->lines($drawing, $font, $da->fontSize, $value, $width, $height, $padding, $align),
                'comb'  => $this->comb($drawing, $font, $da->fontSize, $value, $width, $height, $box['width'], $maxLength),
                default => $this->line($drawing, $font, $da->fontSize, $value, $width, $height, $inset, $padding, $align),
            };
            $cs->endText();
            $cs->restore();
        }
        $cs->endMarkedContent();
        return true;
    }

    /** One line, centred on the height of the field. */
    private function line(
        Drawing $drawing,
        AppearanceFont $font,
        float $size,
        string $text,
        float $width,
        float $height,
        float $inset,
        float $padding,
        int $align,
    ): void {
        $available = max(1.0, $width - 2 * $padding);
        if ($size <= 0.0) {
            // "Fit the field": as tall as the field allows, then narrower if the text is too long.
            $size   = max(4.0, ($height - 2 * $inset) / 1.2);
            $needed = $font->width($text, $size);
            if ($needed > $available) {
                $size = max(4.0, $size * $available / $needed);
            }
        }
        $textWidth = $font->width($text, $size);
        $x = match ($align) {
            1       => ($width - $textWidth) / 2,
            2       => $width - $padding - $textWidth,
            default => $padding,
        };
        $drawing->selectFont($font, $size);
        $drawing->cs->moveText($x, ($height - self::CAP_HEIGHT * $size) / 2);
        $drawing->cs->showText($text);
    }

    /** Wrapped lines, from the top of the field. */
    private function lines(
        Drawing $drawing,
        AppearanceFont $font,
        float $size,
        string $text,
        float $width,
        float $height,
        float $padding,
        int $align,
    ): void {
        $available = max(1.0, $width - 2 * $padding);
        $fit       = $size <= 0.0;
        $size      = $fit ? 12.0 : $size;
        $lines     = $this->wrap($text, $font, $size, $available);
        // "Fit the field": smaller until every line is inside it.
        while ($fit && $size > 4.0 && count($lines) * $size * self::LEADING > $height - 2 * $padding) {
            $size  = max(4.0, $size - 0.5);
            $lines = $this->wrap($text, $font, $size, $available);
        }

        $drawing->selectFont($font, $size);
        $y = $height - $padding - self::ASCENT * $size;
        foreach ($lines as $line) {
            if ($line !== '') {
                $textWidth = $font->width($line, $size);
                $x = match ($align) {
                    1       => ($width - $textWidth) / 2,
                    2       => $width - $padding - $textWidth,
                    default => $padding,
                };
                $drawing->cs->setTextMatrix(1.0, 0.0, 0.0, 1.0, $x, $y);
                $drawing->cs->showText($line);
            }
            $y -= $size * self::LEADING;
        }
    }

    /** One character per cell: the field is divided into as many cells as it holds characters. */
    private function comb(
        Drawing $drawing,
        AppearanceFont $font,
        float $size,
        string $text,
        float $width,
        float $height,
        float $borderWidth,
        int $cells,
    ): void {
        $cell = ($width - 2 * $borderWidth) / $cells;
        if ($size <= 0.0) {
            $size = max(4.0, min(($height - 2 * max(1.0, $borderWidth)) / 1.2, $cell / 0.9));
        }
        $drawing->selectFont($font, $size);
        $y = ($height - self::CAP_HEIGHT * $size) / 2;
        foreach (array_slice(mb_str_split($text, 1, 'UTF-8'), 0, $cells) as $index => $character) {
            $x = $borderWidth + $cell * ($index + 0.5) - $font->width($character, $size) / 2;
            $drawing->cs->setTextMatrix(1.0, 0.0, 0.0, 1.0, $x, $y);
            $drawing->cs->showText($character);
        }
    }

    // ── Choice fields ─────────────────────────────────────────────────────────

    /**
     * @param \Closure(string): ?PdfObject $entry
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     */
    private function choiceField(Drawing $drawing, \Closure $entry, array $box, float $width, float $height, int $flags): bool
    {
        $options  = $this->options($entry('Opt'));
        $selected = $this->selection($entry('V'));

        if (($flags & self::FLAG_COMBO) !== 0) {
            // A combo box shows the label of its value — or the value itself,
            // when the user typed one that is not in the list.
            $value = $selected[0] ?? '';
            foreach ($options as [$export, $label]) {
                if ($export === $value) {
                    $value = $label;
                    break;
                }
            }
            return $this->variableText($drawing, $entry, $box, $width, $height, $value, 'line');
        }

        $cs = $drawing->cs;
        $cs->beginMarkedContent('Tx');
        if ($options !== []) {
            $da   = DefaultAppearance::parse($this->defaultAppearance($entry));
            $font = $this->context->font($da->fontName);
            if ($font === null) {
                return false;
            }
            $size    = $da->fontSize > 0.0 ? $da->fontSize : 12.0;
            $leading = $size * self::LEADING;
            $inset   = max(1.0, $box['width']);
            $padding = max(2.0, 2 * $box['width']);
            $first   = max(0, (int) ($this->number($entry('TI')) ?? 0.0));
            $indices = array_map('intval', $this->numbers($entry('I')));

            $cs->save();
            $cs->rectangle($inset, $inset, max(0.0, $width - 2 * $inset), max(0.0, $height - 2 * $inset))
               ->clip()->endPath();

            // The rows that show, top one first: [label, bottom of the row, selected].
            $rows = [];
            $top  = $height - $inset;
            foreach (array_slice($options, $first, null, true) as $index => [$export, $label]) {
                $bottom = $top - $leading;
                if ($top <= $inset) {
                    break;
                }
                $isSelected = $selected !== []
                    ? in_array($export, $selected, true)
                    : in_array($index, $indices, true);
                $rows[] = [$label, $bottom, $isSelected];
                $top    = $bottom;
            }

            foreach ($rows as [, $bottom, $isSelected]) {
                if ($isSelected) {
                    $cs->raw($this->paint(self::SELECTION, false));
                    $cs->rectangle($inset, $bottom, max(0.0, $width - 2 * $inset), $leading)->fill();
                }
            }

            $cs->beginText();
            $cs->raw($this->paint($da->color, false));
            $drawing->selectFont($font, $size);
            foreach ($rows as [$label, $bottom]) {
                if ($label !== '') {
                    $cs->setTextMatrix(1.0, 0.0, 0.0, 1.0, $padding, $bottom + ($leading - self::CAP_HEIGHT * $size) / 2);
                    $cs->showText($label);
                }
            }
            $cs->endText();
            $cs->restore();
        }
        $cs->endMarkedContent();
        return true;
    }

    /**
     * The options of a choice field (`/Opt`).
     *
     * @return list<array{0: string, 1: string}>  Export value and label of each option.
     */
    private function options(?PdfObject $opt): array
    {
        $opt = $this->context->resolve($opt);
        if (!$opt instanceof PdfArray) {
            return [];
        }
        $options = [];
        foreach ($opt->getItems() as $item) {
            $item = $this->context->resolve($item);
            if ($item instanceof PdfArray && $item->count() >= 2) {
                $export = $this->text($item->get(0));
                $label  = $this->text($item->get(1));
                if ($export !== null && $label !== null) {
                    $options[] = [$export, $label];
                }
            } elseif ($item instanceof PdfString) {
                $text      = self::decodeText($item->getValue());
                $options[] = [$text, $text];
            }
        }
        return $options;
    }

    /**
     * The value of a choice field: one string, or an array of them.
     *
     * @return string[]
     */
    private function selection(?PdfObject $value): array
    {
        $value = $this->context->resolve($value);
        if ($value instanceof PdfString) {
            return [self::decodeText($value->getValue())];
        }
        $selected = [];
        if ($value instanceof PdfArray) {
            foreach ($value->getItems() as $item) {
                $text = $this->text($item);
                if ($text !== null) {
                    $selected[] = $text;
                }
            }
        }
        return $selected;
    }

    // ── Push buttons ──────────────────────────────────────────────────────────

    /**
     * The caption of a push button (`/MK /CA`), centred on it.
     *
     * @param \Closure(string): ?PdfObject $entry
     * @param array{background: ?float[], border: ?float[], width: float, style: string, dash: float[]} $box
     */
    private function caption(Drawing $drawing, PdfDictionary $widget, \Closure $entry, array $box, float $width, float $height): bool
    {
        $mk      = $this->dictionary($widget->get('MK'));
        $caption = $mk !== null ? ($this->text($mk->get('CA')) ?? '') : '';
        if ($caption === '') {
            return true;
        }
        $da   = DefaultAppearance::parse($this->defaultAppearance($entry));
        $font = $this->context->font($da->fontName);
        if ($font === null) {
            return false;
        }
        $inset     = max(1.0, $box['width']);
        $available = max(1.0, $width - 2 * max(2.0, 2 * $box['width']));
        $size      = $da->fontSize;
        if ($size <= 0.0) {
            $size   = max(4.0, min(12.0, ($height - 2 * $inset) * 0.6));
            $needed = $font->width($caption, $size);
            if ($needed > $available) {
                $size = max(4.0, $size * $available / $needed);
            }
        }

        $cs = $drawing->cs;
        $cs->save();
        $cs->rectangle($inset, $inset, max(0.0, $width - 2 * $inset), max(0.0, $height - 2 * $inset))
           ->clip()->endPath();
        $cs->beginText();
        $cs->raw($this->paint($da->color, false));
        $drawing->selectFont($font, $size);
        $cs->moveText(($width - $font->width($caption, $size)) / 2, ($height - self::CAP_HEIGHT * $size) / 2);
        $cs->showText($caption);
        $cs->endText();
        $cs->restore();
        return true;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @param \Closure(string): ?PdfObject $entry */
    private function defaultAppearance(\Closure $entry): string
    {
        $da = $entry('DA');
        return $da instanceof PdfString ? $da->getValue() : '';
    }

    private function normalAppearance(PdfStream $stream): PdfDictionary
    {
        $ap = new PdfDictionary();
        $ap->set('N', $stream);
        return $ap;
    }
}
