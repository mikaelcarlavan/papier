<?php

declare(strict_types=1);

namespace Papier\Annotation;

use Papier\Objects\{PdfArray, PdfReal};

/**
 * Highlight (yellow marker) annotation (`/Subtype /Highlight`).
 *
 * The highlighted region is defined by one or more quad-point sets passed to
 * {@see self::setQuadPoints()}.  Each set of 8 values describes the four
 * corners of one highlighted word or run of text.
 */
final class HighlightAnnotation extends Annotation
{
    public function getSubtype(): string { return 'Highlight'; }

    /**
     * @param float $x1  Lower-left X of the bounding rectangle in points.
     * @param float $y1  Lower-left Y of the bounding rectangle in points.
     * @param float $x2  Upper-right X of the bounding rectangle in points.
     * @param float $y2  Upper-right Y of the bounding rectangle in points.
     */
    public function __construct(float $x1, float $y1, float $x2, float $y2)
    {
        parent::__construct($x1, $y1, $x2, $y2);
        // /QuadPoints is a required entry: until setQuadPoints() says where
        // the text is, the rectangle is the text.
        $left   = min($x1, $x2);
        $right  = max($x1, $x2);
        $bottom = min($y1, $y2);
        $top    = max($y1, $y2);
        $this->setQuadPoints([$left, $top, $right, $top, $left, $bottom, $right, $bottom]);
    }

    /**
     * Set the quad-points array (`/QuadPoints`): where the marked text is.
     *
     * Each run of 8 values gives the four corners of one word or run of
     * words, in rows: top-left, top-right, bottom-left, bottom-right —
     *
     *   [x1, yTop,  x2, yTop,  x1, yBottom,  x2, yBottom]
     *
     * The standard asks for the corners counter-clockwise instead, but the
     * three viewers that were checked — Ghostscript, poppler and Apple's
     * PDFKit — read them in rows when they draw the mark themselves, and draw
     * a twisted shape from the other order.  Text on several lines takes one
     * run of 8 values per line.  Without a call to this method, the
     * rectangle of the annotation is the text.
     *
     * @param float[] $qp  Flat array of coordinates, 8 per quadrilateral.
     */
    public function setQuadPoints(array $qp): static
    {
        $arr = new PdfArray();
        foreach ($qp as $v) { $arr->add(new PdfReal($v)); }
        $this->dict->set('QuadPoints', $arr);
        return $this;
    }
}
