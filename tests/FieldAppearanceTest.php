<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\AcroForm\{
    AcroForm, CheckBoxField, ComboBoxField, FormField, ListBoxField, PushButtonField, RadioButtonField,
    SignatureField, TextField
};
use Papier\Encryption\{EncryptionAlgorithm, StandardSecurityHandler};
use Papier\Font\StandardFonts;
use Papier\Objects\{
    PdfArray, PdfDictionary, PdfIndirectReference, PdfInteger, PdfName, PdfReal, PdfStream, PdfString
};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;
use Papier\Structure\PdfPage;

/**
 * A form field is written with an appearance stream (ISO 32000-1 §12.5.5):
 * the drawing a viewer shows for it.  The stream is built from what the field
 * says — rectangle, border, background, value, default appearance — so that
 * a viewer has nothing to make up.
 */
final class FieldAppearanceTest extends TestCase
{
    use InspectsPdf;

    private const FONT = __DIR__ . '/../examples/Lato-Regular.ttf';

    private PdfDocument $doc;
    private PdfPage $page;
    private AcroForm $form;
    /** Resource name of the document's Helvetica. */
    private string $font;

    protected function setUp(): void
    {
        $this->doc  = PdfDocument::create();
        $this->font = $this->doc->addFont('Helvetica');
        $this->page = $this->doc->addPage();
        $this->form = new AcroForm();
        $this->doc->setAcroForm($this->form);
    }

    // ── Text fields ───────────────────────────────────────────────────────────

    public function testATextFieldIsDrawnWithItsValueItsBorderAndItsBackground(): void
    {
        $this->place((new TextField('name'))
            ->setRect(72, 700, 272, 718)
            ->setDefaultAppearance($this->font, 12)
            ->setBorderColor(0.2, 0.2, 0.2)
            ->setBackgroundColor(0.9, 0.95, 1.0))
            ->setValue(PdfString::text('Hello'));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->field($parser, 'name'));
        $dict   = $stream->getDictionary();

        $this->assertEquals(new PdfName('XObject'), $dict->get('Type'));
        $this->assertEquals(new PdfName('Form'), $dict->get('Subtype'));
        $this->assertSame([0.0, 0.0, 200.0, 18.0], $this->numbers($parser, $dict->get('BBox')));
        $this->assertEquals(new PdfName('FlateDecode'), $dict->get('Filter'), 'the stream is compressed');

        $content = $stream->decode();
        $this->assertStringContainsString('(Hello) Tj', $content);
        $this->assertStringContainsString("/{$this->font} 12 Tf", $content);
        $this->assertMatchesRegularExpression('~/Tx BMC.*\(Hello\) Tj.*EMC~s', $content, 'the value is marked as variable text');
        $this->assertMatchesRegularExpression('~0\.9 0\.95 1 rg\n[\d. ]+ re\nf\n~', $content, 'background');
        $this->assertMatchesRegularExpression('~0\.2 0\.2 0\.2 RG\n1\.0 w\n[\d. ]+ re\nS\n~', $content, 'border');

