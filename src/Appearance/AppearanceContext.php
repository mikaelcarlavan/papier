<?php

declare(strict_types=1);

namespace Papier\Appearance;

use Papier\Objects\PdfObject;

/**
 * What an appearance builder is given by the document it works for: its
 * fonts, what the document may contain, and how to follow a reference.
 *
 * @internal
 */
final class AppearanceContext
{
    /**
     * @param \Closure(string|null, bool): ?AppearanceFont $fonts
     *        Returns the font registered under a resource name.  For a name
     *        the document does not know, and for null, it returns a standard
     *        font to fall back on (bold when the second argument is true), or
     *        null when the document may not use one.
     * @param bool $transparency  Whether blend modes and opacity may be used
     *                            (PDF/A-1 forbids them).
     * @param bool $deviceCmyk    Whether a CMYK colour may be written as one;
     *                            otherwise it is written as its RGB equivalent.
     * @param (\Closure(PdfObject): ?PdfObject)|null $resolver
     *        Follows an indirect reference, when the dictionaries come from a
     *        parsed file.
     */
    public function __construct(
        private readonly \Closure $fonts,
        public readonly bool $transparency = true,
        public readonly bool $deviceCmyk = true,
        private readonly ?\Closure $resolver = null,
    ) {
    }

    /** The font to use for a resource name, or the fallback font for null. */
    public function font(?string $name, bool $bold = false): ?AppearanceFont
    {
        return ($this->fonts)($name, $bold);
    }

    /** $object itself, or what it refers to when it is an indirect reference. */
    public function resolve(?PdfObject $object): ?PdfObject
    {
        if ($object === null || $this->resolver === null) {
            return $object;
        }
        return ($this->resolver)($object);
    }
}
