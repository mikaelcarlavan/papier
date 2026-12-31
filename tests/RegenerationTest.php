<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\AcroForm\{AcroForm, TextField};
use Papier\Annotation\LinkAnnotation;
use Papier\Content\ContentStream;
use Papier\Destination\XYZDestination;
use Papier\Elements\{Image, Text};
use Papier\Encryption\{EncryptionAlgorithm, StandardSecurityHandler};
use Papier\Graphics\Pattern\{ShadingPattern, TilingPattern};
use Papier\Graphics\Shading\AxialShading;
use Papier\Objects\{PdfStream, PdfString};
use Papier\OptionalContent\{OCGroup, OCProperties};
use Papier\PdfDocument;
use Papier\Structure\{PdfOutline, PdfOutlineItem, PdfPage};

/**
 * Generating a document is a read-only operation on the document: calling
 * toString() / save() / output() again must yield the same file, and must not
 * leave the objects the caller built in a different state.
 */
final class RegenerationTest extends TestCase
{
    use InspectsPdf;

    private const FONT = __DIR__ . '/../examples/Lato-Regular.ttf';

    public function testImagesSurviveASecondGeneration(): void
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();
        $page->add(Image::fromJpeg(Fixtures::jpeg())->at(72, 700)->size(40, 40));
        $page->add(Image::fromPng(Fixtures::rgbaPng())->at(150, 700)->size(80, 60));

        $first  = $this->imageSummary($doc->toString());
        $second = $this->imageSummary($doc->toString());
        $third  = $this->imageSummary($doc->toString());

