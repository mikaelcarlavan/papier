# Changelog

All notable changes to this project are documented in this file.

## [3.1.0] - 2026-12-31

Correctness fixes in the writer. The objects a document is built from are no
longer modified while it is written: nested objects are resolved into indirect
objects and references in a separate pass, on copies. That removes a family of
defects around destinations, layers, encryption and generating a document more
than once.

### Fixed

- **Accented text in the standard fonts** — the twelve standard text fonts
  (the Helvetica, Times and Courier families) now declare
  `/Encoding /WinAnsiEncoding`. Text is written as Windows-1252 bytes, but
  without that entry readers used the fonts' built-in encoding, so characters
  outside ASCII such as `é`, `ü`, `—`, `×` and `€` came out wrong or missing.
  Symbol and ZapfDingbats keep their built-in encoding.

- **Destinations** — bookmarks, named destinations, the open action, link
  annotations and `GoToAction` now refer to the target page object. They used
  to embed a copy of the page dictionary, which readers could not resolve to a
  page. The `/Parent` of top-level bookmarks now points to the outline root; it
  pointed to the wrong object.

- **Generating a document more than once** — `toString()` and `save()` can be
  called repeatedly on the same `PdfDocument`. Later generations used to lose
  their images, stack a new subset tag on embedded Unicode fonts and, in an
  encrypted document, encrypt data that was already encrypted.

- **Encrypted PNG images with an alpha channel** — the soft mask was written
  twice and, in an encrypted document, encrypted twice, so the image could not
  be decoded. This affected all four algorithms.

- **Layers** — each optional content group is written once, and the `/OCGs`
  list, the default configuration, the pages' `/Properties` and membership
  dictionaries all refer to that object. Groups used to be copied inline at
  each use, so a layer set to hidden was still shown.

- **Streams in colour spaces** — a stream nested anywhere in the object graph
  is now written as an indirect object. Colour-space resources were not
  covered: an ICC-based colour space added to a page's resources produced an
  invalid file.

- **Annotations that refer to each other** — a note and its popup linked with
  `setPopup()` and `setParent()` are written as references to each other.
  Generating such a document used to exhaust memory.

- **`XYZDestination::create()`** — `$left`, `$top` and `$zoom` now default to
  `null`, so the three-argument call shown in the README works. It used to
  throw an `ArgumentCountError`.

### Changed

- A stream used in several places, such as a form XObject shared by two pages,
  is written once.
- The soft mask of a PNG image is no longer listed among the page's XObject
  resources; it is reached through the image's `/SMask` entry only.
- `Type0Font::getBaseFont()` returns the font name without its subset tag,
  before and after generation.

### Added

- `OCProperties::getOCGs()` returns the registered optional content groups.

### Notes

- Output is not byte-identical to 3.0.0: the standard text fonts gain an
  `/Encoding` entry, and object numbers differ in documents that contain
  images, patterns or other nested streams.

## [3.0.0] - 2026-07-01

Type-safe public API: stringly-typed and loosely-typed parameters are replaced
with enums and a fluent builder. Invalid values are now caught at the type level
instead of silently producing a wrong PDF, and IDE autocompletion makes the
options discoverable.

### ⚠️ Breaking changes

Four public method signatures changed.

- **`PdfDocument::enablePdfA()`** — the conformance level is now a
  `Papier\Metadata\PdfAConformance` enum instead of a string.
  ```php
  // before
  $doc->enablePdfA(2, 'B');
  // after
  $doc->enablePdfA(2, PdfAConformance::Basic);   // ::Accessible, ::Unicode
  ```

- **`PdfDocument::onEachPage()` / `header()` / `footer()`** — the page rule is now
  a `Papier\PageRule` enum. `int` (every Nth page) and `Closure` predicates are
  still accepted. This also fixes a latent bug where a misspelled rule string
  silently matched every page.
  ```php
  // before
  $doc->header($render, 'odd');
  // after
  $doc->header($render, PageRule::Odd);          // ::All (default), ::Even, ::First, ::Last
  ```

- **`PdfDocument::setViewerPreferences()`** — now takes a
  `Papier\Viewer\ViewerPreferences` fluent builder instead of an untyped array.
  Uncommon keys remain available via `->set(string $key, PdfObject $value)`.
  ```php
  // before
  $doc->setViewerPreferences([
      'DisplayDocTitle'       => true,
      'PrintScaling'          => 'None',
      'NonFullScreenPageMode' => 'UseOutlines',
  ]);
  // after
  $doc->setViewerPreferences(
      ViewerPreferences::create()
          ->displayDocTitle()
          ->printScaling(PrintScaling::None)
          ->nonFullScreenPageMode(NonFullScreenPageMode::UseOutlines)
  );
  ```

- **`PdfDocument::encrypt()`** — the `$algorithm` argument is now a
  `Papier\Encryption\EncryptionAlgorithm` enum. The
  `StandardSecurityHandler::RC4_40 / RC4_128 / AES_128 / AES_256` constants have
  been **removed**; the `PERM_*` permission flags are unchanged.
  ```php
  // before
  $doc->encrypt('pw', '', $perms, StandardSecurityHandler::AES_256);
  // after
  $doc->encrypt('pw', '', $perms, EncryptionAlgorithm::Aes_256);
  ```

### Added

- `Papier\Metadata\PdfAConformance` enum (`Basic`, `Accessible`, `Unicode`).
- `Papier\PageRule` enum (`All`, `Odd`, `Even`, `First`, `Last`).
- `Papier\Encryption\EncryptionAlgorithm` enum (`Rc4_40`, `Rc4_128`, `Aes_128`, `Aes_256`).
- `Papier\Viewer\ViewerPreferences` fluent builder, with value enums
  `PrintScaling`, `Duplex`, `NonFullScreenPageMode`, and `ReadingDirection`.

### Notes

- No changes to output format — regenerating a document with the updated call
  sites produces the same bytes.
