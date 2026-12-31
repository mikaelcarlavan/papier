<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Action\GoToAction;
use Papier\Annotation\LinkAnnotation;
use Papier\Destination\{FitDestination, XYZDestination};
use Papier\Elements\Text;
use Papier\Encryption\{EncryptionAlgorithm, StandardSecurityHandler};
use Papier\Objects\{PdfIndirectReference, PdfName};
use Papier\PdfDocument;
use Papier\Structure\{PdfOutline, PdfOutlineItem, PdfPage};

/**
 * A destination names its page by an indirect reference to the page object
 * (ISO 32000-1 §12.3.2.2).  Writing a copy of the page dictionary inline
 * instead yields a destination that leads nowhere.
 */
final class DestinationTest extends TestCase
{
    use InspectsPdf;

    #[DataProvider('outputModes')]
    public function testOutlineDestinationsReferenceThePageObjects(\Closure $configure, ?string $password): void
    {
        [$doc, $p1, $p2] = $this->twoPageDocument();
        $this->addOutline($doc, $p1, $p2);
        $configure($doc);

        $parser  = $this->parsePdf($doc->toString(), $password);
        $pages   = $this->pageObjectNumbers($parser);
        $catalog = $parser->getCatalog();

        $this->assertCount(2, $pages);
        $this->assertReferenceTo(
            $pages[0],
            $this->dig($parser, $catalog, 'Outlines', 'First', 'Dest', 0),
            'the page of the "Chapter 1" destination',
        );
        $this->assertReferenceTo(
            $pages[1],
            $this->dig($parser, $catalog, 'Outlines', 'First', 'First', 'Dest', 0),
            'the page of the "Section 1.1" destination',
        );
        $this->assertReferenceTo(
            $pages[1],
            $this->dig($parser, $catalog, 'Outlines', 'Last', 'Dest', 0),
            'the page of the "Chapter 2" destination',
        );

        $outlines = $parser->getOutlines();
        $this->assertSame('Chapter 1', $outlines[0]['title']);
        $this->assertSame('Section 1.1', $outlines[0]['children'][0]['title']);
        $this->assertSame('Chapter 2', $outlines[1]['title']);
    }

    public function testPageDictionariesAreNotCopiedIntoDestinations(): void
    {
        [$doc, $p1, $p2] = $this->twoPageDocument();
        $this->addOutline($doc, $p1, $p2);
        $doc->addNamedDestination('intro', $p2, 0, 800);
        $doc->setOpenDestination($p1);

        $pdf = $doc->toString();

        $this->assertSame(
            2,
            preg_match_all('/\/Type \/Page(?![A-Za-z])/', $pdf),
            'a two-page document must contain exactly two page dictionaries',
        );
    }

    public function testTopLevelOutlineItemsPointToTheOutlinesRoot(): void
    {
        [$doc, $p1, $p2] = $this->twoPageDocument();
        $this->addOutline($doc, $p1, $p2);

        $parser  = $this->parsePdf($doc->toString());
        $catalog = $parser->getCatalog();

        $root = $catalog->get('Outlines');
        $this->assertInstanceOf(PdfIndirectReference::class, $root);
        $type = $this->dig($parser, $catalog, 'Outlines', 'Type');
        $this->assertInstanceOf(PdfName::class, $type);
        $this->assertSame('Outlines', $type->getValue());

        $this->assertReferenceTo(
            $root->getObjectNumber(),
            $this->dig($parser, $catalog, 'Outlines', 'First', 'Parent'),
            'the /Parent of the first top-level item',
        );
        $this->assertReferenceTo(
            $root->getObjectNumber(),
            $this->dig($parser, $catalog, 'Outlines', 'Last', 'Parent'),
            'the /Parent of the last top-level item',
        );

        $chapter = $this->dig($parser, $catalog, 'Outlines', 'First');
        $this->assertInstanceOf(PdfIndirectReference::class, $chapter);
        $this->assertReferenceTo(
            $chapter->getObjectNumber(),
            $this->dig($parser, $catalog, 'Outlines', 'First', 'First', 'Parent'),
            'the /Parent of a nested item',
        );
    }

    public function testNamedDestinationAndOpenActionReferenceThePageObject(): void
    {
        [$doc, , $p2] = $this->twoPageDocument();
        $doc->addNamedDestination('intro', $p2, 0, 800);
        $doc->setOpenDestination($p2);

        $parser  = $this->parsePdf($doc->toString());
        $pages   = $this->pageObjectNumbers($parser);
        $catalog = $parser->getCatalog();

        $this->assertReferenceTo(
            $pages[1],
            $this->dig($parser, $catalog, 'OpenAction', 0),
            'the page of /OpenAction',
        );
        $this->assertReferenceTo(
            $pages[1],
            $this->dig($parser, $catalog, 'Names', 'Dests', 'Names', 1, 0),
            'the page of the named destination',
        );
    }

