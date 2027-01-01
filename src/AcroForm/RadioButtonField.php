<?php

declare(strict_types=1);

namespace Papier\AcroForm;

use Papier\Objects\{PdfInteger, PdfName};

/**
 * Radio-button field (`/FT /Btn` with the Radio bit) (ISO 32000-1 §12.7.4.2.4).
 *
 * A group of radio buttons is one field: a `RadioButtonField` that holds the
 * name and the value, with one `RadioButtonField` per button added as a kid.
 * A button is only a widget of the group — it has a rectangle and an export
 * value, which is the name it was built with, and nothing else of its own.
 * Selecting one button deselects the others; the value of the group is the
 * export value of the selected button.
 *
 * A button is drawn as a circle, with a dot when it is selected.  One that
 * was given neither a border colour nor a background gets a thin black
 * border, so that it can be seen while it is off; `setBorderStyle(0)` leaves
 * it without one.
 *
 * Example:
 *
 *   $size = new RadioButtonField('size');            // the group
 *   $size->setSelected('medium');
 *   foreach (['small' => 72, 'medium' => 120, 'large' => 168] as $value => $x) {
 *       $button = new RadioButtonField($value);      // its name is its export value
 *       $button->setRect($x, 620, $x + 12, 632)
 *              ->setBorderColor(Color::gray(0.3));
 *       $size->addKid($button);
 *       $page->addFormField($button);                // each button sits on a page
 *   }
 *   $form->addField($size);                          // only the group joins the form
 */
final class RadioButtonField extends FormField
{
    /** One button of the group is always selected: clicking it does not clear it (bit 15). */
    public const FLAG_NO_TOGGLE_TO_OFF  = 1 << 14;
    /** The field is a set of radio buttons (bit 16). */
    public const FLAG_RADIO             = 1 << 15;
    /** Buttons that share an export value turn on and off together (bit 26). */
    public const FLAG_RADIOS_IN_UNISON  = 1 << 25;

    /** The group this button belongs to, once it has been added to one. */
    private ?RadioButtonField $group = null;

    /**
     * @param string $name         Name of the group — or, for a button that is
     *                             added to a group, its export value.
     * @param string $partialName  The `/T` partial name; defaults to $name.
     */
    public function __construct(string $name, string $partialName = '')
    {
        parent::__construct($name, $partialName ?: $name);
        $this->dict->set('FT', new PdfName('Btn'));
        $this->dict->set('Ff', new PdfInteger(self::FLAG_RADIO | self::FLAG_NO_TOGGLE_TO_OFF));
    }

    public function getFieldType(): string { return 'Btn'; }

    /** Without the Radio bit the field is a check box. */
    protected function kindFlags(): int { return self::FLAG_RADIO; }

    /** The mark of a radio button takes the colour a theme gives to check marks. */
    protected function themeKind(): string { return 'toggle'; }

    /**
     * Select a button by setting the value of the group (`/V`) to its export
     * value.
     *
     * Called on a button, it sets the value of the group the button belongs
     * to.
     *
     * @param string $value  The export value of the button to select.
     */
    public function setSelected(string $value): static
    {
        if ($this->group !== null) {
            $this->group->setSelected($value);
            return $this;
        }
        $this->dict->set('V', new PdfName($value));
        return $this;
    }

    /**
     * Return the export value of this button: the name it was built with.
     *
     * It is the value the group takes when the button is selected, and the
     * name of the button's "on" appearance.
     */
    public function getExportValue(): string
    {
        return $this->partialName;
    }

    /**
     * A radio button added to a group stops being a field of its own: the
     * name, the type, the flags and the value belong to the group, and the
     * button keeps what a widget has.  A button that was selected before it
     * joined the group hands its selection over.
     */
    protected function attachedTo(FormField $parent): void
    {
        if (!$parent instanceof self) {
            return;
        }
        $value = $this->dict->get('V');
        foreach (['T', 'FT', 'Ff', 'V'] as $key) {
            $this->dict->remove($key);
        }
        $this->group = $parent;
        if ($value instanceof PdfName && $value->getValue() === $this->getExportValue()) {
            $parent->setSelected($value->getValue());
        }
    }
}
