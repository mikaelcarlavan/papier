<?php

declare(strict_types=1);

namespace Papier\Writer;

use Papier\AcroForm\{AcroForm, CheckBoxField, FormField, RadioButtonField};
use Papier\Annotation\Annotation;
use Papier\Appearance\{AnnotationAppearance, AppearanceContext, AppearanceFont, DefaultAppearance, FieldAppearance};
use Papier\Content\ContentStream;
use Papier\Encryption\StandardSecurityHandler;
use Papier\Font\{Font, TrueTypeFont, Type1Font, Type3Font};
use Papier\Graphics\Image\{JpegImage, PngImage};
use Papier\Graphics\Pattern\TilingPattern;
use Papier\Graphics\Shading\Shading;
use Papier\Graphics\Transparency\ExtGState;
use Papier\LogicalStructure\{StructElement, StructTreeRoot};
use Papier\Metadata\{DocumentInfo, XmpMetadata};
use Papier\Objects\{
    PdfArray, PdfBoolean, PdfDictionary, PdfIndirectReference,
    PdfInteger, PdfName, PdfNull, PdfObject, PdfReal, PdfStream, PdfString
};
use Papier\OptionalContent\OCProperties;
use Papier\Structure\{PdfOutline, PdfOutlineItem, PdfPage, PdfResources};

/**
 * PDF document writer (ISO 32000-1 §7.5).
 *
 * Assembles all PDF objects into a complete, valid PDF byte stream:
 * 1. %PDF-x.x header
 * 2. Indirect object body
 * 3. Cross-reference table (or stream for PDF 1.5+)
 * 4. Trailer dictionary
 * 5. %%EOF marker
 */
final class PdfWriter
{
    private string  $version   = '1.7';
    private bool    $useObjectStreams = false;
    /** PDF/A identification [part, conformance] or null. */
    private ?array  $pdfa      = null;
    /** @var array<int, PdfObject>  object number → object */
    private array   $objects   = [];
    private int     $nextObjNum = 1;
    /** @var array<int, int>  object number → byte offset */
    private array   $offsets   = [];
    /** @var array<int, int>  spl_object_id(page dict) → object number */
    private array   $pageObjNumByDict = [];
    /**
     * Object number of every instance written as an indirect object in the
     * current generation.  It is what lets a nested occurrence of such an
     * instance be written as a reference to it (see {@see resolveObjects()}).
     *
     * @var \SplObjectStorage<PdfObject, int>
     */
    private \SplObjectStorage $objectNumbers;

    // Document components
    /** @var PdfPage[] */
    private array   $pages     = [];
    private ?DocumentInfo    $info        = null;
    private ?XmpMetadata     $xmp         = null;
    private ?PdfOutline      $outline     = null;
    private ?AcroForm        $acroForm    = null;
    private ?OCProperties    $ocProperties = null;
    private ?StructTreeRoot  $structTree  = null;
    private ?StandardSecurityHandler $securityHandler = null;

    // Viewer preferences
    private ?PdfDictionary   $viewerPrefs = null;

    // Named destinations: name → PdfArray destination
    /** @var array<string, PdfArray> */
    private array $namedDests = [];

    // Open action (destination array or action dictionary)
    private ?PdfObject $openAction = null;

    // Page labels: number tree  [pageIndex => labelDict, ...]
    /** @var array<int, PdfDictionary> */
    private array $pageLabels = [];

    // Embedded file attachments: display name → [data, mimeType]
    /** @var array<string, array{data:string,mime:string}> */
    private array $embeddedFiles = [];

    // Font registry: resource name → (Font, registered object number)
    /** @var array<string, array{font: Font, objNum: int}> */
    private array $fontRegistry = [];

    /** Whether a field or an annotation that has no appearance stream is given one. */
    private bool $generateAppearances = true;

    /**
     * What generate() adds to a form field or to an annotation when it writes
     * it — `AP`, and with it `AS` or a widened `Rect` — keyed by the dictionary
     * the document model holds.  The model itself is left as it is.
     *
     * @var \SplObjectStorage<PdfObject, array<string, PdfObject>>
     */
    private \SplObjectStorage $appearances;

    /**
     * Standard fonts the appearance streams fall back on, by base font name.
     *
     * @var array<string, Type1Font>
     */
    private array $fallbackFonts = [];

    /**
     * The fonts that the default appearances of the form's fields select, by
     * resource name: what `/DR` has to hold.
     *
     * @var array<string, AppearanceFont>
     */
    private array $formFonts = [];

    public function __construct(string $version = '1.7')
    {
        $this->version       = $version;
        $this->objectNumbers = new \SplObjectStorage();
        $this->appearances   = new \SplObjectStorage();
    }

    /**
     * Choose whether the form fields and the annotations that have no
     * appearance stream are given one, drawn from what their dictionary says
     * (ISO 32000-1 §12.5.5).  On by default.
     *
     * An appearance stream is what a viewer draws: without one it either
     * shows nothing or makes up an appearance of its own.  A field or an
     * annotation that already has an `/AP` entry always keeps it.
     */
    public function setGenerateAppearances(bool $enabled = true): static
    {
        $this->generateAppearances = $enabled;
        return $this;
    }

    /**
     * Enable object streams + a cross-reference stream (PDF 1.5+, §7.5.7–§7.5.8)
     * for smaller output.  Ignored when the document is encrypted.  When enabled,
     * the header version is bumped to at least 1.5.
     */
    public function setUseObjectStreams(bool $enabled = true): static
    {
        $this->useObjectStreams = $enabled;
        if ($enabled && version_compare($this->version, '1.5', '<')) {
            $this->version = '1.5';
        }
        return $this;
    }

    /**
     * Mark the document for PDF/A conformance (§14.11.5 + ISO 19005), adding an
     * sRGB OutputIntent.  Caller must ensure all fonts are embedded and avoid
     * disallowed features.  PDF/A-1 forbids object streams.
     */
    public function enablePdfA(int $part = 2, string $conformance = 'B'): static
    {
        $this->pdfa = [$part, strtoupper($conformance)];
        // PDF/A-1 → PDF 1.4; PDF/A-2/3 → PDF 1.7.
        $this->version = $part === 1 ? '1.4' : '1.7';
        if ($part === 1) {
            $this->useObjectStreams = false; // not allowed in PDF/A-1
        }
        return $this;
    }

    // ── Page management ───────────────────────────────────────────────────────

    public function addPage(PdfPage $page): static
    {
        $this->pages[] = $page;
        return $this;
    }

    /** @return PdfPage[] */
    public function getPages(): array { return $this->pages; }

    // ── Document metadata ─────────────────────────────────────────────────────

    public function setInfo(DocumentInfo $info): static { $this->info = $info; return $this; }
    public function setXmpMetadata(XmpMetadata $xmp): static { $this->xmp = $xmp; return $this; }
    public function setOutline(PdfOutline $outline): static { $this->outline = $outline; return $this; }
    public function setAcroForm(AcroForm $form): static { $this->acroForm = $form; return $this; }
    public function setOCProperties(OCProperties $oc): static { $this->ocProperties = $oc; return $this; }
    public function setStructTree(StructTreeRoot $st): static { $this->structTree = $st; return $this; }
    public function setViewerPreferences(PdfDictionary $vp): static { $this->viewerPrefs = $vp; return $this; }

