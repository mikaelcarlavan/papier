<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Elements\Text;
use Papier\Objects\PdfStream;
use Papier\PdfDocument;

/**
 * Text drawn with a standard font is written as Windows-1252 bytes, so the font
 * dictionary has to say so.  Without /Encoding a reader falls back to the
 * font's built-in StandardEncoding, where 0xE9 is not "é".
 */
final class StandardFontEncodingTest extends TestCase
{
    use InspectsPdf;

    #[DataProvider('textFonts')]
    public function testStandardTextFontDeclaresWinAnsiEncoding(string $name): void
    {
        $fonts = $this->fontsOfDocumentUsing($name);

        $this->assertCount(1, $fonts);
        $this->assertSame($name, $fonts[0]['baseFont']);
        $this->assertSame(
            'WinAnsiEncoding',
            $fonts[0]['encoding'],
            "$name is drawn with Windows-1252 bytes and must declare /Encoding /WinAnsiEncoding",
        );
    }

    #[DataProvider('symbolicFonts')]
    public function testSymbolicStandardFontKeepsItsBuiltInEncoding(string $name): void
    {
        $fonts = $this->fontsOfDocumentUsing($name);

        $this->assertCount(1, $fonts);
        $this->assertSame($name, $fonts[0]['baseFont']);
        $this->assertSame('', $fonts[0]['encoding'], "$name has its own built-in encoding");
    }

    public function testAccentedTextIsWrittenAsWindows1252Bytes(): void
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont('Helvetica');
        $doc->addPage()->add(Text::write('Bonjour été à ü ñ ç œ €')->at(72, 750)->font($font, 18));

        $parser = $this->parsePdf($doc->toString());

        // The bytes the declared encoding has to decode: é = 0xE9, œ = 0x9C, € = 0x80.
        $content = $parser->resolve($this->dig($parser, $parser->getPages()[0], 'Contents'));
        $this->assertInstanceOf(PdfStream::class, $content);
        $this->assertStringContainsString(
            "(Bonjour \xE9t\xE9 \xE0 \xFC \xF1 \xE7 \x9C \x80) Tj",
            $content->decode(),
        );
        $this->assertSame('WinAnsiEncoding', $parser->getFonts()[0]['encoding']);
        $this->assertSame('Bonjour été à ü ñ ç œ €', trim($parser->extractText()));
    }

    /** @return array<string, array{0: string}> */
    public static function textFonts(): array
    {
        $names = [
            'Courier', 'Courier-Bold', 'Courier-Oblique', 'Courier-BoldOblique',
            'Helvetica', 'Helvetica-Bold', 'Helvetica-Oblique', 'Helvetica-BoldOblique',
            'Times-Roman', 'Times-Bold', 'Times-Italic', 'Times-BoldItalic',
        ];
        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    /** @return array<string, array{0: string}> */
    public static function symbolicFonts(): array
    {
        return ['Symbol' => ['Symbol'], 'ZapfDingbats' => ['ZapfDingbats']];
    }

    /** @return array<int, array{name:string,subtype:string,baseFont:string,encoding:string}> */
    private function fontsOfDocumentUsing(string $baseFont): array
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont($baseFont);
        $doc->addPage()->add(Text::write('Bonjour')->at(72, 750)->font($font, 18));

        return $this->parsePdf($doc->toString())->getFonts();
    }
}
