<?php

declare(strict_types=1);

namespace Papier\AcroForm;

use Papier\Appearance\{AppearanceBuilder, AppearanceContext, AppearanceFont, FieldAppearance};
use Papier\Font\{StandardFonts, Type1Font};
use Papier\Objects\{
    PdfArray, PdfDictionary, PdfIndirectReference, PdfName, PdfNull, PdfObject, PdfStream, PdfString
};
use Papier\Parser\PdfParser;
use Papier\Writer\IncrementalUpdater;

/**
 * Fills the fields of an existing AcroForm and saves via an incremental update
 * (ISO 32000-1 §12.7).
 *
 * A viewer shows a field from its appearance stream, not from its value, so
 * the appearance is brought in line with the value that is set: a text or a
 * choice field has its appearance drawn again, border and background
 * included; a check box or a radio button is switched to the appearance of
 * its new state.
 *
 * Example:
 *
 *   $filler = new FormFiller(file_get_contents('form.pdf'));
 *   $filler->setText('person.name', 'Alice')
 *          ->setCheckbox('subscribe', true)
 *          ->setCheckbox('size', 'medium');   // the radio button to select
 *   file_put_contents('filled.pdf', $filler->save());
 */
final class FormFiller
{
    private PdfParser $parser;

    /**
     * Terminal fields by name.  `inherited` holds the entries the field takes
     * from the fields above it and from the form when it lacks them.
     *
     * @var array<string, array{objNum: int, dict: PdfDictionary, inherited: array<string, PdfObject>}>
     */
    private array $fields = [];

    /** @var array<string, array{type:string, value:mixed}> queued edits by field name */
    private array $edits = [];

    /** The interactive form dictionary of the document. */
    private ?PdfDictionary $form = null;

    private ?int $helvObjNum = null;

    private ?Type1Font $helvetica = null;

    public function __construct(string $pdf)
    {
        $this->parser = new PdfParser($pdf);
        $this->parser->parse();
        $this->collectFields();
    }

    /** Field names discovered in the document. @return string[] */
    public function getFieldNames(): array
    {
        return array_map('strval', array_keys($this->fields));
    }

    /**
     * Set the value of a text field, a combo box or a list box.
     *
     * For a choice field the value is the export value of one of its options;
     * the appearance shows the label of that option.  A name that is not a
     * field of the form is ignored.
     */
    public function setText(string $name, string $value): static
    {
        $this->edits[$name] = ['type' => 'text', 'value' => $value];
        return $this;
    }

    /**
     * Set a check box or a group of radio buttons.
     *
     * `true` turns a check box on, whatever its "on" state is called in the
     * file, and `false` turns it off.  A string names the state to select:
     * for radio buttons, the export value of the button.
     *
     * A state the field does not have becomes its value all the same, and
     * leaves every box of the field off.  `true` selects the first button of
     * a group of radio buttons.
     */
    public function setCheckbox(string $name, bool|string $on): static
    {
        $this->edits[$name] = ['type' => 'button', 'value' => $on];
        return $this;
    }

    /** Generic setter inferring the field type. */
    public function setValue(string $name, mixed $value): static
    {
        return is_bool($value)
            ? $this->setCheckbox($name, $value)
            : $this->setText($name, (string) $value);
    }

    /**
     * Build the filled PDF bytes (original + appended revision).
     *
     * Each call starts from the file that was opened and applies every value
     * set so far: it can be called again after more values are set.
     */
    public function save(): string
    {
        $updater = new IncrementalUpdater($this->parser);
        // Objects added to an earlier revision are not in this one.
        $this->helvObjNum = null;

        $builder = new FieldAppearance(new AppearanceContext(
            fn(?string $name, bool $bold): AppearanceFont => $this->font($name, $updater),
            resolver: fn(PdfObject $object): PdfObject => $this->parser->resolve($object),
        ));

        foreach ($this->edits as $name => $edit) {
            if (!isset($this->fields[$name])) {
                continue;
            }
            // The objects that were read stay as the file has them: what is
            // written is a copy, so that saving again starts from the file,
            // not from what the last call made of it.
            $field         = $this->fields[$name];
            $field['dict'] = clone $field['dict'];
            if ($edit['type'] === 'button') {
                $this->fillButton($field, $edit['value'], $updater, $builder);
            } else {
                $this->fillText($field, (string) $edit['value'], $updater, $builder);
            }
        }

        return $updater->build();
    }

    /** Write the filled PDF to a file. */
    public function saveAs(string $path): void
    {
        if (file_put_contents($path, $this->save()) === false) {
            throw new \RuntimeException("Cannot write PDF to: $path");
        }
    }