    /**
     * Register a named destination.
     *
     * The name can then be used in GoTo / GoToR actions or outline items.
     *
     * @param string   $name  Unique destination name.
     * @param PdfArray $dest  Destination array (e.g. from {@see XYZDestination::create()}).
     */
    public function addNamedDestination(string $name, PdfArray $dest): static
    {
        $this->namedDests[$name] = $dest;
        return $this;
    }

    /**
     * Set the action or destination to use when the document is opened.
     *
     * Pass a destination array (e.g. from XYZDestination::create()) or an
     * action dictionary.
     *
     * @param PdfObject $action  Destination array or action dictionary.
     */
    public function setOpenAction(PdfObject $action): static
    {
        $this->openAction = $action;
        return $this;
    }

    /**
     * Add a page-label range to the document's /PageLabels number tree.
     *
     * @param int           $startPage   0-based page index where this range starts.
     * @param PdfDictionary $labelDict   Label dictionary (`/S`, `/P`, `/St` entries).
     */
    public function addPageLabel(int $startPage, PdfDictionary $labelDict): static
    {
        $this->pageLabels[$startPage] = $labelDict;
        return $this;
    }

    /**
     * Embed a file attachment in the PDF.
     *
     * The file is accessible via the PDF viewer's "Attachments" panel
     * (§7.11.4, /Names /EmbeddedFiles).
     *
     * @param string $filename  Display name shown in the viewer.
     * @param string $data      Raw file contents.
     * @param string $mimeType  MIME type (e.g. `text/plain`, `application/json`).
     */
    public function attachFile(string $filename, string $data, string $mimeType = 'application/octet-stream'): static
    {
        $this->embeddedFiles[$filename] = ['data' => $data, 'mime' => $mimeType];
        return $this;
    }

    public function setEncryption(StandardSecurityHandler $handler): static
    {
        $this->securityHandler = $handler;
        return $this;
    }

    // ── Font registration ─────────────────────────────────────────────────────

    /**
     * Register a font globally (it will be available on all pages unless
     * per-page resources override it).  Returns the resource name.
     */
    public function registerFont(Font $font, string $name = ''): string
    {
        if ($name === '') {
            $name = 'F' . (count($this->fontRegistry) + 1);
        }
        $font->setResourceName($name);
        $this->fontRegistry[$name] = ['font' => $font, 'objNum' => -1];
        return $name;
    }

    /**
     * Return the {@see Font} metrics object registered under a resource name,
     * or null if the name is unknown.  Used for render-time text measurement.
     */
    public function getFontMetrics(string $name): ?Font
    {
        return $this->fontRegistry[$name]['font'] ?? null;
    }

    // ── PDF generation ────────────────────────────────────────────────────────

    /**
     * Generate the complete PDF byte stream.
     */
    public function generate(): string
    {
        if ($this->pdfa !== null && $this->securityHandler !== null) {
            throw new \LogicException('PDF/A documents must not be encrypted.');
        }

        $this->resetState();

        // 1. Generate document file identifier
        $fileId = md5(uniqid('', true) . microtime(true), true);

        // 2. Build encryption dictionary (if configured)
        $encryptObjNum = null;
        if ($this->securityHandler !== null) {
            $encryptDict = $this->securityHandler->buildEncryptDictionary($fileId);
            $encryptObjNum = $this->allocateObject($encryptDict);
        }

        // 3. Lay out the appearance streams of the form fields and of the
        //    annotations.  It has to come before the fonts: a subset font
        //    keeps the glyphs of the text that was encoded by then.
        $this->prepareAppearances();

        //    Build fonts
        $fontObjNums = $this->buildFontObjects();
        foreach ($this->fallbackFonts as $font) {
            $this->allocateOnce($font->getDictionary());
        }

        // 4. Build AcroForm fields FIRST so field object numbers are available
        //    when building page /Annots arrays (merged field+widget approach).
        $acroFormDict = null;
        if ($this->acroForm !== null) {
            $acroFormDict = $this->buildAcroForm();
        }

        // 5. Build pages
        [$pageTreeObjNum, $pageObjNums] = $this->buildPageTree($fontObjNums);

        // 6. Build info dictionary
        $infoObjNum = null;
        if ($this->info !== null) {
            $infoObjNum = $this->allocateObject($this->info->getDictionary());
        }

        // 7. Build XMP metadata stream
        $xmpObjNum = null;
        if ($this->xmp !== null) {
            $xmpObjNum = $this->allocateObject($this->xmp->getStream());
        }

        // 8. Build outlines (bookmarks)
        $outlinesObjNum = null;
        if ($this->outline !== null) {
            $outlinesObjNum = $this->buildOutlines();
        }

        // 9. Optional content properties.  A group is identified by its object:
        //    each one is written once, and every place that names it (the /OCGs
        //    list, the default configuration, page /Properties, membership
        //    dictionaries) then refers to that object.
        $ocObjNum = null;
        if ($this->ocProperties !== null) {
            foreach ($this->ocProperties->getOCGs() as $group) {
                $this->allocateOnce($group->getDictionary());
            }
            $ocObjNum = $this->allocateObject($this->ocProperties->toDictionary());
        }

        // 10. Structure tree root
        $structObjNum = null;
        if ($this->structTree !== null) {
            $structObjNum = $this->buildStructTree();
        }

        // 11. Build catalog
        $catalogObjNum = $this->buildCatalog(
            $pageTreeObjNum,
            $outlinesObjNum,
            $acroFormDict,
            $xmpObjNum,
            $ocObjNum,
            $structObjNum,
        );

        // 12. Resolve the object graph into what is written: indirect references
        //     in place of nested indirect objects, and encrypted strings and
        //     stream data when a security handler is set.
        $this->resolveObjects($encryptObjNum);

        // 13. Serialize to bytes.  Object streams + a cross-reference stream
        // (PDF 1.5+) are used when requested and the document is not encrypted
        // (per-object string encryption is incompatible with object streams).
        if ($this->useObjectStreams && $this->securityHandler === null) {
            return $this->serializeCompressed($fileId, $catalogObjNum, $infoObjNum);
        }

        return $this->serializeClassic($fileId, $catalogObjNum, $infoObjNum, $encryptObjNum);
    }

    /** Serialise using a classic xref table and trailer (§7.5.4, §7.5.5). */
    private function serializeClassic(string $fileId, int $catalogObjNum, ?int $infoObjNum, ?int $encryptObjNum): string
    {
        $output  = "%PDF-{$this->version}\n";
        $output .= "%\xE2\xE3\xCF\xD3\n"; // binary comment (marks as binary file)

        foreach ($this->objects as $objNum => $obj) {
            $this->offsets[$objNum] = strlen($output);
            $output .= "{$objNum} 0 obj\n";
            $output .= $obj->toString();
            $output .= "\nendobj\n";
        }

        $xrefOffset = strlen($output);
        $output    .= $this->buildXRefTable();

        $output .= "trailer\n";
        $trailer = new PdfDictionary();
        $trailer->set('Size', new PdfInteger($this->nextObjNum));
        $trailer->set('Root', new PdfIndirectReference($catalogObjNum));
        if ($infoObjNum !== null) {
            $trailer->set('Info', new PdfIndirectReference($infoObjNum));
        }
        if ($encryptObjNum !== null) {
            $trailer->set('Encrypt', new PdfIndirectReference($encryptObjNum));
        }
        $id = new PdfArray();
        $id->add(PdfString::hex($fileId));
        $id->add(PdfString::hex($fileId));
        $trailer->set('ID', $id);
        $output .= $trailer->toString();
        $output .= "\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $output;
    }

