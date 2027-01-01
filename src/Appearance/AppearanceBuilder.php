<?php

declare(strict_types=1);

namespace Papier\Appearance;

use Papier\Objects\{PdfArray, PdfDictionary, PdfInteger, PdfName, PdfObject, PdfReal, PdfStream, PdfString};

/**
 * What the builders of appearance streams share: reading the entries of an
 * annotation dictionary, colours, text, and the form XObject itself.
 *
 * A builder works from the dictionary alone, so that it serves a document
 * being written as well as one that was read from a file.
 *
 * @internal
 */
abstract class AppearanceBuilder
{
    /** Control-point distance of the Bézier curve closest to a quarter circle. */
    protected const KAPPA = 0.5522847498;

    /** Height of capital letters, as a share of the font size (Latin text fonts are close to it). */
    protected const CAP_HEIGHT = 0.7;

    /** Height above the baseline to leave for the first line of a block of text. */
    protected const ASCENT = 0.85;

    /** Distance between two baselines, as a share of the font size. */
    protected const LEADING = 1.15;

    /**
     * PDFDocEncoding (ISO 32000-1 Annex D.3) where it differs from Latin-1.
     * The codes 0x7F, 0x9F and 0xAD are undefined.
     */
    private const PDF_DOC_ENCODING = [
        0x18 => 0x02D8, 0x19 => 0x02C7, 0x1A => 0x02C6, 0x1B => 0x02D9,
        0x1C => 0x02DD, 0x1D => 0x02DB, 0x1E => 0x02DA, 0x1F => 0x02DC,
        0x7F => 0xFFFD,
        0x80 => 0x2022, 0x81 => 0x2020, 0x82 => 0x2021, 0x83 => 0x2026,
        0x84 => 0x2014, 0x85 => 0x2013, 0x86 => 0x0192, 0x87 => 0x2044,
        0x88 => 0x2039, 0x89 => 0x203A, 0x8A => 0x2212, 0x8B => 0x2030,
        0x8C => 0x201E, 0x8D => 0x201C, 0x8E => 0x201D, 0x8F => 0x2018,
        0x90 => 0x2019, 0x91 => 0x201A, 0x92 => 0x2122, 0x93 => 0xFB01,
        0x94 => 0xFB02, 0x95 => 0x0141, 0x96 => 0x0152, 0x97 => 0x0160,
        0x98 => 0x0178, 0x99 => 0x017D, 0x9A => 0x0131, 0x9B => 0x0142,
        0x9C => 0x0153, 0x9D => 0x0161, 0x9E => 0x017E, 0x9F => 0xFFFD,
        0xA0 => 0x20AC, 0xAD => 0xFFFD,
    ];

    public function __construct(protected readonly AppearanceContext $context)
    {
    }

    // ── Reading a dictionary ──────────────────────────────────────────────────

    protected function number(?PdfObject $object): ?float
    {
        $object = $this->context->resolve($object);
        return ($object instanceof PdfInteger || $object instanceof PdfReal)
            ? (float) $object->getValue()
            : null;
    }

    /**
     * The numbers of an array entry.
     *
     * @return float[]  Empty when the entry is not an array of numbers.
     */
    protected function numbers(?PdfObject $object): array
    {
        $object = $this->context->resolve($object);
        if (!$object instanceof PdfArray) {
            return [];
        }
        $numbers = [];
        foreach ($object->getItems() as $item) {
            $value = $this->number($item);
            if ($value === null) {
                return [];
            }
            $numbers[] = $value;
        }
        return $numbers;
    }

    protected function name(?PdfObject $object): ?string
    {
        $object = $this->context->resolve($object);
        return $object instanceof PdfName ? $object->getValue() : null;
    }

    protected function dictionary(?PdfObject $object): ?PdfDictionary
    {
        $object = $this->context->resolve($object);
        return $object instanceof PdfDictionary ? $object : null;
    }

