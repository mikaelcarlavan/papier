<?php

declare(strict_types=1);

namespace Papier\Appearance;

use Papier\Objects\{PdfArray, PdfDictionary, PdfName, PdfObject, PdfReal, PdfString};

/**
 * Builds the normal appearance of a markup annotation (ISO 32000-1 §12.5.5)
 * from what its dictionary says: its geometry, its colours, its border.
 *
 * A viewer draws an annotation from its appearance stream.  Without one, it
 * either draws nothing or makes up an appearance of its own.
 *
 * The appearance is drawn in the coordinates of the page, with a bounding box
 * equal to the annotation's rectangle.  Where the geometry reaches beyond the
 * rectangle the caller gave — the arrow head of a line, the width of a
 * stroke — the rectangle is widened to hold it.
 *
 * Link and pop-up annotations have no appearance; widgets are the business of
 * {@see FieldAppearance}; an annotation that shows something only its author
 * can provide (a movie, a 3D model, a watermark) is left alone.
 *
 * @internal
 */
final class AnnotationAppearance extends AppearanceBuilder
{
    /**
     * @return array<string, PdfObject>|null  The entries to write in the annotation: `AP`, and `Rect`
     *                                        when the rectangle had to be widened.  Null when this
     *                                        kind of annotation gets no appearance, or when what it
     *                                        needs (a font, transparency) is not available.
     */
    public function build(PdfDictionary $annotation): ?array
    {
        $subtype = $this->name($annotation->get('Subtype'));
        // A line, a polygon or a scribble is where its points are: a rectangle
        // without area — a horizontal line given its own end points as its
        // rectangle — does not make it nothing to draw.
        $rect = $this->rectangle($annotation, in_array($subtype, ['Line', 'Polygon', 'PolyLine', 'Ink'], true));
        if ($rect === null) {
            return null;
        }
        $drawing = new Drawing();
        $drawing->cs->save();

        $opacity = $this->number($annotation->get('CA'));
        if ($opacity !== null && $opacity < 1.0 && $this->context->transparency) {
            $state = new PdfDictionary();
            $state->set('CA', new PdfReal(max(0.0, $opacity)));
            $state->set('ca', new PdfReal(max(0.0, $opacity)));
            $drawing->graphicsState($state);
        }

        $drawn = match ($subtype) {
            'Square'         => $this->shape($drawing, $annotation, $rect, false),
            'Circle'         => $this->shape($drawing, $annotation, $rect, true),
            'Line'           => $this->line($drawing, $annotation),
            'Polygon'        => $this->path($drawing, $annotation, true),
            'PolyLine'       => $this->path($drawing, $annotation, false),
            'Ink'            => $this->ink($drawing, $annotation),
            'Highlight', 'Underline', 'StrikeOut', 'Squiggly'
                             => $this->textMarkup($drawing, $annotation, $rect, (string) $subtype),
            'FreeText'       => $this->freeText($drawing, $annotation, $rect),
            'Stamp'          => $this->stamp($drawing, $annotation, $rect),
            'Caret'          => $this->caret($drawing, $annotation, $rect),
            'Text'           => $this->note($drawing, $annotation, $rect),
            'FileAttachment' => $this->attachment($drawing, $annotation, $rect),
            'Redact'         => $this->redaction($drawing, $annotation, $rect),
            default          => false,
        };
        if (!$drawn) {
            return null;
        }
        $drawing->cs->restore();

        // The bounding box holds the rectangle and everything that was drawn.
        $bbox = $rect;
        if ($drawing->bounds !== null) {
            $bbox = [
                min($rect[0], $drawing->bounds[0]), min($rect[1], $drawing->bounds[1]),
                max($rect[2], $drawing->bounds[2]), max($rect[3], $drawing->bounds[3]),
            ];
        }
        if ($bbox[2] - $bbox[0] <= 0.0 || $bbox[3] - $bbox[1] <= 0.0) {
            return null;
        }

        $ap = new PdfDictionary();
        $ap->set('N', $this->formXObject($drawing, $bbox));
        $entries = ['AP' => $ap];
        if ($bbox !== $rect) {
            $widened = new PdfArray();
            foreach ($bbox as $value) {
                $widened->add(new PdfReal($value));
            }
            $entries['Rect'] = $widened;
        }
        return $entries;
    }

    // ── Squares and circles ───────────────────────────────────────────────────