    /**
     * Serialise using object streams (/ObjStm, §7.5.7) and a cross-reference
     * stream (/XRef, §7.5.8).  Non-stream objects are packed and compressed
     * into object streams; stream objects stay direct.
     */
    private function serializeCompressed(string $fileId, int $catalogObjNum, ?int $infoObjNum): string
    {
        // Partition objects: streams must remain direct; everything else is
        // eligible to be packed into an object stream.
        $direct     = [];   // objNum => PdfObject (written as `n 0 obj`)
        $compressed = [];   // objNum => PdfObject (packed into an ObjStm)
        foreach ($this->objects as $objNum => $obj) {
            if ($obj instanceof PdfStream) {
                $direct[$objNum] = $obj;
            } else {
                $compressed[$objNum] = $obj;
            }
        }

        // Pack compressible objects into object streams (chunked).
        $objStms     = [];   // [objStmNum => ['stream' => PdfStream, 'members' => [objNum => index]]]
        $compressedLoc = []; // objNum => ['stm' => objStmNum, 'idx' => int]
        $chunkSize = 200;
        $chunks = array_chunk($compressed, $chunkSize, true);
        foreach ($chunks as $chunk) {
            $objStmNum = $this->nextObjNum++;
            $header  = '';
            $bodies  = '';
            $index   = 0;
            $offsets = [];
            foreach ($chunk as $objNum => $obj) {
                $body = $obj->toString();
                $offsets[] = "$objNum " . strlen($bodies);
                $bodies   .= $body . "\n";
                $compressedLoc[$objNum] = ['stm' => $objStmNum, 'idx' => $index];
                $index++;
            }
            // Each chunk is non-empty, so the header always ends with a separator.
            $headerStr = implode(' ', $offsets) . ' ';
            $data = $headerStr . $bodies;

            $stm = new PdfStream();
            $stm->getDictionary()->set('Type',  new PdfName('ObjStm'));
            $stm->getDictionary()->set('N',     new PdfInteger($index));
            $stm->getDictionary()->set('First', new PdfInteger(strlen($headerStr)));
            $stm->setData($data);
            $stm->compress();

            $direct[$objStmNum] = $stm;
            $objStms[$objStmNum] = true;
        }

        // The cross-reference stream is itself an indirect object.
        $xrefObjNum = $this->nextObjNum++;
        $size       = $this->nextObjNum;

        // Serialise header + every direct object, recording byte offsets.
        $output  = "%PDF-{$this->version}\n";
        $output .= "%\xE2\xE3\xCF\xD3\n";

        ksort($direct);
        foreach ($direct as $objNum => $obj) {
            $this->offsets[$objNum] = strlen($output);
            $output .= "{$objNum} 0 obj\n";
            $output .= $obj->toString();
            $output .= "\nendobj\n";
        }

        $xrefOffset = strlen($output);

        // Build the xref entry table for objects 0 .. size-1.
        // W = [1, 4, 2]: type byte, 4-byte field 2, 2-byte field 3.
        $entries = '';
        $packEntry = function (int $type, int $f2, int $f3): string {
            return chr($type) . pack('N', $f2) . pack('n', $f3);
        };
        for ($i = 0; $i < $size; $i++) {
            if ($i === 0) {
                $entries .= $packEntry(0, 0, 65535);              // free head
            } elseif ($i === $xrefObjNum) {
                $entries .= $packEntry(1, $xrefOffset, 0);        // the xref stream itself
            } elseif (isset($this->offsets[$i])) {
                $entries .= $packEntry(1, $this->offsets[$i], 0); // direct object
            } elseif (isset($compressedLoc[$i])) {
                $loc = $compressedLoc[$i];
                $entries .= $packEntry(2, $loc['stm'], $loc['idx']); // in object stream
            } else {
                $entries .= $packEntry(0, 0, 0);                  // unused
            }
        }

        // Build the cross-reference stream object.
        $xrefStream = new PdfStream();
        $d = $xrefStream->getDictionary();
        $d->set('Type', new PdfName('XRef'));
        $d->set('Size', new PdfInteger($size));
        $d->set('Root', new PdfIndirectReference($catalogObjNum));
        if ($infoObjNum !== null) {
            $d->set('Info', new PdfIndirectReference($infoObjNum));
        }
        $w = new PdfArray();
        $w->add(new PdfInteger(1));
        $w->add(new PdfInteger(4));
        $w->add(new PdfInteger(2));
        $d->set('W', $w);
        $id = new PdfArray();
        $id->add(PdfString::hex($fileId));
        $id->add(PdfString::hex($fileId));
        $d->set('ID', $id);
        $xrefStream->setData($entries);
        $xrefStream->compress();

        $output .= "{$xrefObjNum} 0 obj\n";
        $output .= $xrefStream->toString();
        $output .= "\nendobj\n";
        $output .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $output;
    }

    /**
     * Write the PDF to a file.
     */
    public function save(string $path): void
    {
        $result = file_put_contents($path, $this->generate());
        if ($result === false) {
            throw new \RuntimeException("Cannot write PDF to: $path");
        }
    }

    // ── Internal builders ─────────────────────────────────────────────────────

    /** Reset the per-generation serialisation state. */
    private function resetState(): void
    {
        $this->objects          = [];
        $this->nextObjNum       = 1;
        $this->offsets          = [];
        $this->pageObjNumByDict = [];
        $this->objectNumbers    = new \SplObjectStorage();
        $this->appearances      = new \SplObjectStorage();
        $this->fallbackFonts    = [];
        $this->formFonts        = [];
    }

    /** Reserve and return the next object number, registering the object. */
    private function allocateObject(PdfObject $obj): int
    {
        $num = $this->nextObjNum++;
        $this->defineObject($num, $obj);
        return $num;
    }

    /**
     * Store $obj as indirect object $num (a number from allocateObject(), or
     * one reserved beforehand with `$this->nextObjNum++`).
     */
    private function defineObject(int $num, PdfObject $obj): void
    {
        $this->objects[$num] = $obj;
        // First number wins: an instance stored under two numbers is referred
        // to by the first one.
        if (!$this->objectNumbers->offsetExists($obj)) {
            $this->objectNumbers->offsetSet($obj, $num);
        }
    }

    /** Object number of $obj, allocating it the first time it is seen. */
    private function allocateOnce(PdfObject $obj): int
    {
        return $this->objectNumbers->offsetExists($obj)
            ? $this->objectNumbers->offsetGet($obj)
            : $this->allocateObject($obj);
    }

    /**
     * Store $written as indirect object $num in place of $model, the instance
     * the document model holds: whatever nests $model is written as a
     * reference to object $num.
     *
     * Used where what is written has entries the model does not — a parent, an
     * appearance stream — so that the model stays as the caller built it.
     */
    private function defineObjectAs(int $num, PdfObject $model, PdfObject $written): void
    {
        $this->objects[$num] = $written;
        if (!$this->objectNumbers->offsetExists($model)) {
            $this->objectNumbers->offsetSet($model, $num);
        }
    }

    /**
     * $dict with $entries added or replaced — in a copy, unless there is
     * nothing to add.
     *
     * @param array<string, PdfObject> $entries
     */
    private function withEntries(PdfDictionary $dict, array $entries): PdfDictionary
    {
        if ($entries === []) {
            return $dict;
        }
        $copy = $this->copyDictionary($dict->getEntries());
        foreach ($entries as $key => $value) {
            $copy->set($key, $value);
        }
        return $copy;
    }