    // ── Filling ─────────────────────────────────────────────────────────────────

    /**
     * Give a text or a choice field its value, and each of its widgets the
     * appearance of that value.
     *
     * @param array{objNum: int, dict: PdfDictionary, inherited: array<string, PdfObject>} $field
     */
    private function fillText(array $field, string $value, IncrementalUpdater $updater, FieldAppearance $builder): void
    {
        $dict = $field['dict'];
        $dict->set('V', PdfString::text($value));
        // What said the same thing as the old value in another way: the
        // indices of the selected options, the rich text.
        $dict->remove('I');
        $dict->remove('RV');

        foreach ($this->widgets($field) as $widget) {
            $inherited = $widget['inherited'];
            if (!$widget['dict']->has('FT') && !isset($inherited['FT'])) {
                $inherited['FT'] = new PdfName('Tx');
            }
            $entries = $builder->build($widget['dict'], $inherited);
            if ($entries === null) {
                continue; // no rectangle to draw in
            }
            // Apple's PDFKit draws the value itself, with the default
            // appearance and the quadding the widget carries, not with those
            // it inherits: they are written on it.
            foreach (['DA', 'Q'] as $key) {
                if (!$widget['dict']->has($key) && isset($inherited[$key])) {
                    $entries[$key] = clone $inherited[$key];
                }
            }
            $this->attach($widget['dict'], $entries, $updater);
            if ($widget['objNum'] !== null && $widget['objNum'] !== $field['objNum']) {
                $updater->updateObject($widget['objNum'], $widget['dict']);
            }
        }
        $updater->updateObject($field['objNum'], $dict);
    }

    /**
     * Put a check box or a group of radio buttons in a state: the value of the
     * field, and the appearance each widget shows.
     *
     * @param array{objNum: int, dict: PdfDictionary, inherited: array<string, PdfObject>} $field
     */
    private function fillButton(array $field, bool|string $value, IncrementalUpdater $updater, FieldAppearance $builder): void
    {
        $dict    = $field['dict'];
        $widgets = $this->widgets($field);

        // The state each widget shows when it is on, as its appearances name it.
        $onStates = [];
        foreach ($widgets as $index => $widget) {
            $onStates[$index] = $this->onState($widget['dict']);
        }
        $known   = array_values(array_filter($onStates, static fn(?string $state): bool => $state !== null));
        $current = $this->parser->resolve($dict->get('V') ?? new PdfNull());
        $current = ($current instanceof PdfName && $current->getValue() !== 'Off') ? $current->getValue() : null;

        $state = match (true) {
            $value === false => 'Off',
            $value === true  => $known[0] ?? $current ?? 'Yes',
            default          => $this->stateNamed((string) $value, $field, $known),
        };
        $dict->set('V', new PdfName($state));

        // Read again: the widgets of a field that is not one itself take its new value from it.
        foreach ($this->widgets($field) as $index => $widget) {
            $widgetDict = $widget['dict'];
            if ($onStates[$index] === null && count($widgets) === 1 && !$widgetDict->has('AP')) {
                // A lone box that has no appearance at all is given the two it needs.
                $inherited = $widget['inherited'];
                if (!$widgetDict->has('FT') && !isset($inherited['FT'])) {
                    $inherited['FT'] = new PdfName('Btn');
                }
                $entries = $builder->build($widgetDict, $inherited, $state !== 'Off' ? $state : ($current ?? 'Yes'));
                if ($entries !== null) {
                    $this->attach($widgetDict, $entries, $updater);
                    $onStates[$index] = $state !== 'Off' ? $state : null;
                }
            }
            // A widget that knows its states shows the one that was asked for,
            // or Off; one that does not is told the state as it is.
            $shown = ($onStates[$index] === null && $known === []) || $onStates[$index] === $state ? $state : 'Off';
            $widgetDict->set('AS', new PdfName($shown));
            if ($widget['objNum'] !== null && $widget['objNum'] !== $field['objNum']) {
                $updater->updateObject($widget['objNum'], $widgetDict);
            }
        }
        $updater->updateObject($field['objNum'], $dict);
    }