    /** @param array{0: float, 1: float, 2: float, 3: float} $rect */
    private function shape(Drawing $drawing, PdfDictionary $annotation, array $rect, bool $ellipse): bool
    {
        $border = $this->border($annotation);
        $stroke = $this->strokeColor($annotation, $border['width']);
        $fill   = $this->color($annotation->get('IC')) ?: null;

        // /RD: how far the shape itself is from the rectangle — left, top, right, bottom.
        $rd = $this->numbers($annotation->get('RD'));
        if (count($rd) === 4) {
            $rect = [$rect[0] + $rd[0], $rect[1] + $rd[3], $rect[2] - $rd[2], $rect[3] - $rd[1]];
        }
        // The border is drawn inside the rectangle.
        $half = $stroke !== null ? $border['width'] / 2 : 0.0;
        $w    = $rect[2] - $rect[0] - 2 * $half;
        $h    = $rect[3] - $rect[1] - 2 * $half;
        if ($w <= 0.0 || $h <= 0.0) {
            return true;
        }

        $this->setStroke($drawing, $stroke, $border);
        if ($fill !== null) {
            $drawing->cs->raw($this->paint($fill, false));
        }
        if ($ellipse) {
            $this->ellipse($drawing, ($rect[0] + $rect[2]) / 2, ($rect[1] + $rect[3]) / 2, $w / 2, $h / 2);
        } else {
            $drawing->cs->rectangle($rect[0] + $half, $rect[1] + $half, $w, $h);
        }
        $this->paintPath($drawing, $fill !== null, $stroke !== null);
        return true;
    }

    // ── Lines, polygons, polylines, ink ───────────────────────────────────────

    private function line(Drawing $drawing, PdfDictionary $annotation): bool
    {
        $l = $this->numbers($annotation->get('L'));
        if (count($l) !== 4) {
            return false;
        }
        return $this->strokedPath($drawing, $annotation, [[$l[0], $l[1]], [$l[2], $l[3]]], false);
    }

    private function path(Drawing $drawing, PdfDictionary $annotation, bool $closed): bool
    {
        $numbers = $this->numbers($annotation->get('Vertices'));
        if (count($numbers) < 4 || count($numbers) % 2 !== 0) {
            return false;
        }
        $points = [];
        for ($i = 0; $i < count($numbers); $i += 2) {
            $points[] = [$numbers[$i], $numbers[$i + 1]];
        }
        return $this->strokedPath($drawing, $annotation, $points, $closed);
    }

    /**
     * A line through $points: closed and filled for a polygon, open with its
     * two line endings otherwise.
     *
     * @param list<array{0: float, 1: float}> $points
     */
    private function strokedPath(Drawing $drawing, PdfDictionary $annotation, array $points, bool $closed): bool
    {
        $border = $this->border($annotation);
        $width  = $border['width'];
        $stroke = $this->strokeColor($annotation, $width);
        $fill   = $this->color($annotation->get('IC')) ?: null;
        $cs     = $drawing->cs;
        $last   = count($points) - 1;

        $this->setStroke($drawing, $stroke, $border);
        $cs->setLineJoin(1);
        if ($fill !== null) {
            $cs->raw($this->paint($fill, false));
        }

        // Line endings shorten the line: it stops where a closed ending begins.
        $endings = [];
        if (!$closed) {
            $le    = $this->context->resolve($annotation->get('LE'));
            $names = $le instanceof PdfArray
                ? [$this->name($le->get(0)) ?? 'None', $this->name($le->get(1)) ?? 'None']
                : ['None', 'None'];
            foreach ([[0, 1, $names[0]], [$last, $last - 1, $names[1]]] as [$at, $from, $style]) {
                $dx     = $points[$at][0] - $points[$from][0];
                $dy     = $points[$at][1] - $points[$from][1];
                $length = hypot($dx, $dy);
                if ($style === 'None' || $length <= 0.0) {
                    continue;
                }
                $size      = min(6.0 * max(1.0, $width), $length / 2);
                $unit      = [$dx / $length, $dy / $length];
                $tip       = $points[$at];
                $endings[] = [$style, $tip, $unit, $size];
                $inset     = $this->endingInset($style, $size);
                $points[$at] = [$tip[0] - $unit[0] * $inset, $tip[1] - $unit[1] * $inset];
            }
        }

        foreach ($points as $index => [$x, $y]) {
            $index === 0 ? $cs->moveTo($x, $y) : $cs->lineTo($x, $y);
            $drawing->cover($x, $y, $width / 2);
        }
        if ($closed) {
            $cs->closePath();
            $this->paintPath($drawing, $fill !== null, $stroke !== null);
        } else {
            $this->paintPath($drawing, false, $stroke !== null);
        }

        foreach ($endings as [$style, $tip, $unit, $size]) {
            $this->ending($drawing, $style, $tip, $unit, $size, $width, $fill !== null, $stroke !== null);
        }
        return true;
    }

