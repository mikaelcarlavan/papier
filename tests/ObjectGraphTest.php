<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\TestCase;
use Papier\Annotation\{LinkAnnotation, PopupAnnotation, TextAnnotation};
use Papier\Color\IccProfile;
use Papier\Content\ContentStream;
use Papier\Graphics\Color\ICCBased;
use Papier\Objects\{PdfArray, PdfDictionary, PdfIndirectReference, PdfInteger, PdfName, PdfStream};
use Papier\PdfDocument;

/**
 * How the writer turns the objects the caller nests into each other into
 * indirect objects and references.
 */
final class ObjectGraphTest extends TestCase
{
    use InspectsPdf;

    public function testStreamNestedInAnAnnotationBecomesAnIndirectObject(): void
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();

        $appearance = $this->formXObject('0 0 1 rg 0 0 20 20 re f');
        $link       = new LinkAnnotation(72, 700, 92, 720);
        $link->setAppearance($appearance);
        $page->addAnnotation($link);

        $parser = $this->parsePdf($doc->toString());

        $normal = $this->dig($parser, $parser->getPages()[0], 'Annots', 0, 'AP', 'N');
        $this->assertInstanceOf(PdfIndirectReference::class, $normal, 'a stream is always an indirect object');
        $stream = $parser->resolve($normal);
        $this->assertInstanceOf(PdfStream::class, $stream);
        $this->assertSame('0 0 1 rg 0 0 20 20 re f', $stream->decode());

        // The annotation the caller built still holds its stream.
        $ap = $link->getDictionary()->get('AP');
        $this->assertInstanceOf(PdfDictionary::class, $ap);
        $this->assertSame($appearance, $ap->get('N'));
    }

    public function testStreamNestedInAResourceArrayBecomesAnIndirectObject(): void
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();

        // An ICC-based colour space is an array holding its profile stream.
        $icc = new ICCBased(IccProfile::srgb(), 3);
        $page->getResources()->addColorSpace('CS1', $icc->toPdfObject());

        $parser = $this->parsePdf($doc->toString());

        $profile = $this->dig($parser, $parser->getPages()[0], 'Resources', 'ColorSpace', 'CS1', 1);
        $this->assertInstanceOf(PdfIndirectReference::class, $profile, 'a stream is always an indirect object');
        $stream = $parser->resolve($profile);
        $this->assertInstanceOf(PdfStream::class, $stream);
        $this->assertSame(IccProfile::srgb(), $stream->decode());
    }

    public function testStreamSharedByTwoPagesIsWrittenOnce(): void
    {
        $doc    = PdfDocument::create();
        $shared = $this->formXObject('1 0 0 rg 0 0 50 50 re f');

        foreach ([$doc->addPage(), $doc->addPage()] as $page) {
            $page->getResources()->addXObject('Fm1', $shared);
            $cs = new ContentStream();
            $cs->save()->drawXObject('Fm1')->restore();
            $page->addContent($cs);
        }

        $pdf    = $doc->toString();
        $parser = $this->parsePdf($pdf);
        $pages  = $parser->getPages();

        $first  = $this->dig($parser, $pages[0], 'Resources', 'XObject', 'Fm1');
        $second = $this->dig($parser, $pages[1], 'Resources', 'XObject', 'Fm1');
        $this->assertInstanceOf(PdfIndirectReference::class, $first);
        $this->assertInstanceOf(PdfIndirectReference::class, $second);
        $this->assertSame($first->getObjectNumber(), $second->getObjectNumber());
        $this->assertSame(1, substr_count($pdf, '/Subtype /Form'), 'the shared form must be written once');
    }

    public function testAnnotationAndItsPopupReferenceEachOther(): void
    {
        $doc  = PdfDocument::create();
        $page = $doc->addPage();

        $note  = new TextAnnotation(500, 745, 520, 765);
        $popup = new PopupAnnotation(300, 600, 500, 740);
        $note->setContents('A note')->setPopup($popup->getDictionary())->setPage($page->getDictionary());
        $popup->setParent($note->getDictionary());
        $page->addAnnotation($note)->addAnnotation($popup);

        $parser = $this->parsePdf($doc->toString());
        $pageNo = $this->pageObjectNumbers($parser)[0];
        $annots = $this->dig($parser, $parser->getPages()[0], 'Annots');
        $this->assertInstanceOf(PdfArray::class, $annots);
        $this->assertCount(2, $annots);

        [$noteRef, $popupRef] = $annots->getItems();
        $this->assertInstanceOf(PdfIndirectReference::class, $noteRef);
        $this->assertInstanceOf(PdfIndirectReference::class, $popupRef);

        $this->assertReferenceTo(
            $popupRef->getObjectNumber(),
            $this->dig($parser, $noteRef, 'Popup'),
            'the /Popup of the note',
        );
        $this->assertReferenceTo(
            $noteRef->getObjectNumber(),
            $this->dig($parser, $popupRef, 'Parent'),
            'the /Parent of the popup',
        );
        $this->assertReferenceTo($pageNo, $this->dig($parser, $noteRef, 'P'), 'the /P of the note');
    }

    private function formXObject(string $content): PdfStream
    {
        $form = new PdfStream();
        $dict = $form->getDictionary();
        $dict->set('Type', new PdfName('XObject'));
        $dict->set('Subtype', new PdfName('Form'));
        $bbox = new PdfArray();
        foreach ([0, 0, 50, 50] as $v) {
            $bbox->add(new PdfInteger($v));
        }
        $dict->set('BBox', $bbox);
        $form->setData($content);

        return $form;
    }
}
