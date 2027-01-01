<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\AcroForm\TextField;
use Papier\Content\ContentStream;
use Papier\Elements\{Circle, Color, Element, Line, Rectangle, Table, TableCell, Text, TextBox, Themable};
use Papier\Font\StandardFonts;
use Papier\Objects\{PdfDictionary, PdfInteger, PdfReal, PdfStream};
use Papier\PdfDocument;
use Papier\Structure\{PdfPage, PdfResources};
use Papier\Ui\Layout\Context;
use Papier\Ui\{FontFamily, Shadow, Theme};

/**
 * A theme put on a document ({@see PdfDocument::theme()}) gives the elements
 * added afterwards what they were not told themselves: the font, size and
 * colour of a text style, the look of a table, of a box or of a rule, and the
 * values that colours, radii and shadows are named by.
 *
 * Three rules are checked throughout: nothing changes without a theme; what
 * an element was told explicitly wins over the theme; and a name that is used
 * while the page has no theme is an error, not a guess.
 */
final class ThemedElementsTest extends TestCase
{
    use InspectsPdf;

    private const FONT = __DIR__ . '/../examples/Lato-Regular.ttf';

    // The colours of the default theme.
    private const PRIMARY = '#1d4ed8';
    private const INK     = '#0f172a';
    private const MUTED   = '#64748b';
    private const LINE    = '#cbd5e1';
    private const SUBTLE  = '#f1f5f9';
    private const SURFACE = '#ffffff';

    // ── Without a theme ───────────────────────────────────────────────────────

    public function testAnEmptyThemeChangesNothing(): void
    {
        $build = static function (PdfDocument $doc): string {
            $font = $doc->addFont('Helvetica');
            $page = $doc->addPage();
            $page->add(
                Text::write('Title')->at(72, 760)->font($font, 18),
                TextBox::write('A paragraph that is long enough to be broken into several lines by the box.')
                    ->at(72, 730)->size(180)->font($font, 11, 'Helvetica'),
                Rectangle::create(72, 600, 120, 60)->fill(Color::hex('#eeeeee'))->stroke(Color::black(), 0.5)->opacity(0.5),
                Line::between(72, 590, 300, 590)->dash([3, 2]),
                Circle::create(250, 630, 20)->fill(Color::rgb(0.2, 0.4, 0.8)),
                Table::create(72, 560)->setColumnWidths(100, 80)->setHeaderRows(1)
                    ->setFont($font, 10, 'Helvetica')
                    ->addRow(['Item', 'Price'])
                    ->addRow([TableCell::make('Paper')->bg(Color::gray(0.9)), '12.00']),
            );
            $field = (new TextField('name'))->setRect(72, 460, 272, 478);
            $doc->form()->addField($field);
            $page->addFormField($field);
            return $doc->toString();
        };

        $plain = $build(PdfDocument::create());
        $empty = $build(PdfDocument::create()->theme(Theme::create()));

        $this->assertSame($this->comparable($plain), $this->comparable($empty));
    }

    public function testADocumentHasNoThemeUntilItIsGivenOne(): void
    {
        $doc = PdfDocument::create();
        $this->assertNull($doc->getTheme());

        $theme = Theme::default();
        $this->assertSame($doc, $doc->theme($theme));
        $this->assertSame($theme, $doc->getTheme());
    }

    /**
     * @param \Closure(): Element $element
     */
    #[DataProvider('elementsThatNameATheme')]
    public function testANameNeedsATheme(\Closure $element, string $name): void
    {
        $doc = PdfDocument::create();
        $doc->addFont('Helvetica');
        $page = $doc->addPage();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("\"$name\" is a name of a theme, and the page has none.");
        $page->add($element());
    }

