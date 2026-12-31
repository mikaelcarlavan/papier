<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\TestCase;
use Papier\PdfDocument;
use Papier\Elements\Text;
use Papier\Objects\PdfName;
use Papier\Parser\PdfParser;
use Papier\Signature\PdfSigner;

final class PdfSignerTest extends TestCase
{
    use InspectsPdf;

    private string $certPem = '';
    private string $keyPem  = '';

    protected function setUp(): void
    {
        $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($pkey === false) {
            $this->markTestSkipped('OpenSSL key generation unavailable in this environment.');
        }
        $csr  = openssl_csr_new(['commonName' => 'Papier Test', 'organizationName' => 'Papier'], $pkey, ['digest_alg' => 'sha256']);
        if ($csr === false) {
            $this->markTestSkipped('OpenSSL CSR generation unavailable.');
        }
        $x509 = openssl_csr_sign($csr, null, $pkey, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($x509, $this->certPem);
        openssl_pkey_export($pkey, $this->keyPem);
    }

    private function unsigned(): string
    {
        $doc  = PdfDocument::create();
        $doc->setTitle('Contract');
        $font = $doc->addFont('Helvetica');
        $page = $doc->addPage();
        $page->add(Text::write('I agree to the terms.')->at(72, 750)->font($font, 14));
        return $doc->toString();
    }

    public function testSignAddsValidSignatureStructure(): void
    {
        $original = $this->unsigned();
        $signer = (new PdfSigner($this->certPem, $this->keyPem))
            ->setReason('Approved')->setLocation('Paris')->setName('Papier Test');
        $signed = $signer->sign($original);

        // Incremental: original preserved as a byte-for-byte prefix.
        $this->assertStringStartsWith($original, $signed);
        $this->assertStringContainsString('/SubFilter /adbe.pkcs7.detached', $signed);
        $this->assertStringContainsString('/Type /Sig', $signed);
        $this->assertStringContainsString('/SigFlags 3', $signed);
        $this->assertSame(2, substr_count($signed, '%%EOF'));

        // ByteRange spans the whole file except the /Contents hex gap.
        $this->assertSame(1, preg_match('/\/ByteRange \[(\d+) (\d+) (\d+) (\d+)\]/', $signed, $br));
        [, $a, $b, $c, $d] = array_map('intval', $br);
        $this->assertSame(0, $a);
        $this->assertSame(strlen($signed), $c + $d);
        // The excluded gap equals the reserved hex string plus the angle brackets.
        $this->assertSame($b, strpos($signed, '/Contents <') + strlen('/Contents '));
    }

    public function testSignatureContentsIsValidDetachedPkcs7(): void
    {
        $signed = (new PdfSigner($this->certPem, $this->keyPem))->sign($this->unsigned());

        $der = $this->signatureContents($signed);

        // DER: SEQUENCE containing the PKCS#7 signedData OID 1.2.840.113549.1.7.2.
        $this->assertSame(0x30, ord($der[0]));
        $this->assertStringContainsString(hex2bin('06092a864886f70d010702'), $der);

        $this->assertOpensslVerifies($signed);
    }

    /**
     * The signer's name, the reason, the place and the contact details are
     * text strings: accented text has to reach a reader as it was given, and
     * the signature still has to cover it.
     */
    public function testSignerInformationIsWrittenAsTextStrings(): void
    {
        $signed = (new PdfSigner($this->certPem, $this->keyPem))
            ->setName('Zoé Müller')
            ->setReason('Approuvé')
            ->setLocation('Besançon')
            ->setContactInfo('zoé@example.com')
            ->sign($this->unsigned());

        $parser = $this->parsePdf($signed);
        $entry  = fn (string $key) => $this->dig($parser, $parser->getCatalog(), 'AcroForm', 'Fields', 0, 'V', $key);

        $type = $entry('Type');
        $this->assertInstanceOf(PdfName::class, $type);
        $this->assertSame('Sig', $type->getValue());
        $this->assertSame('Zoé Müller', $this->textOf($entry('Name')));
        $this->assertSame('Approuvé', $this->textOf($entry('Reason')));
        $this->assertSame('Besançon', $this->textOf($entry('Location')));
        $this->assertSame('zoé@example.com', $this->textOf($entry('ContactInfo')));

        $this->assertOpensslVerifies($signed);
    }

    /** Text made of ASCII is written as it always was. */
    public function testAsciiSignerInformationStaysALiteralString(): void
    {
        $signed = (new PdfSigner($this->certPem, $this->keyPem))
            ->setName('Papier Test')->setReason('Approved (final)')->setLocation('Paris')
            ->sign($this->unsigned());

        $this->assertStringContainsString('/Name (Papier Test)', $signed);
        $this->assertStringContainsString('/Reason (Approved \(final\))', $signed);
        $this->assertStringContainsString('/Location (Paris)', $signed);
    }

    /**
     * The DER signature held by /Contents, without the zeros that fill the
     * rest of the reserved space.
     *
     * Its length is read from its own header.  Stripping the trailing zeros
     * instead also strips the end of a signature whose last byte is 00, which
     * happens about once in 256 signatures.
     */
    private function signatureContents(string $signed): string
    {
        $start = strpos($signed, '/Contents <');
        $this->assertNotFalse($start);
        $start += strlen('/Contents <');
        $end = strpos($signed, '>', $start);
        $this->assertNotFalse($end);

        $reserved = hex2bin(substr($signed, $start, $end - $start));
        $this->assertNotFalse($reserved, '/Contents is not a hexadecimal string');
        $this->assertGreaterThan(4, strlen($reserved));

        // SEQUENCE, then its length: one byte below 0x80, or 0x80 + n followed by n bytes.
        $this->assertSame(0x30, ord($reserved[0]));
        $length = ord($reserved[1]);
        $header = 2;
        if ($length >= 0x80) {
            $bytes = $length & 0x7F;
            $this->assertGreaterThan(0, $bytes, 'a DER length is never indefinite');
            $this->assertLessThanOrEqual(4, $bytes);
            $length = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $length = ($length << 8) | ord($reserved[2 + $i]);
            }
            $header += $bytes;
        }

        $der = substr($reserved, 0, $header + $length);
        $this->assertSame($header + $length, strlen($der), 'the signature is longer than the space reserved for it');
        $this->assertSame('', trim(substr($reserved, $header + $length), "\x00"), 'only zeros may follow the signature');

        return $der;
    }

