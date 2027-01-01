<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\AcroForm\{
    AcroForm, CheckBoxField, ComboBoxField, FormField, PushButtonField, RadioButtonField, TextField
};
use Papier\Elements\Color;
use Papier\Objects\{PdfArray, PdfDictionary, PdfInteger, PdfName, PdfReal, PdfStream, PdfString};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;
use Papier\Structure\PdfPage;
use Papier\Ui\Theme;

/**
 * A form field added to a page of a themed document takes from the theme
 * what it was not given itself: its background and the colour of its border
 * (`/MK`), the width and the style of that border (`/BS`), and the font, size
 * and colour of its text (`/DA`).  The appearance stream of the field is
 * drawn from those entries, so the field looks the part in a viewer.
 *
 * A push button reads the buttons of the theme, every other field its fields.
 */
final class ThemedFieldsTest extends TestCase
{
    use InspectsPdf;

    // The colours of the default theme, as a field dictionary has them.
    private const PRIMARY = [29 / 255, 78 / 255, 216 / 255];
    private const LINE    = [203 / 255, 213 / 255, 225 / 255];
    private const SUBTLE  = [241 / 255, 245 / 255, 249 / 255];
    private const WHITE   = [1.0, 1.0, 1.0];

    private PdfDocument $doc;
    private PdfPage $page;

    protected function setUp(): void
    {
        $this->doc  = PdfDocument::create()->theme(Theme::default());
        $this->page = $this->doc->addPage();
    }

    // ── What the theme gives ──────────────────────────────────────────────────

    public function testAFieldTakesItsLookFromTheTheme(): void
    {
        $this->place((new TextField('Email'))->setRect(200, 690, 523, 712));

        $parser = $this->parsePdf($this->doc->toString());
        $field  = $this->field($parser, 'Email');

        $this->assertEqualsWithDelta(self::WHITE, $this->numbers($parser, $this->dig($parser, $field, 'MK', 'BG')), 1e-6, 'the surface colour');
        $this->assertEqualsWithDelta(self::LINE, $this->numbers($parser, $this->dig($parser, $field, 'MK', 'BC')), 1e-6, 'the line colour');
        $this->assertSame(1.0, $this->number($this->dig($parser, $field, 'BS', 'W')), 'one point');
        $this->assertEquals(new PdfName('S'), $this->dig($parser, $field, 'BS', 'S'), 'a solid border');
        $this->assertSame('/F1 9 Tf 0.0588 0.0902 0.1647 rg', $this->stringOf($field->get('DA')), 'the small style, in the ink colour');

        // The font of the style is one of the document, and the form holds it
        // for the viewer that writes what the user types.
        $this->assertSame('Helvetica', $this->nameOf($this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font', 'F1', 'BaseFont')));
    }

    public function testAFieldIsDrawnWithTheLookOfTheTheme(): void
    {
        $this->place((new TextField('Email'))->setRect(200, 690, 523, 712))->setValue(PdfString::text('ada@example.org'));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'Email'))->decode();

        $this->assertStringContainsString("1 1 1 rg\n0.0 0.0 323.0 22.0 re\nf\n", $content, 'the background');
        $this->assertStringContainsString("0.7961 0.8353 0.8824 RG\n1.0 w\n0.5 0.5 322.0 21.0 re\nS\n", $content, 'the border');
        $this->assertStringContainsString("0.0588 0.0902 0.1647 rg\n/F1 9 Tf\n", $content, 'the text');
        $this->assertStringContainsString('(ada@example.org) Tj', $content);
    }

    public function testAViewerShowsTheFieldInTheColoursOfTheTheme(): void
    {
        $this->doc->theme(Theme::default()->field(background: '#ffcc00', border: '#0000ff', borderWidth: 2));
        $this->place((new TextField('Note'))->setRect(100, 700, 300, 740));

        $pixels = $this->renderedRegion($this->doc->toString(), 100, 700, 300, 740);

        $this->assertGreaterThan(0.75, $this->shareOfColour($pixels, [255, 204, 0]), 'the background, as poppler draws it');
        $this->assertGreaterThan(0.10, $this->shareOfColour($pixels, [0, 0, 255]), 'and the border');
    }