    /** How far from its end the line stops, for a line ending of $size. */
    private function endingInset(string $style, float $size): float
    {
        return match ($style) {
            'ClosedArrow', 'ROpenArrow', 'RClosedArrow' => $size * cos(M_PI / 6),
            'Square', 'Circle', 'Diamond'               => $size / 2,
            default                                     => 0.0,
        };
    }

    /**
     * Draw a line ending (ISO 32000-1 Table 176) at $tip, the line arriving
     * in the direction $unit.
     *
     * @param array{0: float, 1: float} $tip
     * @param array{0: float, 1: float} $unit
     */
    private function ending(
        Drawing $drawing,
        string $style,
        array $tip,
        array $unit,
        float $size,
        float $lineWidth,
        bool $fill,
        bool $stroke,
    ): void {
        $cs        = $drawing->cs;
        [$x, $y]   = $tip;
        [$ux, $uy] = $unit;
        [$nx, $ny] = [-$uy, $ux];
        // A point at $along the direction of the line and $across it, from the tip.
        $at = static fn(float $along, float $across): array
            => [$x + $ux * $along + $nx * $across, $y + $uy * $along + $ny * $across];

        $back = $size * cos(M_PI / 6);
        $side = $size * sin(M_PI / 6);
        $half = $size / 2;

        $points = match ($style) {
            'OpenArrow', 'ClosedArrow'   => [$at(-$back, $side), $at(0.0, 0.0), $at(-$back, -$side)],
            'ROpenArrow', 'RClosedArrow' => [$at(0.0, $side), $at(-$back, 0.0), $at(0.0, -$side)],
            'Square'  => [$at(-$half, $half), $at($half, $half), $at($half, -$half), $at(-$half, -$half)],
            'Diamond' => [$at(-$half, 0.0), $at(0.0, $half), $at($half, 0.0), $at(0.0, -$half)],
            'Butt'    => [$at(0.0, $half), $at(0.0, -$half)],
            'Slash'   => [$at($half * cos(M_PI / 3), $half * sin(M_PI / 3)), $at(-$half * cos(M_PI / 3), -$half * sin(M_PI / 3))],
            default   => [],
        };
        $isClosed = in_array($style, ['ClosedArrow', 'RClosedArrow', 'Square', 'Diamond', 'Circle'], true);

        if ($style === 'Circle') {
            $this->ellipse($drawing, $x, $y, $half, $half);
            $drawing->cover($x, $y, $half + $lineWidth);
        } elseif ($points === []) {
            return;
        } else {
            foreach ($points as $index => [$px, $py]) {
                $index === 0 ? $cs->moveTo($px, $py) : $cs->lineTo($px, $py);
                // A mitred corner reaches further than the half width of the stroke.
                $drawing->cover($px, $py, $lineWidth * 1.5);
            }
            if ($isClosed) {
                $cs->closePath();
            }
        }
        $this->paintPath($drawing, $isClosed && $fill, $stroke);
    }

    private function ink(Drawing $drawing, PdfDictionary $annotation): bool
    {
        $list = $this->context->resolve($annotation->get('InkList'));
        if (!$list instanceof PdfArray) {
            return false;
        }
        $border = $this->border($annotation);
        $stroke = $this->strokeColor($annotation, $border['width']);
        if ($stroke === null) {
            return true;
        }
        $cs = $drawing->cs;
        $this->setStroke($drawing, $stroke, $border);
        $cs->setLineCap(1)->setLineJoin(1);
        foreach ($list->getItems() as $item) {
            $numbers = $this->numbers($item);
            for ($i = 0; $i + 1 < count($numbers); $i += 2) {
                $i === 0 ? $cs->moveTo($numbers[$i], $numbers[$i + 1]) : $cs->lineTo($numbers[$i], $numbers[$i + 1]);
                $drawing->cover($numbers[$i], $numbers[$i + 1], $border['width'] / 2);
            }
            if (count($numbers) >= 4) {
                $cs->stroke();
            } elseif (count($numbers) >= 2) {
                $cs->endPath();
            }
        }
        return true;
    }

    // ── Highlight, underline, strike-out, squiggly ────────────────────────────

