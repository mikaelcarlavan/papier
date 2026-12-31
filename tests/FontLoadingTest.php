<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Elements\Text;
use Papier\Font\StandardFonts;
use Papier\Font\TrueTypeFont;
use Papier\Font\TrueTypeParser;
use Papier\Font\Type0Font;
use Papier\Objects\PdfName;
use Papier\PdfDocument;

/**
 * addFont() takes a standard font name or the path of a font file, and nothing
 * else.  It used to embed any existing file as a font — a text file included,
 * and a file named like a standard font before the standard font — and to
 * accept any unknown name.
 */
final class FontLoadingTest extends TestCase
{
    use InspectsPdf;

    private const LATO = __DIR__ . '/../examples/Lato-Regular.ttf';

    private string $dir = '';
    private string $cwd = '';

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->dir = sys_get_temp_dir() . '/papier_fonts_' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($this->dir, 0777, true), "could not create {$this->dir}");
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    // ── Standard font names ──────────────────────────────────────────

    /** A file called "Helvetica" in the working directory is not the Helvetica font. */
    public function testStandardFontNameNeverLoadsAFileOfThatName(): void
    {
        file_put_contents($this->dir . '/Helvetica', "MARKER not a font\n" . str_repeat('x', 400));
        chdir($this->dir);

        $doc = PdfDocument::create();
        $doc->addPage()->add(Text::write('Hello')->at(72, 720)->font($doc->addFont('Helvetica'), 12));
        $fonts = $this->parsePdf($doc->toString())->getFonts();

        $this->assertCount(1, $fonts);
        $this->assertSame('Type1', $fonts[0]['subtype']);
        $this->assertSame('Helvetica', $fonts[0]['baseFont']);
    }

    #[DataProvider('unknownNames')]
    public function testUnknownFontNameIsRefused(string $name, ?string $suggestion): void
    {
        try {
            PdfDocument::create()->addFont($name);
            $this->fail("addFont('$name') should have been refused");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("Unknown font \"$name\"", $e->getMessage());
            if ($suggestion === null) {
                $this->assertStringNotContainsString('Did you mean', $e->getMessage());
            } else {
                $this->assertStringContainsString("Did you mean \"$suggestion\"?", $e->getMessage());
            }
        }
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function unknownNames(): array
    {
        return [
            'typing error'          => ['Helvetica-Blod', 'Helvetica-Bold'],
            'wrong case'            => ['helvetica', 'Helvetica'],
            'family without a face' => ['Times', 'Times-Roman'],
            'italic for oblique'    => ['Helvetica-Italic', 'Helvetica-Oblique'],
            'oblique for italic'    => ['Times-BoldOblique', 'Times-BoldItalic'],
            'space for hyphen'      => ['Courier Bold', 'Courier-Bold'],
            'not a standard font'   => ['Arial', null],
            'empty name'            => ['', null],
        ];
    }

    public function testClosestNameOfAStandardFontIsThatFont(): void
    {
        foreach (array_keys(StandardFonts::FONTS) as $name) {
            $this->assertSame($name, StandardFonts::closestName($name));
        }
    }

    /** Something written like a path that leads nowhere is a missing file, not an unknown font. */
    #[DataProvider('missingFiles')]
    public function testMissingFontFileIsReportedAsMissing(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Font file not found: $path");

        PdfDocument::create()->addFont($path);
    }

    /** @return array<string, array{0: string}> */
    public static function missingFiles(): array
    {
        return [
            'ttf extension'   => ['NoSuchFont.ttf'],
            'otf extension'   => ['NoSuchFont.otf'],
            'other extension' => ['NoSuchFont.ttc'],
            'directory part'  => ['fonts/NoSuchFont'],
        ];
    }

    public function testDirectoryIsNotAFontFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Font file not found');

        PdfDocument::create()->addFont($this->dir);
    }

    // ── Files that are not fonts ─────────────────────────────────────

    /**
     * Whatever its extension, a file that is not a font is refused by every
     * way of loading one — before anything of it is copied into a document.
     */
    #[DataProvider('fileLoaders')]
    public function testFileThatIsNotAFontIsRefused(\Closure $load, string $fileName): void
    {
        $path = $this->dir . '/' . $fileName;
        file_put_contents($path, "db_password = MARKER-SECRET\n" . str_repeat("some text\n", 100));

        try {
            $load($path);
            $this->fail("$fileName was loaded as a font");
        } catch (\InvalidArgumentException $e) {
            $this->assertSame("Font file \"$path\" is not a TrueType or OpenType font.", $e->getMessage());
        }
    }

    /** @return iterable<string, array{0: \Closure, 1: string}> */
    public static function fileLoaders(): iterable
    {
        $loaders = [
            'PdfDocument::addFont'        => static fn (string $p) => PdfDocument::create()->addFont($p),
            'PdfDocument::addUnicodeFont' => static fn (string $p) => PdfDocument::create()->addUnicodeFont($p),
            'TrueTypeFont::fromFile'      => static fn (string $p) => TrueTypeFont::fromFile($p),
            'TrueTypeFont::loadFromFile'  => static fn (string $p) => (new TrueTypeFont('Test'))->loadFromFile($p),
            'Type0Font::fromTrueType'     => static fn (string $p) => Type0Font::fromTrueType($p),
        ];
        foreach ($loaders as $name => $loader) {
            foreach (['settings.ini', 'settings.ttf'] as $fileName) {
                yield "$name, $fileName" => [$loader, $fileName];
            }
        }
    }

    #[DataProvider('dataLoaders')]
    public function testDataThatIsNotAFontIsRefused(\Closure $load): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Font data is not a TrueType or OpenType font.');

        $load(str_repeat('not a font ', 50));
    }

    /** @return array<string, array{0: \Closure}> */
    public static function dataLoaders(): array
    {
        return [
            'TrueTypeFont::loadFromData' => [static fn (string $d) => (new TrueTypeFont('Test'))->loadFromData($d)],
            'Type0Font::fromData'        => [static fn (string $d) => Type0Font::fromData($d)],
        ];
    }

    /** Formats that are fonts, but not ones that can be embedded as they are. */
    #[DataProvider('otherFontFormats')]
    public function testOtherFontFormatIsNamedInTheMessage(string $data, string $expected): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        TrueTypeParser::assertFont($data, 'Font file "x"');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function otherFontFormats(): array
    {
        $rest = str_repeat("\x00", 64);
        return [
            'collection'   => ['ttcf' . "\x00\x02\x00\x00" . pack('N', 2) . $rest, 'Font file "x" is a TrueType collection (.ttc)'],
            'WOFF'         => ['wOFF' . Fixtures::TRUETYPE . $rest, 'Font file "x" is a WOFF web font'],
            'WOFF2'        => ['wOF2' . Fixtures::TRUETYPE . $rest, 'Font file "x" is a WOFF web font'],
            'Type 1 (PFA)' => ["%!PS-AdobeFont-1.0: Test 001.000\n" . $rest, 'Font file "x" is a PostScript Type 1 font'],
            'Type 1 (PFB)' => ["\x80\x01\x10\x00\x00\x00%!PS-AdobeFont-1.0: Test\n" . $rest, 'Font file "x" is a PostScript Type 1 font'],
            'empty'        => ['', 'Font file "x" is not a TrueType or OpenType font.'],
            'three bytes'  => ["\x00\x01\x00", 'Font file "x" is not a TrueType or OpenType font.'],
        ];
    }

    // ── Fonts that are incomplete ────────────────────────────────────

    #[DataProvider('damagedFonts')]
    public function testIncompleteFontIsRefused(string $data, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Font data is not a usable TrueType or OpenType font: ' . $reason);

        TrueTypeParser::assertFont($data);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function damagedFonts(): iterable
    {
        $tables = Fixtures::fontTables();
        $font   = Fixtures::sfnt(Fixtures::TRUETYPE, $tables);

        yield 'signature only' => [Fixtures::TRUETYPE, 'its table directory is truncated.'];
        yield 'no tables'      => [Fixtures::sfnt(Fixtures::TRUETYPE, []), 'its table directory is truncated.'];
        yield 'directory cut'  => [substr($font, 0, 40), 'its table directory is truncated.'];
        yield 'tables cut'     => [substr($font, 0, strlen($font) - 4), "its 'loca' table lies outside the file"];

        foreach (['head', 'hhea', 'maxp', 'hmtx', 'cmap'] as $required) {
            $without = $tables;
            unset($without[$required]);
            yield "no $required table" => [Fixtures::sfnt(Fixtures::TRUETYPE, $without), "it has no '$required' table."];
        }

        $without = $tables;
        unset($without['glyf']);
        yield 'no outlines' => [Fixtures::sfnt(Fixtures::TRUETYPE, $without), 'it has no glyph outlines'];

        $changed = static function (string $table, int $offset, string $bytes) use ($tables): string {
            $tables[$table] = substr_replace($tables[$table], $bytes, $offset, strlen($bytes));
            return Fixtures::sfnt(Fixtures::TRUETYPE, $tables);
        };
        yield 'wrong magic number'   => [$changed('head', 12, "\x00\x00\x00\x00"), "its 'head' table is damaged."];
        yield 'no units per em'      => [$changed('head', 18, "\x00\x00"), 'it declares 0 units per em.'];
        yield 'no glyphs'            => [$changed('maxp', 4, "\x00\x00"), 'it declares no glyphs.'];
        yield 'no metrics'           => [$changed('hhea', 34, "\x00\x00"), 'its horizontal metrics are missing or truncated.'];
        yield 'more metrics than data' => [$changed('hhea', 34, "\x00\x09"), 'its horizontal metrics are missing or truncated.'];

        $short = $tables;
        $short['head'] = substr($short['head'], 0, 20);
        yield 'short head table' => [Fixtures::sfnt(Fixtures::TRUETYPE, $short), "its 'head' table is damaged."];
    }

    /** A download that stopped half way, or a file cut by a failed copy. */
    #[DataProvider('truncations')]
    public function testTruncatedRealFontIsRefused(float $kept): void
    {
        $data   = (string) file_get_contents(self::LATO);
        $length = (int) (strlen($data) * $kept);
        $this->assertGreaterThan(12, $length);
        $this->assertLessThan(strlen($data), $length);

        $path = $this->dir . '/Truncated.ttf';
        file_put_contents($path, substr($data, 0, $length));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a usable TrueType or OpenType font');

        PdfDocument::create()->addFont($path);
    }

    /** @return array<string, array{0: float}> */
    public static function truncations(): array
    {
        return [
            'inside the table directory' => [0.002],
            'half of the file'           => [0.5],
            'all but the end'            => [0.99],
        ];
    }

    // ── Fonts that are fine ──────────────────────────────────────────

    #[DataProvider('signatures')]
    public function testMinimalFontIsAccepted(string $signature): void
    {
        $data = Fixtures::sfnt($signature, Fixtures::fontTables($signature));
        $path = $this->dir . '/Minimal.font';
        file_put_contents($path, $data);

        TrueTypeParser::assertFont($data);

        $this->assertSame(500.0, (new TrueTypeFont('Minimal'))->loadFromData($data)->stringWidth('A', 1000));
        $baseFont = TrueTypeFont::fromFile($path)->getDictionary()->get('BaseFont');
        $this->assertInstanceOf(PdfName::class, $baseFont);
        $this->assertSame('Minimal', $baseFont->getValue());
        $this->assertSame('Type0', Type0Font::fromData($data)->getSubtype());
        $this->assertSame('Type0', Type0Font::fromTrueType($path)->getSubtype());
    }

    /** @return array<string, array{0: string}> */
    public static function signatures(): array
    {
        return [
            'TrueType'           => [Fixtures::TRUETYPE],
            'TrueType, Apple'    => ['true'],
            'OpenType with CFF'  => [Fixtures::OPENTYPE_CFF],
        ];
    }

    /** A font file is found by its contents: it needs no particular extension. */
    public function testRealFontIsLoadedWhateverItsExtension(): void
    {
        $path = $this->dir . '/Lato';
        copy(self::LATO, $path);

        $doc = PdfDocument::create();
        $doc->addPage()->add(Text::write('Hello')->at(72, 720)->font($doc->addFont($path), 12));
        $fonts = $this->parsePdf($doc->toString())->getFonts();

        $this->assertCount(1, $fonts);
        $this->assertSame('TrueType', $fonts[0]['subtype']);
        $this->assertSame('Lato-Regular', $fonts[0]['baseFont']);
    }
}
