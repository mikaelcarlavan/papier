<?php

/**
 * Example 35: A themed invoice
 *
 * A complete document written with names only: not one font is registered by
 * hand, and not one colour or size is spelled out in the code that draws the
 * page.
 *
 *   - the theme is the default one with two colours changed and three entries
 *     of its own: a text style (`amount`), a box variant (`total`) and the look
 *     of the total rows of its tables;
 *   - every text names a style, every box and every rule a variant, and the
 *     table takes its fonts, colours, borders and padding from the theme;
 *   - the amounts are computed, then written: the theme says how the document
 *     looks, not what it holds.
 *
 * Change the two colours below, or start from `Theme::preset('slate')`
 * instead of `Theme::default()`, and the whole invoice follows.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\Elements\{Line, Rectangle, Table, TableCell, Text, TextBox};
use Papier\Structure\PdfPage;
use Papier\Ui\Theme;

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

// ── The theme ─────────────────────────────────────────────────────────────────

// Each call adds to what the default theme already says: a style or a variant
// keeps the settings that are not mentioned, and `extends` starts a new one
// from another.
$theme = Theme::default()
    ->colors(['primary' => '#0f766e', 'subtle' => '#f0fdfa'])
    ->text('h1', size: 22)
    ->text('amount', extends: 'h1', color: 'primary')
    ->table(footerText: 'strong', footerBg: 'subtle')
    ->box('total', extends: 'card', border: 'primary', borderWidth: 'base');

// ── What the invoice holds ────────────────────────────────────────────────────

$number = '2027-0042';
$items  = [
    // description, quantity, unit price
    ['Brand identity: logo, palette and typography', 1, 2400.00],
    ['Stationery: letterhead and business cards', 1, 650.00],
    ['Website design, per page template', 5, 480.00],
    ['Photo retouching, per picture', 12, 35.00],
    ['Print supervision, per half day', 3, 220.00],
];
$vatRate = 0.20;
$money   = static fn(float $amount): string => '€' . number_format($amount, 2);

// ── The page ──────────────────────────────────────────────────────────────────

$doc = PdfDocument::create()->theme($theme);
$doc->setTitle("Invoice $number");

$page  = $doc->addPage(...PdfPage::SIZE_A4);
$left  = 56.0;
$right = 539.0;

// Who writes, and which invoice this is.  A TextBox takes the alignment it is
// told; its lines are measured with the font of the style.
$page->add(
    Text::write('Studio Papier')->at($left, 776)->style('h1'),
    Text::write('Graphic design and print')->at($left, 760)->style('caption'),
    TextBox::write('Invoice')->at($right - 200, 786)->size(200)->style('label')->align('right'),
    TextBox::write("No. $number")->at($right - 200, 768)->size(200)->style('h3')->align('right'),
    TextBox::write("Issued 4 January 2027\nDue 3 February 2027")
        ->at($right - 200, 752)->size(200)->style('small')->align('right'),
    Line::between($left, 726, $right, 726)->variant('default'),
);

// From, and to.
$page->add(
    Text::write('From')->at($left, 704)->style('label'),
    TextBox::write("Studio Papier\n12 Example Street\n35000 Rennes, France\nhello@example.com")
        ->at($left, 688)->size(220)->style('small'),
    Text::write('Bill to')->at(300, 704)->style('label'),
    TextBox::write("Acme Publishing\nAccounts payable\n8 Sample Avenue\n44000 Nantes, France")
        ->at(300, 688)->size(220)->style('small'),
);

// The lines of the invoice.  The table is told its columns and which rows are
// the header and the totals; the theme does the rest.
$table = Table::create($left, 622)
    ->setColumnWidths(253, 50, 90, 90)
    ->setHeaderRows(1)
    ->setFooterRows(3)
    ->setTextAlign('right')
    ->variant('striped');

$table->addRow([TableCell::make('Description')->align('left'), 'Qty', 'Unit price', 'Amount']);

$subtotal = 0.0;
foreach ($items as [$description, $quantity, $price]) {
    $amount    = $quantity * $price;
    $subtotal += $amount;
    $table->addRow([
        TableCell::make($description)->align('left'),
        (string) $quantity,
        $money($price),
        $money($amount),
    ]);
}

$vat = round($subtotal * $vatRate, 2);
$due = $subtotal + $vat;
foreach ([['Subtotal', $subtotal], ['VAT 20 %', $vat], ['Total', $due]] as [$label, $amount]) {
    $table->addRow([TableCell::make($label)->colspan(3), $money($amount)]);
}
$page->add($table);

// How to pay, and how much: a panel and a box of the theme's own.
$page->add(
    Rectangle::create($left, 316, 263, 82)->variant('panel'),
    Text::write('Payment')->at($left + 14, 378)->style('label'),
    TextBox::write("Bank transfer within thirty days.\nIBAN FR76 0000 0000 0000 0000 0000 000\nReference $number")
        ->at($left + 14, 361)->size(235)->style('small'),

    Rectangle::create(339, 316, 200, 82)->variant('total'),
    Text::write('Total due')->at(353, 378)->style('label'),
    Text::write($money($due))->at(353, 344)->style('amount'),
    Text::write('by 3 February 2027')->at(353, 328)->style('caption'),
);

$page->add(
    TextBox::write(
        'Thank you for your trust. The files of the project are yours once this invoice is settled; '
        . 'until then they are shared for review only.'
    )->at($left, 290)->size($right - $left)->style('caption'),
);

// A running footer is drawn when the document is written, on every page, with
// the theme in force then.
$doc->footer(static function (PdfPage $page, int $current, int $pages): void {
    $page->add(
        Line::between(56, 52, 539, 52)->variant('default'),
        Text::write('Studio Papier — 12 Example Street, 35000 Rennes, France')->at(56, 38)->style('caption'),
        TextBox::write("Page $current of $pages")->at(339, 38)->size(200)->style('caption')->align('right'),
    );
});

$doc->save("$outDir/35_themed_invoice.pdf");
echo "Created: 35_themed_invoice.pdf\n";
echo '  ' . count($items) . ' lines, total due ' . $money($due) . "\n";