    /** The text of a text string entry, in UTF-8; null when the entry is not a string. */
    protected function text(?PdfObject $object): ?string
    {
        $object = $this->context->resolve($object);
        return $object instanceof PdfString ? self::decodeText($object->getValue()) : null;
    }

    /**
     * The rectangle of an annotation, corners in order.
     *
     * @param bool $allowEmpty  Return a rectangle without area as it is: for
     *                          an annotation whose drawing is given by points
     *                          of its own, which the rectangle only has to hold.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     *         Null when the annotation has no rectangle, or an empty one —
     *         such an annotation has no appearance (ISO 32000-2 Table 166).
     */
    protected function rectangle(PdfDictionary $annotation, bool $allowEmpty = false): ?array
    {
        $rect = $this->numbers($annotation->get('Rect'));
        if (count($rect) !== 4) {
            return null;
        }
        $box = [min($rect[0], $rect[2]), min($rect[1], $rect[3]), max($rect[0], $rect[2]), max($rect[1], $rect[3])];
        return ($allowEmpty || ($box[2] - $box[0] > 0.0 && $box[3] - $box[1] > 0.0)) ? $box : null;
    }

    /**
     * A colour entry (`/C`, `/IC`, `/BG`, `/BC`).
     *
     * @return float[]|null  Null when the entry is absent or is not a colour;
     *                       an empty array when it says "no colour"; otherwise
     *                       1 (grey), 3 (RGB) or 4 (CMYK) components.
     */
    protected function color(?PdfObject $object): ?array
    {
        $object = $this->context->resolve($object);
        if (!$object instanceof PdfArray) {
            return null;
        }
        if ($object->count() === 0) {
            return [];
        }
        $components = $this->numbers($object);
        if (!in_array(count($components), [1, 3, 4], true)) {
            return null;
        }
        return array_map(static fn(float $v): float => max(0.0, min(1.0, $v)), $components);
    }

    /**
     * The border of an annotation: `/BS`, or the older `/Border` array.
     *
     * @return array{width: float, style: string, dash: float[]}
     */
    protected function border(PdfDictionary $annotation, float $defaultWidth = 1.0): array
    {
        $width = $defaultWidth;
        $style = 'S';
        $dash  = [];

        $bs = $this->dictionary($annotation->get('BS'));
        if ($bs !== null) {
            $width = $this->number($bs->get('W')) ?? $width;
            $style = $this->name($bs->get('S')) ?? 'S';
            if ($style === 'D') {
                $dash = $this->numbers($bs->get('D')) ?: [3.0];
            }
        } else {
            $legacy = $this->context->resolve($annotation->get('Border'));
            if ($legacy instanceof PdfArray && $legacy->count() >= 3) {
                $width = $this->number($legacy->get(2)) ?? $width;
                $dash  = $this->numbers($legacy->get(3));
                if ($dash !== []) {
                    $style = 'D';
                }
            }
        }

        // A dash array has no negative length and is not all zeros.
        if ($dash !== [] && (min($dash) < 0.0 || max($dash) <= 0.0)) {
            $dash  = [];
            $style = 'S';
        }

        return ['width' => max(0.0, $width), 'style' => $style, 'dash' => $dash];
    }

    // ── Writing ───────────────────────────────────────────────────────────────

    /**
     * The operator that sets a colour, for filling or for stroking.
     *
     * @param float[] $color  1, 3 or 4 components.
     */
    protected function paint(array $color, bool $stroke): string
    {
        if (count($color) === 4 && !$this->context->deviceCmyk) {
            [$c, $m, $y, $k] = $color;
            $color = [(1 - $c) * (1 - $k), (1 - $m) * (1 - $k), (1 - $y) * (1 - $k)];
        }
        $operator = match (count($color)) {
            1       => $stroke ? 'G' : 'g',
            3       => $stroke ? 'RG' : 'rg',
            default => $stroke ? 'K' : 'k',
        };
        return implode(' ', array_map([Drawing::class, 'number'], $color)) . " $operator\n";
    }