        $this->assertContains('8x8 DCTDecode', $first);
        $this->assertContains('4x3 FlateDecode', $first);
        $this->assertSame($first, $second, 'images of the second generation');
        $this->assertSame($first, $third, 'images of the third generation');
    }

    public function testSubsetTagIsNotStackedByASecondGeneration(): void
    {
        $doc  = PdfDocument::create();
        $font = $doc->addUnicodeFont(self::FONT, '', subset: true);
        $doc->addPage()->add(Text::write('Unicode café')->at(72, 750)->font($font, 18));

        $first  = $this->baseFontNames($doc->toString());
        $second = $this->baseFontNames($doc->toString());

        $this->assertNotEmpty($first);
        foreach ($first as $name) {
            $this->assertMatchesRegularExpression('/^[A-Z]{6}\+Lato-Regular$/', $name);
        }
        $this->assertSame($first, $second, 'the subset tag must not change or stack on regeneration');
    }

    #[DataProvider('algorithms')]
    public function testEncryptedDocumentCanBeGeneratedAgain(EncryptionAlgorithm $algorithm): void
    {
        $doc  = PdfDocument::create();
        $doc->setTitle('Round Trip')->setAuthor('Papier');
        $font = $doc->addFont('Helvetica');
        $page = $doc->addPage();
        $page->add(Text::write('Hello again')->at(72, 750)->font($font, 18));
        $page->add(Image::fromPng(Fixtures::rgbaPng())->at(72, 600)->size(80, 60));
        $doc->encrypt('secret', 'owner', StandardSecurityHandler::PERM_ALL, $algorithm);

        foreach (['first', 'second', 'third'] as $generation) {
            $parser = $this->parsePdf($doc->toString(), 'secret');

            $this->assertSame('Round Trip', $parser->getTitle(), "title of the $generation generation");
            $this->assertStringContainsString('Hello again', $parser->extractText(), "text of the $generation generation");

            $samples = array_column($parser->extractImages(), 'data');
            $this->assertContains(Fixtures::rgbSamples(), $samples, "image of the $generation generation");
        }
    }

    #[DataProvider('outputModes')]
    public function testConsecutiveGenerationsAreIdentical(bool $objectStreams): void
    {
        $doc = $this->richDocument();
        $doc->useObjectStreams($objectStreams);

        $first  = $this->withoutFileId($doc->toString());
        $second = $this->withoutFileId($doc->toString());

        $this->assertSame(strlen($first), strlen($second), 'size of the second generation');
        $this->assertTrue($first === $second, 'the second generation differs from the first');
    }

    public function testGenerationLeavesTheDocumentModelUntouched(): void
    {
        $doc  = PdfDocument::create();
        $doc->setTitle('Untouched');
        $page = $doc->addPage();
        $page->add(Image::fromPng(Fixtures::rgbaPng())->at(72, 700)->size(80, 60));
        $doc->encrypt('secret', 'owner');

        $title    = $doc->getInfo()->getDictionary()->get('Title');
        $xobjects = $page->getResources()->getXObjects()->getEntries();
        $this->assertInstanceOf(PdfString::class, $title);
        $this->assertNotEmpty($xobjects);

        $before = [];
        foreach ($xobjects as $name => $object) {
            $this->assertInstanceOf(PdfStream::class, $object);
            $before[$name] = $object->getData();
        }

        $doc->toString();

        $this->assertSame($title, $doc->getInfo()->getDictionary()->get('Title'), 'the Info dictionary was rewritten');
        foreach ($page->getResources()->getXObjects()->getEntries() as $name => $object) {
            $this->assertSame($xobjects[$name], $object, "the /XObject entry $name was replaced");
            $this->assertInstanceOf(PdfStream::class, $object);
            $this->assertTrue($before[$name] === $object->getData(), "the data of $name was modified");
        }
    }

    /** @return array<string, array{0: EncryptionAlgorithm}> */
    public static function algorithms(): array
    {
        return [
            'RC4-40'  => [EncryptionAlgorithm::Rc4_40],
            'RC4-128' => [EncryptionAlgorithm::Rc4_128],
            'AES-128' => [EncryptionAlgorithm::Aes_128],
            'AES-256' => [EncryptionAlgorithm::Aes_256],
        ];
    }

    /** @return array<string, array{0: bool}> */
    public static function outputModes(): array
    {
        return ['classic xref' => [false], 'object streams' => [true]];
    }

    /** A document exercising every kind of content the writer has to wire up. */
    private function richDocument(): PdfDocument
    {
        $doc = PdfDocument::create();
        $doc->setTitle('Regeneration')->setAuthor('Papier');

        $standard = $doc->addFont('Helvetica');
        $embedded = $doc->addFont(self::FONT, '', subset: true);
        $unicode  = $doc->addUnicodeFont(self::FONT, '', subset: true);

        $p1 = $doc->addPage();
        $p1->add(Text::write('Standard font, été')->at(72, 780)->font($standard, 14));
        $p1->add(Text::write('Embedded font')->at(72, 760)->font($embedded, 14));
        $p1->add(Text::write('Unicode font — café')->at(72, 740)->font($unicode, 14));
        $p1->add(Image::fromJpeg(Fixtures::jpeg())->at(72, 660)->size(40, 40));
        $p1->add(Image::fromPng(Fixtures::rgbaPng())->at(150, 660)->size(80, 60));

        $p2 = $doc->addPage();
        $p2->add(Text::write('Second page')->at(72, 780)->font($standard, 14));
        $this->addPatterns($p2);
        $this->addLayer($doc, $p2);

        // Navigation: a link, an outline, a named destination, an open action.
        $link = new LinkAnnotation(72, 700, 200, 720);
        $link->setDestination(XYZDestination::create($p2->getDictionary(), 0, 841));
        $p1->addAnnotation($link);

        $chapter = new PdfOutlineItem('Chapter 1');
        $chapter->setDestination(XYZDestination::create($p1->getDictionary(), 0, 841));
        $section = new PdfOutlineItem('Section 1.1');
        $section->setDestination(XYZDestination::create($p2->getDictionary(), 0, 841));
        $chapter->addChild($section);
        $outline = new PdfOutline();
        $outline->addItem($chapter);
        $doc->setOutline($outline);
        $doc->addNamedDestination('second', $p2, 0, 800);
        $doc->setOpenDestination($p1);

        // A form field.
        $form  = new AcroForm();
        $field = new TextField('person.name', 'person.name');
        $field->setRect(72, 600, 300, 620)
              ->setDefaultAppearance($standard, 12)
              ->setValue(PdfString::text('Alice'));
        $form->addField($field);
        $p1->addFormField($field);
        $doc->setAcroForm($form);

        return $doc;
    }

    private function addPatterns(PdfPage $page): void
    {
        $tile = new TilingPattern(20, 20, 0, 0, 20, 20);
        $tile->getContent()->setFillRGB(0.3, 0.5, 0.8)->drawRect(2, 2, 16, 16, true, false);
        $page->getResources()->addPattern('P1', $tile->getStream());

        $shading = new ShadingPattern(new AxialShading('DeviceRGB', 72, 0, 472, 0));
        $page->getResources()->addPattern('SP1', $shading->getDictionary());

        $cs = new ContentStream();
        $cs->save()
           ->setFillColorSpace('Pattern')->setFillColorN('P1')
           ->drawRect(72, 600, 200, 80, true, false)
           ->setFillColorN('SP1')
           ->drawRect(72, 500, 200, 80, true, false)
           ->restore();
        $page->addContent($cs);
    }

    private function addLayer(PdfDocument $doc, PdfPage $page): void
    {
        $layer = new OCGroup('Notes');
        $page->getResources()->addProperties('OCNotes', $layer->getDictionary());

        $cs = new ContentStream();
        $cs->beginMarkedContentProps('OC', 'OCNotes');
        $cs->setFillRGB(0.9, 0.2, 0.2)->drawRect(300, 600, 100, 80, true, false);
        $cs->endMarkedContent();
        $page->addContent($cs);

        $properties = new OCProperties();
        $properties->addOCG($layer)->setDefaultConfig(name: 'Default', on: [$layer]);
        $doc->setOCProperties($properties);
    }

    /**
     * One "WxH Filter" line per image XObject found on the pages.
     *
     * @return string[]
     */
    private function imageSummary(string $pdf): array
    {
        $lines = [];
        foreach ($this->parsePdf($pdf)->extractImages() as $image) {
            $lines[] = "{$image['width']}x{$image['height']} {$image['filter']}";
        }
        sort($lines);
        return $lines;
    }

    /**
     * Every subset-tagged /BaseFont name written in the file, sorted.
     *
     * @return string[]
     */
    private function baseFontNames(string $pdf): array
    {
        preg_match_all('/\/BaseFont\s*\/(\S*\+[^\s\/>]+)/', $pdf, $m);
        $names = array_values(array_unique($m[1]));
        sort($names);
        return $names;
    }
}
