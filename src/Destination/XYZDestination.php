<?php

declare(strict_types=1);

namespace Papier\Destination;

use Papier\Objects\{PdfArray, PdfName, PdfNull, PdfObject, PdfReal};

final class XYZDestination
{
    /**
     * Build an /XYZ destination (ISO 32000-1 §12.3.2.2, Table 151).
     *
     * @param PdfObject  $page  The target page: pass `$page->getDictionary()`.
     *                          The writer replaces it with an indirect reference
     *                          to the page object.
     * @param float|null $left  Horizontal coordinate at the left of the window,
     *                          or null to leave it unchanged.
     * @param float|null $top   Vertical coordinate at the top of the window,
     *                          or null to leave it unchanged.
     * @param float|null $zoom  Magnification factor, or null to leave it unchanged.
     */
    public static function create(PdfObject $page, ?float $left = null, ?float $top = null, ?float $zoom = null): PdfArray
    {
        $arr = new PdfArray();
        $arr->add($page);
        $arr->add(new PdfName('XYZ'));
        $arr->add($left  !== null ? new PdfReal($left)  : new PdfNull());
        $arr->add($top   !== null ? new PdfReal($top)   : new PdfNull());
        $arr->add($zoom  !== null ? new PdfReal($zoom)  : new PdfNull());
        return $arr;
    }
}
