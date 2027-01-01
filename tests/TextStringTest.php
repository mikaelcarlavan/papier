<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\AcroForm\{AcroForm, ComboBoxField, FormFiller, ListBoxField, TextField};
use Papier\Action\JavaScriptAction;
use Papier\Annotation\{FreeTextAnnotation, LinkAnnotation, RedactAnnotation, TextAnnotation};
use Papier\Appearance\AppearanceBuilder;
use Papier\Multimedia\FileSpec;
use Papier\Objects\{PdfArray, PdfName, PdfString};
use Papier\PdfDocument;

/**
 * Text a person reads or types has to be written as a text string (ISO 32000-1
 * §7.9.2.2): PDFDocEncoding, or UTF-16BE with a byte order mark.  Field names,
 * choices, attachment names, page label prefixes, signer information and
 * several annotation entries used to be written as raw UTF-8, which every
 * reader shows as `prÃ©nom`.
 */
final class TextStringTest extends TestCase
{
    use InspectsPdf;

    // ── PdfString::text() ────────────────────────────────────────────

    #[DataProvider('encodings')]
    public function testTextIsWrittenAsAsciiOrAsUtf16(string $utf8, string $bytes): void
    {
        $this->assertSame(bin2hex($bytes), bin2hex(PdfString::text($utf8)->getValue()));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function encodings(): array
    {
        return [
            // Printable ASCII is its own PDFDocEncoding form.
            'ASCII'               => ['Hello, World!', 'Hello, World!'],
            'empty'               => ['', ''],
            'tab and line breaks' => ["a\tb\r\nc", "a\tb\r\nc"],
            'delimiters'          => ['(a) \\ <b>', '(a) \\ <b>'],
            // Anything else: UTF-16BE after the byte order mark FE FF.
            'accented Latin'      => ['été', "\xFE\xFF\x00\xE9\x00t\x00\xE9"],
            'Euro sign'           => ['10 €', "\xFE\xFF\x001\x000\x00 \x20\xAC"],
            'Japanese'            => ['日本', "\xFE\xFF\x65\xE5\x67\x2C"],
            'beyond the BMP'      => ['😀', "\xFE\xFF\xD8\x3D\xDE\x00"],
            // PDFDocEncoding gives other meanings to the control codes and to 7F.
            'control character'   => ["a\x07b", "\xFE\xFF\x00a\x00\x07\x00b"],
            'DEL'                 => ["a\x7Fb", "\xFE\xFF\x00a\x00\x7F\x00b"],
        ];
    }

    /** Bytes that are not UTF-8 are somebody's own encoding: they are left alone. */
    #[DataProvider('alreadyEncoded')]
    public function testTextKeepsBytesThatAreNotUtf8(string $bytes): void
    {
        $this->assertSame(bin2hex($bytes), bin2hex(PdfString::text($bytes)->getValue()));
    }

    /** @return array<string, array{0: string}> */
    public static function alreadyEncoded(): array
    {
        return [
            'UTF-16BE with its byte order mark' => ["\xFE\xFF\x00p\x00r\x00\xE9\x00n\x00o\x00m"],
            'PDFDocEncoding / Latin-1'          => ["pr\xE9nom"],
        ];
    }

    // ── Reading a text string back ───────────────────────────────────

    /**
     * A text string is read the way a reader reads it: UTF-16 or UTF-8 after
     * the byte order mark of one, PDFDocEncoding otherwise (ISO 32000-2
     * §7.9.2.2 and Table D.3) — which is Latin-1 except between 18 and 1F and
     * between 80 and A0.
     */
    #[DataProvider('encodedTexts')]
    public function testATextStringIsDecodedAsAReaderDoes(string $bytes, string $text): void
    {
        $this->assertSame($text, AppearanceBuilder::decodeText($bytes));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function encodedTexts(): array
    {
        return [
            'ASCII'                         => ['Hello, World!', 'Hello, World!'],
            'empty'                         => ['', ''],
            'UTF-16BE'                      => ["\xFE\xFF\x00p\x00r\x00\xE9\x00n\x00o\x00m", 'prénom'],
            'UTF-16BE beyond the BMP'       => ["\xFE\xFF\xD8\x3D\xDE\x00", '😀'],
            'UTF-16LE'                      => ["\xFF\xFEp\x00r\x00\xE9\x00", 'pré'],
            'UTF-8'                         => ["\xEF\xBB\xBFpr\xC3\xA9nom", 'prénom'],
            'PDFDocEncoding, as Latin-1'    => ["pr\xE9nom \xA1", 'prénom ¡'],
            'PDFDocEncoding, 80 to A0'      => ["\x80 \x84 \x92 \x96\x9C 10 \xA0", '• — ™ Œœ 10 €'],
            'PDFDocEncoding, 18 to 1F'      => ["a\x18\x1Fb", 'a˘˜b'],
            'codes the encoding leaves out' => ["a\x7F\x9F\xADb", "a\u{FFFD}\u{FFFD}\u{FFFD}b"],
        ];
    }

    /** What PdfString::text() writes is read back as the text it was given. */
    #[DataProvider('encodings')]
    public function testWhatIsWrittenIsReadBack(string $utf8): void
    {
        $this->assertSame($utf8, AppearanceBuilder::decodeText(PdfString::text($utf8)->getValue()));
    }

    public function testTextStringSyntax(): void
    {
        $this->assertSame('(Title \(draft\))', PdfString::text('Title (draft)')->toString());
        $this->assertSame('(\376\377\000\351\000t\000\351)', PdfString::text('été')->toString());
    }

    // ── Forms ────────────────────────────────────────────────────────

    public function testFieldNamesAndChoicesAreTextStrings(): void
    {
        $parser = $this->parsePdf($this->formDocument()->toString());
        $fields = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields');
        $this->assertInstanceOf(PdfArray::class, $fields);
        $this->assertCount(3, $fields->getItems());

        $this->assertSame('prénom', $this->textOf($this->dig($parser, $fields, 0, 'T')));
        $this->assertSame('prénom à exporter', $this->textOf($this->dig($parser, $fields, 0, 'TM')));

        // Combo box: [export value, label] pairs, or the label alone when both are equal.
        $this->assertSame('saison', $this->textOf($this->dig($parser, $fields, 1, 'T')));
        $this->assertSame('ete', $this->textOf($this->dig($parser, $fields, 1, 'Opt', 0, 0)));
        $this->assertSame('Été', $this->textOf($this->dig($parser, $fields, 1, 'Opt', 0, 1)));
        $this->assertSame('Hiver', $this->textOf($this->dig($parser, $fields, 1, 'Opt', 1)));
        $this->assertSame('Printemps — été', $this->textOf($this->dig($parser, $fields, 1, 'Opt', 2)));

        // List box: always pairs.
        $this->assertSame('fr', $this->textOf($this->dig($parser, $fields, 2, 'Opt', 0, 0)));
        $this->assertSame('Français', $this->textOf($this->dig($parser, $fields, 2, 'Opt', 0, 1)));
        $this->assertSame('日本語', $this->textOf($this->dig($parser, $fields, 2, 'Opt', 1, 1)));
    }

    /** Names made of ASCII are written exactly as they always were. */
    public function testAsciiTextStaysALiteralAsciiString(): void
    {
        $doc  = PdfDocument::create();
        $doc->setTitle('Blank Form');
        $page = $doc->addPage();
        $form = new AcroForm();
        $field = new TextField('fullname');
        $field->setRect(200, 700, 420, 718)->setMappingName('full_name');
        $form->addField($field);
        $page->addFormField($field);
        $doc->setAcroForm($form);
        $doc->attachFile('data.csv', 'a;b', 'text/csv');
        $doc->addPageLabel(0, prefix: 'A-');

        $pdf = $doc->toString();

        foreach (['/T (fullname)', '/TM (full_name)', '/F (data.csv)', '/UF (data.csv)', '/P (A-)', '/Title (Blank Form)'] as $entry) {
            $this->assertStringContainsString($entry, $pdf);
        }
    }

    /** The library's own reader finds a field by the name it was given. */
    public function testFieldWithAccentedNameCanBeFilled(): void
    {
        $filler = new FormFiller($this->formDocument()->toString());
        $this->assertContains('prénom', $filler->getFieldNames());

        $filled = $filler->setText('prénom', 'Zoé')->save();

        $values = [];
        foreach ($this->parsePdf($filled)->getFormFields() as $field) {
            $values[$field['name']] = $field['value'];
        }
        $this->assertSame('Zoé', $values['prénom'] ?? null);
    }

    // ── Attachments ──────────────────────────────────────────────────

    public function testAttachmentNamesAreTextStringsAndItsTypeIsAName(): void
    {
        $doc = PdfDocument::create();
        $doc->addPage();
        $doc->attachFile('données.txt', 'contenu', 'text/plain');

        $parser = $this->parsePdf($doc->toString());
        $names  = $this->dig($parser, $parser->getCatalog(), 'Names', 'EmbeddedFiles', 'Names');
        $this->assertInstanceOf(PdfArray::class, $names);

        $this->assertSame('données.txt', $this->textOf($this->dig($parser, $names, 0)), 'key of the name tree');
        $this->assertSame('données.txt', $this->textOf($this->dig($parser, $names, 1, 'UF')));
        $this->assertSame('données.txt', $this->textOf($this->dig($parser, $names, 1, 'F')));

        // /Subtype of an embedded file stream is a name: text/plain is written /text#2Fplain.
        $subtype = $this->dig($parser, $names, 1, 'EF', 'F', 'Subtype');
        $this->assertInstanceOf(PdfName::class, $subtype);
        $this->assertSame('text/plain', $subtype->getValue());

        $this->assertSame(
            [['name' => 'données.txt', 'data' => 'contenu', 'mime' => 'text/plain']],
            $parser->getAttachments(),
        );
    }

    public function testFileSpecificationOfAMediaFile(): void
    {
        $spec = FileSpec::fromBytes('vidéo.mp4', 'bytes', 'video/mp4')->getDictionary();

        $this->assertSame('vidéo.mp4', $this->textOf($spec->get('F')));
        $this->assertSame('vidéo.mp4', $this->textOf($spec->get('UF')));
    }

    // ── Page labels, annotations, actions ────────────────────────────

    public function testPageLabelPrefixIsATextString(): void
    {
        $doc = PdfDocument::create();
        $doc->addPage();
        $doc->addPageLabel(0, prefix: 'Préface ');

        $parser = $this->parsePdf($doc->toString());

        $this->assertSame(
            'Préface ',
            $this->textOf($this->dig($parser, $parser->getCatalog(), 'PageLabels', 'Nums', 1, 'P')),
        );
    }

    public function testAnnotationEntriesAreTextStrings(): void
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();

        $note = new TextAnnotation(500, 745, 520, 765);
        $note->setContents('À relire')->setName('note-n°1')->setState('Accepté')->setStateModel('Review');
        $page->addAnnotation($note);

        $redact = new RedactAnnotation(72, 452, 300, 470);
        $redact->setOverlayText('CAVIARDÉ');
        $page->addAnnotation($redact);

        $free = new FreeTextAnnotation(72, 640, 300, 670);
        $free->setRichText('<body><p>Déjà vu</p></body>');
        $page->addAnnotation($free);

        $link = new LinkAnnotation(72, 680, 272, 700);
        $link->setAction(new JavaScriptAction('app.alert("Ça marche");'));
        $page->addAnnotation($link);

        $parser = $this->parsePdf($doc->toString());
        $annots = $this->dig($parser, $parser->getPages()[0], 'Annots');
        $this->assertInstanceOf(PdfArray::class, $annots);

        $this->assertSame('À relire', $this->textOf($this->dig($parser, $annots, 0, 'Contents')));
        $this->assertSame('note-n°1', $this->textOf($this->dig($parser, $annots, 0, 'NM')));
        $this->assertSame('Accepté', $this->textOf($this->dig($parser, $annots, 0, 'State')));
        $this->assertSame('Review', $this->textOf($this->dig($parser, $annots, 0, 'StateModel')));
        $this->assertSame('CAVIARDÉ', $this->textOf($this->dig($parser, $annots, 1, 'OverlayText')));
        $this->assertSame('<body><p>Déjà vu</p></body>', $this->textOf($this->dig($parser, $annots, 2, 'RC')));
        $this->assertSame('app.alert("Ça marche");', $this->textOf($this->dig($parser, $annots, 3, 'A', 'JS')));
    }

    // ── An independent reader ────────────────────────────────────────

    /**
     * qpdf decodes text strings the way a viewer does.  Raw UTF-8 comes out
     * as `prÃ©nom`, or as bytes that are no text at all.
     */
    public function testQpdfReadsTheTextAsItWasGiven(): void
    {
        $doc = $this->formDocument();
        $doc->attachFile('données.txt', 'contenu', 'text/plain');
        $doc->addPageLabel(0, prefix: 'Préface ');
        $pdf = $doc->toString();

        $values = function (string $key) use ($pdf): array {
            return array_column($this->qpdfDictionariesWith($pdf, $key), $key);
        };

        $this->assertContains('u:prénom', $values('/T'));
        $this->assertSame(['u:prénom à exporter'], $values('/TM'));
        $this->assertSame(['u:données.txt'], $values('/UF'));
        $this->assertContains('u:données.txt', $values('/F'));
        $this->assertSame(['u:Préface '], $values('/P'));
        $this->assertContains(
            [['u:ete', 'u:Été'], 'u:Hiver', 'u:Printemps — été'],
            $values('/Opt'),
        );

        // The key of the attachment in the name tree, and its MIME type.
        $this->assertContains(['u:données.txt'], array_map(
            static fn (array $names): array => array_values(array_filter($names, static fn ($v): bool => is_string($v) && str_starts_with($v, 'u:'))),
            array_filter($values('/Names'), 'is_array'),
        ));
        $embedded = array_values(array_filter(
            $this->qpdfDictionariesWith($pdf, '/Subtype'),
            static fn (array $d): bool => ($d['/Type'] ?? null) === '/EmbeddedFile',
        ));
        $this->assertCount(1, $embedded);
        $this->assertSame('/text/plain', $embedded[0]['/Subtype']);
    }

    private function formDocument(): PdfDocument
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont('Helvetica');
        $page = $doc->addPage();
        $form = new AcroForm();

        $name = new TextField('prénom');
        $name->setRect(200, 700, 420, 718)->setDefaultAppearance($font, 12)->setMappingName('prénom à exporter');
        $form->addField($name);
        $page->addFormField($name);

        $season = new ComboBoxField('saison');
        $season->setRect(200, 660, 420, 678)->setDefaultAppearance($font, 12);
        $season->addOption('ete', 'Été')->addOption('Hiver', 'Hiver')->addOption('Printemps — été', 'Printemps — été');
        $form->addField($season);
        $page->addFormField($season);

        $language = new ListBoxField('langue');
        $language->setRect(200, 560, 420, 640)->setDefaultAppearance($font, 12);
        $language->addOption('fr', 'Français')->addOption('ja', '日本語');
        $form->addField($language);
        $page->addFormField($language);

        $doc->setAcroForm($form);
        return $doc;
    }
}
