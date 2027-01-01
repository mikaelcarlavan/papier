<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Annotation\{
    Annotation, CaretAnnotation, CircleAnnotation, FileAttachmentAnnotation, FreeTextAnnotation,
    HighlightAnnotation, InkAnnotation, LineAnnotation, LinkAnnotation, PolygonAnnotation, PolyLineAnnotation,
    PopupAnnotation, RedactAnnotation, SquareAnnotation, SquigglyAnnotation, StampAnnotation, StrikeOutAnnotation,
    TextAnnotation, UnderlineAnnotation
};
use Papier\Elements\{Color, Text};
use Papier\Encryption\{EncryptionAlgorithm, StandardSecurityHandler};
use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfInteger, PdfName, PdfReal, PdfStream};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;
use Papier\Structure\PdfPage;

/**
 * An annotation is written with an appearance stream (ISO 32000-1 §12.5.5):
 * the drawing a viewer shows for it.  Without one, what a square, a stamp or
 * a highlight looks like — and whether it is shown at all — is left to each
 * viewer.
 */
final class AnnotationAppearanceTest extends TestCase
{
    use InspectsPdf;

    private PdfDocument $doc;
    private PdfPage $page;

    protected function setUp(): void
    {
        $this->doc  = PdfDocument::create();
        $this->page = $this->doc->addPage();
    }

    // ── Shapes ────────────────────────────────────────────────────────────────

    public function testASquareIsDrawnInsideItsRectangleWithItsBorderAndItsInterior(): void
    {
        $this->page->addAnnotation((new SquareAnnotation(100, 700, 200, 760))
            ->setColor(Color::rgb(1, 0, 0))
            ->setInteriorColor(Color::rgb(1, 1, 0.8))
            ->setBorderStyle(2));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->annotation($parser));
        $dict   = $stream->getDictionary();

        $this->assertEquals(new PdfName('XObject'), $dict->get('Type'));
        $this->assertEquals(new PdfName('Form'), $dict->get('Subtype'));
        $this->assertEquals(new PdfName('FlateDecode'), $dict->get('Filter'), 'the stream is compressed');
        // The drawing is in page coordinates: its box is the rectangle of the annotation.
        $this->assertSame([100.0, 700.0, 200.0, 760.0], $this->numbers($parser, $dict->get('BBox')));
        $this->assertNull($dict->get('Matrix'));