    /** @return array<string, array{0: \Closure(): Element, 1: string}> */
    public static function elementsThatNameATheme(): array
    {
        $table = static fn (): Table => Table::create(72, 700)->setColumnWidths(100)->setHeaderRows(1)->addRow(['A'])->addRow(['B']);

        return [
            'the colour of a text'        => [static fn () => Text::write('x')->at(72, 700)->color('primary'), 'primary'],
            'the style of a text'         => [static fn () => Text::write('x')->at(72, 700)->style('h1'), 'h1'],
            'the colour of a text box'    => [static fn () => TextBox::write('x')->at(72, 700)->color('ink'), 'ink'],
            'the style of a text box'     => [static fn () => TextBox::write('x')->at(72, 700)->style('small'), 'small'],
            'the fill of a rectangle'     => [static fn () => Rectangle::create(72, 600, 100, 50)->fill('subtle'), 'subtle'],
            'the border of a rectangle'   => [static fn () => Rectangle::create(72, 600, 100, 50)->stroke('line'), 'line'],
            'the radius of a rectangle'   => [static fn () => Rectangle::create(72, 600, 100, 50)->radius('md'), 'md'],
            'the shadow of a rectangle'   => [static fn () => Rectangle::create(72, 600, 100, 50)->shadow('sm'), 'sm'],
            'the colour of a shadow'      => [static fn () => Rectangle::create(72, 600, 100, 50)->shadow(Shadow::soft()), 'ink'],
            'the variant of a rectangle'  => [static fn () => Rectangle::create(72, 600, 100, 50)->variant('card'), 'card'],
            'the colour of a line'        => [static fn () => Line::between(72, 600, 300, 600)->color('line'), 'line'],
            'the variant of a line'       => [static fn () => Line::between(72, 600, 300, 600)->variant('default'), 'default'],
            'the fill of a circle'        => [static fn () => Circle::create(100, 600, 20)->fill('primary'), 'primary'],
            'the border of a circle'      => [static fn () => Circle::create(100, 600, 20)->stroke('line'), 'line'],
            'the variant of a table'      => [static fn () => $table()->variant('striped'), 'striped'],
            'a colour of a table'         => [static fn () => $table()->setHeaderBg('primary'), 'primary'],
            'the border of a table'       => [static fn () => $table()->setBorder('line'), 'line'],
            'the background of a cell'    => [
                static fn () => Table::create(72, 700)->setColumnWidths(100)->addRow([TableCell::make('A')->bg('subtle')]),
                'subtle',
            ],
            'the text colour of a cell'   => [
                static fn () => Table::create(72, 700)->setColumnWidths(100)->addRow([TableCell::make('A')->color('danger')]),
                'danger',
            ],
        ];
    }

    public function testAHexColourARadiusAndAShadowNeedNoTheme(): void
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont('Helvetica');
        $doc->addPage()->add(
            Text::write('Red')->at(72, 760)->font($font, 12)->color('#ff0000'),
            TextBox::write('Green')->at(72, 740)->font($font, 12)->color('#00ff00'),
            Rectangle::create(72, 640, 100, 50)
                ->fill('#eeeeee')->stroke('#333333', 1)->radius(6)
                ->shadow(Shadow::soft(dy: 2, blur: 6, color: '#000000', opacity: 0.2, steps: 4)),
            Line::between(72, 620, 300, 620)->color('#999999'),
            Circle::create(250, 660, 20)->fill('#aabbcc')->stroke('#112233'),
            Table::create(72, 600)->setColumnWidths(100)->setHeaderRows(1)->setFont($font, 10)
                ->setHeaderBg('#1d4ed8')->setHeaderTextColor('#ffffff')->setBorder('#445566', 1)
                ->addRow(['Head'])
                ->addRow([TableCell::make('Cell')->bg('#ffeeee')->color('#aa0000')]),
        );

        $content = $this->content($doc);