    // ── Appearance streams ────────────────────────────────────────────────────

    /**
     * Build the appearance of every form field and of every annotation that
     * has none (ISO 32000-1 §12.5.5), to be added when they are written, and
     * note the fonts the form's resources have to hold.
     */
    private function prepareAppearances(): void
    {
        $context = new AppearanceContext(
            fn(?string $name, bool $bold): ?AppearanceFont => $this->appearanceFont($name, $bold),
            // PDF/A-1 has no transparency; a PDF/A document, whose output
            // intent here is an RGB one, has no device CMYK either.
            transparency: $this->pdfa === null || $this->pdfa[0] !== 1,
            deviceCmyk: $this->pdfa === null,
        );

        if ($this->acroForm !== null) {
            $builder   = new FieldAppearance($context);
            $form      = $this->acroForm->getDictionary();
            $inherited = [];
            foreach (['DA', 'Q'] as $key) {
                if ($form->has($key)) {
                    $inherited[$key] = $form->get($key);
                }
            }
            $this->noteFormFont($inherited['DA'] ?? null);
            foreach ($this->acroForm->getFields() as $field) {
                $this->prepareFieldAppearance($field, $inherited, $builder);
            }
        }

        if (!$this->generateAppearances) {
            return;
        }
        $builder = new AnnotationAppearance($context);
        foreach ($this->pages as $page) {
            foreach ($page->getAnnotations() as $annotation) {
                // An annotation given as a bare object is its author's business.
                if (!$annotation instanceof Annotation) {
                    continue;
                }
                $dict = $annotation->getDictionary();
                if ($dict->has('AP') || $this->appearances->offsetExists($dict)) {
                    continue;
                }
                $entries = $builder->build($dict);
                if ($entries !== null) {
                    $this->appearances->offsetSet($dict, $this->compressed($entries));
                }
            }
        }
    }

    /**
     * @param array<string, PdfObject> $inherited  Entries of the fields above this one, and of the form.
     */
    private function prepareFieldAppearance(FormField $field, array $inherited, FieldAppearance $builder): void
    {
        $dict = $field->getDictionary();
        $kids = $field->getKids();
        $this->noteFormFont($dict->get('DA'));

        if (!empty($kids)) {
            foreach (FieldAppearance::INHERITED as $key) {
                if ($dict->has($key)) {
                    $inherited[$key] = $dict->get($key);
                }
            }
            foreach ($kids as $kid) {
                $this->prepareFieldAppearance($kid, $inherited, $builder);
            }
            return;
        }

        if (!$this->generateAppearances || !$field->isWidget() || $dict->has('AP')) {
            return;
        }
        $onState = match (true) {
            $field instanceof CheckBoxField    => $field->getOnValue(),
            $field instanceof RadioButtonField => $field->getExportValue(),
            default                            => null,
        };
        $entries = $builder->build($dict, $inherited, $onState) ?? [];
        // Apple's PDFKit draws a text or a choice field itself, with the
        // default appearance and the quadding the field carries — not with
        // those it takes from the form or from the field above it, which it
        // leaves out.  What the field inherits is written on it.
        foreach (['DA', 'Q'] as $key) {
            if (!$dict->has($key) && isset($inherited[$key])) {
                $entries[$key] = clone $inherited[$key];
            }
        }
        if ($entries !== []) {
            $this->appearances->offsetSet($dict, $this->compressed($entries));
        }
    }

    /**
     * Note the font a default appearance string selects: the form's resources
     * (`/DR`) have to hold it, whether there is a value to write with it now
     * or not — it is the font a viewer uses when the user types.
     *
     * A font of the document is always noted.  For a name the document does
     * not know, the standard font the appearance streams fall back on is —
     * when appearance streams are generated at all.
     */
    private function noteFormFont(?PdfObject $da): void
    {
        if (!$da instanceof PdfString) {
            return;
        }
        $name = DefaultAppearance::parse($da->getValue())->fontName;
        if ($name === null || isset($this->formFonts[$name])) {
            return;
        }
        if (!isset($this->fontRegistry[$name]) && !$this->generateAppearances) {
            return;
        }
        $font = $this->appearanceFont($name, false);
        if ($font !== null) {
            $this->formFonts[$name] = $font;
        }
    }

    /**
     * The font an appearance stream uses for a resource name: the document's
     * own, or — for a name it does not know, and for no name at all —
     * Helvetica.  A PDF/A document gets no such fallback: a standard font is
     * not embedded.
     */
    private function appearanceFont(?string $name, bool $bold): ?AppearanceFont
    {
        if ($name !== null && isset($this->fontRegistry[$name])) {
            $font = $this->fontRegistry[$name]['font'];
            return new AppearanceFont($name, $font, $font->getDictionary());
        }
        if ($this->pdfa !== null) {
            return null;
        }
        $base = $bold ? 'Helvetica-Bold' : 'Helvetica';
        $font = $this->fallbackFonts[$base] ??= new Type1Font($base);
        return new AppearanceFont($name ?? ($bold ? 'HeBo' : 'Helv'), $font, $font->getDictionary());
    }

    /**
     * Compress the appearance streams of the entries a builder returned.
     *
     * @param array<string, PdfObject> $entries
     *
     * @return array<string, PdfObject>
     */
    private function compressed(array $entries): array
    {
        $ap = $entries['AP'] ?? null;
        if ($ap instanceof PdfDictionary) {
            foreach ($ap->getEntries() as $appearance) {
                $streams = $appearance instanceof PdfDictionary ? $appearance->getEntries() : [$appearance];
                foreach ($streams as $stream) {
                    if ($stream instanceof PdfStream) {
                        $stream->compress();
                    }
                }
            }
        }
        return $entries;
    }

    /**
     * The form's default resources (`/DR`) with the fonts its fields' default
     * appearances select — in a copy; null when there is nothing to add, or
     * when the caller's `/DR` is not a plain dictionary to add to.
     */
    private function formResources(?PdfObject $resources): ?PdfDictionary
    {
        if ($this->formFonts === [] || ($resources !== null && !$resources instanceof PdfDictionary)) {
            return null;
        }
        $fonts = $resources?->get('Font');
        if ($fonts !== null && !$fonts instanceof PdfDictionary) {
            return null;
        }
        $merged = $this->copyDictionary($fonts?->getEntries() ?? []);
        $added  = false;
        foreach ($this->formFonts as $name => $font) {
            if (!$merged->has((string) $name)) {
                $merged->set((string) $name, $font->reference);
                $added = true;
            }
        }
        if (!$added) {
            return null;
        }
        $copy = $this->copyDictionary($resources?->getEntries() ?? []);
        $copy->set('Font', $merged);
        return $copy;
    }

