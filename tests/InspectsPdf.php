<?php

declare(strict_types=1);

namespace Papier\Tests;

use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfObject, PdfStream};
use Papier\Parser\PdfParser;

/**
 * Helpers for asserting on the object structure of a generated PDF, read back
 * with the library's own parser.
 */
trait InspectsPdf
{
    private function parsePdf(string $pdf, ?string $password = null): PdfParser
    {
        $parser = new PdfParser($pdf);
        if ($password !== null) {
            $parser->setPassword($password);
        }
        $parser->parse();
        return $parser;
    }

    /**
     * Follow a path of dictionary keys and array indexes, resolving indirect
     * references on the way.  The last value is returned as stored, so a
     * reference stays a reference and can be asserted on.
     */
    private function dig(PdfParser $parser, ?PdfObject $from, string|int ...$path): ?PdfObject
    {
        $current = $from;
        foreach ($path as $step) {
            if ($current === null) {
                return null;
            }
            $current = $parser->resolve($current);
            if ($current instanceof PdfStream) {
                $current = $current->getDictionary();
            }
            if (is_string($step) && $current instanceof PdfDictionary) {
                $current = $current->get($step);
            } elseif (is_int($step) && $current instanceof PdfArray) {
                $current = $current->get($step);
            } else {
                return null;
            }
        }
        return $current;
    }

    /**
     * Object numbers of the document's pages, in page order.
     *
     * @return int[]
     */
    private function pageObjectNumbers(PdfParser $parser): array
    {
        $kids = $this->dig($parser, $parser->getCatalog(), 'Pages', 'Kids');
        $this->assertInstanceOf(PdfArray::class, $kids, 'the page tree has no /Kids array');

        $numbers = [];
        foreach ($kids->getItems() as $kid) {
            $this->assertInstanceOf(PdfIndirectReference::class, $kid);
            $numbers[] = $kid->getObjectNumber();
        }
        return $numbers;
    }

    /** Assert that $actual is an indirect reference to object number $expected. */
    private function assertReferenceTo(int $expected, ?PdfObject $actual, string $what): void
    {
        $this->assertInstanceOf(
            PdfIndirectReference::class,
            $actual,
            "$what must be an indirect reference, got " . ($actual === null ? 'nothing' : $actual::class),
        );
        $this->assertSame($expected, $actual->getObjectNumber(), "$what points to the wrong object");
    }

    /**
     * Remove what legitimately differs between two generations of the same
     * document: the random file identifier.
     */
    private function withoutFileId(string $pdf): string
    {
        return (string) preg_replace('/\/ID\s*\[\s*<[0-9A-Fa-f]*>\s*<[0-9A-Fa-f]*>\s*\]/', '/ID []', $pdf);
    }
}
