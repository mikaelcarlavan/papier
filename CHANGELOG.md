# Changelog

All notable changes to this project are documented in this file.

## [3.3.0] - 2027-01-01

Appearance streams. Form fields and annotations are written with their
appearance stream — the drawing a viewer shows for them — instead of leaving
each viewer to make up its own. A group of radio buttons is one field, and
the flags of a field are changed one at a time.

### Fixed

- **Form fields without an appearance** — a form field is written with an
  appearance stream (`/AP`), drawn from its rectangle, its border and
  background, its value and its default appearance: the value of a text
  field, aligned, wrapped or set in comb cells, a password as asterisks; the
  label of the value of a combo box; the options of a list box, the selected
  one highlighted; a box with a check mark or a circle with a dot for each
  state of a check box and of a radio button; the caption of a push button.
  Fields used to be written without one, which left each viewer to draw them
  its own way, or not at all: the form of `examples/05_forms.php` showed no
  field in Ghostscript, only the options of its list box in poppler, and
  check boxes of the viewer's own making in Apple's PDFKit.

- **Annotations without an appearance** — squares, circles, lines with their
  endings, polygons, polylines, ink, the four text markups, free text, stamps,
  carets, the icons of notes and file attachments, and redaction marks are
  written with an appearance stream too. Without one, the page of
  `examples/06_annotations.php` came out differently in each of the three
  viewers it was tried in: the stamp was red capitals in Ghostscript, a black
  "Draft" in poppler and a crossed-out box in PDFKit, which left the polygon
  out; Ghostscript drew the free text letter-spaced behind stray characters,
  and neither it nor poppler drew the redaction mark.

- **Groups of radio buttons** — a group is written as one field whose kids are
  the widgets of its buttons: each kid has a `/Parent`, an appearance for
  `Off` and one for its export value, and no name, type, flags or value of
  its own. A group built as the documentation described came out as one
  field per button — `Size.small`, `Size.medium`, `Size.large` — with no
  appearance to switch between and no reference to the group:
  `qpdf --check` reported an invalid `/Parent` for each. Every kid added with
  `addKid()` now gets its `/Parent`, radio button or not.

- **Field flags** — `setReadOnly()` set the flag word to 1 or 0 and so erased
  every other flag: a multiline text field was no longer multiline, and a
  radio button, a combo box or a push button stopped being one, since the bit
  that says so is a flag as well. It now changes its own bit, as
  `setRequired()` always did. `setFlags()` keeps the bit of the field's kind:
  `$combo->setFlags(ComboBoxField::FLAG_EDIT)` used to clear the one that
  makes a choice field a combo box. `ListBoxField::FLAG_COMMIT_ON_SEL` is bit
  27, as the standard has it; it was bit 26.

- **Line annotations** — the constructor of `LineAnnotation` writes the `/L`
  array. It was written by `finalize()` only, and a line built without that
  call lacked a required entry.

- **Text markup annotations** — a highlight, an underline, a strike-out or a
  squiggly underline has `/QuadPoints` from the start: its rectangle, until
  `setQuadPoints()` says where the text is. The entry is required, and
  poppler reports a text markup without it as an error. The comment of
  `HighlightAnnotation::setQuadPoints()` asked for the corners
  counter-clockwise from the lower left; the four classes now ask for them
  in rows — top left, top right, bottom left, bottom right — the order
  Ghostscript, poppler and PDFKit read.

- **Form fields on paper** — the widget of a field carries the Print flag
  (`/F 4`). Without it a field is shown on the screen and left off the
  printed page: Ghostscript, which by default renders a page as it would be
  printed, showed none of the values of a filled form.

- **Fonts of a form** — the form's default resources (`/DR`) hold the fonts
  that the default appearance of the form and of its fields name, as the
  standard requires. Nothing was written unless the caller built the
  dictionary by hand, and the empty one the documentation suggested made
  poppler report an unknown font. A font embedded as a subset gains the
  glyphs of the values of the fields that use it.