    private function buildFontObjects(): array
    {
        $fontObjNums = [];
        foreach ($this->fontRegistry as $name => $reg) {
            $font = $reg['font'];

            // TrueType fonts need a FontFile2 stream
            if ($font instanceof TrueTypeFont) {
                $ffStream = $font->buildFontFileStream();
                $ffObjNum = null;
                if ($ffStream !== null) {
                    $ffObjNum = $this->allocateObject($ffStream);
                    $desc = $font->getDescriptor();
                    if ($desc !== null) {
                        $desc->setFontFile2(new PdfIndirectReference($ffObjNum));
                        $descObjNum = $this->allocateObject($desc->toDictionary());
                        $font->getDictionary()->set('FontDescriptor', new PdfIndirectReference($descObjNum));
                    }
                }

                // ToUnicode CMap → searchable / copy-pasteable text.
                $toUni = $font->buildToUnicodeStream();
                if ($toUni !== null) {
                    $toUniObjNum = $this->allocateObject($toUni);
                    $font->getDictionary()->set('ToUnicode', new PdfIndirectReference($toUniObjNum));
                }
            }

            // Type0 (composite) fonts build their own descendant CIDFont,
            // descriptor, FontFile2, and ToUnicode objects.
            if ($font instanceof \Papier\Font\Type0Font) {
                $font->registerObjects(fn($obj) => $this->allocateObject($obj));
            }

            // Type3 fonts: register glyph streams
            if ($font instanceof Type3Font) {
                $charProcs = new PdfDictionary();
                foreach ($font->getGlyphs() as $code => $glyph) {
                    $glyphStream = new PdfStream();
                    $glyphStream->setData($glyph['stream']->getBuffer());
                    if ($glyph['stream']->isCompressed()) {
                        $glyphStream->compress();
                    }
                    $glyphObjNum  = $this->allocateObject($glyphStream);
                    $charProcs->set($font->glyphName($code), new PdfIndirectReference($glyphObjNum));
                }
                $charProcsObjNum = $this->allocateObject($charProcs);
                $font->getDictionary()->set('CharProcs', new PdfIndirectReference($charProcsObjNum));
            }

            $fontObjNum = $this->allocateObject($font->getDictionary());
            $fontObjNums[$name] = $fontObjNum;
            $this->fontRegistry[$name]['objNum'] = $fontObjNum;
        }
        return $fontObjNums;
    }

    /** @return array{0: int, 1: int[]} [pageTreeObjNum, [pageObjNums]] */
    private function buildPageTree(array $globalFontObjNums): array
    {
        // Allocate the Pages node FIRST so its object number is known before
        // building any page objects (each page needs /Parent → Pages node).
        $pagesDict      = new PdfDictionary();
        $pageTreeObjNum = $this->allocateObject($pagesDict);

        // Build each page
        $pageObjNums = [];
        foreach ($this->pages as $page) {
            $pageObjNums[] = $this->buildPage($page, $globalFontObjNums, $pageTreeObjNum);
        }

        // Now fill in the Pages node (the dict is already registered, mutations
        // are reflected automatically since PHP objects are passed by reference).
        $kids = new PdfArray();
        foreach ($pageObjNums as $n) {
            $kids->add(new PdfIndirectReference($n));
        }

        $w = !empty($this->pages) ? $this->pages[0]->getWidth()  : 595.28;
        $h = !empty($this->pages) ? $this->pages[0]->getHeight() : 841.89;
        $mediaBox = new PdfArray();
        $mediaBox->add(new PdfReal(0.0));
        $mediaBox->add(new PdfReal(0.0));
        $mediaBox->add(new PdfReal($w));
        $mediaBox->add(new PdfReal($h));

        $pagesDict->set('Type',     new PdfName('Pages'));
        $pagesDict->set('Kids',     $kids);
        $pagesDict->set('Count',    new PdfInteger(count($this->pages)));
        $pagesDict->set('MediaBox', $mediaBox);

        return [$pageTreeObjNum, $pageObjNums];
    }

    private function buildPage(PdfPage $page, array $globalFontObjNums, int $pageTreeObjNum): int
    {
        // Merge content streams
        $contentData = '';
        foreach ($page->getContentStreams() as $cs) {
            $contentData .= $cs->getBuffer();
        }

        // Build content stream
        $contentStream = new PdfStream();
        $contentStream->setData($contentData);
        $contentStream->compress();
        $contentObjNum = $this->allocateObject($contentStream);

        // Build resources
        $resources = $page->getResources();

        // Add global fonts to page resources
        foreach ($globalFontObjNums as $name => $num) {
            $resources->addFont($name, new PdfIndirectReference($num));
        }

        // Streams held by the resource sub-dictionaries (images, patterns, form
        // XObjects…) become indirect objects in resolveObjects().
        $resourcesDict   = $resources->toDictionary();
        $resourcesObjNum = $this->allocateObject($resourcesDict);

        // Page MediaBox
        $mediaBox = new PdfArray();
        $mediaBox->add(new PdfReal(0.0));
        $mediaBox->add(new PdfReal(0.0));
        $mediaBox->add(new PdfReal($page->getWidth()));
        $mediaBox->add(new PdfReal($page->getHeight()));

        // Page dictionary
        $pageDict = $page->getDictionary();
        $pageDict->set('Parent', new PdfIndirectReference($pageTreeObjNum));
        $pageDict->set('MediaBox', $mediaBox);
        $pageDict->set('Resources', new PdfIndirectReference($resourcesObjNum));
        $pageDict->set('Contents', new PdfIndirectReference($contentObjNum));

        // Collect all annotations: regular annotations + merged form fields
        $annotsArray = new PdfArray();
        $hasAnnots   = false;

        foreach ($page->getAnnotations() as $annot) {
            $hasAnnots = true;
            $annotDict = ($annot instanceof Annotation)
                ? $annot->getDictionary()
                : $annot;
            // What is written is the annotation with its appearance, when one
            // was built for it.  Streams nested in an annotation (Sound,
            // Movie/Media, appearance, etc.) become indirect objects in
            // resolveObjects().
            $written = ($annotDict instanceof PdfDictionary && $this->appearances->offsetExists($annotDict))
                ? $this->withEntries($annotDict, $this->appearances->offsetGet($annotDict))
                : $annotDict;
            $annotObjNum = $this->nextObjNum++;
            $this->defineObjectAs($annotObjNum, $annotDict, $written);
            $annotsArray->add(new PdfIndirectReference($annotObjNum));
        }

        // Merged form field+widget objects were already allocated in buildAcroForm();
        // include them in the page /Annots array using their object numbers.
        foreach ($page->getFormFields() as $field) {
            $fieldDict = $field->getDictionary();
            if ($this->objectNumbers->offsetExists($fieldDict)) {
                $hasAnnots = true;
                $annotsArray->add(new PdfIndirectReference($this->objectNumbers->offsetGet($fieldDict)));
            }
        }

        if ($hasAnnots) {
            $pageDict->set('Annots', $annotsArray);
        }

        $num = $this->allocateObject($pageDict);
        $this->pageObjNumByDict[spl_object_id($pageDict)] = $num;
        return $num;
    }

    // ── Object graph resolution ───────────────────────────────────────────────

    /**
     * Turn the object graph built above into what is actually written.
     *
     * The builders (and the caller's own code) nest objects freely: an image
     * stream inside a resource dictionary, a page dictionary inside a
     * destination array, an optional content group inside a property list.
     * On the way out:
     *
     *  - a stream nested anywhere becomes an indirect object of its own
     *    (streams are always indirect, §7.3.8), written once however many
     *    times the same instance is nested;
     *  - a dictionary that is itself written as an indirect object (a page,
     *    an optional content group, a form field…) is replaced, wherever it is
     *    nested, by a reference to that object;
     *  - when the document is encrypted, strings and stream data are encrypted
     *    with the key of the object they are written in (§7.6.2).
     *
     * None of this modifies the objects it reads: a container that has to
     * change is copied.  The document model therefore stays as the caller
     * built it, and can be generated again.
     */
    private function resolveObjects(?int $encryptObjNum): void
    {
        // The object list grows while it is walked: streams found on the way
        // are appended and resolved in turn.
        for ($num = 1; $num < $this->nextObjNum; $num++) {
            if (!isset($this->objects[$num])) {
                continue;
            }
            // The Encrypt dictionary itself is never encrypted.
            $encrypt = $this->securityHandler !== null && $num !== $encryptObjNum;
            $this->objects[$num] = $this->resolveIndirectObject($this->objects[$num], $num, $encrypt);
        }
    }