    public function testAFieldIsGivenTheVariantItNames(): void
    {
        $this->place((new TextField('Code'))->setRect(200, 656, 360, 678)->variant('underline'));

        $parser = $this->parsePdf($this->doc->toString());
        $field  = $this->field($parser, 'Code');

        $this->assertEqualsWithDelta(self::SUBTLE, $this->numbers($parser, $this->dig($parser, $field, 'MK', 'BG')), 1e-6);
        $this->assertEquals(new PdfName('U'), $this->dig($parser, $field, 'BS', 'S'), 'a line under the field');
        $this->assertSame(1.0, $this->number($this->dig($parser, $field, 'BS', 'W')), 'from the variant it extends');

        $content = $this->appearance($parser, $field)->decode();
        $this->assertStringContainsString("1.0 w\n0.0 0.5 m\n160.0 0.5 l\nS\n", $content, 'drawn as a line at the bottom');
    }

    /**
     * A viewer draws a field again once the user has typed in it, from the
     * entries of the field.  In the viewer of Chromium a border of 0.5 or
     * 0.75 point was gone after that, and one of 1.5 points came back one
     * point wide.  The themes that ship with the library therefore give
     * their fields a border of a whole number of points.
     */
    #[DataProvider('presets')]
    public function testAPresetGivesFieldsABorderThatAViewerKeeps(string $preset): void
    {
        $this->doc->theme(Theme::preset($preset));
        $fields = [
            $this->place((new TextField('Plain'))->setRect(200, 690, 523, 712)),
            $this->place((new TextField('Lined'))->setRect(200, 650, 523, 672)->variant('underline')),
            $this->place((new CheckBoxField('Box'))->setRect(200, 620, 214, 634)),
        ];

        foreach ($fields as $field) {
            $width = $this->live($field->getDictionary(), 'BS', 'W');
            $this->assertIsFloat($width);
            $this->assertGreaterThanOrEqual(1.0, $width);
            $this->assertSame(floor($width), $width, 'a whole number of points');
        }
    }

    /** @return array<string, array{string}> */
    public static function presets(): array
    {
        return ['default' => ['default'], 'slate' => ['slate'], 'editorial' => ['editorial']];
    }