    /**
     * Cryptographic verification by the OpenSSL command line, when there is
     * one: the signature of /Contents has to be the one of the bytes that
     * /ByteRange designates.
     */
    private function assertOpensslVerifies(string $signed): void
    {
        $this->assertSame(1, preg_match('/\/ByteRange \[(\d+) (\d+) (\d+) (\d+)\]/', $signed, $br));
        [, $a, $b, $c, $d] = array_map('intval', $br);
        $signedData = substr($signed, $a, $b) . substr($signed, $c, $d);
        $der        = $this->signatureContents($signed);

        if (!function_exists('exec')) {
            return;
        }
        $dir = sys_get_temp_dir();
        $df = tempnam($dir, 'd'); $sf = tempnam($dir, 's'); $cf = tempnam($dir, 'c');
        file_put_contents($df, $signedData);
        file_put_contents($sf, $der);
        file_put_contents($cf, $this->certPem);
        $out = []; $rc = 0;
        exec('openssl smime -verify -binary -inform DER -in ' . escapeshellarg($sf)
            . ' -content ' . escapeshellarg($df) . ' -noverify -certfile ' . escapeshellarg($cf)
            . ' -out /dev/null 2>&1', $out, $rc);
        @unlink($df); @unlink($sf); @unlink($cf);
        if ($rc === 127) {
            return; // openssl CLI not installed
        }
        $this->assertSame(0, $rc, 'openssl verification failed: ' . implode(' ', $out));
    }

    public function testSignedPdfStillParses(): void
    {
        $signed = (new PdfSigner($this->certPem, $this->keyPem))->sign($this->unsigned());
        $parser = new PdfParser($signed);
        $parser->parse();
        $this->assertSame(1, $parser->getPageCount());
        $this->assertSame('Contract', $parser->getTitle());
        $this->assertStringContainsString('I agree', $parser->extractText());
    }
}
