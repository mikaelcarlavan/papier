<?php

/**
 * Example 05: Interactive AcroForm
 *
 * Creates a PDF with text fields, check boxes, a group of radio buttons, a
 * combo box, a list box and push buttons.
 *
 * Page decoration (header, labels, rules) uses the elements API; the fields
 * are registered through the AcroForm API.  Every field is written with its
 * appearance stream — border, background, value, check mark — so a viewer
 * shows what the file holds instead of drawing the fields its own way.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\AcroForm\{
    AcroForm, CheckBoxField, ComboBoxField, FormField, ListBoxField, PushButtonField, RadioButtonField, TextField
};
use Papier\Elements\{Color, Line, Rectangle, Text};
use Papier\Objects\PdfString;

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

$doc  = PdfDocument::create();
$doc->setTitle('AcroForm Example');
$f1 = $doc->addFont('Helvetica');
$f2 = $doc->addFont('Helvetica-Bold');

$page = $doc->addPage();

$blue  = Color::rgb(0.2, 0.3, 0.6);
$label = static fn(string $text, float $x, float $y): Text
    => Text::write($text)->at($x, $y)->font($f1, 10)->rgb(0.2, 0.2, 0.2);

// ── Page header ───────────────────────────────────────────────────────────────
$page->add(
    Rectangle::create(0, 780, 595, 61)->fill($blue),
    Text::write('Papier PDF — Interactive Form')
        ->at(72, 800)->font($f2, 22)->color(Color::white()),
);

// ── Section: Personal Info ────────────────────────────────────────────────────
$page->add(
    Text::write('Personal Information')->at(72, 755)->font($f2, 13)->color($blue),
    Line::from(72, 750)->to(523, 750)->color($blue)->width(0.5),

    $label('First Name:', 72, 726),
    $label('Last Name:', 310, 726),
    $label('Email Address:', 72, 696),
    $label('Phone Number:', 72, 666),
);

// ── Section: Preferences ─────────────────────────────────────────────────────
$page->add(
    Text::write('Preferences')->at(72, 640)->font($f2, 13)->color($blue),
    Line::from(72, 635)->to(523, 635)->color($blue)->width(0.5),

    $label('Country:', 72, 611),
    $label('Language:', 310, 611),
    $label('Newsletter:', 72, 581),
    $label('Contact by:', 72, 551),
    $label('Interests:', 72, 521),
);

// ── Section: Comments ─────────────────────────────────────────────────────────
$page->add(
    Text::write('Comments')->at(72, 490)->font($f2, 13)->color($blue),
    Line::from(72, 485)->to(523, 485)->color($blue)->width(0.5),
);

// ── Build AcroForm ────────────────────────────────────────────────────────────
$form = new AcroForm();
// The font and size of every field that does not set its own.
$form->setDefaultAppearance($f1, 10);

// A field is a rectangle with a border and a background; what is drawn inside
// it depends on its kind.  $add() gives it the look of this form and registers
// it with the form and with the page.
$add = static function (FormField $field) use ($form, $page): FormField {
    $field->setBorderColor(Color::gray(0.55))
          ->setBackgroundColor(Color::white());
    $form->addField($field);
    $page->addFormField($field);
    return $field;
};

// Text fields
$add((new TextField('FirstName'))->setRect(160, 720, 290, 738));
$add((new TextField('LastName'))->setRect(375, 720, 523, 738));
$add((new TextField('Email'))->setRect(160, 690, 523, 708));
$add((new TextField('Phone'))->setRect(160, 660, 320, 678));

// Country — combo box, with a value already selected
$country = new ComboBoxField('Country');
$country->addOption('US', 'United States')
        ->addOption('GB', 'United Kingdom')
        ->addOption('FR', 'France')
        ->addOption('DE', 'Germany')
        ->addOption('JP', 'Japan')
        ->setValue(PdfString::text('FR'));
$add($country->setRect(160, 605, 290, 623));

// Language — list box
$language = new ListBoxField('Language');
$language->addOption('en', 'English')
         ->addOption('fr', 'French')
         ->addOption('de', 'German')
         ->addOption('es', 'Spanish')
         ->addOption('ja', 'Japanese')
         ->setValue(PdfString::text('en'));
$add($language->setRect(375, 563, 523, 625));

// Newsletter — check box, checked
$newsletter = new CheckBoxField('Newsletter');
$newsletter->check();
$add($newsletter->setRect(160, 578, 174, 592));
$page->add($label('Yes, send me the newsletter', 180, 581));

// Contact by — a group of radio buttons.  The group is one field; each button
// is a widget of it, named after the value the group takes when it is selected.
$contact = new RadioButtonField('Contact');
$contact->setSelected('email');
foreach (['email' => 160, 'phone' => 230, 'post' => 300] as $value => $x) {
    $button = new RadioButtonField($value);
    $button->setRect($x, 548, $x + 14, 562)
           ->setBorderColor(Color::gray(0.55))
           ->setBackgroundColor(Color::white());
    $contact->addKid($button);
    $page->addFormField($button);            // each button sits on a page…
    $page->add($label(ucfirst($value), $x + 19, 551));
}
$form->addField($contact);                   // …and only the group joins the form

// Interests — check boxes
foreach (['PHP' => 160, 'PDF' => 230, 'Typography' => 300, 'OpenSource' => 395] as $name => $x) {
    $box = new CheckBoxField("Interest_{$name}");
    if ($name === 'PHP' || $name === 'PDF') {
        $box->check();
    }
    $add($box->setRect($x, 518, $x + 14, 532));
    $page->add($label($name, $x + 19, 521));
}

// Comments — multiline text
$add((new TextField('Comments'))->setMultiline()->setRect(72, 410, 523, 475));

// Push buttons: the caption is drawn on the face of the button, in the colour
// and the font of its default appearance.
$submit = new PushButtonField('Submit');
$submit->setRect(310, 365, 430, 390)
       ->setCaption('Submit Form')
       ->setDefaultAppearance($f2, 12, 1.0, 1.0, 1.0)
       ->setBackgroundColor(Color::rgb(0.2, 0.5, 0.9));
$form->addField($submit);
$page->addFormField($submit);

$reset = new PushButtonField('Reset');
$reset->setRect(440, 365, 523, 390)
      ->setCaption('Reset')
      ->setDefaultAppearance($f2, 12, 1.0, 1.0, 1.0)
      ->setBackgroundColor(Color::rgb(0.7, 0.2, 0.2));
$form->addField($reset);
$page->addFormField($reset);

$doc->setAcroForm($form);
$doc->save(__DIR__ . '/output/05_forms.pdf');
echo "Created: 05_forms.pdf\n";