    /** @param array{0: float, 1: float, 2: float, 3: float} $rect */
    private function textMarkup(Drawing $drawing, PdfDictionary $annotation, array $rect, string $subtype): bool
    {
        $color = $this->color($annotation->get('C')) ?? ($subtype === 'Highlight' ? [1.0, 1.0, 0.0] : [0.0]);
        if ($color === []) {
            return true;
        }
        $cs = $drawing->cs;

        if ($subtype === 'Highlight') {
            // The text has to show through: the colour is multiplied with what
            // is under it.  Where blend modes are not allowed, a highlight
            // would hide the text it marks, so none is drawn.
            if (!$this->context->transparency) {
                return false;
            }
            $state = new PdfDictionary();
            $state->set('BM', new PdfName('Multiply'));
            $drawing->graphicsState($state);
            $cs->raw($this->paint($color, false));
        } else {
            $cs->raw($this->paint($color, true));
        }

        foreach ($this->quadrilaterals($annotation, $rect) as [$bl, $br, $tl, $tr]) {
            // Along the text ($u) and from its baseline up ($v).
            $length = hypot($br[0] - $bl[0], $br[1] - $bl[1]);
            $height = hypot($tl[0] - $bl[0], $tl[1] - $bl[1]);
            if ($length <= 0.0 || $height <= 0.0) {
                continue;
            }
            $v = [($tl[0] - $bl[0]) / $height, ($tl[1] - $bl[1]) / $height];

            if ($subtype === 'Highlight') {
                $cs->moveTo($bl[0], $bl[1])->lineTo($br[0], $br[1])->lineTo($tr[0], $tr[1])->lineTo($tl[0], $tl[1])
                   ->closePath()->fill();
                foreach ([$bl, $br, $tl, $tr] as [$x, $y]) {
                    $drawing->cover($x, $y);
                }
                continue;
            }

            $thickness = max(0.5, $height * 0.06);
            $cs->setLineWidth($thickness);
            if ($subtype === 'Squiggly') {
                // A zigzag over the bottom of the text.
                $amplitude = max(0.8, $height * 0.08);
                $steps     = max(2, (int) round($length / (2 * $amplitude)));
                for ($i = 0; $i <= $steps; $i++) {
                    $t    = $i / $steps;
                    $lift = $height * 0.04 + ($i % 2 === 0 ? 0.0 : $amplitude);
                    $x    = $bl[0] + ($br[0] - $bl[0]) * $t + $v[0] * $lift;
                    $y    = $bl[1] + ($br[1] - $bl[1]) * $t + $v[1] * $lift;
                    $i === 0 ? $cs->moveTo($x, $y) : $cs->lineTo($x, $y);
                    $drawing->cover($x, $y, $thickness);
                }
                $cs->stroke();
                continue;
            }
            // Underline: just above the bottom of the text.  Strike-out: through its middle.
            $lift = $height * ($subtype === 'Underline' ? 0.1 : 0.42);
            $from = [$bl[0] + $v[0] * $lift, $bl[1] + $v[1] * $lift];
            $to   = [$br[0] + $v[0] * $lift, $br[1] + $v[1] * $lift];
            $cs->moveTo($from[0], $from[1])->lineTo($to[0], $to[1])->stroke();
            $drawing->cover($from[0], $from[1], $thickness / 2);
            $drawing->cover($to[0], $to[1], $thickness / 2);
        }
        return true;
    }

    /**
     * The quadrilaterals of `/QuadPoints`, each as its bottom-left,
     * bottom-right, top-left and top-right corners — bottom being the edge the
     * text stands on.
     *
     * The standard lists the corners counter-clockwise from the bottom left;
     * the three viewers that were checked (Ghostscript, poppler and PDFKit)
     * read them in rows when they draw a mark themselves: top left, top
     * right, bottom left, bottom right.  Both are read here: the first two
     * points run the same way as the last two in the second order, and the
     * opposite way in the first.  Upright text stands on its lower edge
     * whatever the order.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect  Used when the annotation has no quadrilateral.
     *
     * @return list<array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}, 2: array{0: float, 1: float}, 3: array{0: float, 1: float}}>
     */
    private function quadrilaterals(PdfDictionary $annotation, array $rect): array
    {
        $numbers = $this->numbers($annotation->get('QuadPoints'));
        if (count($numbers) < 8 || count($numbers) % 8 !== 0) {
            return [[[$rect[0], $rect[1]], [$rect[2], $rect[1]], [$rect[0], $rect[3]], [$rect[2], $rect[3]]]];
        }
        $quads = [];
        foreach (array_chunk($numbers, 8) as $q) {
            $p = [[$q[0], $q[1]], [$q[2], $q[3]], [$q[4], $q[5]], [$q[6], $q[7]]];
            $inRows = ($p[1][0] - $p[0][0]) * ($p[3][0] - $p[2][0]) + ($p[1][1] - $p[0][1]) * ($p[3][1] - $p[2][1]) > 0.0;
            [$bl, $br, $tl, $tr] = $inRows
                ? [$p[2], $p[3], $p[0], $p[1]]
                : [$p[0], $p[1], $p[3], $p[2]];
            $upright = abs($br[0] - $bl[0]) >= abs($br[1] - $bl[1]);
            if ($upright && $bl[1] + $br[1] > $tl[1] + $tr[1]) {
                [$bl, $br, $tl, $tr] = [$tl, $tr, $bl, $br];
            }
            $quads[] = [$bl, $br, $tl, $tr];
        }
        return $quads;
    }