    /** Resolve the contents of indirect object $num. */
    private function resolveIndirectObject(PdfObject $obj, int $num, bool $encrypt): PdfObject
    {
        if ($obj instanceof PdfStream) {
            $dict = $this->resolveDictionary($obj->getDictionary(), $num, $encrypt);
            if (!$encrypt) {
                if ($dict === $obj->getDictionary()) {
                    return $obj;
                }
                return (new PdfStream($dict))->setData($obj->getData());
            }
            if ($dict === $obj->getDictionary()) {
                // The copy needs a dictionary of its own: serialising it sets /Length.
                $dict = $this->copyDictionary($dict->getEntries());
            }
            return (new PdfStream($dict))
                ->setData($this->securityHandler->encryptData($obj->getData(), $num, 0));
        }
        if ($obj instanceof PdfDictionary) {
            return $this->resolveDictionary($obj, $num, $encrypt);
        }
        return $this->resolveValue($obj, $num, $encrypt);
    }

    /**
     * Resolve a value nested inside indirect object $ownerNum.
     * Returns $value itself when nothing in it had to change.
     */
    private function resolveValue(PdfObject $value, int $ownerNum, bool $encrypt): PdfObject
    {
        if ($value instanceof PdfDictionary) {
            if ($this->objectNumbers->offsetExists($value)) {
                return new PdfIndirectReference($this->objectNumbers->offsetGet($value));
            }
            return $this->resolveDictionary($value, $ownerNum, $encrypt);
        }
        if ($value instanceof PdfArray) {
            return $this->resolveArray($value, $ownerNum, $encrypt);
        }
        if ($value instanceof PdfStream) {
            return new PdfIndirectReference($this->allocateOnce($value));
        }
        if ($encrypt && $value instanceof PdfString) {
            return PdfString::hex($this->securityHandler->encryptData($value->getValue(), $ownerNum, 0));
        }
        return $value;
    }

    private function resolveDictionary(PdfDictionary $dict, int $ownerNum, bool $encrypt): PdfDictionary
    {
        $entries = $dict->getEntries();
        $changed = false;
        foreach ($entries as $key => $value) {
            $resolved = $this->resolveValue($value, $ownerNum, $encrypt);
            if ($resolved !== $value) {
                $entries[$key] = $resolved;
                $changed       = true;
            }
        }
        return $changed ? $this->copyDictionary($entries) : $dict;
    }

    private function resolveArray(PdfArray $array, int $ownerNum, bool $encrypt): PdfArray
    {
        $items   = $array->getItems();
        $changed = false;
        foreach ($items as $index => $value) {
            $resolved = $this->resolveValue($value, $ownerNum, $encrypt);
            if ($resolved !== $value) {
                $items[$index] = $resolved;
                $changed       = true;
            }
        }
        if (!$changed) {
            return $array;
        }
        $copy = new PdfArray();
        foreach ($items as $item) {
            $copy->add($item);
        }
        return $copy;
    }

    /** @param array<array-key, PdfObject> $entries */
    private function copyDictionary(array $entries): PdfDictionary
    {
        $copy = new PdfDictionary();
        foreach ($entries as $key => $value) {
            $copy->set((string) $key, $value);
        }
        return $copy;
    }

    private function buildCatalog(
        int     $pageTreeObjNum,
        ?int    $outlinesObjNum,
        ?PdfDictionary $acroFormDict,
        ?int    $xmpObjNum,
        ?int    $ocObjNum,
        ?int    $structObjNum,
    ): int {
        $catalog = new PdfDictionary();
        $catalog->set('Type', new PdfName('Catalog'));
        $catalog->set('Pages', new PdfIndirectReference($pageTreeObjNum));

        if ($outlinesObjNum !== null) {
            $catalog->set('Outlines', new PdfIndirectReference($outlinesObjNum));
            $catalog->set('PageMode', new PdfName('UseOutlines'));
        }

        if ($acroFormDict !== null) {
            $acroFormObjNum = $this->allocateObject($acroFormDict);
            $catalog->set('AcroForm', new PdfIndirectReference($acroFormObjNum));
        }

        if ($xmpObjNum !== null) {
            $catalog->set('Metadata', new PdfIndirectReference($xmpObjNum));
        }

        if ($ocObjNum !== null) {
            $catalog->set('OCProperties', new PdfIndirectReference($ocObjNum));
        }

        if ($structObjNum !== null) {
            $catalog->set('StructTreeRoot', new PdfIndirectReference($structObjNum));
            $markInfo = new PdfDictionary();
            $markInfo->set('Marked', new PdfBoolean(true));
            $catalog->set('MarkInfo', $markInfo);
        }

        if ($this->viewerPrefs !== null) {
            $vpObjNum = $this->allocateObject($this->viewerPrefs);
            $catalog->set('ViewerPreferences', new PdfIndirectReference($vpObjNum));
        }

        // /OpenAction
        if ($this->openAction !== null) {
            $catalog->set('OpenAction', $this->openAction);
        }

        // /PageLabels number tree
        if (!empty($this->pageLabels)) {
            ksort($this->pageLabels);
            $nums = new PdfArray();
            foreach ($this->pageLabels as $pageIndex => $labelDict) {
                $nums->add(new PdfInteger($pageIndex));
                $nums->add($labelDict);
            }
            $plDict = new PdfDictionary();
            $plDict->set('Nums', $nums);
            $plObjNum = $this->allocateObject($plDict);
            $catalog->set('PageLabels', new PdfIndirectReference($plObjNum));
        }

        // /Names  (named dests + embedded files)
        $namesDict = new PdfDictionary();

        if (!empty($this->namedDests)) {
            $destNames = new PdfArray();
            foreach ($this->namedDests as $name => $destArr) {
                $destNames->add(new PdfString($name));
                $destNames->add($destArr);
            }
            $destDict = new PdfDictionary();
            $destDict->set('Names', $destNames);
            $namesDict->set('Dests', $destDict);
        }

        if (!empty($this->embeddedFiles)) {
            $efNames = new PdfArray();
            foreach ($this->embeddedFiles as $filename => $attachment) {
                $efStream = new PdfStream();
                $efStream->setData($attachment['data']);
                $efStream->compress();

                $paramsDict = new PdfDictionary();
                $paramsDict->set('Size', new PdfInteger(strlen($attachment['data'])));
                $paramsDict->set('CreationDate', new PdfString('D:' . gmdate('YmdHis') . 'Z'));
                $paramsDict->set('ModDate',      new PdfString('D:' . gmdate('YmdHis') . 'Z'));

                $efStreamDict = $efStream->getDictionary();
                $efStreamDict->set('Type',    new PdfName('EmbeddedFile'));
                if ($attachment['mime'] !== '') {
                    // The MIME type of an embedded file is a name (§7.11.4, Table 45).
                    $efStreamDict->set('Subtype', new PdfName($attachment['mime']));
                }
                $efStreamDict->set('Params',  $paramsDict);

                $efObjNum = $this->allocateObject($efStream);

                $filespecDict = new PdfDictionary();
                $filespecDict->set('Type', new PdfName('Filespec'));
                $filespecDict->set('F',    PdfString::text($filename));
                $filespecDict->set('UF',   PdfString::text($filename));
                $efDict = new PdfDictionary();
                $efDict->set('F', new PdfIndirectReference($efObjNum));
                $filespecDict->set('EF',   $efDict);
                $filespecObjNum = $this->allocateObject($filespecDict);

                $efNames->add(PdfString::text($filename));
                $efNames->add(new PdfIndirectReference($filespecObjNum));
            }
            $efNamesDict = new PdfDictionary();
            $efNamesDict->set('Names', $efNames);
            $namesDict->set('EmbeddedFiles', $efNamesDict);
        }

        if (count($namesDict->getEntries()) > 0) {
            $namesObjNum = $this->allocateObject($namesDict);
            $catalog->set('Names', new PdfIndirectReference($namesObjNum));
        }

        $catalog->set('Lang', new PdfString('en-US'));

        // PDF/A OutputIntent (sRGB) — required for device-independent colour.
        if ($this->pdfa !== null) {
            $icc = new PdfStream();
            $icc->getDictionary()->set('N', new PdfInteger(\Papier\Color\IccProfile::COMPONENTS));
            $icc->setData(\Papier\Color\IccProfile::srgb());
            $icc->compress();
            $iccNum = $this->allocateObject($icc);

            $oi = new PdfDictionary();
            $oi->set('Type', new PdfName('OutputIntent'));
            $oi->set('S', new PdfName('GTS_PDFA1'));
            $oi->set('OutputConditionIdentifier', new PdfString('sRGB IEC61966-2.1'));
            $oi->set('Info', new PdfString('sRGB IEC61966-2.1'));
            $oi->set('RegistryName', new PdfString('http://www.color.org'));
            $oi->set('DestOutputProfile', new PdfIndirectReference($iccNum));

            $oiArr = new PdfArray();
            $oiArr->add($oi);
            $catalog->set('OutputIntents', $oiArr);
        }

        return $this->allocateObject($catalog);
    }