    /**
     * The widgets of a terminal field: its kids, or the field itself when it
     * is merged with its only widget.
     *
     * The dictionary of each kid is a copy of the one that was read, as the
     * dictionary of the field is: see {@see self::save()}.
     *
     * @param array{objNum: int, dict: PdfDictionary, inherited: array<string, PdfObject>} $field
     *
     * @return list<array{objNum: ?int, dict: PdfDictionary, inherited: array<string, PdfObject>}>
     */
    private function widgets(array $field): array
    {
        $dict = $field['dict'];
        $kids = $this->parser->resolve($dict->get('Kids') ?? new PdfNull());
        if (!$kids instanceof PdfArray || $kids->count() === 0) {
            return $dict->has('Rect') ? [$field] : [];
        }

        // A widget takes from its field what it does not say itself.
        $inherited = $field['inherited'];
        foreach (FieldAppearance::INHERITED as $key) {
            if ($dict->has($key)) {
                $inherited[$key] = $dict->get($key);
            }
        }
        $widgets = [];
        $written = new PdfArray();
        $inline  = false;
        foreach ($kids->getItems() as $kid) {
            $kidDict = $this->parser->resolve($kid);
            if (!$kidDict instanceof PdfDictionary) {
                $written->add($kid);
                continue;
            }
            $copy = clone $kidDict;
            if ($kid instanceof PdfIndirectReference) {
                $written->add($kid);
            } else {
                // A widget written inside its field is written again with it.
                $written->add($copy);
                $inline = true;
            }
            $widgets[] = [
                'objNum'    => $kid instanceof PdfIndirectReference ? $kid->getObjectNumber() : null,
                'dict'      => $copy,
                'inherited' => $inherited,
            ];
        }
        if ($inline) {
            $dict->set('Kids', $written);
        }
        return $widgets;
    }

    /** The state a button widget shows when it is on: the appearance it has besides `Off`. */
    private function onState(PdfDictionary $widget): ?string
    {
        $ap = $this->parser->resolve($widget->get('AP') ?? new PdfNull());
        if (!$ap instanceof PdfDictionary) {
            return null;
        }
        $normal = $this->parser->resolve($ap->get('N') ?? new PdfNull());
        // A stream there is one appearance, not a set of states.
        if (!$normal instanceof PdfDictionary) {
            return null;
        }
        foreach (array_keys($normal->getEntries()) as $state) {
            if ((string) $state !== 'Off') {
                return (string) $state;
            }
        }
        return null;
    }

    /**
     * The appearance state a caller means by $value: the state of that name,
     * or — when the field lists its export values in `/Opt`, its states being
     * then numbered — the state of the export value $value.
     *
     * @param array{objNum: int, dict: PdfDictionary, inherited: array<string, PdfObject>} $field
     * @param string[] $known  The "on" states of the field's widgets.
     */
    private function stateNamed(string $value, array $field, array $known): string
    {
        if ($value === 'Off' || in_array($value, $known, true)) {
            return $value;
        }
        $options = $this->parser->resolve($field['dict']->get('Opt') ?? $field['inherited']['Opt'] ?? new PdfNull());
        if ($options instanceof PdfArray) {
            foreach ($options->getItems() as $index => $option) {
                $option = $this->parser->resolve($option);
                if ($option instanceof PdfString && AppearanceBuilder::decodeText($option->getValue()) === $value) {
                    return (string) $index;
                }
            }
        }
        return $value;
    }

    /**
     * Write in a widget the entries an appearance builder returned.  The
     * streams become objects of their own, left uncompressed.
     *
     * @param array<string, PdfObject> $entries
     */
    private function attach(PdfDictionary $widget, array $entries, IncrementalUpdater $updater): void
    {
        foreach ($entries as $key => $entry) {
            if ($key !== 'AP' || !$entry instanceof PdfDictionary) {
                $widget->set($key, $entry);
                continue;
            }
            $ap = new PdfDictionary();
            foreach ($entry->getEntries() as $kind => $appearance) {
                if ($appearance instanceof PdfStream) {
                    $ap->set((string) $kind, new PdfIndirectReference($updater->addObject($appearance)));
                } elseif ($appearance instanceof PdfDictionary) {
                    $states = new PdfDictionary();
                    foreach ($appearance->getEntries() as $state => $stream) {
                        $states->set((string) $state, new PdfIndirectReference($updater->addObject($stream)));
                    }
                    $ap->set((string) $kind, $states);
                }
            }
            $widget->set('AP', $ap);
        }
    }

    // ── Fonts ───────────────────────────────────────────────────────────────────