    public function testAPushButtonTakesTheLookOfAButton(): void
    {
        $this->place((new PushButtonField('Send'))->setRect(200, 620, 280, 642)->setCaption('Send'));
        $this->place((new PushButtonField('Cancel'))->setRect(290, 620, 370, 642)->setCaption('Cancel')->variant('outline'));

        $parser = $this->parsePdf($this->doc->toString());
        $send   = $this->field($parser, 'Send');
        $cancel = $this->field($parser, 'Cancel');

        // Solid, the default: the primary colour under a white caption, in the bold face.
        $this->assertEqualsWithDelta(self::PRIMARY, $this->numbers($parser, $this->dig($parser, $send, 'MK', 'BG')), 1e-6);
        $this->assertNull($this->dig($parser, $send, 'MK', 'BC'), 'a solid button has no border');
        $this->assertSame('/F1 9 Tf 1 1 1 rg', $this->stringOf($send->get('DA')));
        $this->assertSame('Helvetica-Bold', $this->nameOf($this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font', 'F1', 'BaseFont')));
        $this->assertStringContainsString("1 1 1 rg\n/F1 9 Tf\n", $this->appearance($parser, $send)->decode());
        $this->assertStringContainsString('(Send) Tj', $this->appearance($parser, $send)->decode());

        // Outline: the colours the other way round, and a border.
        $this->assertEqualsWithDelta(self::WHITE, $this->numbers($parser, $this->dig($parser, $cancel, 'MK', 'BG')), 1e-6);
        $this->assertEqualsWithDelta(self::PRIMARY, $this->numbers($parser, $this->dig($parser, $cancel, 'MK', 'BC')), 1e-6);
        $this->assertSame('/F1 9 Tf 0.1137 0.3059 0.8471 rg', $this->stringOf($cancel->get('DA')));
    }

    public function testTheMarkOfACheckBoxAndOfARadioButtonTakesItsOwnColour(): void
    {
        $box = $this->place((new CheckBoxField('News'))->setRect(200, 590, 214, 604));
        $this->assertInstanceOf(CheckBoxField::class, $box);
        $box->check();

        $group = new RadioButtonField('Plan');
        $group->setSelected('pro');
        foreach (['basic' => 200, 'pro' => 260] as $value => $x) {
            $button = (new RadioButtonField($value))->setRect($x, 560, $x + 14, 574);
            $group->addKid($button);
            $this->page->addFormField($button);
        }
        $this->doc->form()->addField($group);

        $parser = $this->parsePdf($this->doc->toString());
        $news   = $this->field($parser, 'News');

        $this->assertSame('/F1 9 Tf 0.1137 0.3059 0.8471 rg', $this->stringOf($news->get('DA')), 'the colour the theme gives to check marks');
        $this->assertEqualsWithDelta(self::LINE, $this->numbers($parser, $this->dig($parser, $news, 'MK', 'BC')), 1e-6);
        $this->assertStringContainsString(
            "0.1137 0.3059 0.8471 RG\n",
            $this->appearance($parser, $news, 'Yes')->decode(),
            'the mark is stroked in that colour',
        );

        $pro = $this->dig($parser, $this->field($parser, 'Plan'), 'Kids', 1);
        $pro = $pro === null ? null : $parser->resolve($pro);
        $this->assertInstanceOf(PdfDictionary::class, $pro);
        $this->assertSame('/F1 9 Tf 0.1137 0.3059 0.8471 rg', $this->stringOf($pro->get('DA')));
        $this->assertStringContainsString(
            "0.1137 0.3059 0.8471 rg\n",
            $this->appearance($parser, $pro, 'pro')->decode(),
            'the dot is filled in that colour',
        );
    }

    public function testEveryKindOfFieldIsThemed(): void
    {
        $choice = (new ComboBoxField('Country'))->addOption('FR', 'France')->setRect(200, 500, 330, 520);
        $this->place($choice);

        $parser = $this->parsePdf($this->doc->toString());
        $field  = $this->field($parser, 'Country');

        $this->assertEqualsWithDelta(self::WHITE, $this->numbers($parser, $this->dig($parser, $field, 'MK', 'BG')), 1e-6);
        $this->assertSame('/F1 9 Tf 0.0588 0.0902 0.1647 rg', $this->stringOf($field->get('DA')));
    }

    // ── What the field was told ───────────────────────────────────────────────

    public function testWhatAFieldWasToldWinsOverTheTheme(): void
    {
        $font  = $this->doc->addFont('Courier');
        $field = (new TextField('Own'))
            ->setRect(200, 690, 523, 712)
            ->setBackgroundColor(Color::hex('#ffeecc'))
            ->setBorderStyle(2, 'D')
            ->setDefaultAppearance($font, 12);
        $this->place($field);

        $dict = $field->getDictionary();

        $this->assertEqualsWithDelta([1.0, 238 / 255, 204 / 255], $this->live($dict, 'MK', 'BG'), 1e-9, 'its own background');
        $this->assertEqualsWithDelta(self::LINE, $this->live($dict, 'MK', 'BC'), 1e-9, 'the border colour it did not give: from the theme');
        $this->assertSame(2.0, $this->live($dict, 'BS', 'W'));
        $this->assertEquals(new PdfName('D'), $this->live($dict, 'BS', 'S'));
        $this->assertSame("/$font 12 Tf 0 g", $this->stringOf($dict->get('DA')));
        $this->assertSame([$font => 'Courier'], $this->fonts(), 'and the theme registers no font for it');
    }

    public function testWhatAFieldIsToldOnceItIsPlacedWinsToo(): void
    {
        $field = $this->place((new TextField('Late'))->setRect(200, 690, 523, 712));
        $field->setBorderColor(0.0, 0.0, 0.0)->setBackgroundColor('subtle');

        $dict = $field->getDictionary();
        $this->assertSame([0.0, 0.0, 0.0], $this->live($dict, 'MK', 'BC'));
        $this->assertEqualsWithDelta(self::SUBTLE, $this->live($dict, 'MK', 'BG'), 1e-9, 'a colour of the theme, by its name');

        // Another variant replaces what the theme wrote, and nothing else.
        $field->variant('underline');
        $this->assertSame([0.0, 0.0, 0.0], $this->live($dict, 'MK', 'BC'));
        $this->assertEqualsWithDelta(self::SUBTLE, $this->live($dict, 'MK', 'BG'), 1e-9);
        $this->assertEquals(new PdfName('U'), $this->live($dict, 'BS', 'S'));
    }

    public function testAVariantNamedOnceTheFieldIsPlacedReplacesWhatTheThemeWrote(): void
    {
        $this->doc->theme(Theme::default()->field('bare', text: 'code'));
        $field = $this->place((new TextField('Changing'))->setRect(200, 690, 523, 712));
        $dict  = $field->getDictionary();

        $this->assertEqualsWithDelta(self::WHITE, $this->live($dict, 'MK', 'BG'), 1e-9);
        $this->assertEquals(new PdfName('S'), $this->live($dict, 'BS', 'S'));

        $field->variant('underline');
        $this->assertEqualsWithDelta(self::SUBTLE, $this->live($dict, 'MK', 'BG'), 1e-9);
        $this->assertEquals(new PdfName('U'), $this->live($dict, 'BS', 'S'));

        // A variant that says nothing of colours or borders leaves none behind.
        $field->variant('bare');
        $this->assertFalse($dict->has('MK'), 'what the theme wrote is taken away');
        $this->assertFalse($dict->has('BS'));
        $this->assertSame('/F2 9 Tf 0.0588 0.0902 0.1647 rg', $this->stringOf($dict->get('DA')), 'the code style: Courier');
        $this->assertSame(['F1' => 'Helvetica', 'F2' => 'Courier'], $this->fonts());
    }

    public function testAColourOfAFieldMayBeANameOrAHexString(): void
    {
        $early = (new TextField('Early'))->setRect(200, 690, 523, 712)->setBackgroundColor('subtle')->setBorderColor('#ff0000');
        $this->assertNull($early->getDictionary()->get('MK')?->get('BG'), 'a name waits for the theme of the page');
        $this->assertSame([1.0, 0.0, 0.0], $this->live($early->getDictionary(), 'MK', 'BC'), 'a hex string does not');

        $this->place($early);
        $this->assertEqualsWithDelta(self::SUBTLE, $this->live($early->getDictionary(), 'MK', 'BG'), 1e-9);
        $this->assertSame([1.0, 0.0, 0.0], $this->live($early->getDictionary(), 'MK', 'BC'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown colour "sutble". Did you mean "subtle"?');
        $early->setBackgroundColor('sutble');
    }

    public function testAnUnknownVariantIsRefused(): void
    {
        $field = (new TextField('Code'))->setRect(200, 656, 360, 678)->variant('underlined');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown field variant "underlined". Did you mean "underline"?');
        $this->place($field);
    }

    // ── Without a theme ───────────────────────────────────────────────────────

    public function testWithoutAThemeAFieldIsLeftAsItIs(): void
    {
        foreach ([PdfDocument::create(), PdfDocument::create()->theme(Theme::create())] as $doc) {
            $field = (new TextField('Plain'))->setRect(200, 690, 523, 712)->setBackgroundColor('#ffcc00');
            $doc->form()->addField($field);
            $doc->addPage()->addFormField($field);

            $dict = $field->getDictionary();
            $this->assertSame(['BG'], array_keys($this->entries($dict->get('MK'))), 'nothing but what it was given');
            $this->assertFalse($dict->has('BS'));
            $this->assertFalse($dict->has('DA'));
        }
    }

    /**
     * @param \Closure(FormField): mixed $name
     */
    #[DataProvider('namesOfATheme')]
    public function testANameNeedsAThemeWhenTheFieldIsPlaced(\Closure $name, string $message): void
    {
        $page  = PdfDocument::create()->addPage();
        $field = (new TextField('Plain'))->setRect(200, 690, 523, 712);
        $name($field);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $page->addFormField($field);
    }

    /**
     * @param \Closure(FormField): mixed $name
     */
    #[DataProvider('namesOfATheme')]
    public function testANameNeedsAThemeOnceTheFieldIsPlaced(\Closure $name, string $message): void
    {
        $field = (new TextField('Plain'))->setRect(200, 690, 523, 712);
        PdfDocument::create()->addPage()->addFormField($field);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $name($field);
    }

    /** @return array<string, array{0: \Closure(FormField): mixed, 1: string}> */
    public static function namesOfATheme(): array
    {
        return [
            'a variant' => [
                static fn (FormField $field) => $field->variant('underline'),
                'The field variant "underline" is a name of a theme, and the page has none.',
            ],
            'a background by its name' => [
                static fn (FormField $field) => $field->setBackgroundColor('subtle'),
                'The colour "subtle" is a name of a theme, and the page has none.',
            ],
            'a border by its name' => [
                static fn (FormField $field) => $field->setBorderColor('line'),
                'The colour "line" is a name of a theme, and the page has none.',
            ],
        ];
    }

    public function testAButtonVariantIsNamedAsSuchWhenThereIsNoTheme(): void
    {
        $button = (new PushButtonField('Send'))->setRect(200, 620, 280, 642)->variant('outline');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The button variant "outline" is a name of a theme, and the page has none.');
        PdfDocument::create()->addPage()->addFormField($button);
    }

    public function testTheThemeInForceWhenAFieldIsPlacedIsTheOneItTakes(): void
    {
        $first = $this->place((new TextField('First'))->setRect(200, 690, 523, 712));

        $this->doc->theme(Theme::preset('editorial'));
        $second = $this->place((new TextField('Second'))->setRect(200, 650, 523, 672));

        $this->assertEqualsWithDelta(self::LINE, $this->live($first->getDictionary(), 'MK', 'BC'), 1e-9, 'the default theme');
        $this->assertEqualsWithDelta(
            [168 / 255, 162 / 255, 158 / 255],
            $this->live($second->getDictionary(), 'MK', 'BC'),
            1e-9,
            'the line colour of the theme that followed',
        );
        $this->assertSame(['F1' => 'Helvetica', 'F2' => 'Times-Roman'], $this->fonts());
    }

    // ── The form of the document ──────────────────────────────────────────────

    public function testTheFormOfADocumentIsCreatedOnce(): void
    {
        $doc  = PdfDocument::create();
        $form = $doc->form();

        $this->assertSame($form, $doc->form());

        $doc->addPage();
        $parser = $this->parsePdf($doc->toString());
        $this->assertNotNull($this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields'), 'the form is attached to the document');

        $own = new AcroForm();
        $doc = PdfDocument::create()->setAcroForm($own);
        $this->assertSame($own, $doc->form(), 'the form the document was given is the one it has');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Add a field to the form and to the page of the test.
     *
     * @template T of FormField
     * @param T $field
     * @return T
     */
    private function place(FormField $field): FormField
    {
        $this->doc->form()->addField($field);
        $this->page->addFormField($field);
        return $field;
    }

    /** The field of that name, as the file has it. */
    private function field(PdfParser $parser, string $name): PdfDictionary
    {
        $fields = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields');
        $this->assertInstanceOf(PdfArray::class, $fields);
        foreach ($fields->getItems() as $reference) {
            $field = $parser->resolve($reference);
            if ($field instanceof PdfDictionary && $field->get('T') instanceof PdfString
                && $this->textOf($field->get('T')) === $name
            ) {
                return $field;
            }
        }
        $this->fail("the form has no field named $name");
    }

    /** The normal appearance of a widget: the stream itself, or the one of a state. */
    private function appearance(PdfParser $parser, PdfDictionary $widget, ?string $state = null): PdfStream
    {
        $stored = $state === null
            ? $this->dig($parser, $widget, 'AP', 'N')
            : $this->dig($parser, $widget, 'AP', 'N', $state);
        $this->assertNotNull($stored, 'the widget has no such appearance');
        $stream = $parser->resolve($stored);
        $this->assertInstanceOf(PdfStream::class, $stream);
        return $stream;
    }

    /**
     * An entry of a field that has not been written yet: a number, a list of
     * numbers, or the object itself.
     */
    private function live(PdfDictionary $dict, string ...$path): mixed
    {
        $current = $dict;
        foreach ($path as $key) {
            $this->assertInstanceOf(PdfDictionary::class, $current, "no dictionary to read /$key from");
            $current = $current->get($key);
        }
        if ($current instanceof PdfArray) {
            return array_map(fn (mixed $item): float => $this->number($item), $current->getItems());
        }
        return ($current instanceof PdfInteger || $current instanceof PdfReal) ? (float) $current->getValue() : $current;
    }

    /** @return array<string, mixed> */
    private function entries(mixed $dict): array
    {
        $this->assertInstanceOf(PdfDictionary::class, $dict);
        return $dict->getEntries();
    }

    /** @return float[] */
    private function numbers(PdfParser $parser, mixed $array): array
    {
        $array = $array === null ? null : $parser->resolve($array);
        $this->assertInstanceOf(PdfArray::class, $array);
        return array_map(fn (mixed $item): float => $this->number($item), $array->getItems());
    }

    private function number(mixed $object): float
    {
        $this->assertTrue($object instanceof PdfInteger || $object instanceof PdfReal, 'expected a number');
        return (float) $object->getValue();
    }

    private function stringOf(mixed $string): string
    {
        $this->assertInstanceOf(PdfString::class, $string);
        return $string->getValue();
    }

    private function nameOf(mixed $name): string
    {
        $this->assertInstanceOf(PdfName::class, $name);
        return $name->getValue();
    }

    /**
     * The fonts of the document of the test, as the file has them.
     *
     * @return array<string, string>  Resource name => base font.
     */
    private function fonts(): array
    {
        return array_column($this->parsePdf($this->doc->toString())->getFonts(), 'baseFont', 'name');
    }
}
