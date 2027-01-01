<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\TestCase;
use Papier\PdfDocument;
use Papier\AcroForm\{
    AcroForm, CheckBoxField, ComboBoxField, FormField, FormFiller, ListBoxField, RadioButtonField, TextField
};
use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfInteger, PdfName, PdfStream, PdfString};
use Papier\Parser\PdfParser;
use Papier\Structure\PdfPage;

final class FormFillerTest extends TestCase
{
    use InspectsPdf;

    /** Resource name of the Helvetica of the forms built by {@see self::form()}. */
    private const FONT = 'F1';

    private function blankForm(): string
    {
        $doc  = PdfDocument::create();
        $doc->setTitle('Blank Form');
        $font = $doc->addFont('Helvetica');
        $page = $doc->addPage();

        $form = new AcroForm();

        $name = new TextField('fullname', 'fullname');
        $name->setRect(200, 700, 420, 718)->setDefaultAppearance($font, 12);
        $form->addField($name);
        $page->addFormField($name);

        $email = new TextField('email', 'email');
        $email->setRect(200, 670, 420, 688)->setDefaultAppearance($font, 12);
        $form->addField($email);
        $page->addFormField($email);

        $subscribe = new CheckBoxField('subscribe', 'subscribe');
        $subscribe->setRect(200, 640, 214, 654);
        $form->addField($subscribe);
        $page->addFormField($subscribe);

        $doc->setAcroForm($form);
        return $doc->toString();
    }

    public function testListsFieldNames(): void
    {
        $filler = new FormFiller($this->blankForm());
        $names  = $filler->getFieldNames();
        sort($names);
        $this->assertSame(['email', 'fullname', 'subscribe'], $names);
    }

    public function testFillsValuesAndIsIncremental(): void
    {
        $original = $this->blankForm();
        $filler = new FormFiller($original);
        $filler->setText('fullname', 'Alice Example')
               ->setText('email', 'alice@example.com')
               ->setCheckbox('subscribe', true);
        $filled = $filler->save();

        // Incremental: original preserved, a new revision appended.
        $this->assertStringStartsWith($original, $filled);
        $this->assertSame(2, substr_count($filled, '%%EOF'));

        // Values are readable through the parser.
        $parser = new PdfParser($filled);
        $parser->parse();
        $byName = [];
        foreach ($parser->getFormFields() as $f) {
            $byName[$f['name']] = $f['value'];
        }
        $this->assertSame('Alice Example', $byName['fullname']);
        $this->assertSame('alice@example.com', $byName['email']);
        $this->assertSame('Yes', $byName['subscribe']);
    }

    public function testTextFieldGetsAppearanceStream(): void
    {
        $filler = new FormFiller($this->blankForm());
        $filler->setText('fullname', 'Visible Value');
        $filled = $filler->save();

        // An appearance Form XObject was generated containing the value.
        $this->assertStringContainsString('/Subtype /Form', $filled);
        $this->assertStringContainsString('(Visible Value) Tj', $filled);
        $this->assertStringContainsString('/Tx BMC', $filled);
    }

    public function testUnknownFieldIgnored(): void
    {
        $filler = new FormFiller($this->blankForm());
        $filler->setText('does_not_exist', 'x');
        // Saving must not error; no edit applied.
        $filled = $filler->save();
        $this->assertNotSame('', $filled);
    }

    // ── What a viewer shows ───────────────────────────────────────────────────

