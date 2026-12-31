<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\TestCase;
use Papier\Content\ContentStream;
use Papier\Encryption\{EncryptionAlgorithm, StandardSecurityHandler};
use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfName, PdfString};
use Papier\OptionalContent\{OCGroup, OCMembership, OCProperties};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;

/**
 * An optional content group is identified by its object: the /OCProperties
 * catalogue, its default configuration and the page content all have to refer
 * to the same indirect object (ISO 32000-1 §8.11).  Inline copies are
 * unrelated dictionaries, so a reader cannot tell which layer is off.
 */
final class OptionalContentTest extends TestCase
{
    use InspectsPdf;

    public function testGroupsAreSharedIndirectObjects(): void
    {
        $pdf    = $this->documentWithLayers()->toString();
        $parser = $this->parsePdf($pdf);

        $this->assertSame(2, substr_count($pdf, '/Type /OCG'), 'each group must be written exactly once');
        $this->assertLayerStructure($parser);
    }

    public function testGroupsAreSharedIndirectObjectsWithObjectStreams(): void
    {
        $pdf = $this->documentWithLayers()->useObjectStreams()->toString();

        $this->assertLayerStructure($this->parsePdf($pdf));
    }

    public function testGroupsAreSharedIndirectObjectsWhenEncrypted(): void
    {
        $pdf = $this->documentWithLayers()
            ->encrypt('secret', 'owner', StandardSecurityHandler::PERM_ALL, EncryptionAlgorithm::Aes_128)
            ->toString();

        $this->assertLayerStructure($this->parsePdf($pdf, 'secret'));
    }

    private function assertLayerStructure(PdfParser $parser): void
    {
        $catalog = $parser->getCatalog();

        $ocgs = $this->dig($parser, $catalog, 'OCProperties', 'OCGs');
        $this->assertInstanceOf(PdfArray::class, $ocgs);
        $this->assertCount(2, $ocgs);

        $numbers = [];
        foreach ($ocgs->getItems() as $i => $item) {
            $this->assertInstanceOf(PdfIndirectReference::class, $item, "/OCGs[$i] must be an indirect reference");
            $numbers[] = $item->getObjectNumber();

            $group = $parser->resolve($item);
            $this->assertInstanceOf(PdfDictionary::class, $group);
            $type = $group->get('Type');
            $this->assertInstanceOf(PdfName::class, $type);
            $this->assertSame('OCG', $type->getValue());
        }
        $this->assertNotSame($numbers[0], $numbers[1]);

        // Group names are strings: they only read back if each group was
        // encrypted as the object it is written as.
        $this->assertSame('Visible', $this->textOf($this->dig($parser, $catalog, 'OCProperties', 'OCGs', 0, 'Name')));
        $this->assertSame('Hidden', $this->textOf($this->dig($parser, $catalog, 'OCProperties', 'OCGs', 1, 'Name')));

        // Default configuration.
        $this->assertReferenceTo(
            $numbers[0],
            $this->dig($parser, $catalog, 'OCProperties', 'D', 'ON', 0),
            'the group listed in /D /ON',
        );
        $this->assertReferenceTo(
            $numbers[1],
            $this->dig($parser, $catalog, 'OCProperties', 'D', 'OFF', 0),
            'the group listed in /D /OFF',
        );

        // Page content refers to the groups through /Properties.
        $page = $parser->getPages()[0];
        $this->assertReferenceTo(
            $numbers[0],
            $this->dig($parser, $page, 'Resources', 'Properties', 'OCVisible'),
            'the /Properties entry of the visible layer',
        );
        $this->assertReferenceTo(
            $numbers[1],
            $this->dig($parser, $page, 'Resources', 'Properties', 'OCHidden'),
            'the /Properties entry of the hidden layer',
        );

        // A membership dictionary refers to the same groups.
        $this->assertReferenceTo(
            $numbers[0],
            $this->dig($parser, $page, 'Resources', 'Properties', 'OCBoth', 'OCGs', 0),
            'the first group of the membership dictionary',
        );
        $this->assertReferenceTo(
            $numbers[1],
            $this->dig($parser, $page, 'Resources', 'Properties', 'OCBoth', 'OCGs', 1),
            'the second group of the membership dictionary',
        );
    }

    private function documentWithLayers(): PdfDocument
    {
        $doc  = PdfDocument::create();
        $doc->addFont('Helvetica', 'F1');
        $page = $doc->addPage();

        $visible = new OCGroup('Visible');
        $hidden  = new OCGroup('Hidden');
        $both    = new OCMembership([$visible->getDictionary(), $hidden->getDictionary()], 'AllOn');

        $page->getResources()->addProperties('OCVisible', $visible->getDictionary());
        $page->getResources()->addProperties('OCHidden', $hidden->getDictionary());
        $page->getResources()->addProperties('OCBoth', $both->getDictionary());

        $cs = new ContentStream();
        foreach (['OCVisible' => 760, 'OCHidden' => 720, 'OCBoth' => 680] as $name => $y) {
            $cs->beginMarkedContentProps('OC', $name);
            $cs->beginText()->setFont('F1', 18)->setTextPosition(72, $y)->showText($name)->endText();
            $cs->endMarkedContent();
        }
        $page->addContent($cs);

        $properties = new OCProperties();
        $properties->addOCG($visible)
                   ->addOCG($hidden)
                   ->setDefaultConfig(name: 'Default', on: [$visible], off: [$hidden]);
        $doc->setOCProperties($properties);

        return $doc;
    }

    /** Decode a UTF-16BE (BOM) text string. */
    private function textOf(?\Papier\Objects\PdfObject $string): string
    {
        $this->assertInstanceOf(PdfString::class, $string);
        $value = $string->getValue();
        $this->assertStringStartsWith("\xFE\xFF", $value);

        return mb_convert_encoding(substr($value, 2), 'UTF-8', 'UTF-16BE');
    }
}