        // The text is written with the document's own font, not with a copy of it.
        $pageFont = $this->dig($parser, $parser->getCatalog(), 'Pages', 'Kids', 0, 'Resources', 'Font', $this->font);
        $this->assertInstanceOf(PdfIndirectReference::class, $pageFont);
        $this->assertReferenceTo(
            $pageFont->getObjectNumber(),
            $this->dig($parser, $dict, 'Resources', 'Font', $this->font),
            'the font of the appearance',
        );
    }

    public function testAFieldWithoutAValueHasAnAppearanceToo(): void
    {
        $this->place((new TextField('empty'))->setRect(72, 700, 272, 718)->setDefaultAppearance($this->font, 12));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'empty'))->decode();

        $this->assertStringContainsString('/Tx BMC', $content);
        $this->assertStringNotContainsString('Tj', $content);
    }

    public function testTheTextColourAndTheSizeComeFromTheDefaultAppearance(): void
    {
        $this->place((new TextField('blue'))
            ->setRect(72, 700, 272, 718)
            ->setDefaultAppearance($this->font, 9.5, 0.1, 0.1, 0.5))
            ->setValue(PdfString::text('Blue'));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'blue'))->decode();

        $this->assertMatchesRegularExpression(
            "~BT\n0\\.1 0\\.1 0\\.5 rg\n/{$this->font} 9\\.5 Tf\n~",
            $content,
        );
    }

    public function testAFontSizeOfZeroFitsTheTextToTheField(): void
    {
        $text = 'A value that is much too long for a field this narrow';
        $this->place((new TextField('auto'))
            ->setRect(72, 700, 172, 720)
            ->setDefaultAppearance($this->font, 0))
            ->setValue(PdfString::text($text));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'auto'))->decode();

        $this->assertSame(1, preg_match("~/{$this->font} ([\\d.]+) Tf~", $content, $m));
        $size = (float) $m[1];
        $this->assertGreaterThan(0.0, $size);
        $this->assertLessThanOrEqual(20.0, $size);
        $this->assertLessThanOrEqual(
            100.0 + 0.01,
            StandardFonts::stringWidth($text, 'Helvetica', $size) + 4.0,
            'the text and its padding fit the width of the field',
        );
    }

    /** @return iterable<string, array{0: int, 1: \Closure(float, float): float}> */
    public static function quaddings(): iterable
    {
        // Left edge of a text of a given width in a field 200 wide, without border: padding 2.
        yield 'left'     => [0, static fn(float $fieldWidth, float $textWidth): float => 2.0];
        yield 'centred'  => [1, static fn(float $fieldWidth, float $textWidth): float => ($fieldWidth - $textWidth) / 2];
        yield 'right'    => [2, static fn(float $fieldWidth, float $textWidth): float => $fieldWidth - 2.0 - $textWidth];
    }

    /** @param \Closure(float, float): float $expected */
    #[DataProvider('quaddings')]
    public function testTheTextIsAlignedAsTheQuaddingSays(int $quadding, \Closure $expected): void
    {
        $field = $this->place((new TextField('aligned'))
            ->setRect(72, 700, 272, 718)
            ->setDefaultAppearance($this->font, 12));
        $field->setValue(PdfString::text('Aligned'));
        $field->getDictionary()->set('Q', new PdfInteger($quadding));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'aligned'))->decode();

        $this->assertSame(1, preg_match('~([\d.]+) ([\d.]+) Td\n\(Aligned\) Tj~', $content, $m), $content);
        $width = StandardFonts::stringWidth('Aligned', 'Helvetica', 12);
        $this->assertEqualsWithDelta($expected(200.0, $width), (float) $m[1], 0.01);
    }

    public function testTheQuaddingOfTheFormAppliesToAFieldThatHasNone(): void
    {
        $this->form->setQuadding(2);
        $this->place((new TextField('inherits'))
            ->setRect(72, 700, 272, 718)
            ->setDefaultAppearance($this->font, 12))
            ->setValue(PdfString::text('Right'));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'inherits'))->decode();

        $this->assertSame(1, preg_match('~([\d.]+) ([\d.]+) Td\n\(Right\) Tj~', $content, $m), $content);
        $this->assertEqualsWithDelta(
            198.0 - StandardFonts::stringWidth('Right', 'Helvetica', 12),
            (float) $m[1],
            0.01,
        );
    }

    public function testTheDefaultAppearanceOfTheFormAppliesToAFieldThatHasNone(): void
    {
        $this->form->setDefaultAppearance($this->font, 10);
        $this->place((new TextField('plain'))->setRect(72, 700, 272, 718))
            ->setValue(PdfString::text('From the form'));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'plain'))->decode();

        $this->assertStringContainsString("/{$this->font} 10 Tf", $content);
        $this->assertStringContainsString('(From the form) Tj', $content);
    }

    /**
     * Apple's PDFKit draws a text or a choice field itself, and only with the
     * default appearance and the quadding the field carries: a field that
     * takes them from the form was shown in another size, and unaligned.
     */
    public function testWhatAFieldInheritsFromTheFormIsWrittenOnIt(): void
    {
        $this->form->setDefaultAppearance($this->font, 10)->setQuadding(2);
        $plain = $this->place((new TextField('plain'))->setRect(72, 700, 272, 718));
        $own   = $this->place((new TextField('own'))->setRect(72, 670, 272, 688)->setDefaultAppearance($this->font, 14));
        $own->getDictionary()->set('Q', new PdfInteger(1));

        $parser = $this->parsePdf($this->doc->toString());

        $written = $this->field($parser, 'plain');
        $this->assertSame("/{$this->font} 10 Tf 0 g", $this->textOf($written->get('DA')));
        $this->assertEquals(new PdfInteger(2), $written->get('Q'));
        // What a field says itself is left alone…
        $written = $this->field($parser, 'own');
        $this->assertSame("/{$this->font} 14 Tf 0 g", $this->textOf($written->get('DA')));
        $this->assertEquals(new PdfInteger(1), $written->get('Q'));
        // …and so is the object the caller built.
        $this->assertNull($plain->getDictionary()->get('DA'));
        $this->assertNull($plain->getDictionary()->get('Q'));

        // A caller who writes the form as it is gets it as it is.
        $this->doc->generateAppearances(false);
        $parser = $this->parsePdf($this->doc->toString());
        $this->assertNull($this->field($parser, 'plain')->get('DA'));
        $this->assertNull($this->field($parser, 'plain')->get('Q'));
    }

    public function testMultilineTextIsBrokenIntoLinesThatFitTheField(): void
    {
        $text = "First line\nA second line that is long enough to need breaking between two of its words.";
        $this->place((new TextField('notes'))
            ->setRect(72, 600, 272, 680)
            ->setDefaultAppearance($this->font, 10)
            ->setMultiline())
            ->setValue(PdfString::text($text));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'notes'))->decode();

        $this->assertGreaterThanOrEqual(
            3,
            preg_match_all('~1\.0 0\.0 0\.0 1\.0 ([\d.]+) ([\d.]+) Tm\n\((.*?)\) Tj~', $content, $lines, PREG_SET_ORDER),
            $content,
        );
        $this->assertSame('First line', $lines[0][3], 'a line break in the value ends a line');

        $previous = null;
        $joined   = [];
        foreach ($lines as [, , $y, $line]) {
            $this->assertLessThanOrEqual(196.0 + 0.01, StandardFonts::stringWidth($line, 'Helvetica', 10), "line: $line");
            if ($previous !== null) {
                $this->assertEqualsWithDelta(11.5, $previous - (float) $y, 0.01, 'distance between two baselines');
            }
            $previous = (float) $y;
            $joined[] = $line;
        }
        $this->assertLessThan(80.0, (float) $lines[0][2], 'the first line is inside the field');
        $this->assertSame(str_replace("\n", ' ', $text), implode(' ', $joined), 'no word is lost');
    }

    public function testACombFieldPutsEachCharacterInACellOfItsOwn(): void
    {
        $field = $this->place((new TextField('code'))
            ->setRect(72, 700, 232, 718)
            ->setDefaultAppearance($this->font, 12)
            ->setMaxLength(8));
        $field->setFlags(TextField::FLAG_COMB)->setValue(PdfString::text('AB1'));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'code'))->decode();

        $this->assertSame(
            3,
            preg_match_all('~1\.0 0\.0 0\.0 1\.0 ([\d.]+) [\d.]+ Tm\n\((.)\) Tj~', $content, $cells, PREG_SET_ORDER),
            $content,
        );
        // Eight cells of 20 points: each character is centred in its cell.
        foreach ($cells as $index => [, $x, $character]) {
            $this->assertSame('AB1'[$index], $character);
            $this->assertEqualsWithDelta(
                20.0 * ($index + 0.5) - StandardFonts::stringWidth($character, 'Helvetica', 12) / 2,
                (float) $x,
                0.01,
                "position of $character",
            );
        }
    }

    public function testAPasswordIsNotWrittenInTheAppearance(): void
    {
        $this->place((new TextField('password'))
            ->setRect(72, 700, 272, 718)
            ->setDefaultAppearance($this->font, 12)
            ->setPassword())
            ->setValue(PdfString::text('s3cret'));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'password'))->decode();

        $this->assertStringContainsString('(******) Tj', $content);
        $this->assertStringNotContainsString('s3cret', $content);
    }

    // ── Borders ───────────────────────────────────────────────────────────────

    public function testTheBorderHasTheWidthAndTheStyleOfTheField(): void
    {
        $this->place((new TextField('dashed'))->setRect(72, 700, 272, 718)
            ->setBorderColor(0.0, 0.0, 0.0)->setBorderStyle(2.0, 'D', [4, 2]));
        $this->place((new TextField('underlined'))->setRect(72, 670, 272, 688)
            ->setBorderColor(0.0, 0.0, 0.0)->setBorderStyle(1.5, 'U'));
        $this->place((new TextField('none'))->setRect(72, 640, 272, 658)
            ->setBorderColor(0.0, 0.0, 0.0)->setBorderStyle(0.0));
        $this->place((new TextField('colourless'))->setRect(72, 610, 272, 628));

        $parser = $this->parsePdf($this->doc->toString());

        $dashed = $this->appearance($parser, $this->field($parser, 'dashed'))->decode();
        $this->assertMatchesRegularExpression('~2\.0 w\n\[4\.0 2\.0\] 0(\.0)? d\n1\.0 1\.0 198\.0 16\.0 re\nS\n~', $dashed);

        $underlined = $this->appearance($parser, $this->field($parser, 'underlined'))->decode();
        $this->assertMatchesRegularExpression('~1\.5 w\n0\.0 0\.75 m\n200\.0 0\.75 l\nS\n~', $underlined);

        foreach (['none', 'colourless'] as $name) {
            $content = $this->appearance($parser, $this->field($parser, $name))->decode();
            $this->assertStringNotContainsString('S', str_replace('BMC', '', $content), "field $name has no border");
        }
    }

    // ── Check boxes and radio buttons ─────────────────────────────────────────

    public function testACheckBoxHasAnAppearanceForEachOfItsStates(): void
    {
        $this->place((new CheckBoxField('off'))->setRect(72, 700, 86, 714));
        $this->place((new CheckBoxField('on'))->setRect(100, 700, 114, 714))->check();
        $this->place((new CheckBoxField('news', 'news', 'subscribed'))->setRect(128, 700, 142, 714))->check();

        $parser = $this->parsePdf($this->doc->toString());

        foreach (['off' => ['Yes', 'Off'], 'on' => ['Yes', 'Yes'], 'news' => ['subscribed', 'subscribed']] as $name => [$state, $shown]) {
            $field  = $this->field($parser, $name);
            $states = $this->dig($parser, $field, 'AP', 'N');
            $this->assertInstanceOf(PdfDictionary::class, $states);
            $this->assertEqualsCanonicalizing(['Off', $state], array_map('strval', array_keys($states->getEntries())));
            $this->assertEquals(new PdfName($shown), $field->get('AS'), "/AS of $name");

            $on  = $this->appearance($parser, $field, $state)->decode();
            $off = $this->appearance($parser, $field, 'Off')->decode();
            $this->assertMatchesRegularExpression('~ m\n[\d. ]+ l\n[\d. ]+ l\nS\n~', $on, 'the "on" appearance has the mark');
            $this->assertStringNotContainsString(' l', $off, 'the "off" appearance has no mark');
        }
    }

    public function testTheMarkOfACheckBoxHasTheColourOfTheDefaultAppearance(): void
    {
        $this->place((new CheckBoxField('green'))->setRect(72, 700, 86, 714)
            ->setDefaultAppearance($this->font, 0, 0.0, 0.5, 0.0))->check();

        $parser = $this->parsePdf($this->doc->toString());
        $on     = $this->appearance($parser, $this->field($parser, 'green'), 'Yes')->decode();

        $this->assertStringContainsString("0 0.5 0 RG\n", $on);
    }

    public function testACheckedBoxAndASelectedRadioButtonShowTheirMarkInAViewer(): void
    {
        $this->place((new CheckBoxField('off'))->setRect(72, 700, 86, 714));
        $this->place((new CheckBoxField('on'))->setRect(100, 700, 114, 714))->check();

        $group = new RadioButtonField('size');
        foreach (['small' => 72, 'large' => 100] as $value => $x) {
            $button = (new RadioButtonField($value))->setRect($x, 660, $x + 14, 674);
            $group->addKid($button);
            $this->page->addFormField($button);
        }
        $group->setSelected('large');
        $this->form->addField($group);
        $pdf = $this->doc->toString();

        $dark = [0, 0, 0];
        // Inside the box, clear of its border: where the mark is.
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($pdf, 74.5, 702.5, 83.5, 711.5), $dark), 'unchecked box');
        $this->assertGreaterThan(0.03, $this->shareOfColour($this->renderedRegion($pdf, 102.5, 702.5, 111.5, 711.5), $dark), 'checked box');
        // The dot of a radio button is at its centre.
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($pdf, 77, 665, 81, 669), $dark), 'button that is off');
        $this->assertSame(1.0, $this->shareOfColour($this->renderedRegion($pdf, 105, 665, 109, 669), $dark), 'selected button');
    }

    /**
     * A check box that says nothing of how it looks — no border colour, no
     * background — would be a mark that comes from nowhere when it is on, and
     * nothing a reader can see when it is off.  Apple's PDFKit draws a box of
     * its own for such a widget as long as the file holds no appearance for
     * it: an appearance with the mark alone took that box away.
     */
    public function testACheckBoxOrARadioButtonIsNeverLeftWithoutABox(): void
    {
        $bare = $this->place((new CheckBoxField('bare'))->setRect(72, 700, 86, 714));
        $this->place((new CheckBoxField('thick'))->setRect(100, 700, 114, 714)->setBorderStyle(2));
        $group  = new RadioButtonField('size');
        $button = (new RadioButtonField('small'))->setRect(72, 660, 86, 674);
        $group->addKid($button);
        $this->page->addFormField($button);
        $this->form->addField($group);

        $pdf    = $this->doc->toString();
        $parser = $this->parsePdf($pdf);

        // A black line, one point wide — the width a border has when nothing says it.
        $box = "q\n0 G\n1.0 w\n0.5 0.5 13.0 13.0 re\nS\nQ";
        $this->assertSame($box, trim($this->appearance($parser, $this->field($parser, 'bare'), 'Off')->decode()));
        $this->assertStringStartsWith($box . "\n", $this->appearance($parser, $this->field($parser, 'bare'), 'Yes')->decode());
        // The width of the border is the one the field gave.
        $this->assertSame(
            "q\n0 G\n2.0 w\n1.0 1.0 12.0 12.0 re\nS\nQ",
            trim($this->appearance($parser, $this->field($parser, 'thick'), 'Off')->decode()),
        );
        // A radio button gets a circle.
        $radio = $parser->resolve($this->dig($parser, $this->field($parser, 'size'), 'Kids', 0));
        $this->assertInstanceOf(PdfDictionary::class, $radio);
        $this->assertMatchesRegularExpression(
            '~^q\n0 G\n1\.0 w\n13\.5 7\.0 m\n(?:[\d. ]+ c\n){4}h\nS\nQ$~',
            trim($this->appearance($parser, $radio, 'Off')->decode()),
        );

        // The field is left as it was built: the box is in the drawing only.
        $this->assertNull($bare->getDictionary()->get('MK'));
        $this->assertNull($this->field($parser, 'bare')->get('MK'));

        // What a viewer shows of a box that is off: its left side.
        $this->assertGreaterThan(
            0.9,
            $this->shareOfColour($this->renderedRegion($pdf, 72.25, 702, 72.75, 712), [0, 0, 0], 90),
            'the unchecked box shows in a viewer',
        );
    }

    /** What the field says about its box is what is drawn — "none" included. */
    public function testACheckBoxThatSaysHowItLooksIsDrawnAsItSays(): void
    {
        $this->place((new CheckBoxField('none'))->setRect(72, 700, 86, 714)->setBorderStyle(0));
        $this->place((new CheckBoxField('filled'))->setRect(100, 700, 114, 714)->setBackgroundColor(1.0, 1.0, 0.8));
        $this->place((new CheckBoxField('grey'))->setRect(128, 700, 142, 714)->setBorderColor(0.4, 0.4, 0.4));
        $clear = $this->place((new CheckBoxField('clear'))->setRect(156, 700, 170, 714));
        $mk    = new PdfDictionary();
        $mk->set('BC', new PdfArray());   // an empty array: a transparent border
        $clear->getDictionary()->set('MK', $mk);

        $parser = $this->parsePdf($this->doc->toString());
        $off    = fn(string $name): string => trim($this->appearance($parser, $this->field($parser, $name), 'Off')->decode());

        $this->assertSame('', $off('none'), 'a border of width 0 is no box');
        $this->assertSame('', $off('clear'), 'a transparent border is no box');
        $this->assertStringContainsString("1 1 0.8 rg\n", $off('filled'));
        $this->assertStringNotContainsString("S\n", $off('filled') . "\n", 'a background is enough to be seen: no border is added');
        $this->assertStringContainsString("0.4 0.4 0.4 RG\n", $off('grey'));
        $this->assertStringNotContainsString("0 G\n", $off('grey'));
    }

    // ── Choice fields ─────────────────────────────────────────────────────────

    public function testAComboBoxShowsTheLabelOfItsValue(): void
    {
        $country = $this->place((new ComboBoxField('country'))
            ->setRect(72, 700, 272, 718)->setDefaultAppearance($this->font, 11));
        $country->addOption('FR', 'France')->addOption('DE', 'Germany')->setValue(PdfString::text('DE'));

        $typed = $this->place((new ComboBoxField('typed'))
            ->setRect(72, 670, 272, 688)->setDefaultAppearance($this->font, 11));
        $typed->addOption('FR', 'France')->setValue(PdfString::text('Somewhere else'));

        $parser = $this->parsePdf($this->doc->toString());

        $content = $this->appearance($parser, $this->field($parser, 'country'))->decode();
        $this->assertStringContainsString('(Germany) Tj', $content);
        $this->assertStringNotContainsString('France', $content);

        $this->assertStringContainsString(
            '(Somewhere else) Tj',
            $this->appearance($parser, $this->field($parser, 'typed'))->decode(),
            'a value that is not an option is shown as it is',
        );
    }

    public function testAListBoxShowsItsOptionsAndHighlightsTheSelectedOne(): void
    {
        $list = $this->place((new ListBoxField('language'))
            ->setRect(72, 600, 272, 660)->setDefaultAppearance($this->font, 10));
        $list->addOption('en', 'English')->addOption('fr', 'French')->addOption('de', 'German')
             ->setValue(PdfString::text('fr'));

        $plain = $this->place((new ListBoxField('unselected'))
            ->setRect(72, 500, 272, 560)->setDefaultAppearance($this->font, 10));
        $plain->addOption('en', 'English')->addOption('fr', 'French');

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'language'))->decode();

        foreach (['English', 'French', 'German'] as $label) {
            $this->assertStringContainsString("($label) Tj", $content);
        }
        // One highlighted row, one line high (11.5), under the first row: from 36 to 47.5 of a box 60 high.
        $this->assertSame(1, preg_match_all('~0\.6 0\.757 0\.855 rg\n1\.0 ([\d.]+) 198\.0 11\.5 re\nf\n~', $content, $m), $content);
        $this->assertEqualsWithDelta(36.0, (float) $m[1][0], 0.01);

        $this->assertStringNotContainsString(
            '0.6 0.757 0.855 rg',
            $this->appearance($parser, $this->field($parser, 'unselected'))->decode(),
        );
    }

    // ── Push buttons and signature fields ─────────────────────────────────────

    public function testAPushButtonIsDrawnWithItsCaption(): void
    {
        $this->place((new PushButtonField('send'))
            ->setRect(72, 700, 172, 724)
            ->setDefaultAppearance($this->font, 12, 1.0, 1.0, 1.0)
            ->setBackgroundColor(0.2, 0.5, 0.9)
            ->setCaption('Send'));

        $parser = $this->parsePdf($this->doc->toString());
        $field  = $this->field($parser, 'send');
        $this->assertSame('Send', $this->textOf($this->dig($parser, $field, 'MK', 'CA')));

        $content = $this->appearance($parser, $field)->decode();
        $this->assertMatchesRegularExpression('~0\.2 0\.5 0\.9 rg\n[\d. ]+ re\nf\n~', $content, 'face of the button');
        $this->assertSame(1, preg_match('~([\d.]+) ([\d.]+) Td\n\(Send\) Tj~', $content, $m), $content);
        $this->assertEqualsWithDelta(
            (100.0 - StandardFonts::stringWidth('Send', 'Helvetica', 12)) / 2,
            (float) $m[1],
            0.01,
            'the caption is centred',
        );
        $this->assertStringNotContainsString('BMC', $content, 'a caption is not a value a viewer replaces');
    }

    public function testAnEmptySignatureFieldIsDrawnAsItsBox(): void
    {
        $this->place((new SignatureField('signature'))
            ->setRect(72, 600, 272, 660)->setBorderColor(0.0, 0.0, 0.0));

        $parser  = $this->parsePdf($this->doc->toString());
        $content = $this->appearance($parser, $this->field($parser, 'signature'))->decode();

        $this->assertMatchesRegularExpression('~0 0 0 RG\n1\.0 w\n[\d. ]+ re\nS\n~', $content);
        $this->assertStringNotContainsString('Tj', $content);
    }

    // ── Fonts ─────────────────────────────────────────────────────────────────

    public function testTheResourcesOfTheFormHoldTheFontsOfItsFields(): void
    {
        $bold = $this->doc->addFont('Helvetica-Bold');
        // The form is given an empty font dictionary, as the documentation has long shown.
        $resources = new PdfDictionary();
        $resources->set('Font', new PdfDictionary());
        $this->form->setDefaultResources($resources);
        $this->form->setDefaultAppearance($this->font, 10);
        $this->place((new TextField('title'))->setRect(72, 700, 272, 718)->setDefaultAppearance($bold, 12));

        foreach ([true, false] as $appearances) {
            $this->doc->generateAppearances($appearances);
            $parser = $this->parsePdf($this->doc->toString());
            $fonts  = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font');
            $this->assertInstanceOf(PdfDictionary::class, $fonts);

            foreach ([$this->font, $bold] as $name) {
                $pageFont = $this->dig($parser, $parser->getCatalog(), 'Pages', 'Kids', 0, 'Resources', 'Font', $name);
                $this->assertInstanceOf(PdfIndirectReference::class, $pageFont);
                $this->assertReferenceTo($pageFont->getObjectNumber(), $fonts->get($name), "/DR /Font /$name");
            }
        }
        $this->assertSame([], $resources->get('Font')->getEntries(), 'the dictionary the caller gave is left as it was');
    }

    public function testAnEmbeddedFontHasTheGlyphsOfTheFieldValues(): void
    {
        $unicode = $this->doc->addUnicodeFont(self::FONT, '', subset: true);
        $this->place((new TextField('work'))
            ->setRect(72, 700, 272, 718)->setDefaultAppearance($unicode, 11))
            ->setValue(PdfString::text('Œuvre à 25 €'));

        $pdf     = $this->doc->toString();
        $parser  = $this->parsePdf($pdf);
        $stream  = $this->appearance($parser, $this->field($parser, 'work'));
        $content = $stream->decode();

        $this->assertMatchesRegularExpression('~<[0-9A-Fa-f]{4,}> Tj~', $content, 'the text is written as glyph numbers');

        // No page uses the font: the characters of its subset are those of the field.
        $toUnicode = $parser->resolve($this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', $unicode, 'ToUnicode'));
        $this->assertInstanceOf(PdfStream::class, $toUnicode);
        $map = strtoupper($toUnicode->decode());
        foreach (['0152' => 'Œ', '20AC' => '€', '00E0' => 'à'] as $code => $character) {
            $this->assertStringContainsString("<$code>", $map, "the subset has no glyph for $character");
        }

        // A viewer finds glyphs to draw: the field is not left blank.
        $this->assertGreaterThan(0.02, $this->shareOfColour($this->renderedRegion($pdf, 72, 700, 272, 718), [0, 0, 0], 90));
    }

    public function testAFontTheDocumentDoesNotKnowIsReplacedByHelvetica(): void
    {
        $this->place((new TextField('stray'))
            ->setRect(72, 700, 272, 718)->setDefaultAppearanceRaw('/Helv 11 Tf 0 g'))
            ->setValue(PdfString::text('Fallback'));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->field($parser, 'stray'));

        $this->assertStringContainsString("/Helv 11 Tf\n", $stream->decode());
        $font = $this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', 'Helv');
        $this->assertInstanceOf(PdfIndirectReference::class, $font);
        $this->assertEquals(new PdfName('Helvetica'), $this->dig($parser, $font, 'BaseFont'));
        $this->assertReferenceTo(
            $font->getObjectNumber(),
            $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font', 'Helv'),
            'the form resources name the same font',
        );
    }

    public function testAPdfADocumentGetsNoFontThatIsNotEmbedded(): void
    {
        $doc  = PdfDocument::create();
        $doc->enablePdfA(2);
        $font = $doc->addUnicodeFont(self::FONT, '', subset: true);
        $page = $doc->addPage();
        $form = new AcroForm();
        $doc->setAcroForm($form);

        $known = (new TextField('known'))->setRect(72, 700, 272, 718)->setDefaultAppearance($font, 11);
        $known->setValue(PdfString::text('Embedded'));
        $stray = (new TextField('stray'))->setRect(72, 670, 272, 688)->setDefaultAppearanceRaw('/Helv 11 Tf 0 g');
        $stray->setValue(PdfString::text('No font'));
        foreach ([$known, $stray] as $field) {
            $form->addField($field);
            $page->addFormField($field);
        }

        $pdf    = $doc->toString();
        $parser = $this->parsePdf($pdf);

        $this->assertInstanceOf(PdfStream::class, $this->appearance($parser, $this->field($parser, 'known')));
        $this->assertNull($this->field($parser, 'stray')->get('AP'), 'no appearance without an embedded font to write it with');
        $this->assertStringNotContainsString('/BaseFont /Helvetica', $pdf);
        $this->assertNull($this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font', 'Helv'));
    }

    // ── What the caller decides ───────────────────────────────────────────────

    public function testAppearancesCanBeSwitchedOff(): void
    {
        $this->place((new TextField('name'))->setRect(72, 700, 272, 718)->setDefaultAppearance($this->font, 12))
            ->setValue(PdfString::text('Hello'));
        $this->place((new CheckBoxField('box'))->setRect(72, 670, 86, 684))->check();
        $this->doc->generateAppearances(false);

        $parser = $this->parsePdf($this->doc->toString());
        foreach (['name', 'box'] as $name) {
            $field = $this->field($parser, $name);
            $this->assertNull($field->get('AP'), "field $name");
            $this->assertNull($field->get('AS'), "field $name");
        }

        $this->doc->generateAppearances();
        $parser = $this->parsePdf($this->doc->toString());
        $this->assertNotNull($this->field($parser, 'name')->get('AP'));
    }

    public function testAnAppearanceTheCallerGaveIsKept(): void
    {
        $own = new PdfStream();
        $own->getDictionary()->set('Type', new PdfName('XObject'));
        $own->getDictionary()->set('Subtype', new PdfName('Form'));
        $bbox = new PdfArray();
        foreach ([0, 0, 200, 18] as $value) {
            $bbox->add(new PdfInteger($value));
        }
        $own->getDictionary()->set('BBox', $bbox);
        $own->setData('0 1 0 rg 0 0 200 18 re f');
        $ap = new PdfDictionary();
        $ap->set('N', $own);

        $field = $this->place((new TextField('own'))->setRect(72, 700, 272, 718)->setDefaultAppearance($this->font, 12));
        $field->setValue(PdfString::text('Ignored'));
        $field->getDictionary()->set('AP', $ap);

        $parser = $this->parsePdf($this->doc->toString());
        $this->assertSame('0 1 0 rg 0 0 200 18 re f', $this->appearance($parser, $this->field($parser, 'own'))->decode());
    }

    public function testAWidgetIsPrintedUnlessItsFlagsSayOtherwise(): void
    {
        $this->place((new TextField('printed'))->setRect(72, 700, 272, 718));
        $this->place((new PushButtonField('screen'))->setRect(72, 670, 172, 690)->setWidgetFlags(0));
        $this->place((new TextField('early'))->setWidgetFlags(FormField::WIDGET_PRINT | 64)->setRect(72, 640, 272, 658));

        $parser = $this->parsePdf($this->doc->toString());
        $this->assertEquals(new PdfInteger(4), $this->field($parser, 'printed')->get('F'));
        $this->assertEquals(new PdfInteger(0), $this->field($parser, 'screen')->get('F'));
        $this->assertEquals(new PdfInteger(68), $this->field($parser, 'early')->get('F'), 'flags set before the rectangle are kept');
    }

    public function testAFieldWithoutAreaHasNoAppearance(): void
    {
        $this->place((new TextField('hidden'))->setRect(0, 0, 0, 0)->setDefaultAppearance($this->font, 12))
            ->setValue(PdfString::text('Nowhere'));

        $parser = $this->parsePdf($this->doc->toString());
        $this->assertNull($this->field($parser, 'hidden')->get('AP'));
    }

    public function testATurnedWidgetIsDrawnLyingDownAndTurned(): void
    {
        $field = $this->place((new TextField('upright'))
            ->setRect(72, 600, 92, 700)->setDefaultAppearance($this->font, 12)->setBorderColor(0.0, 0.0, 0.0));
        $field->setValue(PdfString::text('Turned'));
        $field->getDictionary()->get('MK')->set('R', new PdfInteger(90));

        $parser = $this->parsePdf($this->doc->toString());
        $stream = $this->appearance($parser, $this->field($parser, 'upright'));

        // The rectangle is 20 by 100: the text is laid out in a box 100 wide and 20 high…
        $this->assertSame([0.0, 0.0, 100.0, 20.0], $this->numbers($parser, $stream->getDictionary()->get('BBox')));
        // …which a quarter turn, then a shift by the width of the rectangle, puts back over it.
        $this->assertSame(
            [0.0, 1.0, -1.0, 0.0, 20.0, 0.0],
            $this->numbers($parser, $stream->getDictionary()->get('Matrix')),
        );
        $this->assertStringContainsString('(Turned) Tj', $stream->decode());
    }

    /**
     * `/MK /R` turns the widget counter-clockwise.  Where a viewer puts the
     * start of the text tells which way it was turned.
     *
     * @return iterable<string, array{0: int, 1: float[], 2: float[], 3: float[], 4: float[], 5: float[]}>
     *         Rotation, rectangle, expected box and matrix of the appearance, then the part of
     *         the rectangle where the text starts and a part it does not reach.
     */
    public static function rotations(): iterable
    {
        $tall = [72.0, 600.0, 92.0, 700.0];
        $wide = [72.0, 600.0, 272.0, 620.0];
        yield 'a quarter turn: the text runs up from the bottom' => [
            90, $tall, [0.0, 0.0, 100.0, 20.0], [0.0, 1.0, -1.0, 0.0, 20.0, 0.0],
            [72.0, 600.0, 92.0, 630.0], [72.0, 660.0, 92.0, 700.0],
        ];
        yield 'three quarters: the text runs down from the top' => [
            270, $tall, [0.0, 0.0, 100.0, 20.0], [0.0, -1.0, 1.0, 0.0, 0.0, 100.0],
            [72.0, 670.0, 92.0, 700.0], [72.0, 600.0, 92.0, 640.0],
        ];
        yield 'half a turn: the text starts at the right, upside down' => [
            180, $wide, [0.0, 0.0, 200.0, 20.0], [-1.0, 0.0, 0.0, -1.0, 200.0, 20.0],
            [232.0, 600.0, 272.0, 620.0], [72.0, 600.0, 200.0, 620.0],
        ];
        yield 'no turn: the text starts at the left' => [
            0, $wide, [0.0, 0.0, 200.0, 20.0], [],
            [72.0, 600.0, 112.0, 620.0], [140.0, 600.0, 272.0, 620.0],
        ];
    }

    /**
     * @param float[] $rect
     * @param float[] $bbox
     * @param float[] $matrix
     * @param float[] $start
     * @param float[] $empty
     */
    #[DataProvider('rotations')]
    public function testAViewerShowsATurnedWidgetTurnedTheRightWay(
        int $rotation,
        array $rect,
        array $bbox,
        array $matrix,
        array $start,
        array $empty,
    ): void {
        $field = $this->place((new TextField('turned'))
            ->setRect(...$rect)->setDefaultAppearance($this->font, 12)->setBackgroundColor(1.0, 1.0, 1.0));
        $field->setValue(PdfString::text('Ab'));
        $field->getDictionary()->get('MK')->set('R', new PdfInteger($rotation));

        $pdf    = $this->doc->toString();
        $parser = $this->parsePdf($pdf);
        $dict   = $this->appearance($parser, $this->field($parser, 'turned'))->getDictionary();

        $this->assertSame($bbox, $this->numbers($parser, $dict->get('BBox')));
        if ($matrix === []) {
            $this->assertNull($dict->get('Matrix'));
        } else {
            $this->assertSame($matrix, $this->numbers($parser, $dict->get('Matrix')));
        }

        // The value is in a standard font, which a viewer draws with a font of the machine.
        $this->requireViewerFont();
        $dark = [0, 0, 0];
        $this->assertGreaterThan(0.02, $this->shareOfColour($this->renderedRegion($pdf, ...$start), $dark, 90), 'where the text starts');
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($pdf, ...$empty), $dark, 90), 'where it does not reach');
    }

    // ── Generating is a read-only operation ───────────────────────────────────

    public function testTheObjectsTheCallerBuiltAreLeftAsTheyWere(): void
    {
        $name = $this->place((new TextField('name'))->setRect(72, 700, 272, 718)->setDefaultAppearance($this->font, 12));
        $name->setValue(PdfString::text('Hello'));
        $box = $this->place((new CheckBoxField('box'))->setRect(72, 670, 86, 684));
        $box->check();

        $before = [$name->getDictionary()->toString(), $box->getDictionary()->toString(), $this->form->getDictionary()->toString()];
        $first  = $this->withoutFileId($this->doc->toString());
        $after  = [$name->getDictionary()->toString(), $box->getDictionary()->toString(), $this->form->getDictionary()->toString()];

        $this->assertSame($before, $after, 'what the writer adds goes into the file, not into the model');
        $this->assertSame($first, $this->withoutFileId($this->doc->toString()), 'second generation');
        $this->assertSame($first, $this->withoutFileId($this->doc->toString()), 'third generation');
    }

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
        $this->form->setDefaultAppearance($this->font, 9);
        $this->place((new TextField('name'))->setRect(72, 700, 272, 718)->setDefaultAppearance($this->font, 12))
            ->setValue(PdfString::text('Hello'));
        $this->place((new CheckBoxField('box', 'box', 'chosen'))->setRect(72, 670, 86, 684))->check();
        $this->place((new TextField('plain'))->setRect(72, 640, 272, 658));
        $configure($this->doc);

        $parser = $this->parsePdf($this->doc->toString(), $password);

        // The default appearance written on a field that inherits it is a string of its own object.
        $this->assertSame("/{$this->font} 9 Tf 0 g", $this->textOf($this->field($parser, 'plain')->get('DA')));
        $this->assertSame("/{$this->font} 9 Tf 0 g", $this->textOf($this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DA')));
        $this->assertStringContainsString('(Hello) Tj', $this->appearance($parser, $this->field($parser, 'name'))->decode());
        $box = $this->field($parser, 'box');
        $this->assertEquals(new PdfName('chosen'), $box->get('AS'));
        $this->assertStringContainsString(' l', $this->appearance($parser, $box, 'chosen')->decode());
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Add a field to the form and to the page.
     *
     * @template T of FormField
     * @param T $field
     * @return T
     */
    private function place(FormField $field): FormField
    {
        $this->form->addField($field);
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