    // ── Free text ─────────────────────────────────────────────────────────────

    /** @param array{0: float, 1: float, 2: float, 3: float} $rect */
    private function freeText(Drawing $drawing, PdfDictionary $annotation, array $rect): bool
    {
        $daString = $this->context->resolve($annotation->get('DA'));
        $da       = DefaultAppearance::parse($daString instanceof PdfString ? $daString->getValue() : '');
        $text     = $this->text($annotation->get('Contents')) ?? '';
        $font     = null;
        if ($text !== '') {
            $font = $this->context->font($da->fontName);
            if ($font === null) {
                return false;
            }
        }
        $border     = $this->border($annotation);
        $background = $this->color($annotation->get('C')) ?: null;
        $cs         = $drawing->cs;

        // The callout line, from the point it shows to the text box.
        $callout = $this->numbers($annotation->get('CL'));
        if ((count($callout) === 4 || count($callout) === 6) && $border['width'] > 0.0) {
            $this->setStroke($drawing, $da->color, $border);
            for ($i = 0; $i < count($callout); $i += 2) {
                $i === 0 ? $cs->moveTo($callout[$i], $callout[$i + 1]) : $cs->lineTo($callout[$i], $callout[$i + 1]);
                $drawing->cover($callout[$i], $callout[$i + 1], $border['width'] / 2);
            }
            $cs->stroke();
        }

        // The text box: the rectangle, less /RD where there is a callout.
        $rd = $this->numbers($annotation->get('RD'));
        if (count($rd) === 4) {
            $rect = [$rect[0] + $rd[0], $rect[1] + $rd[3], $rect[2] - $rd[2], $rect[3] - $rd[1]];
        }
        $half = $border['width'] / 2;
        $w    = $rect[2] - $rect[0] - 2 * $half;
        $h    = $rect[3] - $rect[1] - 2 * $half;
        if ($w <= 0.0 || $h <= 0.0) {
            return true;
        }
        if ($background !== null) {
            $cs->raw($this->paint($background, false));
        }
        if ($border['width'] > 0.0) {
            $this->setStroke($drawing, $da->color, $border);
        }
        if ($background !== null || $border['width'] > 0.0) {
            $cs->rectangle($rect[0] + $half, $rect[1] + $half, $w, $h);
            $this->paintPath($drawing, $background !== null, $border['width'] > 0.0);
        }

        if ($font === null) {
            return true;
        }
        $size    = $da->fontSize > 0.0 ? $da->fontSize : 12.0;
        $padding = $border['width'] + 2.0;
        $inner   = max(1.0, $rect[2] - $rect[0] - 2 * $padding);
        $align   = (int) ($this->number($annotation->get('Q')) ?? 0.0);

        $cs->save();
        $cs->rectangle($rect[0] + $border['width'], $rect[1] + $border['width'],
            max(0.0, $rect[2] - $rect[0] - 2 * $border['width']), max(0.0, $rect[3] - $rect[1] - 2 * $border['width']))
           ->clip()->endPath();
        $cs->beginText();
        $cs->raw($this->paint($da->color, false));
        $drawing->selectFont($font, $size);
        $y = $rect[3] - $padding - self::ASCENT * $size;
        foreach ($this->wrap($text, $font, $size, $inner) as $line) {
            if ($line !== '') {
                $lineWidth = $font->width($line, $size);
                $x = match ($align) {
                    1       => ($rect[0] + $rect[2] - $lineWidth) / 2,
                    2       => $rect[2] - $padding - $lineWidth,
                    default => $rect[0] + $padding,
                };
                $cs->setTextMatrix(1.0, 0.0, 0.0, 1.0, $x, $y);
                $cs->showText($line);
            }
            $y -= $size * self::LEADING;
        }
        $cs->endText();
        $cs->restore();
        return true;
    }

    // ── Stamps ────────────────────────────────────────────────────────────────

