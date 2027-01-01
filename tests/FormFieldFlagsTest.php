<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\AcroForm\{
    CheckBoxField, ComboBoxField, FormField, ListBoxField, PushButtonField, RadioButtonField, TextField
};
use Papier\Objects\PdfInteger;

/**
 * The field flags (`/Ff`, ISO 32000-1 §12.7.3.1) are a word of independent
 * bits: setting or clearing one leaves the others alone, and the bit that
 * makes a field what it is — a combo box, a radio button, a push button — is
 * never lost.
 */
final class FormFieldFlagsTest extends TestCase
{
    public function testReadOnlyAndRequiredLeaveTheOtherFlagsAlone(): void
    {
        $field = (new TextField('notes'))->setMultiline()->setRequired();
        $this->assertSame(TextField::FLAG_MULTILINE | FormField::FLAG_REQUIRED, $this->flags($field));

        $field->setReadOnly();
        $this->assertSame(
            TextField::FLAG_MULTILINE | FormField::FLAG_REQUIRED | FormField::FLAG_READ_ONLY,
            $this->flags($field),
            'setReadOnly() must add its bit to the flags that are set',
        );

        $field->setRequired(false);
        $this->assertSame(TextField::FLAG_MULTILINE | FormField::FLAG_READ_ONLY, $this->flags($field));

        $field->setReadOnly(false)->setMultiline(false);
        $this->assertSame(0, $this->flags($field));
    }

    public function testEachSetterOfATextFieldTogglesItsOwnBit(): void
    {
        $field = (new TextField('secret'))->setPassword()->setRichText()->setMultiline();
        $this->assertSame(
            TextField::FLAG_PASSWORD | TextField::FLAG_RICH_TEXT | TextField::FLAG_MULTILINE,
            $this->flags($field),
        );
        $field->setPassword(false);
        $this->assertSame(TextField::FLAG_RICH_TEXT | TextField::FLAG_MULTILINE, $this->flags($field));
    }

    public function testMultiSelectLeavesTheOtherFlagsAlone(): void
    {
        $list = (new ListBoxField('languages'))->setRequired()->setMultiSelect();
        $this->assertSame(FormField::FLAG_REQUIRED | ListBoxField::FLAG_MULTI_SELECT, $this->flags($list));
        $list->setMultiSelect(false);
        $this->assertSame(FormField::FLAG_REQUIRED, $this->flags($list));
    }

    /**
     * @param \Closure(): FormField $make
     */
    #[DataProvider('kinds')]
    public function testTheBitThatMakesTheFieldWhatItIsIsNeverLost(\Closure $make, int $kind): void
    {
        // A new radio button has NoToggleToOff besides the bit of its kind.
        $initial = $this->flags($make());
        $this->assertSame($kind, $initial & $kind, 'a new field has the bit of its kind');

        $field = $make()->setReadOnly();
        $this->assertSame($initial | FormField::FLAG_READ_ONLY, $this->flags($field), 'after setReadOnly()');

        $field->setReadOnly(false)->setRequired();
        $this->assertSame($initial | FormField::FLAG_REQUIRED, $this->flags($field), 'after setRequired()');

        $field->setFlags(FormField::FLAG_NO_EXPORT);
        $this->assertSame($kind | FormField::FLAG_NO_EXPORT, $this->flags($field), 'after setFlags()');

        $field->setFlags(0);
        $this->assertSame($kind, $this->flags($field), 'after setFlags(0)');
    }

    /** @return iterable<string, array{0: \Closure(): FormField, 1: int}> */
    public static function kinds(): iterable
    {
        yield 'radio button' => [static fn(): FormField => new RadioButtonField('choice'), RadioButtonField::FLAG_RADIO];
        yield 'push button'  => [static fn(): FormField => new PushButtonField('send'), PushButtonField::FLAG_PUSH_BUTTON];
        yield 'combo box'    => [static fn(): FormField => new ComboBoxField('country'), ComboBoxField::FLAG_COMBO];
    }

    public function testAnEditableComboBoxIsStillAComboBox(): void
    {
        $combo = new ComboBoxField('country');
        $combo->setFlags(ComboBoxField::FLAG_EDIT | ComboBoxField::FLAG_SORT);

        $this->assertSame(
            ComboBoxField::FLAG_COMBO | ComboBoxField::FLAG_EDIT | ComboBoxField::FLAG_SORT,
            $this->flags($combo),
            'without the Combo bit the field is a list box, and the Edit bit means nothing',
        );
    }

    public function testFieldsWithoutAKindBitKeepPlainFlags(): void
    {
        $this->assertNull((new TextField('name'))->getDictionary()->get('Ff'));
        $this->assertNull((new CheckBoxField('agree'))->getDictionary()->get('Ff'));

        $box = (new CheckBoxField('agree'))->setRequired();
        $this->assertSame(FormField::FLAG_REQUIRED, $this->flags($box));
    }

    /**
     * Bit positions as the standard numbers them, from 1 (ISO 32000-2 Tables
     * 227, 229, 231 and 233).
     */
    #[DataProvider('positions')]
    public function testFlagsAreAtTheBitTheStandardGivesThem(int $flag, int $position): void
    {
        $this->assertSame(1 << ($position - 1), $flag);
    }

    /** @return iterable<string, array{0: int, 1: int}> */
    public static function positions(): iterable
    {
        yield 'ReadOnly'          => [FormField::FLAG_READ_ONLY, 1];
        yield 'Required'          => [FormField::FLAG_REQUIRED, 2];
        yield 'NoExport'          => [FormField::FLAG_NO_EXPORT, 3];
        yield 'Multiline'         => [TextField::FLAG_MULTILINE, 13];
        yield 'Password'          => [TextField::FLAG_PASSWORD, 14];
        yield 'FileSelect'        => [TextField::FLAG_FILE_SELECT, 21];
        yield 'DoNotSpellCheck'   => [TextField::FLAG_DO_NOT_SPELL_CHECK, 23];
        yield 'DoNotScroll'       => [TextField::FLAG_DO_NOT_SCROLL, 24];
        yield 'Comb'              => [TextField::FLAG_COMB, 25];
        yield 'RichText'          => [TextField::FLAG_RICH_TEXT, 26];
        yield 'NoToggleToOff'     => [RadioButtonField::FLAG_NO_TOGGLE_TO_OFF, 15];
        yield 'Radio'             => [RadioButtonField::FLAG_RADIO, 16];
        yield 'Pushbutton'        => [PushButtonField::FLAG_PUSH_BUTTON, 17];
        yield 'RadiosInUnison'    => [RadioButtonField::FLAG_RADIOS_IN_UNISON, 26];
        yield 'Combo'             => [ComboBoxField::FLAG_COMBO, 18];
        yield 'Edit'              => [ComboBoxField::FLAG_EDIT, 19];
        yield 'Sort'              => [ComboBoxField::FLAG_SORT, 20];
        yield 'MultiSelect'       => [ListBoxField::FLAG_MULTI_SELECT, 22];
        yield 'CommitOnSelChange' => [ListBoxField::FLAG_COMMIT_ON_SEL, 27];
    }

    private function flags(FormField $field): int
    {
        $flags = $field->getDictionary()->get('Ff');
        $this->assertInstanceOf(PdfInteger::class, $flags, 'the field has no /Ff entry');
        return $flags->getValue();
    }
}
