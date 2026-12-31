<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Elements\Text;
use Papier\Font\StandardFonts;
use Papier\Font\Type1Font;
use Papier\PdfDocument;

/**
 * A standard font is not embedded and has no /Widths: the reader places each
 * glyph with the font's own metrics.  Whatever the library measures to align,
 * centre or wrap text has to be those same metrics, for each of the 14 fonts.
 * The bold and italic faces used to be measured with the widths of the regular
 * face, and Times had no widths beyond ASCII.
 */
final class StandardFontWidthsTest extends TestCase
{
    use InspectsPdf;

    /**
     * Widths from the Adobe Font Metrics files, by WinAnsiEncoding code.
     */
    #[DataProvider('publishedWidths')]
    public function testGlyphWidthIsTheOneOfTheFontMetrics(string $font, int $code, int $width): void
    {
        $this->assertSame($width, StandardFonts::getGlyphWidth($font, $code));
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int}> */
    public static function publishedWidths(): iterable
    {
        $widths = [
            'Helvetica' => [
                32 => 278, 39 => 191, 65 => 667, 77 => 833, 96 => 333, 97 => 556, 105 => 222,
                128 => 556, 133 => 1000, 149 => 350, 150 => 556, 151 => 1000, 156 => 944,
                160 => 278, 173 => 333, 176 => 400, 201 => 667, 233 => 556, 255 => 500,
            ],
            'Helvetica-Bold' => [
                33 => 333, 34 => 474, 39 => 238, 65 => 722, 77 => 833, 87 => 944, 97 => 556,
                105 => 278, 109 => 889, 128 => 556, 151 => 1000, 156 => 944, 201 => 667,
                233 => 556, 255 => 556,
            ],
            'Times-Roman' => [
                32 => 250, 65 => 722, 97 => 444, 128 => 500, 133 => 1000, 149 => 350,
                150 => 500, 151 => 1000, 156 => 722, 160 => 250, 173 => 333, 201 => 611,
                233 => 444, 255 => 500,
            ],
            'Times-Bold' => [
                34 => 555, 37 => 1000, 39 => 278, 43 => 570, 65 => 722, 77 => 944,
                87 => 1000, 97 => 500, 109 => 833, 201 => 667, 233 => 444,
            ],
            'Times-Italic' => [
                34 => 420, 39 => 214, 43 => 675, 65 => 611, 77 => 833, 87 => 833, 97 => 500,
                109 => 722, 133 => 889, 151 => 889, 156 => 667, 255 => 444,
            ],
            'Times-BoldItalic' => [
                33 => 389, 34 => 555, 43 => 570, 65 => 667, 77 => 889, 87 => 889, 97 => 500,
                109 => 778, 201 => 667, 255 => 444,
            ],
            // Symbol and ZapfDingbats: codes of the built-in encoding.
            'Symbol'       => [32 => 250, 65 => 722, 97 => 631, 112 => 549, 160 => 750, 229 => 713, 254 => 494],
            'ZapfDingbats' => [32 => 278, 33 => 974, 72 => 816, 108 => 791, 110 => 761, 254 => 918],
        ];
        foreach ($widths as $font => $byCode) {
            foreach ($byCode as $code => $width) {
                yield "$font, code $code" => [$font, $code, $width];
            }
        }
    }

    /**
     * The oblique Helvetica faces have the widths of the upright ones, and the
     * Courier fonts are fixed-pitch.  Nothing else is shared between fonts.
     */
    public function testWhichFontsShareTheirWidths(): void
    {
        $table = static function (string $font): array {
            $widths = [];
            for ($code = 32; $code <= 255; $code++) {
                $widths[$code] = StandardFonts::getGlyphWidth($font, $code);
            }
            return $widths;
        };

        $this->assertSame($table('Helvetica'), $table('Helvetica-Oblique'));
        $this->assertSame($table('Helvetica-Bold'), $table('Helvetica-BoldOblique'));
        foreach (['Courier', 'Courier-Bold', 'Courier-Oblique', 'Courier-BoldOblique'] as $courier) {
            $this->assertSame([600], array_values(array_unique($table($courier))), $courier);
        }

        $distinct = ['Helvetica', 'Helvetica-Bold', 'Times-Roman', 'Times-Bold', 'Times-Italic', 'Times-BoldItalic'];
        foreach ($distinct as $i => $a) {
            foreach (array_slice($distinct, $i + 1) as $b) {
                $this->assertNotSame($table($a), $table($b), "$a and $b do not have the same widths");
            }
        }
    }

