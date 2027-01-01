<?php

/**
 * Example 36: Themes kept in files
 *
 * A theme is data.  It can be kept in a file beside the templates of a
 * project, handed to someone who does not write PHP, and read back:
 *
 *   - `Theme::fromFile()` reads a `.json` file, or a `.php` file that returns
 *     an array; the font files a theme names are looked for from the directory
 *     of the theme file;
 *   - a theme file holds only what it changes: `extend()` puts it on top of
 *     the default theme, which is left as it is;
 *   - `toArray()` gives a theme back as plain data, ready for `json_encode()`.
 *
 * The same rate card is written once per theme: the default one, then each of
 * the two files of `examples/themes/`.  The default theme is also written out
 * as JSON, as a starting point for a theme file of your own.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\Elements\{Line, Rectangle, Table, TableCell, Text, TextBox};
use Papier\Structure\PdfPage;
use Papier\Ui\Theme;

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

// ── The themes ────────────────────────────────────────────────────────────────

$house  = Theme::default();
$themes = ['default' => $house];

foreach (['harbour.json', 'terracotta.php'] as $file) {
    // What the file says, and nothing else…
    $changes = Theme::fromFile(__DIR__ . "/themes/$file");
    // …on top of the house theme.  extend() gives a new theme each time.
    $themes[pathinfo($file, PATHINFO_FILENAME)] = $house->extend($changes);

    echo "Read themes/$file: it sets " . implode(', ', array_keys($changes->toArray())) . "\n";
}

// ── One page, which knows nothing of its look ─────────────────────────────────

$services = [
    ['Brand identity', 'per project', '€2,400'],
    ['Editorial design', 'per page', '€85'],
    ['Website design', 'per page template', '€480'],
    ['Illustration', 'per day', '€560'],
    ['Print supervision', 'per half day', '€220'],
];

$draw = static function (PdfDocument $doc, string $themeName) use ($services): void {
    $page  = $doc->addPage(...PdfPage::SIZE_A4);
    $left  = 56.0;
    $right = 539.0;

    $page->add(
        Text::write('Rate card 2027')->at($left, 790)->style('label'),
        Text::write('Rates and services')->at($left, 756)->style('h1'),
        TextBox::write(
            'What the studio charges for the work it does most often. Every estimate is written '
            . 'from these rates, and says so when it departs from them.'
        )->at($left, 730)->size(420)->style('lead'),
        Line::between($left, 680, $right, 680)->variant('default'),
    );

    $table = Table::create($left, 660)
        ->setColumnWidths(253, 130, 100)
        ->setHeaderRows(1);
    $table->addRow(['Service', 'Unit', TableCell::make('Rate')->align('right')]);
    foreach ($services as [$service, $unit, $rate]) {
        $table->addRow([$service, $unit, TableCell::make($rate)->align('right')]);
    }
    $page->add($table);

    $page->add(
        Rectangle::create($left, 376, 232, 104)->variant('card'),
        Text::write('Included')->at($left + 14, 460)->style('label'),
        TextBox::write("Two rounds of revisions\nPrint-ready and web-ready files\nA style sheet for the project")
            ->at($left + 14, 441)->size(204)->style('small'),

        Rectangle::create(307, 376, 232, 104)->variant('panel'),
        Text::write('Terms')->at(321, 460)->style('label'),
        TextBox::write('Rates are before tax. Half is due on order, the balance on delivery, within thirty days.')
            ->at(321, 441)->size(204)->style('small'),

        Text::write("Written with the \"$themeName\" theme.")->at($left, 350)->style('caption'),
    );
};

foreach ($themes as $name => $theme) {
    $doc = PdfDocument::create()->theme($theme);
    $doc->setTitle("Rate card, $name theme");
    $draw($doc, $name);
    $doc->save("$outDir/36_theme_$name.pdf");
    echo "Created: 36_theme_$name.pdf\n";
}

// ── A theme written out ───────────────────────────────────────────────────────

// Everything the default theme says, as a file to start a theme of your own
// from.  Read back, it is the same theme.
$json = json_encode(
    $house->toArray(),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
) . "\n";
file_put_contents("$outDir/36_default_theme.json", $json);

$same = Theme::fromFile("$outDir/36_default_theme.json")->toArray() === $house->toArray();
echo 'Created: 36_default_theme.json, ' . strlen($json) . ' bytes; '
    . ($same ? 'read back, it is the same theme' : 'read back, it DIFFERS') . "\n";
