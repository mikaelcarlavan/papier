<?php

declare(strict_types=1);

namespace Papier\AcroForm;

use Papier\Objects\{PdfInteger, PdfName, PdfString};

/**
 * Push-button field (`/FT /Btn` with bit 17 set) (ISO 32000-1 §12.7.4.2).
 *
 * A push button is momentary; it does not retain a value.  Its behaviour is
 * entirely defined by the actions attached to the widget annotation (e.g. a
 * JavaScript action on the `/A` activation action key).
 *
 * Its face is drawn from what the field says about it: a background and a
 * border colour ({@see FormField::setBackgroundColor()},
 * {@see FormField::setBorderColor()}) and a caption
 * ({@see self::setCaption()}), written with the field's default appearance.
 * A button with none of them is an invisible, clickable area that can be laid
 * over a face drawn on the page.
 *
 * Example:
 *
 *   $btn = new PushButtonField('submit');
 *   $btn->setRect(400, 30, 520, 54)
 *       ->setCaption('Submit')
 *       ->setDefaultAppearance($font, 11)
 *       ->setBackgroundColor(Color::gray(0.9))
 *       ->setBorderColor(Color::gray(0.4));
 *   $form->addField($btn);
 *   $page->addFormField($btn);
 */
final class PushButtonField extends FormField
{
    /** The field is a push button that keeps no value (bit 17). */
    public const FLAG_PUSH_BUTTON = 1 << 16;

    /**
     * @param string $name         Fully-qualified field name.
     * @param string $partialName  The `/T` partial name; defaults to $name.
     */
    public function __construct(string $name, string $partialName = '')
    {
        parent::__construct($name, $partialName ?: $name);
        $this->dict->set('FT', new PdfName('Btn'));
        $this->dict->set('Ff', new PdfInteger(self::FLAG_PUSH_BUTTON));
    }

    public function getFieldType(): string { return 'Btn'; }

    /** Without the Pushbutton bit the field is a check box. */
    protected function kindFlags(): int { return self::FLAG_PUSH_BUTTON; }

    /** A push button reads the buttons of a theme, not its fields. */
    protected function themeKind(): string { return 'button'; }

    /**
     * Set the caption shown on the button (`/MK /CA`).
     *
     * It is written centred on the button, in the font, size and colour of
     * the default appearance ({@see FormField::setDefaultAppearance()}, or
     * the form's).
     *
     * @param string $caption  Caption text (UTF-8).
     */
    public function setCaption(string $caption): static
    {
        $this->getOrCreateMK()->set('CA', PdfString::text($caption));
        return $this;
    }
}
