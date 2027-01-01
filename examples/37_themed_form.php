<?php

/**
 * Example 37: A themed form
 *
 * The fields of a form take their look from the theme as they are added to a
 * page: their background, their border, and the font, the size and the colour
 * of their text.  Each field is written with its appearance stream, so a
 * viewer shows the form as the theme describes it.
 *
 *   - a text field, a combo box and a list box read the field variants of the
 *     theme, a push button its button variants, and a check box or a radio
 *     button takes the colour of its mark from it;
 *   - `variant()` picks another variant, and a variant of one's own is one
 *     call on the theme;
 *   - what a field is given itself wins over the theme: here, the border of
 *     the one field that has to be filled in.
 *
 * The labels and the notes are texts like any other: each names a style.
 *
 * Give the border of a field a whole number of points: a viewer draws a field
 * again once a value was typed in it, and the viewer of Chromium was seen to
 * drop a border narrower than one point when it does.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\AcroForm\{CheckBoxField, ComboBoxField, ListBoxField, PushButtonField, RadioButtonField, TextField};
use Papier\Elements\{Line, Text, TextBox};
use Papier\Objects\PdfString;
use Papier\Structure\PdfPage;
use Papier\Ui\Theme;

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

// ── The theme ─────────────────────────────────────────────────────────────────

$theme = Theme::default()
    // The heading of a group of fields.
    ->text('legend', extends: 'h3', color: 'primary')
    // Two variants of one's own: a field with a tinted background and no
    // border, and a button that stays in the background.
    ->field('filled', extends: 'default', background: 'subtle', border: 'none')
    ->button('quiet', extends: 'outline', color: 'muted', border: 'line');

// ── The page and its form ─────────────────────────────────────────────────────

$doc = PdfDocument::create()->theme($theme);
$doc->setTitle('Workshop registration');

$page = $doc->addPage(...PdfPage::SIZE_A4);
$form = $doc->form();          // the form of the document, created on the first call

$left  = 56.0;                 // first column
$right = 308.0;                // second column
$width = 231.0;                // width of a column

// A field belongs to the form and its widget to a page.  It is as it is added
// to the page that it takes its look from the theme.
$place = static function (\Papier\AcroForm\FormField $field) use ($form, $page): void {
    $form->addField($field);
    $page->addFormField($field);
};

$page->add(
    Text::write('Workshop registration')->at($left, 772)->style('h1'),
    Text::write('Printing by hand: one day at the press, 14 March 2027.')->at($left, 750)->style('lead'),
    Line::between($left, 734, $right + $width, 734)->variant('default'),
);

// ── Participant ───────────────────────────────────────────────────────────────

$page->add(
    Text::write('Participant')->at($left, 704)->style('legend'),
    Text::write('First name')->at($left, 684)->style('label'),
    Text::write('Last name')->at($right, 684)->style('label'),
    Text::write('Email')->at($left, 634)->style('label'),
    Text::write('Company')->at($right, 634)->style('label'),
    Text::write('Required. The confirmation is sent to this address.')->at($left, 594)->style('caption'),
    Text::write('Leave it empty if you come on your own.')->at($right, 594)->style('caption'),
);

$place((new TextField('first_name'))->setRect($left, 656, $left + $width, 678)->setValue(PdfString::text('Alice')));
$place((new TextField('last_name'))->setRect($right, 656, $right + $width, 678)->setValue(PdfString::text('Martin')));

// Told explicitly, so it wins: this field keeps the border it is given here,
// and takes the rest — background and text — from the theme.
$place(
    (new TextField('email'))
        ->setRect($left, 606, $left + $width, 628)
        ->setRequired()
        ->setBorderColor('primary')
        ->setBorderStyle(2)
);

// Another variant of the theme: a tinted field with a line under it.
$place((new TextField('company'))->setRect($right, 606, $right + $width, 628)->variant('underline'));

// ── Workshop ──────────────────────────────────────────────────────────────────

$page->add(
    Text::write('Workshop')->at($left, 560)->style('legend'),
    Text::write('Session')->at($left, 540)->style('label'),
    Text::write('What you would like to print')->at($right, 540)->style('label'),
    Text::write('Seat')->at($left, 490)->style('label'),
);

$session = new ComboBoxField('session');
$session->addOption('morning', 'Morning, 9:00 to 12:30')
        ->addOption('afternoon', 'Afternoon, 14:00 to 17:30')
        ->addOption('day', 'The whole day')
        ->setValue(PdfString::text('day'));
$place($session->setRect($left, 512, $left + $width, 534));

$prints = new ListBoxField('prints');
$prints->addOption('poster', 'A poster')
       ->addOption('cards', 'A set of cards')
       ->addOption('booklet', 'A booklet')
       ->addOption('letterhead', 'A letterhead')
       ->setMultiSelect()
       ->setValue(PdfString::text('cards'));
$place($prints->setRect($right, 466, $right + $width, 534));

// A group of radio buttons: the group is the field, its buttons are its kids.
$seat = new RadioButtonField('seat');
$seat->setSelected('press');
foreach (['press' => ['At the press', $left], 'bench' => ['At the bench', $left + 110]] as $value => [$caption, $x]) {
    $button = (new RadioButtonField($value))->setRect($x, 466, $x + 14, 480);
    $seat->addKid($button);
    $page->addFormField($button);
    $page->add(Text::write($caption)->at($x + 20, 469)->style('small'));
}
$form->addField($seat);

$lunch = (new CheckBoxField('lunch'))->setRect($left, 432, $left + 14, 446);
$lunch->check();
$place($lunch);
$place((new CheckBoxField('terms'))->setRect($left, 410, $left + 14, 424));

$page->add(
    Text::write('I will have lunch with the group')->at($left + 20, 435)->style('small'),
    Text::write('I have read the terms of the workshop')->at($left + 20, 413)->style('small'),
);

// ── A note, and the buttons ───────────────────────────────────────────────────

$page->add(
    Text::write('Anything we should know?')->at($left, 372)->style('legend'),
    TextBox::write('A field of the "filled" variant, defined above in one call: a tint, and no border.')
        ->at($left, 354)->size($right + $width - $left)->style('caption'),
);

$place(
    (new TextField('note'))
        ->setMultiline()
        ->setRect($left, 268, $right + $width, 342)
        ->variant('filled')
);

// A push button reads the buttons of the theme: `solid` unless it names another.
$place((new PushButtonField('send'))->setRect($left, 226, $left + 96, 250)->setCaption('Register'));
$place((new PushButtonField('clear'))->setRect($left + 106, 226, $left + 202, 250)->setCaption('Clear')->variant('outline'));
$place((new PushButtonField('print'))->setRect($left + 212, 226, $left + 308, 250)->setCaption('Print')->variant('quiet'));

$page->add(
    Line::between($left, 52, $right + $width, 52)->variant('default'),
    Text::write('The buttons of this example carry no action: they are here for their look.')->at($left, 38)->style('caption'),
);

$doc->save("$outDir/37_themed_form.pdf");
echo "Created: 37_themed_form.pdf\n";
echo '  ' . count($form->getFields()) . " fields in the form\n";