    /**
     * A rubber stamp: the name of the stamp, in capitals, in a frame.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     */
    private function stamp(Drawing $drawing, PdfDictionary $annotation, array $rect): bool
    {
        $font = $this->context->font(null, true);
        if ($font === null) {
            return false;
        }
        // "NotForPublicRelease" reads "NOT FOR PUBLIC RELEASE".
        $name  = $this->name($annotation->get('Name')) ?? 'Draft';
        $label = mb_strtoupper(trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $name)), 'UTF-8');
        $color = $this->color($annotation->get('C')) ?? [0.8, 0.0, 0.0];
        if ($color === []) {
            return true;
        }
        $w  = $rect[2] - $rect[0];
        $h  = $rect[3] - $rect[1];
        $lw = max(1.0, min(4.0, min($w, $h) * 0.06));
        $cs = $drawing->cs;

        // The frame, with rounded corners.
        $x1 = $rect[0] + $lw / 2;
        $y1 = $rect[1] + $lw / 2;
        $x2 = $rect[2] - $lw / 2;
        $y2 = $rect[3] - $lw / 2;
        $r  = min($x2 - $x1, $y2 - $y1) * 0.2;
        $k  = $r * (1 - self::KAPPA);
        $cs->raw($this->paint($color, true));
        $cs->setLineWidth($lw);
        $cs->moveTo($x1 + $r, $y1)
           ->lineTo($x2 - $r, $y1)->curveTo($x2 - $k, $y1, $x2, $y1 + $k, $x2, $y1 + $r)
           ->lineTo($x2, $y2 - $r)->curveTo($x2, $y2 - $k, $x2 - $k, $y2, $x2 - $r, $y2)
           ->lineTo($x1 + $r, $y2)->curveTo($x1 + $k, $y2, $x1, $y2 - $k, $x1, $y2 - $r)
           ->lineTo($x1, $y1 + $r)->curveTo($x1, $y1 + $k, $x1 + $k, $y1, $x1 + $r, $y1)
           ->closePath()->stroke();

        if ($label === '') {
            return true;
        }
        // The label: half the height of the stamp, narrower if it is too long.
        $available = max(1.0, $w - 4 * $lw - 2 * $r * 0.5);
        $size      = max(2.0, $h * 0.5);
        $needed    = $font->width($label, $size);
        if ($needed > $available) {
            $size *= $available / $needed;
        }
        $cs->beginText();
        $cs->raw($this->paint($color, false));
        $drawing->selectFont($font, $size);
        $cs->moveText(
            ($rect[0] + $rect[2] - $font->width($label, $size)) / 2,
            ($rect[1] + $rect[3] - self::CAP_HEIGHT * $size) / 2,
        );
        $cs->showText($label);
        $cs->endText();
        return true;
    }

    // ── Carets and redaction marks ────────────────────────────────────────────

    /** @param array{0: float, 1: float, 2: float, 3: float} $rect */
    private function caret(Drawing $drawing, PdfDictionary $annotation, array $rect): bool
    {
        $color = $this->color($annotation->get('C')) ?? [0.0];
        if ($color === []) {
            return true;
        }
        $rd = $this->numbers($annotation->get('RD'));
        if (count($rd) === 4) {
            $rect = [$rect[0] + $rd[0], $rect[1] + $rd[3], $rect[2] - $rd[2], $rect[3] - $rd[1]];
        }
        [$x1, $y1, $x2, $y2] = $rect;
        if ($x2 <= $x1 || $y2 <= $y1) {
            return true;
        }
        $xm = ($x1 + $x2) / 2;
        $ym = ($y1 + $y2) / 2;
        $drawing->cs->raw($this->paint($color, false));
        $drawing->cs
            ->moveTo($x1, $y1)
            ->curveTo($x1 + ($xm - $x1) * 0.6, $y1, $xm, $ym, $xm, $y2)
            ->curveTo($xm, $ym, $x2 - ($x2 - $xm) * 0.6, $y1, $x2, $y1)
            ->closePath()->fill();
        return true;
    }

    /**
     * A redaction mark that has not been applied yet: the outline of what it
     * will remove.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     */
    private function redaction(Drawing $drawing, PdfDictionary $annotation, array $rect): bool
    {
        $color = $this->color($annotation->get('OC')) ?? [1.0, 0.0, 0.0];
        if ($color === []) {
            return true;
        }
        $cs = $drawing->cs;
        $cs->raw($this->paint($color, true));
        $cs->setLineWidth(1.0);
        foreach ($this->quadrilaterals($annotation, $rect) as [$bl, $br, $tl, $tr]) {
            $cs->moveTo($bl[0], $bl[1])->lineTo($br[0], $br[1])->lineTo($tr[0], $tr[1])->lineTo($tl[0], $tl[1])
               ->closePath()->stroke();
            foreach ([$bl, $br, $tl, $tr] as [$x, $y]) {
                $drawing->cover($x, $y, 0.5);
            }
        }
        return true;
    }

    // ── Icons ─────────────────────────────────────────────────────────────────

    /**
     * The icon of a text annotation (a sticky note), by its `/Name`.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     */
    private function note(Drawing $drawing, PdfDictionary $annotation, array $rect): bool
    {
        $paper = $this->color($annotation->get('C')) ?? [1.0, 0.85, 0.3];
        [$at, $side] = $this->iconSpace($rect);
        $cs = $drawing->cs;
        $cs->raw($this->paint([0.2], true));
        if ($paper !== []) {
            $cs->raw($this->paint($paper, false));
        }
        $cs->setLineWidth(max(0.4, $side * 0.05))->setLineJoin(1)->setLineCap(1);
        $filled = $paper !== [];
        // Draw a closed outline through points given in the unit square.
        $outline = function (array $points) use ($cs, $at, $drawing, $filled): void {
            foreach ($points as $index => [$u, $v]) {
                [$x, $y] = $at($u, $v);
                $index === 0 ? $cs->moveTo($x, $y) : $cs->lineTo($x, $y);
            }
            $cs->closePath();
            $this->paintPath($drawing, $filled, true);
        };
        $stroke = static function (array $points) use ($cs, $at): void {
            foreach ($points as $index => [$u, $v]) {
                [$x, $y] = $at($u, $v);
                $index === 0 ? $cs->moveTo($x, $y) : $cs->lineTo($x, $y);
            }
            $cs->stroke();
        };

        switch ($this->name($annotation->get('Name')) ?? 'Note') {
            case 'Comment':
                // A speech bubble.
                $outline([[0.08, 0.34], [0.30, 0.34], [0.24, 0.10], [0.52, 0.34], [0.92, 0.34], [0.92, 0.90], [0.08, 0.90]]);
                $stroke([[0.24, 0.72], [0.76, 0.72]]);
                $stroke([[0.24, 0.54], [0.76, 0.54]]);
                break;

            case 'Help':
                // A question mark in a circle.
                [$cx, $cy] = $at(0.5, 0.5);
                $this->ellipse($drawing, $cx, $cy, $side * 0.42, $side * 0.42);
                $this->paintPath($drawing, $filled, true);
                [$x0, $y0] = $at(0.36, 0.64);
                [$x1, $y1] = $at(0.36, 0.82);
                [$x2, $y2] = $at(0.64, 0.82);
                [$x3, $y3] = $at(0.64, 0.64);
                [$x4, $y4] = $at(0.64, 0.50);
                [$x5, $y5] = $at(0.50, 0.52);
                [$x6, $y6] = $at(0.50, 0.38);
                $cs->moveTo($x0, $y0)->curveTo($x1, $y1, $x2, $y2, $x3, $y3)->curveTo($x4, $y4, $x5, $y5, $x6, $y6)->stroke();
                $stroke([[0.50, 0.25], [0.50, 0.24]]);
                break;

            case 'Insert':
            case 'NewParagraph':
                // A caret: text goes in here.
                $outline([[0.50, 0.90], [0.90, 0.12], [0.10, 0.12]]);
                break;

            case 'Paragraph':
                // A pilcrow.
                [$x0, $y0] = $at(0.46, 0.90);
                [$x1, $y1] = $at(0.12, 0.90);
                [$x2, $y2] = $at(0.12, 0.48);
                [$x3, $y3] = $at(0.46, 0.48);
                $cs->moveTo($x0, $y0)->curveTo($x1, $y1, $x2, $y2, $x3, $y3)->closePath();
                $this->paintPath($drawing, $filled, true);
                $stroke([[0.46, 0.90], [0.80, 0.90]]);
                $stroke([[0.46, 0.90], [0.46, 0.10]]);
                $stroke([[0.66, 0.90], [0.66, 0.10]]);
                break;

            case 'Key':
                [$cx, $cy] = $at(0.30, 0.68);
                $this->ellipse($drawing, $cx, $cy, $side * 0.20, $side * 0.20);
                $this->paintPath($drawing, $filled, true);
                $stroke([[0.44, 0.54], [0.88, 0.10]]);
                $stroke([[0.72, 0.26], [0.82, 0.36]]);
                $stroke([[0.60, 0.38], [0.70, 0.48]]);
                break;

            default:
                // A sheet of paper with a few lines on it.
                $outline([[0.12, 0.06], [0.88, 0.06], [0.88, 0.94], [0.12, 0.94]]);
                $stroke([[0.28, 0.74], [0.72, 0.74]]);
                $stroke([[0.28, 0.54], [0.72, 0.54]]);
                $stroke([[0.28, 0.34], [0.72, 0.34]]);
        }
        return true;
    }

    /**
     * The icon of a file attachment annotation, by its `/Name`: a paper clip,
     * or a push pin.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     */
    private function attachment(Drawing $drawing, PdfDictionary $annotation, array $rect): bool
    {
        $color = $this->color($annotation->get('C')) ?? [0.55];
        [$at, $side] = $this->iconSpace($rect);
        $cs = $drawing->cs;
        $cs->setLineJoin(1)->setLineCap(1);

        if (($this->name($annotation->get('Name')) ?? 'PushPin') === 'Paperclip') {
            $cs->raw($this->paint($color === [] ? [0.2] : $color, true));
            $cs->setLineWidth(max(0.5, $side * 0.07));
            [$x0, $y0] = $at(0.66, 0.30);
            [$x1, $y1] = $at(0.66, 0.74);
            [$c1x, $c1y] = $at(0.66, 0.94);
            [$c2x, $c2y] = $at(0.34, 0.94);
            [$x2, $y2] = $at(0.34, 0.74);
            [$x3, $y3] = $at(0.34, 0.22);
            [$c3x, $c3y] = $at(0.34, 0.06);
            [$c4x, $c4y] = $at(0.56, 0.06);
            [$x4, $y4] = $at(0.56, 0.22);
            [$x5, $y5] = $at(0.56, 0.66);
            $cs->moveTo($x0, $y0)->lineTo($x1, $y1)->curveTo($c1x, $c1y, $c2x, $c2y, $x2, $y2)
               ->lineTo($x3, $y3)->curveTo($c3x, $c3y, $c4x, $c4y, $x4, $y4)->lineTo($x5, $y5)->stroke();
            return true;
        }

        $cs->raw($this->paint([0.2], true));
        if ($color !== []) {
            $cs->raw($this->paint($color, false));
        }
        $cs->setLineWidth(max(0.4, $side * 0.05));
        [$cx, $cy] = $at(0.5, 0.70);
        $this->ellipse($drawing, $cx, $cy, $side * 0.24, $side * 0.24);
        $this->paintPath($drawing, $color !== [], true);
        foreach ([[[0.28, 0.44], [0.72, 0.44]], [[0.5, 0.44], [0.5, 0.06]]] as [[$u0, $v0], [$u1, $v1]]) {
            [$x0, $y0] = $at($u0, $v0);
            [$x1, $y1] = $at($u1, $v1);
            $cs->moveTo($x0, $y0)->lineTo($x1, $y1)->stroke();
        }
        return true;
    }

    /**
     * Where an icon is drawn: the largest square that fits the rectangle,
     * against its top left corner.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rect
     *
     * @return array{0: \Closure(float, float): array{0: float, 1: float}, 1: float}
     *         Maps a point of the unit square to the page, and the side of the square.
     */
    private function iconSpace(array $rect): array
    {
        $side = min($rect[2] - $rect[0], $rect[3] - $rect[1]);
        $x    = $rect[0];
        $y    = $rect[3] - $side;
        return [static fn(float $u, float $v): array => [$x + $u * $side, $y + $v * $side], $side];
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * The colour of an annotation's line: `/C`, black when there is none, and
     * no line at all when `/C` is empty or the border has no width.
     *
     * @return float[]|null
     */
    private function strokeColor(PdfDictionary $annotation, float $width): ?array
    {
        $color = $this->color($annotation->get('C')) ?? [0.0];
        return ($color === [] || $width <= 0.0) ? null : $color;
    }

    /**
     * @param float[]|null $color
     * @param array{width: float, style: string, dash: float[]} $border
     */
    private function setStroke(Drawing $drawing, ?array $color, array $border): void
    {
        if ($color === null) {
            return;
        }
        $drawing->cs->raw($this->paint($color, true));
        $drawing->cs->setLineWidth($border['width']);
        if ($border['dash'] !== []) {
            $drawing->cs->setDash($border['dash']);
        }
    }

    private function paintPath(Drawing $drawing, bool $fill, bool $stroke): void
    {
        match (true) {
            $fill && $stroke => $drawing->cs->fillStroke(),
            $fill            => $drawing->cs->fill(),
            $stroke          => $drawing->cs->stroke(),
            default          => $drawing->cs->endPath(),
        };
    }
}