    private function buildOutlines(): int
    {
        $items = $this->outline->getRootItems();
        $rootObjNum = $this->nextObjNum++;   // reserve so top-level items can set /Parent
        $rootDict   = new PdfDictionary();
        $rootDict->set('Type', new PdfName('Outlines'));

        [$firstNum, $lastNum, $count] = $this->buildOutlineItems($items, $rootObjNum);

        if ($firstNum !== null) {
            $rootDict->set('First', new PdfIndirectReference($firstNum));
            $rootDict->set('Last',  new PdfIndirectReference($lastNum));
            $rootDict->set('Count', new PdfInteger($count));
        }

        $this->defineObject($rootObjNum, $rootDict);
        return $rootObjNum;
    }

    /** @param PdfOutlineItem[] $items */
    private function buildOutlineItems(array $items, int $parentObjNum): array
    {
        if (empty($items)) { return [null, null, 0]; }

        $objNums = [];
        $dicts   = [];

        foreach ($items as $item) {
            $dict = new PdfDictionary();
            $dict->set('Title', PdfString::text($item->getTitle()));
            $dict->set('Parent', new PdfIndirectReference($parentObjNum));

            if (($dest = $item->getDestination()) !== null) {
                $dict->set('Dest', $dest);
            }
            if (($action = $item->getAction()) !== null) {
                $dict->set('A', $action);
            }
            if (($color = $item->getColor()) !== null) {
                $c = new PdfArray();
                $c->add(new PdfReal($color[0]));
                $c->add(new PdfReal($color[1]));
                $c->add(new PdfReal($color[2]));
                $dict->set('C', $c);
            }
            if ($item->getFlags() !== 0) {
                $dict->set('F', new PdfInteger($item->getFlags()));
            }

            $num = $this->nextObjNum++;
            $objNums[] = $num;
            $dicts[]   = $dict;
        }

        // Link siblings
        for ($i = 0; $i < count($items); $i++) {
            if ($i > 0)                   { $dicts[$i]->set('Prev', new PdfIndirectReference($objNums[$i - 1])); }
            if ($i < count($items) - 1)   { $dicts[$i]->set('Next', new PdfIndirectReference($objNums[$i + 1])); }

            // Build children
            $kids = $items[$i]->getChildren();
            if (!empty($kids)) {
                [$firstKid, $lastKid, $kidCount] = $this->buildOutlineItems($kids, $objNums[$i]);
                if ($firstKid !== null) {
                    $dicts[$i]->set('First', new PdfIndirectReference($firstKid));
                    $dicts[$i]->set('Last',  new PdfIndirectReference($lastKid));
                    $dicts[$i]->set('Count', new PdfInteger($kidCount));
                }
            }
        }

        // Register objects
        foreach ($objNums as $i => $num) {
            $this->defineObject($num, $dicts[$i]);
        }

        return [$objNums[0], end($objNums), count($items)];
    }

    private function buildAcroForm(): PdfDictionary
    {
        $form   = $this->acroForm;
        $fields = $form->getFields();
        $dict   = $form->getDictionary();

        $fieldRefs = new PdfArray();
        foreach ($fields as $field) {
            $fieldObjNum = $this->buildFormField($field);
            $fieldRefs->add(new PdfIndirectReference($fieldObjNum));
        }

        $entries   = ['Fields' => $fieldRefs];
        $resources = $this->formResources($dict->get('DR'));
        if ($resources !== null) {
            $entries['DR'] = $resources;
        }
        return $this->withEntries($dict, $entries);
    }

    /**
     * Write a field and the fields under it.  What is written is the field's
     * dictionary with what only the writer knows: the reference to its parent,
     * the references to its kids, its appearance.
     */
    private function buildFormField(FormField $field, ?int $parentObjNum = null): int
    {
        // The number comes first: the kids refer to it.
        $objNum = $this->nextObjNum++;
        $dict   = $field->getDictionary();
        $kids   = $field->getKids();

        $entries = [];
        if ($parentObjNum !== null) {
            $entries['Parent'] = new PdfIndirectReference($parentObjNum);
        }
        if (!empty($kids)) {
            // Non-terminal field: has child fields; /FT is inherited, not required here.
            $kidsArr = new PdfArray();
            foreach ($kids as $kid) {
                $kidsArr->add(new PdfIndirectReference($this->buildFormField($kid, $objNum)));
            }
            $entries['Kids'] = $kidsArr;
        } elseif ($dict->has('T') && !$dict->has('FT')) {
            // Terminal (leaf) field: ensure /FT is set.  A kid without a name
            // is not a field but a widget of its parent, whose type it has.
            $entries['FT'] = new PdfName($field->getFieldType());
        }
        if ($this->appearances->offsetExists($dict)) {
            $entries += $this->appearances->offsetGet($dict);
        }

        $this->defineObjectAs($objNum, $dict, $this->withEntries($dict, $entries));
        $field->setAllocatedObjNum($objNum);
        return $objNum;
    }