- **`FormFiller`**
  - The appearance drawn for a new value keeps the border, the background
    and the alignment of the field. They were dropped: a right-aligned
    amount came out on the left, without its box.
  - A combo box shows the label of its new value, and a list box its
    options, the selected one highlighted. Both showed the export value
    alone.
  - `setCheckbox($name, true)` turns a box on in the state its appearances
    name. It wrote `/Yes` whatever that state was called.
  - A string selects a button of a radio group by its export value, and the
    other buttons are switched off.
  - Every widget of a field that has several is drawn again, and so is a
    widget written inside its field rather than as an object of its own.
  - A check box that has no appearance is given the two it switches
    between. It was given a value, and nothing to show for it.
  - A standard font found in the form's resources is used again. A second
    copy of Helvetica was added to the file.
  - Field names written in PDFDocEncoding are decoded: `prénom` was returned
    as an invalid UTF-8 string.
  - A field tree that loops — a field that lists its own parent among its
    kids — is read once. It exhausted the memory.
  - `save()` can be called again, after more values are set or not: each
    call starts from the file that was opened. A second call used to return
    a different file.

### Changed

- Appearance streams are generated by default. A field or an annotation that
  already has an `/AP` entry — from `setAppearance()`, for one — keeps it, and
  `$doc->generateAppearances(false)` leaves out the ones the library would
  draw. The objects the caller holds are never modified: what is added goes
  into the copy that is written.
- A check box or a radio button that is given neither a border colour nor a
  background is drawn with a thin black border, so that it can be seen while
  it is off. `setBorderStyle(0)` leaves it without one.
- The `/Rect` of an annotation is widened in the file where its drawing
  reaches beyond the rectangle it was given: the head of an arrow, the width
  of a stroke, a vertex outside it. A line whose rectangle has no area — a
  horizontal one given its two end points — is drawn all the same.
- A field that takes its default appearance or its alignment from the form
  has them written on it as well. Apple's PDFKit draws a text or a choice
  field with the entries the field carries, and leaves out those it
  inherits.
- A radio button added to a group with `addKid()` loses the `/T`, `/FT`,
  `/Ff` and `/V` entries its constructor wrote; the group holds them. A
  button that was selected before it joined hands its selection over.
- `LineAnnotation::finalize()` is kept for code that calls it, and changes
  nothing.
- `examples/05_forms.php` no longer sets `/NeedAppearances` or builds `/DR`
  by hand, and `examples/06_annotations.php` no longer calls `finalize()`.
  The two form examples gain borders and a radio group, and the buttons of
  the first their captions.

### Added

- `PdfDocument::generateAppearances()` and
  `PdfWriter::setGenerateAppearances()` switch the generation of appearance
  streams off, or on again.
- `FormField::setBorderStyle()` sets the width and the style of a widget's
  border: solid, dashed or underline.
- `FormField::setWidgetFlags()` sets the annotation flags of a widget, and
  `FormField::WIDGET_PRINT` names the one it has by default.
- `PushButtonField::setCaption()` sets the caption drawn on a button.
- `RadioButtonField::getExportValue()` returns the export value of a button.
- Flag constants: `FormField::FLAG_READ_ONLY`, `FLAG_REQUIRED` and
  `FLAG_NO_EXPORT`; `RadioButtonField::FLAG_RADIO`, `FLAG_NO_TOGGLE_TO_OFF`
  and `FLAG_RADIOS_IN_UNISON`; `PushButtonField::FLAG_PUSH_BUTTON`.

### Notes

- Output is not byte-identical to 3.2.0 in a document with form fields or
  annotations: they gain their appearance streams, and the document looks
  different wherever a viewer used to draw them itself.
- Code that calls `setNeedAppearances(true)`, as the documentation advised,
  still works, but the flag tells a viewer to draw the fields itself:
  poppler then leaves aside the appearance streams in the file. Remove the
  call to have what the file holds shown.
- Form fields are now printed. `setWidgetFlags(0)` gives a field that is
  shown on the screen only, as all of them were. Annotations are unchanged:
  they are printed when `setFlags(4)` says so.
- `FormFiller` leaves the flags of the widgets as the file has them. A form
  written by 3.2.0 or earlier is filled and shown, but its fields stay off
  the printed page until the blank form is written again.
- In a PDF/A document a font has to be embedded, so nothing falls back on
  Helvetica: a stamp, and a field or a free text whose default appearance
  does not name a font of the document, are written without an appearance.
  PDF/A-1 allows no transparency: a highlight gets no appearance there, and
  the opacity of an annotation is not applied. A CMYK colour is drawn in
  RGB, the colour space of the output intent the library writes.