        // A border 2 wide, its outer edge on the rectangle.
        $this->assertSame(
            "q\n1 0 0 RG\n2.0 w\n1 1 0.8 rg\n101.0 701.0 98.0 58.0 re\nB\nQ\n",
            $stream->decode(),
        );
    }

    public function testACircleIsDrawnAsFourCurvesInsideItsRectangle(): void
    {
        $this->page->addAnnotation((new CircleAnnotation(100, 600, 200, 660))->setColor(Color::rgb(0, 0, 1)));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->annotation($parser))->decode();

        $this->assertMatchesRegularExpression(
            '~^q\n0 0 1 RG\n1\.0 w\n199\.5 630\.0 m\n([\d. ]+ c\n){4}h\nS\nQ\n$~',
            $content,
        );
        // Top, left and bottom of the ellipse, half a line width inside the rectangle.
        foreach (['150.0 659.5 c', '100.5 630.0 c', '150.0 600.5 c', '199.5 630.0 c'] as $curve) {
            $this->assertStringContainsString($curve, $content);
        }
    }

    public function testAShapeWithoutColourHasNoOutline(): void
    {
        $this->page->addAnnotation((new SquareAnnotation(100, 700, 200, 760))
            ->clearColor()->setInteriorColor(Color::gray(0.5)));
        $this->page->addAnnotation((new SquareAnnotation(100, 600, 200, 660))->setBorderStyle(0));

        $parser = $this->parsePdf($this->doc->toString());

        $this->assertSame(
            "q\n0.5 g\n100.0 700.0 100.0 60.0 re\nf\nQ\n",
            $this->appearance($parser, $this->annotation($parser, 0))->decode(),
            'an empty /C: the interior alone, over the whole rectangle',
        );
        $this->assertSame(
            "q\n100.0 600.0 100.0 60.0 re\nn\nQ\n",
            $this->appearance($parser, $this->annotation($parser, 1))->decode(),
            'a border without width and no interior: nothing is painted',
        );
    }

    public function testTheBorderIsDashedOrAsWideAsTheAnnotationSays(): void
    {
        $this->page->addAnnotation((new SquareAnnotation(100, 700, 200, 760))->setBorderStyle(1.5, 'D', [3, 2]));
        $this->page->addAnnotation((new SquareAnnotation(100, 600, 200, 660))->setBorder(0, 0, 3));

        $parser = $this->parsePdf($this->doc->toString());

        $this->assertStringContainsString(
            "0 G\n1.5 w\n[3.0 2.0] 0.0 d\n100.75 700.75 98.5 58.5 re\nS\n",
            $this->appearance($parser, $this->annotation($parser, 0))->decode(),
        );
        $this->assertStringContainsString(
            "0 G\n3.0 w\n101.5 601.5 97.0 57.0 re\nS\n",
            $this->appearance($parser, $this->annotation($parser, 1))->decode(),
            'the older /Border array gives the width too',
        );
    }

    // ── Lines ─────────────────────────────────────────────────────────────────

    public function testALineIsWrittenWithItsEndPointsAndDrawnWithItsEndings(): void
    {
        // No call to finalize(): the constructor writes /L.
        $this->page->addAnnotation((new LineAnnotation(100, 500, 300, 560, 110, 510, 290, 550))
            ->setLineEndings('OpenArrow', 'ClosedArrow')
            ->setColor(Color::rgb(0, 0.5, 0))
            ->setInteriorColor(Color::rgb(0, 0.5, 0)));

        $parser     = $this->parsePdf($this->doc->toString());
        $annotation = $this->annotation($parser);
        $this->assertSame([110.0, 510.0, 290.0, 550.0], $this->numbers($parser, $annotation->get('L')));

        $content = $this->appearance($parser, $annotation)->decode();

        // The line: it stops where the closed arrow begins, so that its square end does not show at the tip.
        $this->assertSame(1, preg_match('~110\.0 510\.0 m\n([\d.]+) ([\d.]+) l\nS\n~', $content, $line), $content);
        $length = hypot(180.0, 40.0);
        $back   = 6.0 * cos(M_PI / 6);
        $this->assertEqualsWithDelta(290.0 - 180.0 / $length * $back, (float) $line[1], 0.0001);
        $this->assertEqualsWithDelta(550.0 - 40.0 / $length * $back, (float) $line[2], 0.0001);

        // The open arrow: two strokes that meet at the start of the line.
        $this->assertMatchesRegularExpression('~[\d.]+ [\d.]+ m\n110\.0 510\.0 l\n[\d.]+ [\d.]+ l\nS\n~', $content);
        // The closed arrow: a triangle at the end of the line, filled with the interior colour.
        $this->assertMatchesRegularExpression('~[\d.]+ [\d.]+ m\n290\.0 550\.0 l\n[\d.]+ [\d.]+ l\nh\nB\n~', $content);
        $this->assertStringContainsString("0 0.5 0 rg\n", $content);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function lineEndings(): iterable
    {
        yield 'square'           => ['Square', '~([\d.]+ [\d.]+ [ml]\n){4}h\nS\n~'];
        yield 'diamond'          => ['Diamond', '~([\d.]+ [\d.]+ [ml]\n){4}h\nS\n~'];
        yield 'circle'           => ['Circle', '~[\d.]+ [\d.]+ m\n([\d. ]+ c\n){4}h\nS\n~'];
        yield 'butt'             => ['Butt', '~200\.0 303\.0 m\n200\.0 297\.0 l\nS\n~'];
        yield 'slash'            => ['Slash', '~201\.5 302\.598076 m\n198\.5 297\.401924 l\nS\n~'];
        yield 'reversed open'    => ['ROpenArrow', '~200\.0 303\.0 m\n194\.803848 300\.0 l\n200\.0 297\.0 l\nS\n~'];
        yield 'reversed closed'  => ['RClosedArrow', '~200\.0 303\.0 m\n194\.803848 300\.0 l\n200\.0 297\.0 l\nh\nS\n~'];
    }

    #[DataProvider('lineEndings')]
    public function testEveryLineEndingOfTheStandardIsDrawn(string $style, string $expected): void
    {
        $this->page->addAnnotation((new LineAnnotation(90, 290, 210, 310, 100, 300, 200, 300))
            ->setLineEndings('None', $style));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->annotation($parser))->decode();

        $this->assertMatchesRegularExpression($expected, $content);
        $this->assertStringStartsWith("q\n0 G\n1.0 w\n1 j\n100.0 300.0 m\n", $content);
    }

    public function testALineWhoseRectangleHasNoAreaIsDrawnAndItsRectangleWidened(): void
    {
        // A horizontal line given its own end points as its rectangle.
        $line = new LineAnnotation(100, 480, 300, 480, 100, 480, 300, 480);
        $this->page->addAnnotation($line);

        $parser     = $this->parsePdf($this->doc->toString());
        $annotation = $this->annotation($parser);
        $stream     = $this->appearance($parser, $annotation);

        $this->assertStringContainsString("100.0 480.0 m\n300.0 480.0 l\nS\n", $stream->decode());
        // Half the width of the line on each side.
        $this->assertSame([99.5, 479.5, 300.5, 480.5], $this->numbers($parser, $annotation->get('Rect')));
        $this->assertSame([99.5, 479.5, 300.5, 480.5], $this->numbers($parser, $stream->getDictionary()->get('BBox')));
        $this->assertSame('[100.0 480.0 300.0 480.0]', $line->getDictionary()->get('Rect')->toString());
    }

    public function testAPolygonIsClosedAndAPolylineIsNot(): void
    {
        $this->page->addAnnotation((new PolygonAnnotation(100, 400, 200, 460))
            ->setVertices([100, 400, 200, 400, 150, 460])->setColor(Color::rgb(0.5, 0, 0.5)));
        $this->page->addAnnotation((new PolyLineAnnotation(100, 300, 200, 360))
            ->setVertices([100, 300, 150, 360, 200, 300]));

        $parser = $this->parsePdf($this->doc->toString());

        $this->assertSame(
            "q\n0.5 0 0.5 RG\n1.0 w\n1 j\n100.0 400.0 m\n200.0 400.0 l\n150.0 460.0 l\nh\nS\nQ\n",
            $this->appearance($parser, $this->annotation($parser, 0))->decode(),
        );
        $this->assertSame(
            "q\n0 G\n1.0 w\n1 j\n100.0 300.0 m\n150.0 360.0 l\n200.0 300.0 l\nS\nQ\n",
            $this->appearance($parser, $this->annotation($parser, 1))->decode(),
        );
    }

    public function testAnInkAnnotationIsDrawnStrokeByStroke(): void
    {
        $this->page->addAnnotation((new InkAnnotation(100, 200, 200, 260))
            ->setInkList([[100, 200, 150, 260, 200, 200], [120, 210, 180, 210]])
            ->setColor(Color::rgb(0, 0, 1))
            ->setBorderStyle(2));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->annotation($parser))->decode();

        $this->assertSame(
            "q\n0 0 1 RG\n2.0 w\n1 J\n1 j\n"
            . "100.0 200.0 m\n150.0 260.0 l\n200.0 200.0 l\nS\n"
            . "120.0 210.0 m\n180.0 210.0 l\nS\nQ\n",
            $content,
        );
    }

    /**
     * The rectangle of an annotation is what a viewer fits its appearance
     * into: a drawing that reaches outside — half the width of a line around
     * the points of a polygon — would be scaled, or cut.
     */
    public function testTheRectangleIsWidenedToHoldTheDrawingInTheFileNotInTheObject(): void
    {
        $polygon = (new PolygonAnnotation(100, 400, 200, 460))
            ->setVertices([100, 400, 200, 400, 150, 460])->setBorderStyle(4);
        $this->page->addAnnotation($polygon);
        $before = $polygon->getDictionary()->toString();

        $parser     = $this->parsePdf($this->doc->toString());
        $annotation = $this->annotation($parser);
        $stream     = $this->appearance($parser, $annotation);

        $this->assertSame([98.0, 398.0, 202.0, 462.0], $this->numbers($parser, $annotation->get('Rect')));
        $this->assertSame(
            $this->numbers($parser, $annotation->get('Rect')),
            $this->numbers($parser, $stream->getDictionary()->get('BBox')),
            'the box of the drawing is the rectangle: nothing is scaled',
        );
        $this->assertSame($before, $polygon->getDictionary()->toString(), 'the object the caller built is left as it was');
    }

    // ── Text markup ───────────────────────────────────────────────────────────

    public function testAHighlightIsMultipliedWithTheTextUnderIt(): void
    {
        $this->page->addAnnotation((new HighlightAnnotation(300, 700, 400, 714))
            ->setQuadPoints([300, 714, 400, 714, 300, 700, 400, 700])
            ->setColor(Color::rgb(1, 1, 0)));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->annotation($parser));

        $this->assertSame(
            "q\n/GS0 gs\n1 1 0 rg\n300.0 700.0 m\n400.0 700.0 l\n400.0 714.0 l\n300.0 714.0 l\nh\nf\nQ\n",
            $stream->decode(),
        );
        $this->assertEquals(
            new PdfName('Multiply'),
            $this->dig($parser, $stream->getDictionary(), 'Resources', 'ExtGState', 'GS0', 'BM'),
        );
    }

    public function testAViewerShowsTheTextThroughAHighlight(): void
    {
        $font = $this->doc->addFont('Helvetica-Bold');
        $this->page->add(Text::write('Highlighted')->at(300, 703)->font($font, 12));
        $this->page->addAnnotation((new HighlightAnnotation(296, 699, 376, 715))->setColor(Color::rgb(1, 1, 0)));

        $pixels = $this->renderedRegion($this->doc->toString(), 296, 699, 376, 715);

        $this->assertGreaterThan(0.5, $this->shareOfColour($pixels, [255, 255, 0]), 'the highlight is drawn');

        // The text is in a standard font, which a viewer draws with a font of the machine.
        $this->requireViewerFont();
        $this->assertGreaterThan(0.05, $this->shareOfColour($pixels, [0, 0, 0], 60), 'the text is still there');
    }

    /** @return iterable<string, array{0: class-string<Annotation>, 1: string}> */
    public static function markups(): iterable
    {
        // Text 14 high standing on y = 680: a line 6% of that thick…
        yield 'underline'  => [UnderlineAnnotation::class, "q\n0 0 1 RG\n0.84 w\n300.0 681.4 m\n400.0 681.4 l\nS\nQ\n"];
        yield 'strike-out' => [StrikeOutAnnotation::class, "q\n0 0 1 RG\n0.84 w\n300.0 685.88 m\n400.0 685.88 l\nS\nQ\n"];
    }

    /** @param class-string<Annotation> $class */
    #[DataProvider('markups')]
    public function testALineMarksTheTextWhereItsKindSays(string $class, string $expected): void
    {
        $annotation = new $class(300, 680, 400, 694);
        $this->assertTrue(method_exists($annotation, 'setQuadPoints'));
        $annotation->setQuadPoints([300, 694, 400, 694, 300, 680, 400, 680])->setColor(Color::rgb(0, 0, 1));
        $this->page->addAnnotation($annotation);

        $parser = $this->parsePdf($this->doc->toString());
        $this->assertSame($expected, $this->appearance($parser, $this->annotation($parser))->decode());
    }

    public function testASquigglyLineIsAZigzagUnderTheText(): void
    {
        $this->page->addAnnotation((new SquigglyAnnotation(300, 640, 400, 654))
            ->setQuadPoints([300, 654, 400, 654, 300, 640, 400, 640])
            ->setColor(Color::rgb(0, 0.6, 0)));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->annotation($parser))->decode();

        $this->assertStringStartsWith("q\n0 0.6 0 RG\n0.84 w\n300.0 640.56 m\n", $content);
        $this->assertGreaterThan(20, preg_match_all('~([\d.]+) ([\d.]+) l\n~', $content, $points, PREG_SET_ORDER));
        // It goes from one end of the text to the other, up and down between two heights.
        $this->assertSame('400.0', end($points)[1]);
        $heights = array_values(array_unique(array_map(static fn(array $p): string => $p[2], $points)));
        sort($heights);
        $this->assertSame(['640.56', '641.68'], $heights);
        foreach ($points as $index => $point) {
            $this->assertSame($index % 2 === 0 ? '641.68' : '640.56', $point[2], "point $index");
        }
    }

    /**
     * `/QuadPoints` is a required entry of a text markup annotation: poppler
     * draws nothing for a highlight that has none.  A new annotation marks
     * its whole rectangle, corners in rows from the top left — the order
     * Ghostscript, poppler and PDFKit draw an untwisted mark from.
     */
    public function testATextMarkupMarksItsRectangleUntilToldWhereTheTextIs(): void
    {
        $classes = [
            HighlightAnnotation::class, UnderlineAnnotation::class,
            StrikeOutAnnotation::class, SquigglyAnnotation::class,
        ];
        foreach ($classes as $class) {
            $this->page->addAnnotation(new $class(300, 680, 400, 694));
            // Corners given the other way round describe the same rectangle.
            $this->page->addAnnotation(new $class(400, 694, 300, 680));
        }
        $this->page->addAnnotation((new HighlightAnnotation(300, 680, 400, 694))
            ->setQuadPoints([310, 692, 390, 692, 310, 682, 390, 682]));

        $parser = $this->parsePdf($this->doc->toString());

        foreach (array_keys($classes) as $index) {
            foreach ([2 * $index, 2 * $index + 1] as $position) {
                $this->assertSame(
                    [300.0, 694.0, 400.0, 694.0, 300.0, 680.0, 400.0, 680.0],
                    $this->numbers($parser, $this->annotation($parser, $position)->get('QuadPoints')),
                    $classes[$index],
                );
            }
        }
        $this->assertSame(
            [310.0, 692.0, 390.0, 692.0, 310.0, 682.0, 390.0, 682.0],
            $this->numbers($parser, $this->annotation($parser, 8)->get('QuadPoints')),
            'setQuadPoints() replaces them',
        );
    }

    /**
     * The standard lists the corners of a quadrilateral counter-clockwise from
     * the bottom left; the viewers that draw a mark themselves read them in
     * rows from the top left.  The appearance is the same for both.
     */
    public function testBothOrdersOfQuadPointsGiveTheSameDrawing(): void
    {
        $inRows           = [300, 694, 400, 694, 300, 680, 400, 680];
        $counterClockwise = [300, 680, 400, 680, 400, 694, 300, 694];
        foreach ([$inRows, $counterClockwise] as $points) {
            $this->page->addAnnotation((new HighlightAnnotation(300, 680, 400, 694))->setQuadPoints($points));
            $this->page->addAnnotation((new UnderlineAnnotation(300, 680, 400, 694))->setQuadPoints($points));
        }

        $parser = $this->parsePdf($this->doc->toString());

        foreach ([0, 1] as $index) {
            $this->assertSame(
                $this->appearance($parser, $this->annotation($parser, $index))->decode(),
                $this->appearance($parser, $this->annotation($parser, $index + 2))->decode(),
            );
        }
        $this->assertStringContainsString(
            "300.0 681.4 m\n400.0 681.4 l\nS\n",
            $this->appearance($parser, $this->annotation($parser, 3))->decode(),
            'the line is under the text, not over it',
        );
    }

    public function testEveryLineOfAMarkupSpanningSeveralLinesIsMarked(): void
    {
        $this->page->addAnnotation((new UnderlineAnnotation(300, 660, 400, 694))->setQuadPoints([
            300, 694, 400, 694, 300, 680, 400, 680,
            300, 674, 360, 674, 300, 660, 360, 660,
        ]));
        // An annotation that has lost its quadrilaterals: the rectangle is the text.
        $bare = new UnderlineAnnotation(300, 620, 400, 634);
        $bare->getDictionary()->remove('QuadPoints');
        $this->page->addAnnotation($bare);

        $parser = $this->parsePdf($this->doc->toString());

        $content = $this->appearance($parser, $this->annotation($parser, 0))->decode();
        $this->assertStringContainsString("300.0 681.4 m\n400.0 681.4 l\nS\n", $content);
        $this->assertStringContainsString("300.0 661.4 m\n360.0 661.4 l\nS\n", $content);

        $this->assertStringContainsString(
            "300.0 621.4 m\n400.0 621.4 l\nS\n",
            $this->appearance($parser, $this->annotation($parser, 1))->decode(),
        );
    }

    // ── Text ──────────────────────────────────────────────────────────────────

    public function testAFreeTextIsWrittenInItsBoxWithTheFontOfItsDefaultAppearance(): void
    {
        $font = $this->doc->addFont('Helvetica');
        $this->page->addAnnotation((new FreeTextAnnotation(300, 560, 460, 620))
            ->setContents('A note in the page')
            ->setDefaultAppearance($font, 11, Color::rgb(0, 0, 0.6)));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->annotation($parser));

        $this->assertSame(
            "q\n0 0 0.6 RG\n1.0 w\n300.5 560.5 159.0 59.0 re\nS\n"
            . "q\n301.0 561.0 158.0 58.0 re\nW\nn\n"
            . "BT\n0 0 0.6 rg\n/{$font} 11 Tf\n1.0 0.0 0.0 1.0 303.0 607.65 Tm\n(A note in the page) Tj\nET\nQ\nQ\n",
            $stream->decode(),
        );

        $pageFont = $this->dig($parser, $parser->getCatalog(), 'Pages', 'Kids', 0, 'Resources', 'Font', $font);
        $this->assertInstanceOf(PdfIndirectReference::class, $pageFont);
        $this->assertReferenceTo(
            $pageFont->getObjectNumber(),
            $this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', $font),
            'the font of the appearance is the font of the document',
        );
    }

    public function testAFreeTextIsBrokenIntoLinesAndAlignedAsItsQuaddingSays(): void
    {
        $font = $this->doc->addFont('Helvetica');
        $this->page->addAnnotation((new FreeTextAnnotation(300, 560, 400, 620))
            ->setContents('Several words that do not fit one line')
            ->setDefaultAppearance($font, 10)
            ->setJustification(2));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->annotation($parser))->decode();

        $this->assertGreaterThanOrEqual(
            2,
            preg_match_all('~1\.0 0\.0 0\.0 1\.0 ([\d.]+) ([\d.]+) Tm\n\((.*?)\) Tj~', $content, $lines, PREG_SET_ORDER),
            $content,
        );
        $words = [];
        foreach ($lines as [, $x, , $line]) {
            // Right-aligned: every line ends 3 points (border and padding) from the right edge.
            $this->assertEqualsWithDelta(
                397.0,
                (float) $x + \Papier\Font\StandardFonts::stringWidth($line, 'Helvetica', 10),
                0.01,
                "line: $line",
            );
            $words[] = $line;
        }
        $this->assertSame('Several words that do not fit one line', implode(' ', $words));
    }

    public function testAFreeTextWhoseFontTheDocumentDoesNotKnowIsWrittenInHelvetica(): void
    {
        $this->page->addAnnotation((new FreeTextAnnotation(300, 560, 460, 620))
            ->setContents('Fallback')->setDefaultAppearance('Helv', 11));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->annotation($parser));

        $this->assertStringContainsString("/Helv 11 Tf\n", $stream->decode());
        $this->assertEquals(
            new PdfName('Helvetica'),
            $this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', 'Helv', 'BaseFont'),
        );
    }

    public function testAStampIsLetteredWithItsNameInAFrame(): void
    {
        $this->page->addAnnotation((new StampAnnotation(300, 480, 460, 530))->setIcon('NotApproved'));
        $this->page->addAnnotation(new StampAnnotation(300, 400, 460, 450));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->annotation($parser, 0));

        $content = $stream->decode();
        $this->assertStringContainsString('(NOT APPROVED) Tj', $content);
        $this->assertMatchesRegularExpression('~0\.8 0 0 RG\n3\.0 w\n[\d.]+ [\d.]+ m\n.*h\nS\nBT\n0\.8 0 0 rg\n~s', $content);
        $this->assertEquals(
            new PdfName('Helvetica-Bold'),
            $this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', 'HeBo', 'BaseFont'),
        );

        // The label fits between the sides of the frame.
        $this->assertSame(1, preg_match('~/HeBo ([\d.]+) Tf\n([\d.]+) [\d.]+ Td~', $content, $m));
        $width = \Papier\Font\StandardFonts::stringWidth('NOT APPROVED', 'Helvetica-Bold', (float) $m[1]);
        $this->assertGreaterThan(300.0, (float) $m[2]);
        $this->assertLessThan(460.0, (float) $m[2] + $width);
        $this->assertEqualsWithDelta(380.0, (float) $m[2] + $width / 2, 0.01, 'the label is centred');

        $this->assertStringContainsString(
            '(DRAFT) Tj',
            $this->appearance($parser, $this->annotation($parser, 1))->decode(),
            'a stamp without a name is a draft stamp',
        );
    }

    // ── Icons and marks ───────────────────────────────────────────────────────

    public function testANoteAndAnAttachmentAreDrawnAsTheIconTheyName(): void
    {
        $icons = ['Note', 'Comment', 'Help', 'Insert', 'Paragraph', 'Key'];
        foreach ($icons as $index => $icon) {
            $this->page->addAnnotation((new TextAnnotation(100 + 30 * $index, 400, 120 + 30 * $index, 420))->setIcon($icon));
        }
        $this->page->addAnnotation(new TextAnnotation(100, 360, 120, 380));
        $this->page->addAnnotation((new FileAttachmentAnnotation(100, 320, 114, 340))->setIcon('Paperclip'));
        $this->page->addAnnotation(new FileAttachmentAnnotation(130, 320, 144, 340));

        $parser   = $this->parsePdf($this->doc->toString());
        $drawings = [];
        foreach ($icons as $index => $icon) {
            $annotation = $this->annotation($parser, $index);
            $stream     = $this->appearance($parser, $annotation);
            $content    = $stream->decode();
            $this->assertStringStartsWith("q\n0.2 G\n1 0.85 0.3 rg\n", $content, "icon $icon");
            $this->assertSame(
                $this->numbers($parser, $annotation->get('Rect')),
                $this->numbers($parser, $stream->getDictionary()->get('BBox')),
                "icon $icon stays inside the rectangle",
            );
            // The same shape wherever it is: compare the drawings without their coordinates.
            $drawings[$icon] = preg_replace('~[\d.]+~', '#', $content);
        }
        $this->assertCount(count($icons), array_unique($drawings), 'each name has a drawing of its own');

        $this->assertSame(
            $drawings['Note'],
            preg_replace('~[\d.]+~', '#', $this->appearance($parser, $this->annotation($parser, 6))->decode()),
            'a note without a name is drawn as a note',
        );

        $paperclip = $this->appearance($parser, $this->annotation($parser, 7))->decode();
        $pushPin   = $this->appearance($parser, $this->annotation($parser, 8))->decode();
        $this->assertStringContainsString(" c\n", $paperclip);
        $this->assertStringNotContainsString("B\n", $paperclip, 'a paper clip is a line');
        $this->assertStringContainsString("B\n", $pushPin, 'a push pin has a head');
    }

    public function testACaretAndARedactionMarkAreDrawn(): void
    {
        $this->page->addAnnotation((new CaretAnnotation(300, 440, 312, 452))->setColor(Color::rgb(0, 0, 1)));
        $this->page->addAnnotation(new RedactAnnotation(300, 320, 400, 334));

        $parser = $this->parsePdf($this->doc->toString());

        $this->assertSame(
            "q\n0 0 1 rg\n300.0 440.0 m\n303.6 440.0 306.0 446.0 306.0 452.0 c\n"
            . "306.0 446.0 308.4 440.0 312.0 440.0 c\nh\nf\nQ\n",
            $this->appearance($parser, $this->annotation($parser, 0))->decode(),
        );

        // A redaction that has not been applied: the outline of what it will remove, the text still readable.
        $redaction = $this->annotation($parser, 1);
        $this->assertSame(
            "q\n1 0 0 RG\n1.0 w\n300.0 320.0 m\n400.0 320.0 l\n400.0 334.0 l\n300.0 334.0 l\nh\nS\nQ\n",
            $this->appearance($parser, $redaction)->decode(),
        );
        $this->assertSame([299.5, 319.5, 400.5, 334.5], $this->numbers($parser, $redaction->get('Rect')));
    }

    // ── Annotations that get none ─────────────────────────────────────────────

    public function testALinkAPopupAndABareObjectGetNoAppearance(): void
    {
        $this->page->addAnnotation((new LinkAnnotation(300, 280, 400, 294))->setURI('https://example.com'));
        $this->page->addAnnotation(new PopupAnnotation(300, 240, 400, 270));

        // An annotation given as a dictionary is written as it is.
        $bare = new PdfDictionary();
        $bare->set('Type', new PdfName('Annot'));
        $bare->set('Subtype', new PdfName('Square'));
        $rect = new PdfArray();
        foreach ([100, 100, 200, 200] as $value) {
            $rect->add(new PdfInteger($value));
        }
        $bare->set('Rect', $rect);
        $this->page->addAnnotation($bare);

        $parser = $this->parsePdf($this->doc->toString());
        foreach ([0 => 'Link', 1 => 'Popup', 2 => 'Square'] as $index => $subtype) {
            $annotation = $this->annotation($parser, $index);
            $this->assertEquals(new PdfName($subtype), $annotation->get('Subtype'));
            $this->assertNull($annotation->get('AP'), "$subtype annotation");
        }
    }

    public function testAnAnnotationWithoutAreaGetsNoAppearance(): void
    {
        $this->page->addAnnotation(new SquareAnnotation(100, 700, 100, 700));
        $this->page->addAnnotation((new TextAnnotation(100, 600, 100, 620))->setContents('Nowhere'));

        $parser = $this->parsePdf($this->doc->toString());
        foreach ([0, 1] as $index) {
            $this->assertNull($this->annotation($parser, $index)->get('AP'));
        }
    }

    // ── What the caller decides ───────────────────────────────────────────────

    public function testAnAppearanceTheCallerGaveIsKept(): void
    {
        $own = new PdfStream();
        $own->getDictionary()->set('Type', new PdfName('XObject'));
        $own->getDictionary()->set('Subtype', new PdfName('Form'));
        $bbox = new PdfArray();
        foreach ([0, 0, 100, 60] as $value) {
            $bbox->add(new PdfInteger($value));
        }
        $own->getDictionary()->set('BBox', $bbox);
        $own->setData('0 1 0 rg 0 0 100 60 re f');

        $this->page->addAnnotation((new SquareAnnotation(100, 700, 200, 760))->setAppearance($own));

        $parser     = $this->parsePdf($this->doc->toString());
        $annotation = $this->annotation($parser);
        $this->assertSame('0 1 0 rg 0 0 100 60 re f', $this->appearance($parser, $annotation)->decode());
        $this->assertSame([100.0, 700.0, 200.0, 760.0], $this->numbers($parser, $annotation->get('Rect')));
    }

    public function testAppearancesCanBeSwitchedOff(): void
    {
        $this->page->addAnnotation((new PolygonAnnotation(100, 400, 200, 460))->setVertices([100, 400, 200, 400, 150, 460]));
        $this->doc->generateAppearances(false);

        $parser     = $this->parsePdf($this->doc->toString());
        $annotation = $this->annotation($parser);
        $this->assertNull($annotation->get('AP'));
        $this->assertSame([100.0, 400.0, 200.0, 460.0], $this->numbers($parser, $annotation->get('Rect')), 'the rectangle is left alone too');

        $this->doc->generateAppearances();
        $parser = $this->parsePdf($this->doc->toString());
        $this->assertNotNull($this->annotation($parser)->get('AP'));
    }

    public function testGeneratingTwiceGivesTheSameFileAndLeavesTheAnnotationsAsTheyWere(): void
    {
        $annotations = [
            (new SquareAnnotation(100, 700, 200, 760))->setColor(Color::rgb(1, 0, 0)),
            (new PolygonAnnotation(100, 400, 200, 460))->setVertices([100, 400, 200, 400, 150, 460]),
            (new StampAnnotation(300, 480, 460, 530))->setIcon('Approved'),
            (new HighlightAnnotation(300, 700, 400, 714))->setColor(Color::rgb(1, 1, 0)),
        ];
        foreach ($annotations as $annotation) {
            $this->page->addAnnotation($annotation);
        }
        $before = array_map(static fn(Annotation $a): string => $a->getDictionary()->toString(), $annotations);

        $first = $this->withoutFileId($this->doc->toString());

        $this->assertSame(
            $before,
            array_map(static fn(Annotation $a): string => $a->getDictionary()->toString(), $annotations),
            'what the writer adds goes into the file, not into the objects',
        );
        $this->assertSame($first, $this->withoutFileId($this->doc->toString()), 'second generation');
        $this->assertSame($first, $this->withoutFileId($this->doc->toString()), 'third generation');
    }

    // ── Transparency and colour spaces ────────────────────────────────────────

    public function testOpacityIsWrittenAsAGraphicsState(): void
    {
        $square = (new SquareAnnotation(100, 700, 200, 760))->setInteriorColor(Color::rgb(1, 0, 0));
        $square->getDictionary()->set('CA', new PdfReal(0.4));
        $this->page->addAnnotation($square);

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->annotation($parser));

        $this->assertStringStartsWith("q\n/GS0 gs\n", $stream->decode());
        $state = $this->dig($parser, $stream->getDictionary(), 'Resources', 'ExtGState', 'GS0');
        $this->assertInstanceOf(PdfDictionary::class, $state);
        $this->assertSame(0.4, (float) $state->get('CA')->getValue(), 'opacity of the lines');
        $this->assertSame(0.4, (float) $state->get('ca')->getValue(), 'opacity of the fills');
    }

    /**
     * PDF/A-1 allows no transparency: a highlight, which only works by letting
     * the text show through, is not drawn, and an opacity is not applied.
     * PDF/A-2 allows both.
     */
    public function testPdfAPartOneGetsNoTransparency(): void
    {
        foreach ([1 => false, 2 => true] as $part => $transparency) {
            $doc = PdfDocument::create();
            $doc->enablePdfA($part);
            $page = $doc->addPage();
            $page->addAnnotation((new HighlightAnnotation(300, 700, 400, 714))->setColor(Color::rgb(1, 1, 0)));
            $square = (new SquareAnnotation(100, 700, 200, 760))->setInteriorColor(Color::rgb(1, 0, 0));
            $square->getDictionary()->set('CA', new PdfReal(0.4));
            $page->addAnnotation($square);

            $pdf    = $doc->toString();
            $parser = $this->parsePdf($pdf);

            $this->assertSame(
                $transparency,
                $this->annotation($parser, 0)->get('AP') !== null,
                "highlight in PDF/A-$part",
            );
            $stream = $this->appearance($parser, $this->annotation($parser, 1));
            $this->assertSame(
                $transparency,
                $this->dig($parser, $stream->getDictionary(), 'Resources', 'ExtGState') !== null,
                "opacity in PDF/A-$part",
            );
            $this->assertStringContainsString("1 0 0 rg\n", $stream->decode());
            $this->assertSame($transparency, str_contains($pdf, '/Multiply'), "blend mode in PDF/A-$part");
        }
    }

    /**
     * A device CMYK colour needs a CMYK output intent in PDF/A; the one this
     * library writes is RGB.  The colour of the annotation is converted.
     */
    public function testACmykColourIsConvertedInAPdfADocument(): void
    {
        $build = static function (PdfDocument $doc): void {
            $doc->addPage()->addAnnotation((new SquareAnnotation(100, 700, 200, 760))
                ->setColor(Color::cmyk(0, 1, 1, 0))
                ->setInteriorColor(Color::cmyk(0, 0, 0.2, 0.5)));
        };

        $plain = PdfDocument::create();
        $build($plain);
        $parser = $this->parsePdf($plain->toString());
        $this->assertStringContainsString(
            "0 1 1 0 K\n1.0 w\n0 0 0.2 0.5 k\n",
            $this->appearance($parser, $this->annotation($parser))->decode(),
        );

        $archival = PdfDocument::create();
        $archival->enablePdfA(2);
        $build($archival);
        $parser  = $this->parsePdf($archival->toString());
        $content = $this->appearance($parser, $this->annotation($parser))->decode();
        $this->assertStringContainsString("1 0 0 RG\n1.0 w\n0.5 0.5 0.4 rg\n", $content);
        $this->assertDoesNotMatchRegularExpression('~ [Kk]\n~', $content);
    }

    /** A standard font is not embedded: a PDF/A document gets no text written with one. */
    public function testAPdfADocumentGetsNoFontThatIsNotEmbedded(): void
    {
        $doc = PdfDocument::create();
        $doc->enablePdfA(2);
        $font = $doc->addUnicodeFont(__DIR__ . '/../examples/Lato-Regular.ttf', '', subset: true);
        $page = $doc->addPage();
        $page->addAnnotation((new FreeTextAnnotation(300, 560, 460, 620))
            ->setContents('Embedded')->setDefaultAppearance($font, 11));
        $page->addAnnotation((new FreeTextAnnotation(300, 480, 460, 540))
            ->setContents('No font')->setDefaultAppearance('Helv', 11));
        $page->addAnnotation(new StampAnnotation(300, 400, 460, 450));

        $pdf    = $doc->toString();
        $parser = $this->parsePdf($pdf);

        $this->assertMatchesRegularExpression(
            '~<[0-9A-Fa-f]{4,}> Tj~',
            $this->appearance($parser, $this->annotation($parser, 0))->decode(),
        );
        $this->assertNull($this->annotation($parser, 1)->get('AP'), 'free text in a font the document does not have');
        $this->assertNull($this->annotation($parser, 2)->get('AP'), 'stamp');
        $this->assertStringNotContainsString('/BaseFont /Helvetica', $pdf);
    }

    // ── Containers ────────────────────────────────────────────────────────────

    /** @return iterable<string, array{0: \Closure(PdfDocument): void, 1: ?string}> */
    public static function containers(): iterable
    {
        yield 'object streams' => [static function (PdfDocument $doc): void {
            $doc->useObjectStreams();
        }, null];
        foreach ([EncryptionAlgorithm::Rc4_128, EncryptionAlgorithm::Aes_128, EncryptionAlgorithm::Aes_256] as $algorithm) {
            yield 'encrypted, ' . $algorithm->name => [static function (PdfDocument $doc) use ($algorithm): void {
                $doc->encrypt('user', 'owner', StandardSecurityHandler::PERM_ALL, $algorithm);
            }, 'user'];
        }
    }

    /** @param \Closure(PdfDocument): void $configure */
    #[DataProvider('containers')]
    public function testAppearancesSurviveCompressionOfObjectsAndEncryption(\Closure $configure, ?string $password): void
    {
        $this->page->addAnnotation((new SquareAnnotation(100, 700, 200, 760))->setColor(Color::rgb(1, 0, 0)));
        $this->page->addAnnotation((new StampAnnotation(300, 480, 460, 530))->setIcon('Approved'));
        $configure($this->doc);

        $parser = $this->parsePdf($this->doc->toString(), $password);

        $this->assertSame(
            "q\n1 0 0 RG\n1.0 w\n100.5 700.5 99.0 59.0 re\nS\nQ\n",
            $this->appearance($parser, $this->annotation($parser, 0))->decode(),
        );
        $this->assertStringContainsString('(APPROVED) Tj', $this->appearance($parser, $this->annotation($parser, 1))->decode());
    }

    // ── What a viewer shows ───────────────────────────────────────────────────

    public function testAViewerDrawsTheSquareTheAnnotationDescribes(): void
    {
        $this->page->addAnnotation((new SquareAnnotation(100, 700, 200, 760))
            ->setColor(Color::rgb(1, 0, 0))
            ->setInteriorColor(Color::rgb(0, 0, 1))
            ->setBorderStyle(4));
        $pdf = $this->doc->toString();

        // The interior, well inside the border…
        $this->assertSame(1.0, $this->shareOfColour($this->renderedRegion($pdf, 110, 710, 190, 750), [0, 0, 255]));
        // …the border itself, along the left edge…
        $this->assertSame(1.0, $this->shareOfColour($this->renderedRegion($pdf, 101, 710, 103, 750), [255, 0, 0]));
        // …and nothing outside the rectangle.
        $this->assertSame(1.0, $this->shareOfColour($this->renderedRegion($pdf, 90, 710, 98, 750), [255, 255, 255]));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** An annotation of the first page, as the file has it. */
    private function annotation(PdfParser $parser, int $index = 0): PdfDictionary
    {
        $annotation = $this->dig($parser, $parser->getCatalog(), 'Pages', 'Kids', 0, 'Annots', $index);
        $annotation = $annotation === null ? null : $parser->resolve($annotation);
        $this->assertInstanceOf(PdfDictionary::class, $annotation, "the page has no annotation $index");
        return $annotation;
    }

    private function appearance(PdfParser $parser, PdfDictionary $annotation): PdfStream
    {
        $stored = $this->dig($parser, $annotation, 'AP', 'N');
        $this->assertNotNull($stored, 'the annotation has no appearance');
        $stream = $parser->resolve($stored);
        $this->assertInstanceOf(PdfStream::class, $stream);
        return $stream;
    }

    /** @return float[] */
    private function numbers(PdfParser $parser, mixed $array): array
    {
        $array = $array === null ? null : $parser->resolve($array);
        $this->assertInstanceOf(PdfArray::class, $array);
        return array_map(
            function ($item): float {
                $this->assertTrue($item instanceof PdfInteger || $item instanceof PdfReal);
                return (float) $item->getValue();
            },
            $array->getItems(),
        );
    }
}
