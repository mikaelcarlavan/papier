<?php

/**
 * Example 30: Filling an existing PDF form
 *
 * Open a PDF containing an AcroForm, set field values, and save via an
 * incremental update.  A viewer shows a field from its appearance stream, so
 * the filler brings it in line with the new value: a text field is drawn
 * again, border and background included; a check box or a radio button is
 * switched to the appearance of its new state.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\AcroForm\{AcroForm, CheckBoxField, FormFiller, RadioButtonField, TextField};
use Papier\Elements\{Color, Text};
use Papier\Parser\PdfParser;

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

// 1. Create a blank form (the "template").
$doc  = PdfDocument::create();
$doc->setTitle('Registration Form');
$font = $doc->addFont('Helvetica');
$page = $doc->addPage();
$page->add(
    Text::write('Registration')->at(72, 770)->font($font, 18),
    Text::write('Name:')->at(72, 703)->font($font, 12),
    Text::write('Email:')->at(72, 673)->font($font, 12),
    Text::write('Subscribe to newsletter:')->at(72, 643)->font($font, 12),
    Text::write('Plan:')->at(72, 613)->font($font, 12),
);

$border = Color::gray(0.55);
$form   = new AcroForm();
foreach (['name' => 700, 'email' => 670] as $fname => $y) {
    $tf = new TextField($fname, $fname);
    $tf->setRect(200, $y, 420, $y + 18)
       ->setDefaultAppearance($font, 12)
       ->setBorderColor($border);
    $form->addField($tf);
    $page->addFormField($tf);
}
$cb = new CheckBoxField('subscribe', 'subscribe');
$cb->setRect(230, 641, 244, 655)->setBorderColor($border);
$form->addField($cb);
$page->addFormField($cb);

// A group of radio buttons: one field, one widget per button.
$plan = new RadioButtonField('plan');
$plan->setSelected('basic');
foreach (['basic' => 200, 'pro' => 280] as $value => $x) {
    $button = new RadioButtonField($value);
    $button->setRect($x, 611, $x + 14, 625)->setBorderColor($border);
    $plan->addKid($button);
    $page->addFormField($button);
    $page->add(Text::write(ucfirst($value))->at($x + 19, 613)->font($font, 12));
}
$form->addField($plan);
$doc->setAcroForm($form);

$blank = "$outDir/30_form_blank.pdf";
$doc->save($blank);
echo "Created: 30_form_blank.pdf\n";

// 2. Fill it.
$filler = new FormFiller(file_get_contents($blank));
echo "Fields found: " . implode(', ', $filler->getFieldNames()) . "\n";

$filler->setText('name', 'Alice Example')
       ->setText('email', 'alice@example.com')
       ->setCheckbox('subscribe', true)     // true: the "on" state, whatever the file calls it
       ->setCheckbox('plan', 'pro');        // radio buttons: the export value of the button

$filled = "$outDir/30_form_filled.pdf";
$filler->saveAs($filled);
echo "Created: 30_form_filled.pdf\n\n";

// 3. Read the values back.
$parser = new PdfParser(file_get_contents($filled));
$parser->parse();
echo "--- Filled values ---\n";
foreach ($parser->getFormFields() as $f) {
    echo "  {$f['name']} = {$f['value']}\n";
}

echo "\nDone.\n";
