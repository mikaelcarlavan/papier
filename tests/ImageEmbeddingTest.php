<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Elements\Image;
use Papier\Encryption\{EncryptionAlgorithm, StandardSecurityHandler};
use Papier\Objects\{PdfIndirectReference, PdfStream};
use Papier\Parser\PdfParser;
use Papier\PdfDocument;

/**
 * A PNG with an alpha channel is written as a colour image plus a soft mask.
 * Each stream has to be written once, as one object, encrypted once.
 */
final class ImageEmbeddingTest extends TestCase
{
    use InspectsPdf;

    public function testAlphaPngIsWrittenAsOneImageAndOneMask(): void
    {
        $pdf = $this->documentWithAlphaPng()->toString();

        $this->assertSame(
            2,
            substr_count($pdf, '/Subtype /Image'),
            'an RGBA PNG must yield exactly two image streams: the colour image and its soft mask',
        );

        $parser = $this->parsePdf($pdf);
        [$image, $mask] = $this->imageAndMask($parser);
        $this->assertSame(Fixtures::rgbSamples(), $image->decode());
        $this->assertSame(Fixtures::alphaSamples(), $mask->decode());
    }

    #[DataProvider('algorithms')]
    public function testAlphaPngSurvivesEncryption(EncryptionAlgorithm $algorithm): void
    {
        $pdf = $this->documentWithAlphaPng()
            ->encrypt('secret', 'owner', StandardSecurityHandler::PERM_ALL, $algorithm)
            ->toString();

        $parser = $this->parsePdf($pdf, 'secret');
        [$image, $mask] = $this->imageAndMask($parser);

        $this->assertSame(Fixtures::rgbSamples(), $image->decode(), 'colour samples after decryption');
        $this->assertSame(Fixtures::alphaSamples(), $mask->decode(), 'alpha samples after decryption');
    }

    public function testJpegSurvivesEncryption(): void
    {
        $doc = PdfDocument::create();
        $doc->addPage()->add(Image::fromJpeg(Fixtures::jpeg())->at(72, 700)->size(40, 40));
        $pdf = $doc->encrypt('secret', 'owner')->toString();

        $images = $this->parsePdf($pdf, 'secret')->extractImages();

        $this->assertCount(1, $images);
        $this->assertSame('DCTDecode', $images[0]['filter']);
        $this->assertSame(Fixtures::jpeg(), $images[0]['data']);
    }

    /**
     * qpdf is an independent reader: its --check decrypts and decodes every
     * stream of the file.
     */
    #[DataProvider('algorithms')]
    public function testQpdfDecodesEveryStreamOfAnEncryptedDocumentWithAlphaPng(EncryptionAlgorithm $algorithm): void
    {
        $qpdf = trim((string) shell_exec('command -v qpdf 2>/dev/null'));
        if ($qpdf === '') {
            $this->markTestSkipped('qpdf not available.');
        }

        $pdf = $this->documentWithAlphaPng()
            ->encrypt('secret', 'owner', StandardSecurityHandler::PERM_ALL, $algorithm)
            ->toString();

        $file = tempnam(sys_get_temp_dir(), 'papier_img_');
        $this->assertNotFalse($file);
        try {
            file_put_contents($file, $pdf);
            exec(
                escapeshellarg($qpdf) . ' --password=secret --check ' . escapeshellarg($file) . ' 2>&1',
                $output,
                $exitCode,
            );
        } finally {
            @unlink($file);
        }

        $this->assertSame(0, $exitCode, "qpdf --check reported problems:\n" . implode("\n", $output));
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

    private function documentWithAlphaPng(): PdfDocument
    {
        $doc = PdfDocument::create();
        $doc->setTitle('Alpha');
        $doc->addPage()->add(Image::fromPng(Fixtures::rgbaPng())->at(72, 700)->size(80, 60));
        return $doc;
    }

    /**
     * The colour image of page 1 (the XObject carrying an /SMask) and its mask.
     *
     * @return array{0: PdfStream, 1: PdfStream}
     */
    private function imageAndMask(PdfParser $parser): array
    {
        $xobjects = $parser->resolve($this->dig($parser, $parser->getPages()[0], 'Resources', 'XObject'));
        $this->assertInstanceOf(\Papier\Objects\PdfDictionary::class, $xobjects);

        foreach ($xobjects->getEntries() as $entry) {
            $this->assertInstanceOf(PdfIndirectReference::class, $entry, 'an image XObject must be an indirect object');
            $image = $parser->resolve($entry);
            $this->assertInstanceOf(PdfStream::class, $image);

            $maskRef = $image->getDictionary()->get('SMask');
            if ($maskRef === null) {
                continue;
            }
            $this->assertInstanceOf(PdfIndirectReference::class, $maskRef, '/SMask must be an indirect reference');
            $mask = $parser->resolve($maskRef);
            $this->assertInstanceOf(PdfStream::class, $mask);

            return [$image, $mask];
        }

        $this->fail('page 1 has no image XObject with a soft mask');
    }
}
