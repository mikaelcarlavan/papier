<?php

/**
 * Smoke test — exercises the library end to end without dev dependencies.
 *
 *     php tools/smoke.php
 *
 * PHPUnit 11 requires PHP 8.2, but the library supports 8.1. This script runs
 * on 8.1 with production dependencies only, so the lowest supported version is
 * covered by something that actually builds and re-reads a document rather
 * than only by a version constraint in composer.json.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\AcroForm\AcroForm;
use Papier\AcroForm\CheckBoxField;
use Papier\AcroForm\ComboBoxField;
use Papier\AcroForm\FormFiller;
use Papier\AcroForm\PushButtonField;
use Papier\AcroForm\RadioButtonField;
use Papier\AcroForm\TextField;
use Papier\Annotation\FreeTextAnnotation;
use Papier\Annotation\HighlightAnnotation;
use Papier\Annotation\LineAnnotation;
use Papier\Annotation\SquareAnnotation;
use Papier\Annotation\StampAnnotation;
use Papier\Elements\Color;
use Papier\Elements\Rectangle;
use Papier\Elements\Table;
use Papier\Elements\Text;
use Papier\Elements\TextBox;
use Papier\Objects\PdfArray;
use Papier\Objects\PdfDictionary;
use Papier\Objects\PdfString;
use Papier\Parser\PdfParser;
use Papier\PdfDocument;

$failures = [];

/** Assert a condition, collecting failures rather than stopping at the first. */
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures;

    if ($ok) {
        echo "  ok    {$what}\n";
        return;
    }

    $failures[] = $what . ($detail !== '' ? " ({$detail})" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

echo 'Smoke test on PHP ' . PHP_VERSION . "\n\n";

// ─────────────────────────────────────────────────────────────────────────────
// Build a document exercising the main subsystems
// ─────────────────────────────────────────────────────────────────────────────

echo "Writing:\n";

$doc = PdfDocument::create();
$doc->setTitle('Smoke Test')
    ->setAuthor('CI')
    ->setSubject('End-to-end check');

$regular = $doc->addFont('Helvetica');
$bold    = $doc->addFont('Helvetica-Bold');

$page = $doc->addPage();

$page->add(
    Rectangle::create(0, 780, 595.28, 60)->fill(Color::hex('#2c3e7a')),
    Text::write('Smoke Test')->at(40, 806)->font($bold, 22)->color(Color::white()),
    Text::write('Accented text: éàüñ')->at(40, 740)->font($regular, 12),
    TextBox::write('A paragraph long enough that the text box has to wrap it across '
        . 'more than one line, which exercises the width measurement path.')
        ->at(40, 700)->size(500)->font($regular, 11)->lineHeight(1.4),
);

$table = Table::create(40, 620)
    ->setColumnWidths(200, 120, 120)
    ->setFont($regular, 10, 'Helvetica')
    ->setHeaderFont($bold, 10, 'Helvetica-Bold')
    ->setHeaderRows(1);

$table->addRow(['Item', 'Quantity', 'Amount']);
$table->addRow(['First', '2', '19.90']);
$table->addRow(['Second', '5', '44.50']);

$page->add($table);

$bytes = $doc->toString();

check('document produced bytes', $bytes !== '', 'toString() returned an empty string');
check('starts with a PDF header', str_starts_with($bytes, '%PDF-'), 'header: ' . substr($bytes, 0, 8));
check('ends with the EOF marker', str_contains(substr($bytes, -32), '%%EOF'));
check('is a plausible size', strlen($bytes) > 1000, strlen($bytes) . ' bytes');

// ─────────────────────────────────────────────────────────────────────────────
// Read it back
// ─────────────────────────────────────────────────────────────────────────────

echo "\nReading back:\n";

$parser = new PdfParser($bytes);
$parser->parse();

check('page count is 1', $parser->getPageCount() === 1, 'got ' . $parser->getPageCount());

$metadata = $parser->getMetadata();
check('title round-trips', ($metadata['title'] ?? null) === 'Smoke Test', 'got ' . var_export($metadata['title'] ?? null, true));

$text = $parser->extractText();
check('extracted text contains the heading', str_contains($text, 'Smoke Test'));
check('extracted text contains accented characters', str_contains($text, 'éàüñ'));
check('extracted text contains a table cell', str_contains($text, 'Second'));

// ─────────────────────────────────────────────────────────────────────────────
// 3. Form fields and annotations, written with their appearance streams
// ─────────────────────────────────────────────────────────────────────────────

echo "\nForm fields and annotations:\n";

$doc  = PdfDocument::create();
$font = $doc->addFont('Helvetica');
$page = $doc->addPage();
$form = new AcroForm();
$form->setDefaultAppearance($font, 11);

$name = (new TextField('name'))->setRect(72, 700, 272, 718)->setBorderColor(Color::gray(0.5));
$name->setValue(PdfString::text('Zoé'));
$terms   = (new CheckBoxField('terms'))->setRect(72, 670, 86, 684);
$country = (new ComboBoxField('country'))->setRect(72, 640, 272, 658);
$country->addOption('FR', 'France')->addOption('DE', 'Germany')->setValue(PdfString::text('FR'));
$send = (new PushButtonField('send'))->setRect(72, 600, 172, 624)->setCaption('Send');
foreach ([$name, $terms, $country, $send] as $field) {
    $form->addField($field);
    $page->addFormField($field);
}
$plan = new RadioButtonField('plan');
$plan->setSelected('basic');
foreach (['basic' => 72, 'pro' => 120] as $value => $x) {
    $button = (new RadioButtonField($value))->setRect($x, 570, $x + 14, 584);
    $plan->addKid($button);
    $page->addFormField($button);
}
$form->addField($plan);
$doc->setAcroForm($form);

$page->addAnnotation((new SquareAnnotation(320, 700, 420, 740))->setColor(Color::rgb(1, 0, 0)));
$page->addAnnotation((new HighlightAnnotation(320, 670, 420, 684))->setColor(Color::rgb(1, 1, 0)));
$page->addAnnotation((new LineAnnotation(320, 640, 420, 660, 322, 642, 418, 658))->setLineEndings('None', 'ClosedArrow'));
$page->addAnnotation((new StampAnnotation(320, 590, 440, 630))->setIcon('Approved'));
$page->addAnnotation((new FreeTextAnnotation(320, 540, 440, 580))->setContents('Note')->setDefaultAppearance($font, 10));

$formBytes = $doc->toString();
$parser    = new PdfParser($formBytes);
$parser->parse();

$firstPage   = $parser->getPages()[0] ?? null;
$annotations = $firstPage?->get('Annots');
$annotations = $annotations !== null ? $parser->resolve($annotations) : null;
$drawn       = 0;
$total       = 0;
if ($annotations instanceof PdfArray) {
    foreach ($annotations->getItems() as $item) {
        $item = $parser->resolve($item);
        if ($item instanceof PdfDictionary) {
            $total++;
            $drawn += $item->has('AP') ? 1 : 0;
        }
    }
}
// Four fields, two radio buttons and five annotations.
check('every field and annotation has an appearance stream', $total === 11 && $drawn === 11, "{$drawn} of {$total}");

$filler = new FormFiller($formBytes);
$names  = $filler->getFieldNames();
sort($names);
check('the form lists its fields', $names === ['country', 'name', 'plan', 'send', 'terms'], implode(', ', $names));

$filled = $filler->setText('name', 'Alice')
                 ->setText('country', 'DE')
                 ->setCheckbox('terms', true)
                 ->setCheckbox('plan', 'pro')
                 ->save();
check('filling appends a revision', str_starts_with($filled, $formBytes) && strlen($filled) > strlen($formBytes));
check('the new value is drawn', str_contains($filled, '(Alice) Tj') && str_contains($filled, '(Germany) Tj'));

$parser = new PdfParser($filled);
$parser->parse();
$values = [];
foreach ($parser->getFormFields() as $field) {
    $values[$field['name']] = $field['value'];
}
check(
    'filled values read back',
    ($values['name'] ?? null) === 'Alice' && ($values['terms'] ?? null) === 'Yes' && ($values['plan'] ?? null) === 'pro',
    json_encode($values),
);

// ─────────────────────────────────────────────────────────────────────────────

echo "\n";

if ($failures) {
    echo count($failures) . " check(s) failed:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}

echo "All smoke checks passed.\n";