        foreach (['#ff0000', '#00ff00', '#eeeeee', '#aabbcc', '#1d4ed8', '#ffffff', '#ffeeee', '#aa0000'] as $hex) {
            $this->assertStringContainsString($this->fill($hex), $content, "fill colour $hex");
        }
        foreach (['#333333', '#999999', '#112233', '#445566'] as $hex) {
            $this->assertStringContainsString($this->stroke($hex), $content, "stroke colour $hex");
        }
        $this->assertSame(4, substr_count($content, ' gs'), 'the four layers of the shadow');
        $this->assertStringContainsString("78.0 640.0 m\n166.0 640.0 l\n", $content, 'a radius of 6 points');
    }

    public function testAPageThatBelongsToNoDocumentHasNoTheme(): void
    {
        $page = new PdfPage();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"h1" is a name of a theme, and the page has none.');
        $page->add(Text::write('x')->at(72, 700)->style('h1'));
    }

    // ── Text ──────────────────────────────────────────────────────────────────

    public function testATextIsWrittenInTheStyleItNames(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(Text::write('Sales')->at(36, 790)->style('h2'));

        $content = $this->content($doc);

        $this->assertStringContainsString(
            "BT\n" . $this->fill(self::INK) . "\n/F1 19.0 Tf\n1.0 0.0 0.0 1.0 36.0 790.0 Tm\n(Sales) Tj\nET",
            $content,
        );
        $this->assertStringNotContainsString(' Tc', $content, 'no letter spacing unless the style has some');
        $this->assertSame(['F1' => 'Helvetica-Bold'], $this->fonts($doc), 'the font of the style, registered by the theme');
    }

    public function testAStyleMayWriteInCapitalsWithLetterSpacing(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(Text::write('Total à régler')->at(88, 708)->style('label'));

        $content = $this->content($doc);

        $this->assertStringContainsString($this->fill(self::MUTED) . "\n/F1 7.5 Tf\n0.4 Tc\n", $content);
        // The spacing is part of the text state, which outlives the text
        // object: it is put back before the object ends.
        $this->assertStringContainsString("(TOTAL \xC0 R\xC9GLER) Tj\n0.0 Tc\nET", $content);
    }

    public function testATextWithoutAStyleIsWrittenAsBodyText(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(Text::write('Plain')->at(72, 700));

        $this->assertStringContainsString($this->fill(self::INK) . "\n/F1 10.5 Tf\n", $this->content($doc));
        $this->assertSame(['F1' => 'Helvetica'], $this->fonts($doc));

        // A theme that has no body style leaves such a text as it is.
        $doc  = PdfDocument::create()->theme(Theme::create()->text('h1', size: 20));
        $font = $doc->addFont('Courier');
        $doc->addPage()->add(Text::write('Plain')->at(72, 700)->font($font, 12));

        $this->assertStringContainsString($this->fill(Color::black()) . "\n/$font 12.0 Tf\n", $this->content($doc));
        $this->assertSame([$font => 'Courier'], $this->fonts($doc));
    }

    public function testWhatATextWasToldWinsOverItsStyle(): void
    {
        $doc  = PdfDocument::create()->theme(Theme::default());
        $mono = $doc->addFont('Courier');
        $doc->addPage()->add(
            Text::write('A')->at(72, 700)->style('h1')->font($mono, 14),
            Text::write('B')->at(72, 680)->style('h1')->color(Color::hex('#ff0000')),
            Text::write('C')->at(72, 660)->style('h1')->color('danger'),
            Text::write('D')->at(72, 640)->style('h1')->rgb(0, 1, 0),
            Text::write('E')->at(72, 620)->style('h1')->color('#123456'),
        );

        $content = $this->content($doc);
        $fonts   = $this->fonts($doc);
        $bold    = array_search('Helvetica-Bold', $fonts, true);

        $this->assertSame([$mono => 'Courier', $bold => 'Helvetica-Bold'], $fonts);
        $this->assertStringContainsString($this->fill(self::INK) . "\n/$mono 14.0 Tf\n", $content, 'its own font, in the colour of the style');
        $this->assertStringContainsString($this->fill('#ff0000') . "\n/$bold 26.0 Tf\n", $content, 'its own colour, in the font of the style');
        $this->assertStringContainsString($this->fill('#b91c1c') . "\n/$bold 26.0 Tf\n", $content, 'a colour of the theme, by its name');
        $this->assertStringContainsString($this->fill('#00ff00') . "\n/$bold 26.0 Tf\n", $content);
        $this->assertStringContainsString($this->fill('#123456') . "\n/$bold 26.0 Tf\n", $content);
    }

    public function testAnElementKeepsWhatItWasToldWhenItIsAddedAgain(): void
    {
        $title = Text::write('Title')->at(72, 700)->style('h1');

        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add($title);
        $doc->theme(Theme::preset('editorial'));
        $doc->addPage()->add($title);

        $fonts = $this->fonts($doc);
        $this->assertSame(['F1' => 'Helvetica-Bold', 'F2' => 'Times-Bold'], $fonts);
        $this->assertStringContainsString($this->fill(self::INK) . "\n/F1 26.0 Tf\n", $this->content($doc, 0));
        $this->assertStringContainsString($this->fill('#1c1917') . "\n/F2 26.0 Tf\n", $this->content($doc, 1));
    }

    public function testAnUnknownStyleIsRefused(): void
    {
        $page = PdfDocument::create()->theme(Theme::default())->addPage();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown text style "h7".');
        $page->add(Text::write('x')->at(72, 700)->style('h7'));
    }

    // ── Text boxes ────────────────────────────────────────────────────────────

    public function testATextBoxBreaksItsLinesWithTheWidthsOfTheFontOfItsStyle(): void
    {
        // Thirty "i", 155 points wide in Helvetica at 10.5 points: they fit a
        // box of 200 points.
        $text = implode(' ', array_fill(0, 30, 'i'));

        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(TextBox::write($text)->at(72, 700)->size(200));
        $this->assertSame(1, substr_count($this->content($doc), ' Tj'), 'one line');

        // Without a theme, a box that is not told which standard font it
        // writes with has a guess to go by, and breaks the same line.
        $plain = PdfDocument::create();
        $font  = $plain->addFont('Helvetica');
        $plain->addPage()->add(TextBox::write($text)->at(72, 700)->size(200)->font($font, 10.5));
        $this->assertGreaterThan(1, substr_count($this->content($plain), ' Tj'));
    }

    public function testATextBoxTakesItsLineHeightAndItsAlignmentFromItsStyle(): void
    {
        $theme = Theme::default()->text('note', extends: 'small', lineHeight: 2.0, align: 'right');
        $doc   = PdfDocument::create()->theme($theme);
        $doc->addPage()->add(
            TextBox::write("one\ntwo")->at(72, 700)->size(200)->style('note'),
            TextBox::write('three')->at(72, 600)->size(200)->style('note')->lineHeight(1.0)->align('left'),
        );

        $content = $this->content($doc);
        $x       = 72 + 200 - StandardFonts::stringWidth('one', 'Helvetica', 9.0);

        $this->assertStringContainsString("/F1 9.0 Tf\n18.0 TL\n", $content, 'nine points, twice as high');
        $this->assertStringContainsString($this->position($x, 700.0) . "\n(one) Tj", $content, 'aligned right');
        $this->assertStringContainsString("/F1 9.0 Tf\n9.0 TL\n" . $this->position(72.0, 600.0) . "\n(three) Tj", $content, 'what the box was told wins');
    }

    public function testATextBoxWritesInCapitalsWithLetterSpacingWhenItsStyleSaysSo(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(TextBox::write('Adresse de livraison')->at(72, 700)->size(60)->style('label'));

        $content = $this->content($doc);

        // 60 points hold ADRESSE DE (46 points with its spacing) and not the
        // third word: the spacing counts in the width of a line.
        $this->assertStringContainsString("0.4 Tc\n", $content);
        $this->assertStringContainsString("(ADRESSE DE) Tj\n", $content);
        $this->assertStringContainsString("(LIVRAISON) Tj\n0.0 Tc\nET", $content);
    }

    // ── Rectangles ────────────────────────────────────────────────────────────

    public function testARectangleIsDrawnAsABoxOfTheTheme(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(Rectangle::create(72, 640, 220, 96)->variant('card'));

        $parser  = $this->parsePdf($doc->toString());
        $content = $this->contentOf($parser, 0);

        // The box: the surface colour, a thin border in the line colour, and
        // corners of the "md" radius, 4 points.
        $box = "q\n" . $this->fill(self::SURFACE) . "\n" . $this->stroke(self::LINE) . "\n0.5 w\n76.0 640.0 m\n288.0 640.0 l\n";
        $this->assertStringContainsString($box, $content);
        $this->assertStringContainsString("h\nB\nQ", $content, 'filled and stroked');

        // Its shadow, "sm": six layers, drawn before the box, that add up to
        // an opacity of 0.10.
        $this->assertSame(6, substr_count($content, "/GS_sh_174 gs\n" . $this->fill(self::INK) . "\n"));
        $this->assertLessThan(strpos($content, $box), strrpos($content, '/GS_sh_174 gs'), 'the shadow lies under the box');
        $this->assertStringNotContainsString('W*', $content, 'an opaque box hides what is under it: nothing to clip');

        $state = $this->dig($parser, $parser->getPages()[0], 'Resources', 'ExtGState', 'GS_sh_174');
        $this->assertInstanceOf(PdfDictionary::class, $state);
        $this->assertEqualsWithDelta(0.0174, $this->number($state->get('ca')), 1e-9);
        $this->assertEqualsWithDelta(0.10, 1 - (1 - 0.0174) ** 6, 0.001);
    }

    public function testARectangleTakesColoursRadiusAndShadowByTheirNames(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(
            Rectangle::create(312, 640, 211, 96)->fill('subtle')->stroke('line', 0.5)->radius('md')->shadow('md'),
        );

        $content = $this->content($doc);

        $this->assertStringContainsString(
            "q\n" . $this->fill(self::SUBTLE) . "\n" . $this->stroke(self::LINE) . "\n0.5 w\n316.0 640.0 m\n519.0 640.0 l\n",
            $content,
        );
        $this->assertSame(6, substr_count($content, ' gs'), 'the six layers of the "md" shadow');
    }

    public function testARectangleIsNotThemedUnlessItSaysSo(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(Rectangle::create(72, 640, 100, 50)->fill(Color::hex('#eeeeee')));

        $this->assertSame(
            "q\n" . $this->fill('#eeeeee') . "\n72.0 640.0 100.0 50.0 re\nf\nQ\n",
            $this->content($doc),
            'no border, no radius and no shadow from the theme',
        );
        $this->assertSame([], $this->fonts($doc), 'and a theme that writes no text registers no font');
    }

    public function testWhatARectangleWasToldWinsOverItsVariant(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(
            Rectangle::create(72, 640, 100, 50)
                ->variant('card')->fill(Color::hex('#ffeecc'))->noStroke()->radius(0)->shadow(Shadow::none()),
        );

        $this->assertSame("q\n" . $this->fill('#ffeecc') . "\n72.0 640.0 100.0 50.0 re\nf\nQ\n", $this->content($doc));
    }

    public function testRoundedCornersAreQuarterCircles(): void
    {
        $doc = PdfDocument::create();
        $doc->addPage()->add(Rectangle::create(0, 0, 100, 50)->fill(Color::black())->radius(10));

        // 4.477 is the radius times (1 - 0.5523): how far the control points
        // of each curve sit from the corner.
        $this->assertSame(
            "q\n0.0 g\n"
            . "10.0 0.0 m\n"
            . "90.0 0.0 l\n95.523 0.0 100.0 4.477 100.0 10.0 c\n"
            . "100.0 40.0 l\n100.0 45.523 95.523 50.0 90.0 50.0 c\n"
            . "10.0 50.0 l\n4.477 50.0 0.0 45.523 0.0 40.0 c\n"
            . "0.0 10.0 l\n0.0 4.477 4.477 0.0 10.0 0.0 c\n"
            . "h\nf\nQ\n",
            $this->content($doc),
        );
    }

    public function testARadiusStopsAtHalfTheShorterSide(): void
    {
        $doc = PdfDocument::create();
        $doc->addPage()->add(Rectangle::create(0, 0, 100, 50)->stroke(Color::black())->radius(500));

        $content = $this->content($doc);

        $this->assertStringContainsString("25.0 0.0 m\n75.0 0.0 l\n", $content, 'a radius of 25 points: a pill');
        $this->assertStringContainsString("h\nS\nQ", $content);
    }

    public function testAShadowStaysOutsideARectangleThatLetsItShow(): void
    {
        $shadow = Shadow::layer(dx: 2, dy: 3, spread: 1, color: '#000000', opacity: 0.25);

        $doc = PdfDocument::create();
        $doc->addPage()->add(Rectangle::create(100, 100, 80, 40)->stroke(Color::black())->shadow($shadow));
        $content = $this->content($doc);

        // The layer: the outline 1 point away from the rectangle — its corners
        // are rounded by that much — moved 2 points to the right and 3 down.
        $this->assertStringContainsString(
            "/GS_sh_2500 gs\n" . $this->fill('#000000') . "\n102.0 96.0 m\n182.0 96.0 l\n182.5523 96.0 183.0 96.4477 183.0 97.0 c\n183.0 137.0 l\n",
            $content,
        );
        // It is clipped to what lies between a larger rectangle and the outline.
        $this->assertStringContainsString("q\n93.0 93.0 94.0 54.0 re\n100.0 100.0 80.0 40.0 re\nW*\nn\n", $content);

        // A translucent fill lets it show too, and dims it.
        $doc = PdfDocument::create();
        $doc->addPage()->add(
            Rectangle::create(100, 100, 80, 40)->fill(Color::white())->opacity(0.5)->shadow($shadow),
        );
        $content = $this->content($doc);
        $this->assertStringContainsString('W*', $content);
        $this->assertStringContainsString('/GS_sh_1250 gs', $content, 'a quarter, halved');

        // An opaque fill hides it: nothing to clip.
        $doc = PdfDocument::create();
        $doc->addPage()->add(Rectangle::create(100, 100, 80, 40)->fill(Color::white())->shadow($shadow));
        $this->assertStringNotContainsString('W*', $this->content($doc));
    }

    // ── Lines and circles ─────────────────────────────────────────────────────

    public function testALineIsDrawnAsARuleOfTheTheme(): void
    {
        $theme = Theme::default()->rule('dotted', extends: 'default', width: 'base', dash: [1, 2]);
        $doc   = PdfDocument::create()->theme($theme);
        $doc->addPage()->add(
            Line::between(72, 700, 523, 700)->variant('default'),
            Line::between(72, 680, 523, 680)->variant('dotted'),
            Line::between(72, 660, 523, 660)->variant('dotted')->color(Color::black())->width(2)->dash([]),
            Line::between(72, 640, 523, 640)->color('primary'),
            Line::between(72, 620, 523, 620),
        );

        $content = $this->content($doc);
        $dash    = trim((new ContentStream())->setDash([1.0, 2.0])->getBuffer());

        $this->assertStringContainsString("q\n" . $this->stroke(self::LINE) . "\n0.5 w\n72.0 700.0 m", $content);
        $this->assertStringContainsString("q\n" . $this->stroke(self::LINE) . "\n1.0 w\n$dash\n72.0 680.0 m", $content);
        $this->assertStringContainsString("q\n" . $this->stroke(Color::black()) . "\n2.0 w\n72.0 660.0 m", $content, 'what the line was told wins');
        $this->assertStringContainsString("q\n" . $this->stroke(self::PRIMARY) . "\n1.0 w\n72.0 640.0 m", $content, 'a colour by its name');
        $this->assertStringContainsString("q\n" . $this->stroke(Color::black()) . "\n1.0 w\n72.0 620.0 m", $content, 'a line is not themed unless it says so');
    }

    public function testACircleTakesItsColoursByTheirNames(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(Circle::create(100, 100, 20)->fill('primary')->stroke('line', 0.5));

        $this->assertStringContainsString(
            "q\n" . $this->fill(self::PRIMARY) . "\n" . $this->stroke(self::LINE) . "\n0.5 w\n",
            $this->content($doc),
        );
    }

    // ── Tables ────────────────────────────────────────────────────────────────

    public function testATableIsDrawnAsTheDefaultTableOfTheTheme(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add($this->sales());

        $content = $this->content($doc);
        $fonts   = $this->fonts($doc);
        $bold    = array_search('Helvetica-Bold', $fonts, true);
        $regular = array_search('Helvetica', $fonts, true);

        // Header: the primary colour under white capitals, spaced out, in the label style.
        $this->assertStringContainsString("q\n" . $this->fill(self::PRIMARY) . "\n36.0 ", $content, 'the background of the header row');
        $this->assertStringContainsString(
            "BT\n" . $this->fill(self::SURFACE) . "\n/$bold 7.5 Tf\n0.4 Tc\n",
            $content,
        );
        $this->assertStringContainsString("(CAT\xC9GORIE) Tj", $content);

        // Body: the small style.
        $this->assertStringContainsString("BT\n" . $this->fill(self::INK) . "\n/$regular 9.0 Tf\n", $content);
        $this->assertStringContainsString('(Logiciels) Tj', $content);
        $this->assertStringNotContainsString('(LOGICIELS) Tj', $content);

        // Borders: the line colour, thin outside, a hairline inside.
        $this->assertStringContainsString($this->stroke(self::LINE) . "\n0.5 w\n", $content);
        $this->assertStringContainsString($this->stroke(self::LINE) . "\n0.25 w\n", $content);

        // Padding: "sm" (8 points) on the sides.
        $this->assertStringContainsString($this->position(44.0, 742.5) . "\n(CAT\xC9GORIE) Tj", $content);
        $this->assertStringNotContainsString($this->fill(self::SUBTLE), $content, 'no stripes in the default table');
    }

    public function testATableIsDrawnAsTheVariantItNames(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add($this->sales()->variant('striped'));

        $content = $this->content($doc);

        $this->assertStringContainsString("q\n" . $this->fill(self::SUBTLE) . "\n36.0 ", $content, 'every other row on the subtle colour');
        $this->assertStringContainsString("q\n" . $this->fill(self::PRIMARY) . "\n36.0 ", $content, 'the header of the default table');
        $this->assertStringNotContainsString("\n0.25 w\n", $content, 'an inner border of no width is not drawn');
        $this->assertStringContainsString("\n0.5 w\n", $content, 'the outer border is');
    }

    public function testWhatATableWasToldWinsOverItsVariant(): void
    {
        $doc  = PdfDocument::create()->theme(Theme::default());
        $mono = $doc->addFont('Courier');
        $doc->addPage()->add(
            $this->sales()
                ->variant('striped')
                ->setFont($mono, 8)
                ->setTextColor(Color::hex('#222222'))
                ->setHeaderBg(Color::hex('#000000'))
                ->setHeaderTextColor('#ffff00')
                ->setAltRowBg('#fafafa')
                ->setCellPadding(2)
                ->noBorder(),
        );

        $content = $this->content($doc);

        $this->assertStringContainsString("BT\n" . $this->fill('#222222') . "\n/$mono 8.0 Tf\n", $content);
        $this->assertStringContainsString("q\n" . $this->fill('#000000') . "\n36.0 ", $content);
        $this->assertStringContainsString("BT\n" . $this->fill('#ffff00') . "\n", $content);
        $this->assertStringContainsString("q\n" . $this->fill('#fafafa') . "\n36.0 ", $content);
        $this->assertStringNotContainsString($this->fill(self::PRIMARY), $content);
        $this->assertStringNotContainsString($this->fill(self::SUBTLE), $content);
        $this->assertStringNotContainsString($this->stroke(self::LINE), $content, 'no border was asked for');
        $this->assertStringContainsString($this->position(38.0, 745.5) . "\n(CAT\xC9GORIE) Tj", $content, 'a padding of 2 points');
    }

    public function testACellTakesItsColoursByTheirNames(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage()->add(
            Table::create(72, 700)->setColumnWidths(120, 120)
                ->addRow([
                    TableCell::make('Late')->bg('subtle')->color('danger')->border('primary', 1),
                    TableCell::make('Paid')->bg('#eeffee')->color(Color::hex('#006600')),
                ]),
        );

        $content = $this->content($doc);

        $this->assertStringContainsString("q\n" . $this->fill(self::SUBTLE) . "\n72.0 ", $content);
        $this->assertStringContainsString("BT\n" . $this->fill('#b91c1c') . "\n", $content);
        $this->assertStringContainsString($this->stroke(self::PRIMARY) . "\n1.0 w\n", $content);
        $this->assertStringContainsString("q\n" . $this->fill('#eeffee') . "\n192.0 ", $content);
        $this->assertStringContainsString("BT\n" . $this->fill('#006600') . "\n", $content);
    }

    public function testAHeaderWithoutABackgroundIsWrittenNone(): void
    {
        $doc = PdfDocument::create()->theme(Theme::preset('editorial'));
        $doc->addPage()->add($this->sales());

        $content = $this->content($doc);
        $bold    = array_search('Times-Bold', $this->fonts($doc), true);

        $this->assertIsString($bold, 'the header is written in the bold face of the family of the theme');
        $this->assertStringNotContainsString(" re\nf\n", $content, 'no row has a background');
        $this->assertStringContainsString("BT\n" . $this->fill('#1c1917') . "\n/$bold 7.5 Tf\n0.4 Tc\n", $content, 'the header in the ink colour');
    }

    // ── Fonts ─────────────────────────────────────────────────────────────────

    public function testAFaceOfAThemeIsRegisteredOnce(): void
    {
        $doc  = PdfDocument::create()->theme(Theme::default());
        $page = $doc->addPage();
        $page->add(
            Text::write('A')->at(72, 760)->style('h1'),
            Text::write('B')->at(72, 730)->style('h2'),
            Text::write('C')->at(72, 700)->style('label'),
            Text::write('D')->at(72, 680),
            TextBox::write('E')->at(72, 660)->style('small'),
            Text::write('F')->at(72, 640)->style('code'),
        );
        $doc->addPage()->add(Text::write('G')->at(72, 760)->style('h3'));

        $this->assertSame(['F1' => 'Helvetica-Bold', 'F2' => 'Helvetica', 'F3' => 'Courier'], $this->fonts($doc));
        $this->assertSame(['F1' => 'Helvetica-Bold', 'F2' => 'Helvetica', 'F3' => 'Courier'], $this->fonts($doc), 'nor when the document is written again');
    }

    public function testAFamilyOfFontFilesIsEmbedded(): void
    {
        $theme = Theme::default()->font('heading', FontFamily::files(regular: self::FONT));
        $doc   = PdfDocument::create()->theme($theme);
        $doc->addPage()->add(
            Text::write('Embedded')->at(72, 700)->style('h1'),   // bold: the family has no bold face, so the regular one
            Text::write('Body')->at(72, 660),
        );

        $parser = $this->parsePdf($doc->toString());
        $fonts  = array_column($parser->getFonts(), null, 'name');

        $this->assertSame(['F1', 'F2'], array_keys($fonts));
        $this->assertSame('TrueType', $fonts['F1']['subtype']);
        $this->assertStringContainsString('Lato', $fonts['F1']['baseFont']);
        $this->assertSame('Helvetica', $fonts['F2']['baseFont']);
        $this->assertNotNull(
            $this->dig($parser, $parser->getPages()[0], 'Resources', 'Font', 'F1', 'FontDescriptor', 'FontFile2'),
            'the font file is in the document',
        );
        $this->assertSame("Embedded\nBody", trim($parser->extractText()));
    }

    // ── Running elements ──────────────────────────────────────────────────────

    public function testARunningHeaderIsWrittenInTheThemeOfTheDocument(): void
    {
        $doc = PdfDocument::create()->theme(Theme::default());
        $doc->addPage();
        $doc->addPage();
        $doc->header(static function (PdfPage $page, int $number, int $total): void {
            $page->add(Text::write("Page $number of $total")->at(72, 800)->style('caption'));
        });

        $first = $this->content($doc, 0);
        $this->assertStringContainsString($this->fill(self::MUTED) . "\n/F1 7.5 Tf\n", $first);
        $this->assertStringContainsString('(Page 1 of 2) Tj', $first);
        $this->assertStringContainsString('(Page 2 of 2) Tj', $this->content($doc, 1));
        $this->assertSame(['F1' => 'Helvetica'], $this->fonts($doc), 'the font is registered once, however often the document is written');
    }

    // ── The rendering context ─────────────────────────────────────────────────

    public function testAnElementOfOnesOwnReadsTheThemeThroughTheContext(): void
    {
        $probe = new class implements Element, Themable {
            public ?Context $context = null;

            public function applyTheme(Context $context): void
            {
                $this->context = $context;
            }

            public function render(ContentStream $cs, PdfResources $resources): void
            {
            }
        };

        $plain = PdfDocument::create();
        $plain->addPage()->add($probe);
        $this->assertNull($probe->context, 'an element is not handed a theme the document does not have');

        $theme = Theme::default();
        $doc   = PdfDocument::create()->theme($theme);
        $doc->addPage();
        $doc->addPage()->add($probe);
        $context = $probe->context;

        $this->assertInstanceOf(Context::class, $context);
        $this->assertSame($theme, $context->theme());
        $this->assertSame($doc, $context->document());
        $this->assertSame(2, $context->pageNumber());

        $this->assertEquals(Color::hex(self::PRIMARY), $context->color('primary'));
        $this->assertNull($context->paint('none'));
        $this->assertSame([12.0, 12.0, 4.0, 0.5], [
            $context->size('lg'), $context->space('md'), $context->radius('md'), $context->border('thin'),
        ]);
        $this->assertSame(3.0, $context->space(3));
        $this->assertCount(6, $context->shadow('sm')->layers());
        $this->assertSame('subtle', $context->variant('table', 'striped')['altRowBg']);

        // Text is measured as its style writes it: "TOTAL", in bold, with
        // 0.4 point after each of its letters but the last.
        $this->assertEqualsWithDelta(
            StandardFonts::stringWidth('TOTAL', 'Helvetica-Bold', 7.5) + 4 * 0.4,
            $context->textWidth('Total', 'label'),
            1e-9,
        );
        $this->assertEqualsWithDelta(28.6, $context->lineHeight('h1'), 1e-9);
        $this->assertSame(['ADRESSE DE', 'LIVRAISON'], $context->wrap('Adresse de livraison', 'label', 60));
        $this->assertSame(['one', '', 'two'], $context->wrap("one\n\ntwo", 'body', 200));
        $this->assertEqualsWithDelta(2 * 7.5 * 1.45, $context->textHeight('Adresse de livraison', 'label', 60), 1e-9);

        // A font is registered when it is first asked for, to draw or to
        // measure: the bold face for the label, then the regular one for the body.
        $this->assertSame('F1', $context->fontName('label'));
        $this->assertSame('F2', $context->fontName('body'));
        $this->assertSame(['F1' => 'Helvetica-Bold', 'F2' => 'Helvetica'], $this->fonts($doc));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** The table of the tests: a header row and two rows of figures. */
    private function sales(): Table
    {
        $table = Table::create(36, 755)
            ->setColumnWidths(160, 70, 70)
            ->setHeaderRows(1)
            ->setTextAlign('right');
        foreach ([['Catégorie', 'T1', 'T2'], ['Logiciels', '120', '135'], ['Services', '84', '91']] as $row) {
            $row[0] = TableCell::make($row[0])->align('left');
            $table->addRow($row);
        }
        return $table;
    }

    /** The decoded content of a page of the document. */
    private function content(PdfDocument $doc, int $page = 0): string
    {
        return $this->contentOf($this->parsePdf($doc->toString()), $page);
    }

    private function contentOf(\Papier\Parser\PdfParser $parser, int $page): string
    {
        $content = $this->dig($parser, $parser->getPages()[$page], 'Contents');
        $this->assertNotNull($content, 'the page has no content');
        $content = $parser->resolve($content);
        $this->assertInstanceOf(PdfStream::class, $content);
        return $content->decode();
    }

    /**
     * The fonts of the document, as the file has them.
     *
     * @return array<string, string>  Resource name => base font.
     */
    private function fonts(PdfDocument $doc): array
    {
        return array_column($this->parsePdf($doc->toString())->getFonts(), 'baseFont', 'name');
    }

    /** The operator that selects a fill colour, as the library writes it. */
    private function fill(Color|string $colour): string
    {
        $cs = new ContentStream();
        (is_string($colour) ? Color::hex($colour) : $colour)->applyFill($cs);
        return trim($cs->getBuffer());
    }

    /** The operator that selects a stroke colour, as the library writes it. */
    private function stroke(Color|string $colour): string
    {
        $cs = new ContentStream();
        (is_string($colour) ? Color::hex($colour) : $colour)->applyStroke($cs);
        return trim($cs->getBuffer());
    }

    /** The operator that places a line of text, as the library writes it. */
    private function position(float $x, float $y): string
    {
        return trim((new ContentStream())->setTextPosition($x, $y)->getBuffer());
    }

    private function number(mixed $object): float
    {
        $this->assertTrue($object instanceof PdfInteger || $object instanceof PdfReal, 'expected a number');
        return (float) $object->getValue();
    }

    /**
     * A file without what differs between two documents that say the same:
     * the file identifier and the dates.
     */
    private function comparable(string $pdf): string
    {
        $pdf = $this->withoutFileId($pdf);
        $pdf = (string) preg_replace('/D:\d{14}[^)]*/', 'D:', $pdf);
        return (string) preg_replace('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})/', 'DATE', $pdf);
    }
}