    private function buildStructTree(): int
    {
        $root       = $this->structTree;
        $rootDict   = $root->getDictionary();
        $rootObjNum = $this->nextObjNum++;   // reserve so children can set /P

        // pageObjNum → [mcid => structElemObjNum]; pageObjNum → page dict.
        $parentTree = [];
        $pageDicts  = [];

        $kArr = new PdfArray();
        foreach ($root->getKids() as $kid) {
            $kidNum = $this->buildStructElement($kid, $rootObjNum, $parentTree, $pageDicts);
            $kArr->add(new PdfIndirectReference($kidNum));
        }
        if (count($kArr) > 0) {
            $rootDict->set('K', $kArr);
        }

        // Build the /ParentTree number tree and assign /StructParents per page.
        if (!empty($parentTree)) {
            $nums    = new PdfArray();
            $nextKey = 0;
            foreach ($parentTree as $pageObjNum => $mcidMap) {
                $index = $nextKey++;
                if (isset($pageDicts[$pageObjNum])) {
                    $pageDicts[$pageObjNum]->set('StructParents', new PdfInteger($index));
                }
                ksort($mcidMap);
                $max  = max(array_keys($mcidMap));
                $refs = new PdfArray();
                for ($i = 0; $i <= $max; $i++) {
                    $refs->add(isset($mcidMap[$i])
                        ? new PdfIndirectReference($mcidMap[$i])
                        : new PdfNull());
                }
                $nums->add(new PdfInteger($index));
                $nums->add($refs);
            }
            $ptDict = new PdfDictionary();
            $ptDict->set('Nums', $nums);
            $ptNum = $this->allocateObject($ptDict);
            $rootDict->set('ParentTree', new PdfIndirectReference($ptNum));
            $rootDict->set('ParentTreeNextKey', new PdfInteger($nextKey));
        }

        $this->defineObject($rootObjNum, $rootDict);
        return $rootObjNum;
    }

    /**
     * Build a structure element and its descendants, wiring /P parent links,
     * /K content (child elements and MCID integers), and /Pg, while collecting
     * the page → (MCID → element) data needed for the /ParentTree.
     *
     * @param array<int, array<int, int>> $parentTree
     * @param array<int, PdfDictionary>   $pageDicts
     */
    private function buildStructElement(StructElement $element, int $parentObjNum, array &$parentTree, array &$pageDicts): int
    {
        $dict   = $element->getDictionary();
        $objNum = $this->nextObjNum++;   // reserve before recursing into children
        $dict->set('P', new PdfIndirectReference($parentObjNum));

        $kArr        = new PdfArray();
        $pgForElement = null;
        foreach ($element->getContent() as $item) {
            if ($item['type'] === 'elem') {
                $childNum = $this->buildStructElement($item['elem'], $objNum, $parentTree, $pageDicts);
                $kArr->add(new PdfIndirectReference($childNum));
                continue;
            }

            // Marked-content reference: emit the MCID integer and record it.
            $mcid     = $item['mcid'];
            $pageDict = $item['pg'];
            $kArr->add(new PdfInteger($mcid));

            $pageObjNum = $this->pageObjNumByDict[spl_object_id($pageDict)] ?? null;
            if ($pageObjNum !== null) {
                $pgForElement ??= $pageObjNum;
                $parentTree[$pageObjNum][$mcid] = $objNum;
                $pageDicts[$pageObjNum]         = $pageDict;
            }
        }

        if ($pgForElement !== null) {
            $dict->set('Pg', new PdfIndirectReference($pgForElement));
        }
        if (count($kArr) === 1) {
            $dict->set('K', $kArr->get(0));   // a single kid may be stored directly
        } elseif (count($kArr) > 0) {
            $dict->set('K', $kArr);
        }

        $this->defineObject($objNum, $dict);
        return $objNum;
    }

    private function buildXRefTable(): string
    {
        $count = $this->nextObjNum;
        $xref  = "xref\n0 {$count}\n";
        // Free entry for object 0 (exactly 20 bytes: 10+SP+5+SP+1+CR+LF)
        $xref .= "0000000000 65535 f\r\n";

        for ($i = 1; $i < $count; $i++) {
            $offset = $this->offsets[$i] ?? 0;
            $xref  .= sprintf("%010d 00000 n\r\n", $offset);
        }
        return $xref;
    }

    // ── Helper methods for common document assembly ───────────────────────────

    /**
     * Convenience: add a JPEG image to a page and return its resource name.
     *
     * @param PdfPage $page    Target page.
     * @param string  $path    Path to the JPEG file.
     * @param float   $x       X position (lower-left).
     * @param float   $y       Y position (lower-left).
     * @param float   $width   Rendered width; height auto-scaled if 0.
     * @param float   $height  Rendered height.
     * @return string  Resource name of the image (e.g., 'Im1').
     */
    public function addJpegImage(PdfPage $page, string $path, float $x, float $y, float $width = 0, float $height = 0): string
    {
        $img    = JpegImage::fromFile($path);
        $stream = $img->getStream();
        $objNum = $this->allocateObject($stream);

        $imgName = 'Im' . ($this->nextObjNum - 1);
        $page->getResources()->addXObject($imgName, new PdfIndirectReference($objNum));

        // Calculate dimensions (0 means "auto from the image's pixel size")
        if ($width == 0.0 && $height == 0.0) {
            $width  = (float) $img->getWidth();
            $height = (float) $img->getHeight();
        } elseif ($width == 0.0) {
            $width = $height * $img->getWidth() / max(1, $img->getHeight());
        } elseif ($height == 0.0) {
            $height = $width * $img->getHeight() / max(1, $img->getWidth());
        }

        // Add rendering instructions to page content
        $cs = $this->getOrCreateContentStream($page);
        $cs->save()
           ->transform($width, 0, 0, $height, $x, $y)
           ->drawXObject($imgName)
           ->restore();

        return $imgName;
    }

    /**
     * Convenience: add a PNG image to a page.
     */
    public function addPngImage(PdfPage $page, string $path, float $x, float $y, float $width = 0, float $height = 0): string
    {
        $img    = PngImage::fromFile($path);

        // Register soft-mask (alpha channel) if present
        if ($img->hasAlpha() && $img->getSMaskStream() !== null) {
            $sMaskObjNum = $this->allocateObject($img->getSMaskStream());
            $img->getStream()->getDictionary()->set('SMask', new PdfIndirectReference($sMaskObjNum));
        }

        $stream = $img->getStream();
        $objNum = $this->allocateObject($stream);
        $imgName = 'Im' . ($this->nextObjNum - 1);
        $page->getResources()->addXObject($imgName, new PdfIndirectReference($objNum));

        if ($width == 0.0 && $height == 0.0) {
            $width  = (float) $img->getWidth();
            $height = (float) $img->getHeight();
        } elseif ($width == 0.0) {
            $width = $height * $img->getWidth() / max(1, $img->getHeight());
        } elseif ($height == 0.0) {
            $height = $width * $img->getHeight() / max(1, $img->getWidth());
        }

        $cs = $this->getOrCreateContentStream($page);
        $cs->save()
           ->transform($width, 0, 0, $height, $x, $y)
           ->drawXObject($imgName)
           ->restore();

        return $imgName;
    }

    /**
     * Get or create the primary content stream for a page.
     */
    public function getOrCreateContentStream(PdfPage $page): ContentStream
    {
        $streams = $page->getContentStreams();
        if (!empty($streams)) {
            return end($streams);
        }
        $cs = new ContentStream();
        $page->addContent($cs);
        return $cs;
    }

    /**
     * Add a named extended graphics state (for transparency, etc.) to a page.
     */
    public function addExtGState(PdfPage $page, string $name, ExtGState $gs): static
    {
        $page->getResources()->addExtGState($name, $gs->getDictionary());
        return $this;
    }
}