    /**
     * Guards the tables against an accidental edit: the sum of the widths of
     * the codes 32 to 255 of each font.
     */
    #[DataProvider('checksums')]
    public function testWidthTableIsIntact(string $font, int $sum): void
    {
        $total = 0;
        for ($code = 32; $code <= 255; $code++) {
            $width = StandardFonts::getGlyphWidth($font, $code);
            $this->assertGreaterThan(0, $width, "$font, code $code");
            $total += $width;
        }
        $this->assertSame($sum, $total);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function checksums(): array
    {
        return [
            'Courier'               => ['Courier', 134400],
            'Courier-Bold'          => ['Courier-Bold', 134400],
            'Courier-Oblique'       => ['Courier-Oblique', 134400],
            'Courier-BoldOblique'   => ['Courier-BoldOblique', 134400],
            'Helvetica'             => ['Helvetica', 120823],
            'Helvetica-Bold'        => ['Helvetica-Bold', 125109],
            'Helvetica-Oblique'     => ['Helvetica-Oblique', 120823],
            'Helvetica-BoldOblique' => ['Helvetica-BoldOblique', 125109],
            'Times-Roman'           => ['Times-Roman', 115160],
            'Times-Bold'            => ['Times-Bold', 119951],
            'Times-Italic'          => ['Times-Italic', 114393],
            'Times-BoldItalic'      => ['Times-BoldItalic', 116587],
            'Symbol'                => ['Symbol', 119686],
            'ZapfDingbats'          => ['ZapfDingbats', 155765],
        ];
    }

    public function testEveryStandardFontHasAChecksum(): void
    {
        $this->assertSame(array_keys(StandardFonts::FONTS), array_keys(self::checksums()));
    }

    /**
     * WinAnsiEncoding leaves six codes unused; a reader shows the bullet for
     * them.  160 is a second space and 173 a second hyphen (Annex D.2).
     */
    #[DataProvider('textFonts')]
    public function testUnusedWinAnsiCodesAreMeasuredAsTheGlyphAReaderShows(string $font): void
    {
        $bullet = StandardFonts::getGlyphWidth($font, 0x95);
        foreach ([127, 129, 141, 143, 144, 157] as $unused) {
            $this->assertSame($bullet, StandardFonts::getGlyphWidth($font, $unused), "$font, code $unused");
        }
        $this->assertSame(StandardFonts::getGlyphWidth($font, 32), StandardFonts::getGlyphWidth($font, 160));
        $this->assertSame(StandardFonts::getGlyphWidth($font, 45), StandardFonts::getGlyphWidth($font, 173));
    }

    /** A code that has no glyph at all is measured as a space. */
    public function testCodeWithoutGlyphIsMeasuredAsSpace(): void
    {
        $this->assertSame(278, StandardFonts::getGlyphWidth('Helvetica-Bold', 9));
        $this->assertSame(250, StandardFonts::getGlyphWidth('Times-Roman', 9));
        $this->assertSame(600, StandardFonts::getGlyphWidth('Courier', 9));
        $this->assertSame(250, StandardFonts::getGlyphWidth('Symbol', 130));
        $this->assertSame(278, StandardFonts::getGlyphWidth('ZapfDingbats', 128));
    }

    public function testStringWidthUsesTheWidthsOfTheFaceItIsGiven(): void
    {
        // H e l l o _ W o r l d, in 1/1000 of the font size.
        $this->assertSame(5167.0, StandardFonts::stringWidth('Hello World', 'Helvetica', 1000));
        $this->assertSame(5556.0, StandardFonts::stringWidth('Hello World', 'Helvetica-Bold', 1000));
        $this->assertSame(5027.0, StandardFonts::stringWidth('Hello World', 'Times-Roman', 1000));
        $this->assertSame(4972.0, StandardFonts::stringWidth('Hello World', 'Times-Italic', 1000));
        $this->assertSame(5084.0, StandardFonts::stringWidth('Hello World', 'Times-BoldItalic', 1000));
        $this->assertSame(6600.0, StandardFonts::stringWidth('Hello World', 'Courier-Bold', 1000));
    }

    public function testStringWidthCountsOneGlyphPerCharacterBeyondAscii(): void
    {
        // É 611, t 278, é 444, space 250, à 444, space 250, 1 500, 2 500, space 250, € 500.
        $this->assertSame(4027.0, StandardFonts::stringWidth('Été à 12 €', 'Times-Roman', 1000));
        $this->assertEqualsWithDelta(40.27, StandardFonts::stringWidth('Été à 12 €', 'Times-Roman', 10), 1e-9);
    }

    public function testFontObjectMeasuresWithItsOwnFace(): void
    {
        $this->assertSame(
            StandardFonts::stringWidth('Total', 'Helvetica-Bold', 12),
            (new Type1Font('Helvetica-Bold'))->stringWidth('Total', 12),
        );
        $this->assertNotSame(
            (new Type1Font('Helvetica'))->stringWidth('Total', 12),
            (new Type1Font('Helvetica-Bold'))->stringWidth('Total', 12),
        );
    }

    /** A name that is not a standard font keeps the widths of its apparent family. */
    public function testOtherFontNamesFallBackOnTheirFamily(): void
    {
        $this->assertSame(667, StandardFonts::getGlyphWidth('Helvetica-Narrow', 65));
        $this->assertSame(722, StandardFonts::getGlyphWidth('Times New Roman', 65));
        $this->assertSame(600, StandardFonts::getGlyphWidth('Courier New', 65));
        $this->assertSame(500, StandardFonts::getGlyphWidth('Arial', 65));
    }

    /**
     * poppler is an independent reader with its own copy of the standard font
     * metrics: the width it gives a line of text is the one the library has to
     * predict.
     */
    #[DataProvider('allFonts')]
    public function testPopplerPlacesTextWhereTheLibraryMeasuresIt(string $font): void
    {
        $pdftotext = $this->requireProgram('pdftotext');

        $text = in_array($font, ['Symbol', 'ZapfDingbats'], true)
            ? 'abc ABC 123 xyz'
            : 'Voilà “déjà vu” — résumé naïf : 1 234,50 (H&M) Ça Ñandú Œuvre';
        $size = 100.0;
        $left = 50.0;

        $doc = PdfDocument::create();
        $doc->addPage(8000, 300)->add(Text::write($text)->at($left, 100)->font($doc->addFont($font), $size));

        $xml = $this->withPdfFile($doc->toString(), static function (string $file) use ($pdftotext): string {
            return (string) shell_exec(escapeshellarg($pdftotext) . ' -bbox ' . escapeshellarg($file) . ' - 2>/dev/null');
        });
        $found = preg_match_all('/<word xMin="([-0-9.]+)" yMin="[-0-9.]+" xMax="([-0-9.]+)"/', $xml, $words);
        $this->assertGreaterThan(0, $found, 'pdftotext -bbox found no text');

        $this->assertEqualsWithDelta($left, min(array_map('floatval', $words[1])), 0.01, 'start of the line');
        $this->assertEqualsWithDelta(
            $left + StandardFonts::stringWidth($text, $font, $size),
            max(array_map('floatval', $words[2])),
            0.01,
            "end of the line in $font",
        );
    }

    /** @return array<string, array{0: string}> */
    public static function textFonts(): array
    {
        $fonts = [];
        foreach (array_keys(StandardFonts::FONTS) as $name) {
            if ($name !== 'Symbol' && $name !== 'ZapfDingbats') {
                $fonts[$name] = [$name];
            }
        }
        return $fonts;
    }

    /** @return array<string, array{0: string}> */
    public static function allFonts(): array
    {
        $fonts = [];
        foreach (array_keys(StandardFonts::FONTS) as $name) {
            $fonts[$name] = [$name];
        }
        return $fonts;
    }
}