    public function testLinkDestinationAndGoToActionReferenceThePageObject(): void
    {
        [$doc, $p1, $p2] = $this->twoPageDocument();

        $link = new LinkAnnotation(72, 700, 200, 720);
        $link->setDestination(XYZDestination::create($p2->getDictionary(), 0, 841));
        $p1->addAnnotation($link);

        $jump = new LinkAnnotation(72, 660, 200, 680);
        $jump->setAction(new GoToAction(FitDestination::create($p2->getDictionary())));
        $p1->addAnnotation($jump);

        $parser = $this->parsePdf($doc->toString());
        $pages  = $this->pageObjectNumbers($parser);
        $page1  = $parser->getPages()[0];

        $this->assertReferenceTo(
            $pages[1],
            $this->dig($parser, $page1, 'Annots', 0, 'Dest', 0),
            'the page of the link /Dest',
        );
        $this->assertReferenceTo(
            $pages[1],
            $this->dig($parser, $page1, 'Annots', 1, 'A', 'D', 0),
            'the page of the GoTo action /D',
        );
    }

    /**
     * qpdf is an independent reader: it resolves each outline destination to a
     * page position, which it can only do when the destination references a
     * page object of the document.
     */
    public function testQpdfResolvesOutlineDestinationsToPages(): void
    {
        $qpdf = trim((string) shell_exec('command -v qpdf 2>/dev/null'));
        if ($qpdf === '') {
            $this->markTestSkipped('qpdf not available.');
        }

        [$doc, $p1, $p2] = $this->twoPageDocument();
        $this->addOutline($doc, $p1, $p2);

        [$exitCode, $json, $errors] = $this->withPdfFile(
            $doc->toString(),
            static function (string $file) use ($qpdf): array {
                $errorFile = $file . '.err';
                exec(
                    escapeshellarg($qpdf) . ' --json --json-key=outlines ' . escapeshellarg($file)
                        . ' 2> ' . escapeshellarg($errorFile),
                    $output,
                    $exitCode,
                );
                return [$exitCode, implode("\n", $output), (string) @file_get_contents($errorFile)];
            },
        );

        $this->assertSame(0, $exitCode, "qpdf --json reported problems:\n" . $errors);

        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $outlines = $data['outlines'] ?? null;
        $this->assertIsArray($outlines);
        $this->assertCount(2, $outlines);

        $this->assertSame(1, $outlines[0]['destpageposfrom1'], 'Chapter 1 leads to page 1');
        $this->assertSame(2, $outlines[0]['kids'][0]['destpageposfrom1'], 'Section 1.1 leads to page 2');
        $this->assertSame(2, $outlines[1]['destpageposfrom1'], 'Chapter 2 leads to page 2');
    }

    /** @return array<string, array{0: \Closure, 1: ?string}> */
    public static function outputModes(): array
    {
        return [
            'classic xref' => [
                static function (PdfDocument $doc): void {},
                null,
            ],
            'object streams' => [
                static function (PdfDocument $doc): void { $doc->useObjectStreams(); },
                null,
            ],
            'encrypted' => [
                static function (PdfDocument $doc): void {
                    $doc->encrypt('secret', 'owner', StandardSecurityHandler::PERM_ALL, EncryptionAlgorithm::Aes_128);
                },
                'secret',
            ],
        ];
    }

    /** @return array{0: PdfDocument, 1: PdfPage, 2: PdfPage} */
    private function twoPageDocument(): array
    {
        $doc  = PdfDocument::create();
        $font = $doc->addFont('Helvetica');

        $p1 = $doc->addPage();
        $p1->add(Text::write('Page one')->at(72, 750)->font($font, 18));
        $p2 = $doc->addPage();
        $p2->add(Text::write('Page two')->at(72, 750)->font($font, 18));

        return [$doc, $p1, $p2];
    }

    private function addOutline(PdfDocument $doc, PdfPage $p1, PdfPage $p2): void
    {
        $chapter = new PdfOutlineItem('Chapter 1');
        $chapter->setDestination(XYZDestination::create($p1->getDictionary(), 0, 841));

        $section = new PdfOutlineItem('Section 1.1');
        $section->setDestination(FitDestination::create($p2->getDictionary()));
        $chapter->addChild($section);

        $second = new PdfOutlineItem('Chapter 2');
        $second->setDestination(XYZDestination::create($p2->getDictionary(), 0, 841));

        $outline = new PdfOutline();
        $outline->addItem($chapter)->addItem($second);
        $doc->setOutline($outline);
    }
}
