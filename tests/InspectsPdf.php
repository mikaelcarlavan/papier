<?php

declare(strict_types=1);

namespace Papier\Tests;

use Papier\Elements\Text;
use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfObject, PdfStream, PdfString};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;

/**
 * Helpers for inspecting a generated PDF: its object structure, read back with
 * the library's own parser, and a temporary file to hand to an external reader.
 */
trait InspectsPdf
{
    /**
     * The text of a text string (§7.9.2.2) as UTF-8, in either of the forms the
     * library writes: UTF-16BE with a byte order mark, or plain ASCII.
     *
     * Anything else fails: UTF-8 bytes written as they are, in particular,
     * which a reader would decode as PDFDocEncoding.
     */
    private function textOf(?PdfObject $string): string
    {
        $this->assertInstanceOf(PdfString::class, $string);
        $value = $string->getValue();

        if (str_starts_with($value, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($value, 2), 'UTF-8', 'UTF-16BE');
        }
        $this->assertMatchesRegularExpression(
            '/^[\x09\x0A\x0D\x20-\x7E]*$/D',
            $value,
            'a text string without a byte order mark has to be plain ASCII, got ' . bin2hex($value),
        );
        return $value;
    }

    /** Path of an external program; the test is skipped when it is not installed. */
    private function requireProgram(string $name): string
    {
        $path = trim((string) shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
        if ($path === '') {
            $this->markTestSkipped("$name not available.");
        }
        return $path;
    }

    /**
     * Every dictionary of $pdf that has the entry $key, as qpdf reads the
     * file (`qpdf --json`): an independent reader, which decodes text strings
     * the way a viewer does and shows them as `u:` followed by the text.
     *
     * @return list<array<string, mixed>>
     */
    private function qpdfDictionariesWith(string $pdf, string $key): array
    {
        $qpdf = $this->requireProgram('qpdf');

        [$exitCode, $json, $errors] = $this->withPdfFile(
            $pdf,
            static function (string $file) use ($qpdf): array {
                $errorFile = $file . '.err';
                exec(
                    escapeshellarg($qpdf) . ' --json --json-key=qpdf ' . escapeshellarg($file)
                        . ' 2> ' . escapeshellarg($errorFile),
                    $output,
                    $exitCode,
                );
                return [$exitCode, implode("\n", $output), (string) @file_get_contents($errorFile)];
            },
        );
        $this->assertSame(0, $exitCode, "qpdf --json reported problems:\n" . $errors);

        $data = json_decode($json, true);
        $this->assertIsArray($data, 'qpdf --json did not print JSON');

        $found = [];
        $walk  = static function (mixed $node) use (&$walk, &$found, $key): void {
            if (!is_array($node)) {
                return;
            }
            if (array_key_exists($key, $node)) {
                $found[] = $node;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($data);

        return $found;
    }

    /**
     * A region of the first page as poppler draws it (`pdftoppm`): the colour
     * of its pixels, row by row from the top, $scale pixels to the point.
     *
     * The region is given in page coordinates, by its lower-left and
     * upper-right corners.  poppler is an independent reader: it draws a form
     * field or an annotation from its appearance stream, as a viewer does.
     * The test is skipped when pdftoppm is not installed.
     *
     * @return list<array{0: int, 1: int, 2: int}>  Red, green and blue of each pixel, 0 to 255.
     */
    private function renderedRegion(
        string $pdf,
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $pageHeight = 841.89,
        int $scale = 4,
    ): array {
        $pdftoppm = $this->requireProgram('pdftoppm');
        $width    = max(1, (int) round(($x2 - $x1) * $scale));
        $height   = max(1, (int) round(($y2 - $y1) * $scale));
        $command  = sprintf(
            '%s -r %d -f 1 -l 1 -x %d -y %d -W %d -H %d %%s 2>/dev/null',
            escapeshellarg($pdftoppm),
            72 * $scale,
            (int) round($x1 * $scale),
            (int) round(($pageHeight - $y2) * $scale),
            $width,
            $height,
        );

        $ppm = $this->withPdfFile(
            $pdf,
            static fn(string $file): string => (string) shell_exec(sprintf($command, escapeshellarg($file))),
        );
        $this->assertSame(
            1,
            preg_match('/^P6\s+(\d+)\s+(\d+)\s+255\s/', $ppm, $header),
            'pdftoppm did not print an image',
        );
        $this->assertSame([$width, $height], [(int) $header[1], (int) $header[2]], 'size of the rendered region');

        $pixels = [];
        foreach (str_split(substr($ppm, strlen($header[0])), 3) as $rgb) {
            if (strlen($rgb) === 3) {
                $pixels[] = [ord($rgb[0]), ord($rgb[1]), ord($rgb[2])];
            }
        }
        $this->assertCount($width * $height, $pixels, 'pixels of the rendered region');
        return $pixels;
    }

    /**
     * The share of $pixels that are close to a colour: each component within
     * $tolerance of it.
     *
     * @param list<array{0: int, 1: int, 2: int}> $pixels
     * @param array{0: int, 1: int, 2: int}       $colour
     */
    private function shareOfColour(array $pixels, array $colour, int $tolerance = 40): float
    {
        $close = 0;
        foreach ($pixels as $pixel) {
            if (abs($pixel[0] - $colour[0]) <= $tolerance
                && abs($pixel[1] - $colour[1]) <= $tolerance
                && abs($pixel[2] - $colour[2]) <= $tolerance
            ) {
                $close++;
            }
        }
        return $pixels === [] ? 0.0 : $close / count($pixels);
    }

    /**
     * Skip the test when poppler has no font to draw a standard font with.
     *
     * A standard font is not embedded: the viewer draws its text with a font
     * of the machine, and leaves the text out on a machine that has none.
     * That says nothing about the file, so a test that looks for such text in
     * what poppler draws asks for this first.
     */
    private function requireViewerFont(): void
    {
        static $drawn = null;

        if ($drawn === null) {
            $doc = PdfDocument::create();
            $doc->addPage()->add(Text::write('Hxg')->at(72, 700)->font($doc->addFont('Helvetica'), 24));
            $drawn = $this->shareOfColour(
                $this->renderedRegion($doc->toString(), 72, 690, 172, 730),
                [0, 0, 0],
                90,
            ) > 0.0;
        }
        if (!$drawn) {
            $this->markTestSkipped('poppler has no font to draw Helvetica with.');
        }
    }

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

    /**
     * Write $pdf to a file an external program can open, hand its path to
     * $use, and remove the file again.
     *
     * The file is named document.pdf and sits in a directory of its own.
     * qpdf on the CI runners refuses to open the extension-less file that
     * tempnam() creates directly in the temporary directory ("Permission
     * denied"), while it reads a .pdf file in a subdirectory.
     *
     * @template T
     * @param callable(string): T $use
     * @return T
     */
    private function withPdfFile(string $pdf, callable $use): mixed
    {
        $dir = sys_get_temp_dir() . '/papier_test_' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($dir, 0777, true), "could not create $dir");
        $file = $dir . '/document.pdf';

        try {
            $this->assertNotFalse(file_put_contents($file, $pdf), "could not write $file");
            return $use($file);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($dir);
        }
    }
}