    /** Add an ellipse to the current path. */
    protected function ellipse(Drawing $drawing, float $cx, float $cy, float $rx, float $ry): void
    {
        $kx = self::KAPPA * $rx;
        $ky = self::KAPPA * $ry;
        $drawing->cs
            ->moveTo($cx + $rx, $cy)
            ->curveTo($cx + $rx, $cy + $ky, $cx + $kx, $cy + $ry, $cx, $cy + $ry)
            ->curveTo($cx - $kx, $cy + $ry, $cx - $rx, $cy + $ky, $cx - $rx, $cy)
            ->curveTo($cx - $rx, $cy - $ky, $cx - $kx, $cy - $ry, $cx, $cy - $ry)
            ->curveTo($cx + $kx, $cy - $ry, $cx + $rx, $cy - $ky, $cx + $rx, $cy)
            ->closePath();
    }

    /**
     * Break text into the lines that fit a width.
     *
     * Line breaks in the text are kept; a line is otherwise broken at a space,
     * and inside a word only when the word alone is wider than the line.
     *
     * @return string[]
     */
    protected function wrap(string $text, AppearanceFont $font, float $size, float $width): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $paragraph) {
            $line = '';
            foreach (explode(' ', $paragraph) as $word) {
                $candidate = $line === '' ? $word : $line . ' ' . $word;
                if ($line === '' || $font->width($candidate, $size) <= $width) {
                    $line = $candidate;
                } else {
                    $lines[] = $line;
                    $line    = $word;
                }
                // A word wider than the line is cut where it stops fitting.
                while ($line !== '' && $font->width($line, $size) > $width && mb_strlen($line, 'UTF-8') > 1) {
                    $fit = 1;
                    $len = mb_strlen($line, 'UTF-8');
                    while ($fit < $len && $font->width(mb_substr($line, 0, $fit + 1, 'UTF-8'), $size) <= $width) {
                        $fit++;
                    }
                    $lines[] = mb_substr($line, 0, $fit, 'UTF-8');
                    $line    = mb_substr($line, $fit, null, 'UTF-8');
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /**
     * Wrap what was drawn in a form XObject.
     *
     * The stream is left uncompressed: the caller decides.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $bbox
     */
    protected function formXObject(Drawing $drawing, array $bbox): PdfStream
    {
        $stream = new PdfStream();
        $dict   = $stream->getDictionary();
        $dict->set('Type', new PdfName('XObject'));
        $dict->set('Subtype', new PdfName('Form'));

        $box = new PdfArray();
        foreach ($bbox as $value) {
            $box->add(new PdfReal($value));
        }
        $dict->set('BBox', $box);

        $resources = new PdfDictionary();
        if ($drawing->fonts !== []) {
            $fonts = new PdfDictionary();
            foreach ($drawing->fonts as $name => $font) {
                $fonts->set((string) $name, $font->reference);
            }
            $resources->set('Font', $fonts);
        }
        if ($drawing->states !== []) {
            $states = new PdfDictionary();
            foreach ($drawing->states as $name => $state) {
                $states->set((string) $name, $state);
            }
            $resources->set('ExtGState', $states);
        }
        $dict->set('Resources', $resources);

        $stream->setData($drawing->cs->getBuffer());
        return $stream;
    }

    /**
     * Decode a text string (ISO 32000-1 §7.9.2.2) to UTF-8, the way a reader
     * does: UTF-16 or UTF-8 when the string starts with the byte order mark of
     * one, PDFDocEncoding otherwise.
     */
    public static function decodeText(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($bytes, "\xFF\xFE")) {
            return (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }
        if (preg_match('/^[\x00-\x17\x20-\x7E]*$/D', $bytes) === 1) {
            return $bytes;
        }
        $text = '';
        $len  = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $code  = ord($bytes[$i]);
            $text .= mb_chr(self::PDF_DOC_ENCODING[$code] ?? $code, 'UTF-8');
        }
        return $text;
    }
}
