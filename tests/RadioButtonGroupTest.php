<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\TestCase;
use Papier\AcroForm\{AcroForm, FormFiller, RadioButtonField, TextField};
use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfName};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;

/**
 * A group of radio buttons is one field with one widget per button (ISO
 * 32000-1 §12.7.4.2.4): the group has the name, the type and the value; each
 * button refers to it with `/Parent`, has an appearance for its "on" state
 * named after its export value, and says in `/AS` which one it shows.
 */
final class RadioButtonGroupTest extends TestCase
{
    use InspectsPdf;

    /** A page with a group "Size" of three buttons, "medium" selected. */
    private function documentWithGroup(?\Closure $configure = null): PdfDocument
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();
        $form = new AcroForm();

        $size = new RadioButtonField('Size');
        $size->setSelected('medium');
        foreach (['small' => 72, 'medium' => 120, 'large' => 168] as $value => $x) {
            $button = new RadioButtonField($value);
            $button->setRect($x, 700, $x + 14, 714);
            $size->addKid($button);
            $page->addFormField($button);
        }
        $form->addField($size);
        if ($configure !== null) {
            $configure($size, $form, $doc);
        }
        $doc->setAcroForm($form);
        return $doc;
    }

    public function testTheGroupIsOneFieldAndTheButtonsAreItsWidgets(): void
    {
        $parser = $this->parsePdf($this->documentWithGroup()->toString());

        $fields = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields');
        $this->assertInstanceOf(PdfArray::class, $fields);
        $this->assertCount(1, $fields->getItems(), 'only the group is a field of the form');

        $groupRef = $fields->get(0);
        $this->assertInstanceOf(PdfIndirectReference::class, $groupRef);
        $group = $parser->resolve($groupRef);
        $this->assertInstanceOf(PdfDictionary::class, $group);

        $this->assertSame('Size', $this->textOf($group->get('T')));
        $this->assertEquals(new PdfName('Btn'), $group->get('FT'));
        $this->assertEquals(new PdfName('medium'), $group->get('V'));
        $this->assertNotSame(0, $group->get('Ff')->getValue() & RadioButtonField::FLAG_RADIO);
        $this->assertNull($group->get('Subtype'), 'the group itself is not a widget');

        $kids = $group->get('Kids');
        $this->assertInstanceOf(PdfArray::class, $kids);
        $this->assertCount(3, $kids->getItems());

        $expected = ['small' => 'Off', 'medium' => 'medium', 'large' => 'Off'];
        foreach (array_keys($expected) as $index => $value) {
            $button = $parser->resolve($kids->get($index));
            $this->assertInstanceOf(PdfDictionary::class, $button);

            $this->assertReferenceTo($groupRef->getObjectNumber(), $button->get('Parent'), "/Parent of button $value");
            $this->assertEquals(new PdfName('Widget'), $button->get('Subtype'));
            foreach (['T', 'FT', 'Ff', 'V'] as $key) {
                $this->assertNull($button->get($key), "button $value must leave /$key to the group");
            }

            $states = $this->dig($parser, $button, 'AP', 'N');
            $this->assertInstanceOf(PdfDictionary::class, $states, "button $value has no appearance states");
            $names = array_map('strval', array_keys($states->getEntries()));
            sort($names);
            $want = ['Off', $value];
            sort($want);
            $this->assertSame($want, $names, "appearance states of button $value");
            $this->assertEquals(new PdfName($expected[$value]), $button->get('AS'), "/AS of button $value");
        }
    }

    public function testTheButtonsAreAnnotationsOfTheirPage(): void
    {
        $parser = $this->parsePdf($this->documentWithGroup()->toString());

        $kids   = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields', 0, 'Kids');
        $annots = $this->dig($parser, $parser->getCatalog(), 'Pages', 'Kids', 0, 'Annots');
        $this->assertInstanceOf(PdfArray::class, $kids);
        $this->assertInstanceOf(PdfArray::class, $annots);

        $numbers = static fn(PdfArray $refs): array => array_map(
            static fn($ref): int => $ref instanceof PdfIndirectReference ? $ref->getObjectNumber() : -1,
            $refs->getItems(),
        );
        $this->assertSame($numbers($kids), $numbers($annots), 'the page shows the same objects the group lists');
    }

    public function testAReaderSeesOneFieldWithTheSelectedValue(): void
    {
        $pdf = $this->documentWithGroup()->toString();

        $parser = new PdfParser($pdf);
        $parser->parse();
        $fields = $parser->getFormFields();
        $this->assertCount(1, $fields);
        $this->assertSame('Size', $fields[0]['name']);
        $this->assertSame('Btn', $fields[0]['type']);
        $this->assertSame('medium', $fields[0]['value']);

        $this->assertSame(['Size'], (new FormFiller($pdf))->getFieldNames());
    }

    public function testQpdfFindsNothingToCorrectInTheFieldTree(): void
    {
        $qpdf = $this->requireProgram('qpdf');

        [$exitCode, $output] = $this->withPdfFile(
            $this->documentWithGroup()->toString(),
            static function (string $file) use ($qpdf): array {
                exec(escapeshellarg($qpdf) . ' --check ' . escapeshellarg($file) . ' 2>&1', $lines, $exitCode);
                return [$exitCode, implode("\n", $lines)];
            },
        );

        $this->assertSame(0, $exitCode, "qpdf --check:\n" . $output);
        $this->assertStringNotContainsString('WARNING', $output);
    }

    public function testSelectingThroughAButtonSetsTheValueOfTheGroup(): void
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();
        $form = new AcroForm();

        $group   = new RadioButtonField('Plan');
        $buttons = [];
        foreach (['basic' => 72, 'pro' => 120] as $value => $x) {
            $buttons[$value] = (new RadioButtonField($value))->setRect($x, 700, $x + 14, 714);
            $group->addKid($buttons[$value]);
            $page->addFormField($buttons[$value]);
        }
        $buttons['basic']->setSelected('pro');
        $form->addField($group);
        $doc->setAcroForm($form);

        $this->assertEquals(new PdfName('pro'), $group->getDictionary()->get('V'));
        $this->assertNull($buttons['basic']->getDictionary()->get('V'));

        $parser = $this->parsePdf($doc->toString());
        $kids   = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields', 0, 'Kids');
        $this->assertEquals(new PdfName('Off'), $this->dig($parser, $kids, 0, 'AS'));
        $this->assertEquals(new PdfName('pro'), $this->dig($parser, $kids, 1, 'AS'));
    }

    public function testAButtonSelectedBeforeItJoinsTheGroupHandsItsSelectionOver(): void
    {
        $group  = new RadioButtonField('Plan');
        $button = (new RadioButtonField('pro'))->setRect(72, 700, 86, 714);
        $button->setSelected('pro');
        $group->addKid($button);

        $this->assertEquals(new PdfName('pro'), $group->getDictionary()->get('V'));
        $this->assertSame('pro', $button->getExportValue());
    }

    public function testNoButtonIsOnWhenTheGroupHasNoValue(): void
    {
        $doc = $this->documentWithGroup(static function (RadioButtonField $size): void {
            $size->getDictionary()->remove('V');
        });
        $parser = $this->parsePdf($doc->toString());
        $kids   = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields', 0, 'Kids');

        foreach ([0, 1, 2] as $index) {
            $this->assertEquals(new PdfName('Off'), $this->dig($parser, $kids, $index, 'AS'));
        }
    }

    /** The reference to the parent is written for every kid, not only for radio buttons. */
    public function testEveryKidOfAFieldRefersToItsParent(): void
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont('Helvetica');
        $page = $doc->addPage();
        $form = new AcroForm();

        $person = new TextField('person');
        foreach (['first' => 700, 'last' => 670] as $name => $y) {
            $kid = (new TextField($name))->setRect(72, $y, 272, $y + 18)->setDefaultAppearance($font, 11);
            $person->addKid($kid);
            $page->addFormField($kid);
        }
        $form->addField($person);
        $doc->setAcroForm($form);
        $pdf = $doc->toString();

        $parser    = $this->parsePdf($pdf);
        $personRef = $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields', 0);
        $this->assertInstanceOf(PdfIndirectReference::class, $personRef);
        foreach ([0, 1] as $index) {
            $this->assertReferenceTo(
                $personRef->getObjectNumber(),
                $this->dig($parser, $personRef, 'Kids', $index, 'Parent'),
                "/Parent of kid $index",
            );
        }

        $names = (new FormFiller($pdf))->getFieldNames();
        sort($names);
        $this->assertSame(['person.first', 'person.last'], $names);

        // What the writer adds is not left in the objects the caller built.
        $this->assertNull($person->getDictionary()->get('Kids'));
        foreach ($person->getKids() as $kid) {
            $this->assertNull($kid->getDictionary()->get('Parent'));
            $this->assertNull($kid->getDictionary()->get('AP'));
        }
    }
}