    /**
     * The font to write a value with.
     *
     * It is the font the field's default appearance names when that font can
     * be used from here: a standard font with the WinAnsi encoding, found in
     * the form's resources.  Any other font — an embedded one above all, whose
     * glyphs for the new value may not be in the file — is replaced by
     * Helvetica, under the same name in the resources of the appearance.
     */
    private function font(?string $name, IncrementalUpdater $updater): AppearanceFont
    {
        if ($name !== null && $this->form !== null) {
            $resources = $this->parser->resolve($this->form->get('DR') ?? new PdfNull());
            $fonts     = $resources instanceof PdfDictionary
                ? $this->parser->resolve($resources->get('Font') ?? new PdfNull())
                : null;
            $reference = $fonts instanceof PdfDictionary ? $fonts->get($name) : null;
            if ($reference instanceof PdfIndirectReference) {
                $base = $this->standardWinAnsiFont($this->parser->resolve($reference));
                if ($base !== null) {
                    return new AppearanceFont($name, new Type1Font($base), $reference);
                }
            }
        }

        if ($this->helvObjNum === null) {
            $font = new PdfDictionary();
            $font->set('Type', new PdfName('Font'));
            $font->set('Subtype', new PdfName('Type1'));
            $font->set('BaseFont', new PdfName('Helvetica'));
            $font->set('Encoding', new PdfName('WinAnsiEncoding'));
            $this->helvObjNum = $updater->addObject($font);
        }
        return new AppearanceFont(
            $name ?? 'Helv',
            $this->helvetica ??= new Type1Font('Helvetica'),
            new PdfIndirectReference($this->helvObjNum),
        );
    }

    /** The base font of a font dictionary that is a standard text font in WinAnsi, null otherwise. */
    private function standardWinAnsiFont(PdfObject $font): ?string
    {
        if (!$font instanceof PdfDictionary) {
            return null;
        }
        $subtype  = $this->parser->resolve($font->get('Subtype') ?? new PdfNull());
        $base     = $this->parser->resolve($font->get('BaseFont') ?? new PdfNull());
        $encoding = $this->parser->resolve($font->get('Encoding') ?? new PdfNull());
        if (!$subtype instanceof PdfName || $subtype->getValue() !== 'Type1'
            || !$base instanceof PdfName
            || !$encoding instanceof PdfName || $encoding->getValue() !== 'WinAnsiEncoding'
        ) {
            return null;
        }
        $name = $base->getValue();
        return (StandardFonts::isStandard($name) && !in_array($name, ['Symbol', 'ZapfDingbats'], true)) ? $name : null;
    }

    // ── Reading the form ────────────────────────────────────────────────────────

    private function collectFields(): void
    {
        $catalog = $this->parser->getCatalog();
        if ($catalog === null) {
            return;
        }
        $acro = $this->parser->resolve($catalog->get('AcroForm') ?? new PdfNull());
        if (!$acro instanceof PdfDictionary) {
            return;
        }
        $this->form = $acro;
        $fields = $this->parser->resolve($acro->get('Fields') ?? new PdfNull());
        if (!$fields instanceof PdfArray) {
            return;
        }
        // What every field takes from the form when nothing nearer says it.
        $inherited = [];
        foreach (['DA', 'Q'] as $key) {
            if ($acro->has($key)) {
                $inherited[$key] = $acro->get($key);
            }
        }
        foreach ($fields->getItems() as $ref) {
            $this->walkField($ref, '', $inherited);
        }
    }

    /**
     * @param array<string, PdfObject> $inherited  Entries of the fields above this one, and of the form.
     * @param array<int, true>         $seen       Objects on the way down, so that a loop in the tree ends.
     */
    private function walkField(PdfObject $ref, string $parentName, array $inherited, array $seen = []): void
    {
        if (!$ref instanceof PdfIndirectReference) {
            return;
        }
        $objNum = $ref->getObjectNumber();
        $dict   = $this->parser->resolveObject($objNum);
        if (!$dict instanceof PdfDictionary || isset($seen[$objNum])) {
            return;
        }
        $seen[$objNum] = true;

        $t    = $dict->get('T');
        $part = $t instanceof PdfString ? AppearanceBuilder::decodeText($t->getValue()) : '';
        $name = $parentName === '' ? $part : ($part === '' ? $parentName : "$parentName.$part");

        $kids = $this->parser->resolve($dict->get('Kids') ?? new PdfNull());
        if ($kids instanceof PdfArray && $this->hasFieldKids($kids)) {
            foreach (FieldAppearance::INHERITED as $key) {
                if ($dict->has($key)) {
                    $inherited[$key] = $dict->get($key);
                }
            }
            foreach ($kids->getItems() as $kid) {
                $this->walkField($kid, $name, $inherited, $seen);
            }
            return;
        }

        $this->fields[$name] = ['objNum' => $objNum, 'dict' => $dict, 'inherited' => $inherited];
    }

    private function hasFieldKids(PdfArray $kids): bool
    {
        foreach ($kids->getItems() as $kid) {
            $k = $this->parser->resolve($kid);
            if ($k instanceof PdfDictionary && $k->get('T') !== null) {
                return true;
            }
        }
        return false;
    }
}