- `FormFiller` writes a new value in the font the field names when that is a
  standard font, and in Helvetica otherwise. A character Windows-1252 does
  not have is drawn as `?`; the value itself is stored whole.
- The appearance streams were compared in Ghostscript, poppler and Apple's
  PDFKit. Adobe Acrobat was not tried.

## [3.2.0] - 2026-12-31

Fonts and text strings. The standard fonts are measured with their own
metrics, a font is checked before it is embedded, and text a person reads —
field names, attachment names, signer details — is written in an encoding
readers understand.

### Fixed

- **Widths of the standard fonts** — text in a bold or italic standard font is
  now measured with the widths of that font. The four Helvetica faces shared
  one table and the four Times faces another, each holding the widths of the
  regular face, and the Times table stopped at ASCII; Symbol and ZapfDingbats
  were given 500 for every character. Regular Helvetica was affected too: the
  apostrophe had the width of a curly quote, and the typographic quotes, the
  dashes, `…`, `€` and `œ` (codes 128 to 159) that of a space. Text that is
  right-aligned, centred, justified or wrapped was misplaced as a result: a
  bold table header aligned to the right ended a few points past the numbers
  below it. The tables now hold the advance widths of the fonts' Adobe Font
  Metrics (AFM) files, for all 14 fonts.

- **Files that are not fonts** — `addFont()`, `addUnicodeFont()`,
  `TrueTypeFont` and `Type0Font` check that what they are given is a single
  TrueType or OpenType font before they read or embed it. Any existing file
  used to be embedded as a font program whatever it contained — a text file
  included — and a truncated font was embedded as it was, after a stream of
  PHP warnings. A TrueType collection (`.ttc`), a WOFF file or a Type 1 font
  is refused with a message that names the format; a damaged font, with one
  that says what is missing.

- **Unknown font names** — `addFont()` throws an `InvalidArgumentException`
  for a name that is neither one of the 14 standard fonts nor a file, and
  suggests the closest standard name (`Helvetica-Blod` → `Helvetica-Bold`,
  `Times` → `Times-Roman`). Such a name used to be written to the document
  as it was, leaving each reader to substitute a font of its own. A standard
  font name now always means the standard font: a file called `Helvetica` in
  the working directory used to be embedded in its place.

- **Text outside ASCII in forms, attachments and signatures** — these values
  are now written as text strings: field names and mapping names, the choices
  of combo boxes and list boxes, attachment names, page label prefixes, the
  signer's name, reason, location and contact details, JavaScript actions,
  and the annotation entries `/NM`, `/State`, `/StateModel`, `/OverlayText`,
  `/RC` and the titles and names of screen, movie and media objects. They
  were written as raw UTF-8, which readers show as `prÃ©nom` for `prénom`.

- **MIME type of attachments** — the `/Subtype` of an embedded file is written
  as a name, as the specification requires (`/text#2Fplain`). It was written
  as a string, and qpdf, for one, then reports no MIME type for the file.

### Changed

- `PdfString::text()` writes text made only of printable ASCII as a plain
  literal string — `(Invoice 42)` — and keeps UTF-16BE with a byte order mark
  for everything else. Both are valid text strings and readers show the same
  text; the ASCII form is shorter and readable in the file. A value that is
  not valid UTF-8 is kept byte for byte, so a string that is already encoded
  goes through unchanged.
- A character that a standard font has no glyph for, such as a tab, is
  measured as a space of that font. In the Times fonts it was measured as 500
  units, twice the width of their space.
- A font path that names a directory is reported as a missing font file.

### Added

- `TrueTypeParser::assertFont()` checks the contents of a font file and throws
  an `InvalidArgumentException` that says why it is refused.
- `StandardFonts::closestName()` returns the standard font name closest to a
  given name, or `null`.

### Notes

- Output is not byte-identical to 3.1.0. Text in a bold or italic standard
  font can move or wrap differently where its width matters, and text strings
  made of ASCII are written in their shorter form.
- `addFont()` is stricter: code that passed an unknown font name, or the path
  of a file that is not a TrueType or OpenType font, now gets an
  `InvalidArgumentException`. It used to get a document, written with that
  name or with that file embedded as it was. To refer to a font that is
  neither standard nor embedded, build a `Type1Font` and pass it to
  `registerFont()`.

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