    /**
     * A viewer draws a field from its appearance stream, not from its value:
     * filling a field is only done when the two say the same thing.
     */
    public function testAViewerShowsTheValuesThatWereFilledIn(): void
    {
        $blank  = $this->blankForm();
        $filled = (new FormFiller($blank))
            ->setText('fullname', 'Alice Example')
            ->setCheckbox('subscribe', true)
            ->save();

        $dark = [0, 0, 0];
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($blank, 200, 700, 420, 718), $dark, 90));
        // Inside the box, clear of its border: where the mark is.
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($blank, 202.5, 642.5, 211.5, 651.5), $dark, 90));

        $this->assertGreaterThan(0.03, $this->shareOfColour($this->renderedRegion($filled, 202.5, 642.5, 211.5, 651.5), $dark, 90), 'check mark');
        // The other text field was left alone.
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($filled, 200, 670, 420, 688), $dark, 90));

        // The value is in a standard font, which a viewer draws with a font of the machine.
        $this->requireViewerFont();
        $this->assertGreaterThan(0.02, $this->shareOfColour($this->renderedRegion($filled, 200, 700, 420, 718), $dark, 90), 'text');
    }

    // ── Text and choice fields ────────────────────────────────────────────────

    public function testFillingKeepsTheBorderTheBackgroundAndTheAlignmentOfAField(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font): void {
            $field = $place((new TextField('amount'))
                ->setRect(72, 700, 272, 718)
                ->setDefaultAppearance($font, 12, 0.1, 0.1, 0.5)
                ->setBorderColor(0.2, 0.2, 0.2)
                ->setBackgroundColor(0.9, 0.95, 1.0));
            $field->setValue(PdfString::text('before'));
            $field->getDictionary()->set('Q', new PdfInteger(2));
        });
        $font = self::FONT;

        $parser  = $this->parsePdf((new FormFiller($pdf))->setText('amount', '1 250,00')->save());
        $content = $this->appearance($parser, $this->field($parser, 'amount'))->decode();

        $this->assertMatchesRegularExpression('~0\.9 0\.95 1 rg\n[\d. ]+ re\nf\n~', $content, 'background');
        $this->assertMatchesRegularExpression('~0\.2 0\.2 0\.2 RG\n1\.0 w\n[\d. ]+ re\nS\n~', $content, 'border');
        $this->assertStringContainsString("0.1 0.1 0.5 rg\n/{$font} 12 Tf\n", $content, 'colour and size of the text');
        $this->assertStringNotContainsString('before', $content);

        $this->assertSame(1, preg_match('~([\d.]+) [\d.]+ Td\n\(1 250,00\) Tj~', $content, $m), $content);
        // Right-aligned: the text ends 2 points from the right edge, 1 point inside the border.
        $this->assertEqualsWithDelta(
            198.0,
            (float) $m[1] + \Papier\Font\StandardFonts::stringWidth('1 250,00', 'Helvetica', 12),
            0.01,
        );
    }

    public function testTheDefaultAppearanceOfTheFormIsUsedByAFieldThatHasNone(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font): void {
            $form->setDefaultAppearance($font, 9)->setQuadding(1);
            $place((new TextField('plain'))->setRect(72, 700, 272, 718));
        });
        $font = self::FONT;

        $parser  = $this->parsePdf((new FormFiller($pdf))->setText('plain', 'Centred')->save());
        $content = $this->appearance($parser, $this->field($parser, 'plain'))->decode();

        // PDFKit draws the value itself, with what the field carries: it is given what it inherits.
        $this->assertSame("/{$font} 9 Tf 0 g", $this->textOf($this->field($parser, 'plain')->get('DA')));
        $this->assertEquals(new PdfInteger(1), $this->field($parser, 'plain')->get('Q'));

        $this->assertStringContainsString("/{$font} 9 Tf\n", $content);
        $this->assertSame(1, preg_match('~([\d.]+) [\d.]+ Td\n\(Centred\) Tj~', $content, $m), $content);
        $this->assertEqualsWithDelta(
            (200.0 - \Papier\Font\StandardFonts::stringWidth('Centred', 'Helvetica', 9)) / 2,
            (float) $m[1],
            0.01,
        );
    }

    /**
     * The font the form already has is used again when values can be written
     * with it from here: a standard font in WinAnsi.
     */
    public function testAStandardFontOfTheFormIsUsedAgain(): void
    {
        $blank  = $this->blankForm();
        $filled = (new FormFiller($blank))->setText('fullname', 'Zoé — 25 €')->save();
        $parser = $this->parsePdf($filled);

        $stream = $this->appearance($parser, $this->field($parser, 'fullname'));
        $inForm = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font', 'F1');
        $this->assertInstanceOf(PdfIndirectReference::class, $inForm);
        $this->assertReferenceTo(
            $inForm->getObjectNumber(),
            $this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', 'F1'),
            'the font of the appearance',
        );
        $this->assertSame(
            substr_count($blank, '/BaseFont /Helvetica'),
            substr_count($filled, '/BaseFont /Helvetica'),
            'no font was added',
        );
        // Characters outside ASCII are written in the encoding of the font.
        $this->assertStringContainsString("(Zo\xE9 \x97 25 \x80) Tj", $stream->decode());
    }

    /**
     * An embedded font holds the glyphs of the text it was subset for, not
     * those of a value typed later: the value is written in Helvetica, under
     * the name the field uses for its font.
     */
    public function testAnEmbeddedFontIsReplacedByHelveticaInTheAppearance(): void
    {
        $embedded = '';
        $pdf = $this->form(function (AcroForm $form, \Closure $place, string $font, PdfDocument $doc) use (&$embedded): void {
            $embedded = $doc->addUnicodeFont(__DIR__ . '/../examples/Lato-Regular.ttf', '', subset: true);
            $place((new TextField('work'))->setRect(72, 700, 272, 718)->setDefaultAppearance($embedded, 11))
                ->setValue(PdfString::text('Œuvre'));
        });

        $parser = $this->parsePdf((new FormFiller($pdf))->setText('work', 'Zoé Ω')->save());
        $stream = $this->appearance($parser, $this->field($parser, 'work'));

        $font = $this->dig($parser, $stream->getDictionary(), 'Resources', 'Font', $embedded);
        $this->assertInstanceOf(PdfIndirectReference::class, $font);
        $this->assertEquals(new PdfName('Type1'), $this->dig($parser, $font, 'Subtype'));
        $this->assertEquals(new PdfName('Helvetica'), $this->dig($parser, $font, 'BaseFont'));
        $this->assertEquals(new PdfName('WinAnsiEncoding'), $this->dig($parser, $font, 'Encoding'));

        // A character Helvetica cannot write in that encoding is a question mark.
        $this->assertStringContainsString("/{$embedded} 11 Tf\n", $stream->decode());
        $this->assertStringContainsString("(Zo\xE9 ?) Tj", $stream->decode());
        // The value itself is whole, and the form still names the embedded font.
        $this->assertSame('Zoé Ω', $this->textOf($this->field($parser, 'work')->get('V')));
        $this->assertEquals(
            new PdfName('Type0'),
            $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'DR', 'Font', $embedded, 'Subtype'),
        );
    }

    public function testAComboBoxShowsTheLabelOfItsNewValueAndAListBoxHighlightsIt(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font): void {
            $country = $place((new ComboBoxField('country'))->setRect(72, 700, 272, 718)->setDefaultAppearance($font, 11));
            $country->addOption('FR', 'France')->addOption('DE', 'Germany')->setValue(PdfString::text('FR'));

            $language = $place((new ListBoxField('language'))->setRect(72, 600, 272, 660)->setDefaultAppearance($font, 10));
            $language->addOption('en', 'English')->addOption('fr', 'French')->addOption('de', 'German')
                     ->setValue(PdfString::text('fr'));
        });

        $parser = $this->parsePdf((new FormFiller($pdf))->setText('country', 'DE')->setText('language', 'de')->save());

        $combo = $this->appearance($parser, $this->field($parser, 'country'))->decode();
        $this->assertStringContainsString('(Germany) Tj', $combo);
        $this->assertStringNotContainsString('France', $combo);

        $list = $this->appearance($parser, $this->field($parser, 'language'))->decode();
        foreach (['English', 'French', 'German'] as $label) {
            $this->assertStringContainsString("($label) Tj", $list);
        }
        // The third row of a box 60 high, rows 11.5 apart.
        $this->assertSame(1, preg_match_all('~0\.6 0\.757 0\.855 rg\n1\.0 ([\d.]+) 198\.0 11\.5 re\nf\n~', $list, $m), $list);
        $this->assertEqualsWithDelta(24.5, (float) $m[1][0], 0.01);
    }

    public function testEveryWidgetOfATextFieldIsDrawnAgain(): void
    {
        // One field shown in two places: the kids are widgets, with no name of their own.
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font, PdfDocument $doc, PdfPage $page): void {
            $reference = (new TextField('reference'))->setDefaultAppearance($font, 10);
            $reference->setValue(PdfString::text('old'));
            foreach ([700, 400] as $y) {
                $widget = (new TextField('reference'))->setRect(72, $y, 272, $y + 18);
                foreach (['T', 'FT'] as $key) {
                    $widget->getDictionary()->remove($key);
                }
                $reference->addKid($widget);
                $page->addFormField($widget);
            }
            $form->addField($reference);
        });

        $font   = self::FONT;
        $filler = new FormFiller($pdf);
        $this->assertSame(['reference'], $filler->getFieldNames());
        $parser = $this->parsePdf($filler->setText('reference', 'REF-2041')->save());

        $field = $this->field($parser, 'reference');
        $this->assertSame('REF-2041', $this->textOf($field->get('V')));
        foreach ([0, 1] as $index) {
            $widget = $parser->resolve($this->dig($parser, $field, 'Kids', $index));
            $this->assertInstanceOf(PdfDictionary::class, $widget);
            $content = $this->appearance($parser, $widget)->decode();
            $this->assertStringContainsString('(REF-2041) Tj', $content, "widget $index");
            $this->assertStringContainsString("/{$font} 10 Tf", $content, "widget $index takes the font of its field");
        }
    }

    // ── Check boxes and radio buttons ─────────────────────────────────────────

    /**
     * What a box shows when it is on is the appearance its file names — "Yes"
     * in one file, anything else in another.  `true` means that state.
     */
    public function testACheckBoxIsTurnedOnInTheStateItsAppearancesName(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place): void {
            $place((new CheckBoxField('news', 'news', 'subscribed'))->setRect(72, 700, 86, 714));
            $place((new CheckBoxField('terms', 'terms', 'accepted'))->setRect(72, 670, 86, 684))->check();
        });

        $parser = $this->parsePdf((new FormFiller($pdf))->setCheckbox('news', true)->setCheckbox('terms', false)->save());

        $news = $this->field($parser, 'news');
        $this->assertEquals(new PdfName('subscribed'), $news->get('V'));
        $this->assertEquals(new PdfName('subscribed'), $news->get('AS'));
        $this->assertInstanceOf(PdfStream::class, $parser->resolve($this->dig($parser, $news, 'AP', 'N', 'subscribed')));

        $terms = $this->field($parser, 'terms');
        $this->assertEquals(new PdfName('Off'), $terms->get('V'));
        $this->assertEquals(new PdfName('Off'), $terms->get('AS'));
    }

    public function testAStateCanBeNamedAndAStateTheBoxDoesNotHaveLeavesItOff(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place): void {
            $place((new CheckBoxField('news', 'news', 'subscribed'))->setRect(72, 700, 86, 714));
            $place((new CheckBoxField('terms', 'terms', 'accepted'))->setRect(72, 670, 86, 684));
        });

        $parser = $this->parsePdf((new FormFiller($pdf))
            ->setCheckbox('news', 'subscribed')
            ->setCheckbox('terms', 'Yes')
            ->save());

        $this->assertEquals(new PdfName('subscribed'), $this->field($parser, 'news')->get('AS'));
        // No appearance is called "Yes" here: the box cannot show it.
        $this->assertEquals(new PdfName('Off'), $this->field($parser, 'terms')->get('AS'));
    }

    public function testARadioGroupSelectsTheButtonOfTheExportValue(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font, PdfDocument $doc, PdfPage $page): void {
            $size = new RadioButtonField('size');
            foreach (['small' => 72, 'medium' => 120, 'large' => 168] as $value => $x) {
                $button = (new RadioButtonField($value))->setRect($x, 700, $x + 14, 714);
                $size->addKid($button);
                $page->addFormField($button);
            }
            $size->setSelected('small');
            $form->addField($size);
        });

        $filler = new FormFiller($pdf);
        $this->assertSame(['size'], $filler->getFieldNames());
        $filled = $filler->setCheckbox('size', 'large')->save();
        $parser = $this->parsePdf($filled);

        $group = $this->field($parser, 'size');
        $this->assertEquals(new PdfName('large'), $group->get('V'));
        foreach (['Off', 'Off', 'large'] as $index => $shown) {
            $this->assertEquals(new PdfName($shown), $this->dig($parser, $group, 'Kids', $index, 'AS'), "button $index");
        }

        // A viewer shows the dot in the third button, and no longer in the first.
        $dark = [0, 0, 0];
        $this->assertSame(1.0, $this->shareOfColour($this->renderedRegion($pdf, 77, 705, 81, 709), $dark), 'before: small');
        $this->assertSame(0.0, $this->shareOfColour($this->renderedRegion($filled, 77, 705, 81, 709), $dark), 'after: small');
        $this->assertSame(1.0, $this->shareOfColour($this->renderedRegion($filled, 173, 705, 177, 709), $dark), 'after: large');
    }

    // ── Forms written without appearances ─────────────────────────────────────

    /** A form with no appearance stream at all, as this library wrote them until 3.2. */
    public function testAFormWithoutAppearancesIsGivenThoseOfTheFieldsThatAreFilled(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font, PdfDocument $doc): void {
            $place((new TextField('name'))->setRect(72, 700, 272, 718)->setDefaultAppearance($font, 12));
            $place((new CheckBoxField('on'))->setRect(72, 670, 86, 684));
            $place((new CheckBoxField('off', 'off', 'chosen'))->setRect(72, 640, 86, 654))->check();
            $doc->generateAppearances(false);
        });
        $this->assertStringNotContainsString('/AP', $pdf);

        $parser = $this->parsePdf((new FormFiller($pdf))
            ->setText('name', 'Alice')
            ->setCheckbox('on', true)
            ->setCheckbox('off', false)
            ->save());

        $this->assertStringContainsString('(Alice) Tj', $this->appearance($parser, $this->field($parser, 'name'))->decode());

        // A box needs the two appearances it switches between, and says which one it shows.
        foreach (['on' => ['Yes', 'Yes'], 'off' => ['chosen', 'Off']] as $name => [$state, $shown]) {
            $box    = $this->field($parser, $name);
            $states = $this->dig($parser, $box, 'AP', 'N');
            $this->assertInstanceOf(PdfDictionary::class, $states, "box $name");
            $this->assertEqualsCanonicalizing(['Off', $state], array_map('strval', array_keys($states->getEntries())));
            $this->assertEquals(new PdfName($shown), $box->get('AS'), "box $name");
            $this->assertEquals(new PdfName($shown), $box->get('V'), "box $name");
            $this->assertStringContainsString(' l', $this->appearance($parser, $box, $state)->decode(), 'the mark');
            // A box that said nothing of how it looks is given one: a viewer that drew its
            // own for a widget without an appearance now draws what the file holds.
            foreach ([$state, 'Off'] as $drawn) {
                $this->assertStringStartsWith(
                    "q\n0 G\n1.0 w\n0.5 0.5 13.0 13.0 re\nS\nQ",
                    $this->appearance($parser, $box, $drawn)->decode(),
                    "the box of $name, $drawn",
                );
            }
        }
    }

    // ── Saving ────────────────────────────────────────────────────────────────

    /** Saving starts from the file each time: nothing of one call is left in the next. */
    public function testSavingAgainGivesTheSameFile(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font, PdfDocument $doc): void {
            $place((new TextField('name'))->setRect(72, 700, 272, 718)->setDefaultAppearance('Helv', 12));
            $place((new CheckBoxField('box'))->setRect(72, 670, 86, 684));
            $doc->generateAppearances(false);
        });

        $filler = (new FormFiller($pdf))->setText('name', 'Alice')->setCheckbox('box', true);
        $first  = $filler->save();
        $this->assertSame($first, $filler->save());

        // Every appearance the second file refers to is in it.
        $parser = $this->parsePdf($filler->save());
        $box    = $this->field($parser, 'box');
        foreach (['Yes', 'Off'] as $state) {
            $this->assertInstanceOf(PdfStream::class, $parser->resolve($this->dig($parser, $box, 'AP', 'N', $state)), $state);
        }
        $this->assertInstanceOf(
            PdfDictionary::class,
            $parser->resolve($this->dig(
                $parser,
                $this->appearance($parser, $this->field($parser, 'name'))->getDictionary(),
                'Resources',
                'Font',
                'Helv',
            )),
        );

        // An edit made after a save is added to the earlier ones.
        $parser = $this->parsePdf($filler->setText('name', 'Bob')->save());
        $this->assertSame('Bob', $this->textOf($this->field($parser, 'name')->get('V')));
        $this->assertEquals(new PdfName('Yes'), $this->field($parser, 'box')->get('V'));
    }

    // ── Reading the form ──────────────────────────────────────────────────────

    public function testFieldNamesAreReadAsText(): void
    {
        $pdf = $this->form(static function (AcroForm $form, \Closure $place, string $font): void {
            // One name the PDF writes in PDFDocEncoding or UTF-16, one it can only write in UTF-16.
            $place((new TextField('prénom'))->setRect(72, 700, 272, 718)->setDefaultAppearance($font, 12));
            $place((new TextField('Ωmega'))->setRect(72, 670, 272, 688)->setDefaultAppearance($font, 12));
        });

        $filler = new FormFiller($pdf);
        $this->assertSame(['prénom', 'Ωmega'], $filler->getFieldNames());

        $parser = $this->parsePdf($filler->setText('prénom', 'Zoé')->setText('Ωmega', 'last')->save());
        $this->assertSame('Zoé', $this->textOf($this->field($parser, 'prénom')->get('V')));
        $this->assertSame('last', $this->textOf($this->field($parser, 'Ωmega')->get('V')));
    }

    public function testANameWrittenInPdfDocEncodingIsReadAsText(): void
    {
        // "prénom" in PDFDocEncoding: é is the single byte E9.
        $pdf = $this->handWritten([
            '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [4 0 R] /DA (/Helv 10 Tf 0 g) >> >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] /Annots [4 0 R] >>',
            "<< /Type /Annot /Subtype /Widget /FT /Tx /T (pr\xE9nom) /Rect [10 10 210 30] /P 3 0 R >>",
        ]);

        $filler = new FormFiller($pdf);
        $this->assertSame(['prénom'], $filler->getFieldNames());

        $parser = $this->parsePdf($filler->setText('prénom', 'Zoé')->save());
        $field  = $parser->resolve($this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields', 0));
        $this->assertInstanceOf(PdfDictionary::class, $field);
        $this->assertSame('Zoé', $this->textOf($field->get('V')));
        $this->assertStringContainsString("(Zo\xE9) Tj", $this->appearance($parser, $field)->decode());
    }

    public function testAFieldTreeThatLoopsIsReadToItsEnd(): void
    {
        // Field 5 lists its own parent among its kids.
        $pdf = $this->handWritten([
            '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [4 0 R] >> >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] >>',
            '<< /T (a) /Kids [5 0 R] >>',
            '<< /T (b) /Parent 4 0 R /Kids [4 0 R 6 0 R] >>',
            '<< /T (c) /FT /Tx /Parent 5 0 R >>',
        ]);

        $this->assertSame(['a.b.c'], (new FormFiller($pdf))->getFieldNames());
    }

    public function testAWidgetWrittenInsideItsFieldIsFilledToo(): void
    {
        // The only kid of the field is not an object of its own.
        $pdf = $this->handWritten([
            '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [4 0 R] /DA (/Helv 10 Tf 0 g) >> >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] >>',
            '<< /T (code) /FT /Tx /Kids [ << /Type /Annot /Subtype /Widget /Rect [10 10 210 30] /Parent 4 0 R >> ] >>',
        ]);

        $filler = (new FormFiller($pdf))->setText('code', 'ABC');
        $filled = $filler->save();
        $this->assertSame($filled, $filler->save());

        $parser = $this->parsePdf($filled);
        $widget = $this->dig($parser, $this->field($parser, 'code'), 'Kids', 0);
        $this->assertInstanceOf(PdfDictionary::class, $widget);
        $this->assertStringContainsString('(ABC) Tj', $this->appearance($parser, $widget)->decode());
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * A one-page document with a form.
     *
     * @param \Closure(AcroForm, \Closure(FormField): FormField, string, PdfDocument, PdfPage): void $build
     *        Receives the form, a function that adds a field to the form and to the page, the
     *        resource name of the document's Helvetica ({@see self::FONT}), the document and
     *        its page.
     */
    private function form(\Closure $build): string
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont('Helvetica', self::FONT);
        $page = $doc->addPage();
        $form = new AcroForm();
        $doc->setAcroForm($form);

        $place = static function (FormField $field) use ($form, $page): FormField {
            $form->addField($field);
            $page->addFormField($field);
            return $field;
        };
        $build($form, $place, $font, $doc, $page);
        return $doc->toString();
    }

    /**
     * A PDF made of the given objects, numbered from 1; the first is the catalog.
     *
     * @param list<string> $objects
     */
    private function handWritten(array $objects): string
    {
        $pdf     = "%PDF-1.7\n";
        $offsets = [];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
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
}
