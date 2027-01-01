<?php

/**
 * Example 34: A theme
 *
 * A theme names the values a document is made of — colours, fonts, sizes,
 * spacings, radii, shadows — and says how each kind of element looks: text
 * styles, tables, boxes, rules, form fields and buttons.  It is put on the
 * document, and what is added afterwards takes its look from it:
 *
 *   - a text names a style (`->style('h1')`) instead of a font, a size and a colour;
 *   - a rectangle, a line, a table or a form field names a variant (`->variant('card')`);
 *   - a colour, a radius or a shadow is given by its name (`->fill('subtle')`);
 *   - what an element is told explicitly always wins over the theme.
 *
 * The same page is drawn three times, under three themes: the default one, a
 * client's theme made by changing a few values of it, and one of the presets.
 * Not one line of the function that draws the page knows which.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\AcroForm\{CheckBoxField, PushButtonField, RadioButtonField, TextField};
use Papier\Elements\{Line, Rectangle, Table, TableCell, Text, TextBox};
use Papier\Structure\PdfPage;
use Papier\Ui\{FontFamily, Theme};

// ── Three themes ──────────────────────────────────────────────────────────────

// The theme that ships with the library, with the total row of its tables
// defined on top: a call adds to what the theme already says.
$house = Theme::default()
    ->table(footerText: 'strong', footerBg: 'subtle');

// A theme is data: a client's theme is the house theme with a few values
// changed.  The house theme itself is left as it is.  (Only the regular face
// of the client's font is given here: what the theme writes in bold in that
// family — the labels, the total row, the captions of the buttons — falls
// back on it.)
$client = $house->extend([
    'colors' => ['primary' => '#9d174d', 'subtle' => '#fdf2f8', 'line' => '#f3c6dc'],
    'radii'  => ['sm' => 4, 'md' => 8, 'lg' => 14],
    'text'   => ['h1' => ['size' => 24]],
])->font('body', FontFamily::files(regular: __DIR__ . '/Lato-Regular.ttf'));

// One of the presets, on top of the house theme.
$editorial = $house->extend(Theme::preset('editorial'));

// ── One page, drawn without a word about its look ─────────────────────────────

$draw = static function (PdfDocument $doc, string $id, string $title, string $lead): void {
    $page  = $doc->addPage(...PdfPage::SIZE_A4);
    $form  = $doc->form();
    $left  = 56.0;
    $right = 539.0;

    // Title, lead and a rule.
    $page->add(
        Text::write($title)->at($left, 772)->style('h1'),
        Text::write($lead)->at($left, 752)->style('lead'),
        Line::between($left, 740, $right, 740)->variant('default'),
    );

    // Text styles: each line is written in the style it names.
    $page->add(
        Text::write('Text styles')->at($left, 716)->style('label'),
        Text::write('Heading two')->at($left, 692)->style('h2'),
        Text::write('Heading three')->at($left, 670)->style('h3'),
        TextBox::write(
            'Body text is what a text is written in when it names no style: its font, its size, '
            . 'its colour and its line height come from the theme.'
        )->at($left, 650)->size(224),
        Text::write('Small text, for notes and for the cells of a table.')->at($left, 596)->style('small'),
        Text::write('A caption, for what sits under a figure.')->at($left, 582)->style('caption'),
        Text::write('$doc->theme(Theme::default());')->at($left, 566)->style('code'),
    );

    // Boxes: a card and a panel by their variant, then the texts they hold.
    $page->add(
        Text::write('Boxes')->at(300, 716)->style('label'),
        Rectangle::create(300, 624, 239, 80)->variant('card'),
        Text::write('Total due')->at(314, 684)->style('label'),
        Text::write('3 855,88 €')->at(314, 646)->style('h1')->color('primary'),   // told explicitly: it wins
        Rectangle::create(300, 560, 239, 52)->variant('panel'),
        TextBox::write('Payment by bank transfer within thirty days of the date of the invoice.')
            ->at(312, 594)->size(215)->style('small'),
    );

    // A table: the variant gives fonts, colours, borders and padding.
    $table = Table::create($left, 524)
        ->setColumnWidths(183, 75, 75, 75, 75)
        ->setHeaderRows(1)
        ->setFooterRows(1)
        ->setTextAlign('right')
        ->variant('striped');
    $rows = [
        ['Category', 'Q1', 'Q2', 'Q3', 'Q4'],
        ['Software', '120', '135', '128', '160'],
        ['Services', '84', '91', '97', '110'],
        ['Training', '31', '28', '40', '44'],
        ['Total', '235', '254', '265', '314'],
    ];
    foreach ($rows as $row) {
        $row[0] = TableCell::make($row[0])->align('left');
        $table->addRow($row);
    }
    $page->add(Text::write('Tables')->at($left, 536)->style('label'), $table);

    // Form fields: background, border and font come from the theme as each
    // field is added to the page.  A push button reads the theme's buttons.
    // (A field has a name of its own in the form: $id keeps the three pages apart.)
    $name  = (new TextField("name_$id"))->setRect(150, 350, 330, 372);
    $code  = (new TextField("code_$id"))->setRect(150, 320, 250, 342)->variant('underline');
    $news  = (new CheckBoxField("news_$id"))->setRect(150, 292, 164, 306);
    $send  = (new PushButtonField("send_$id"))->setRect(150, 226, 230, 248)->setCaption('Send');
    $reset = (new PushButtonField("reset_$id"))->setRect(240, 226, 320, 248)->setCaption('Reset')->variant('outline');
    $news->check();
    foreach ([$name, $code, $news, $send, $reset] as $field) {
        $form->addField($field);
        $page->addFormField($field);
    }

    $contact = new RadioButtonField("contact_$id");
    $contact->setSelected('email');
    foreach (['email' => 150, 'post' => 220] as $value => $x) {
        $button = (new RadioButtonField($value))->setRect($x, 264, $x + 14, 278);
        $contact->addKid($button);
        $page->addFormField($button);
        $page->add(Text::write(ucfirst($value))->at($x + 20, 267)->style('small'));
    }
    $form->addField($contact);

    $page->add(
        Text::write('Form fields')->at($left, 390)->style('label'),
        Text::write('Name')->at($left, 357)->style('small'),
        Text::write('Client code')->at($left, 327)->style('small'),
        Text::write('Newsletter')->at($left, 295)->style('small'),
        Text::write('Yes, send it to me')->at(170, 295)->style('small'),
        Text::write('Contact by')->at($left, 267)->style('small'),
    );

    // Values by their names: the names of the theme stand where a colour, a
    // radius or a shadow would.
    $page->add(
        Text::write('By name')->at(360, 390)->style('label'),
        Rectangle::create(360, 226, 179, 146)->fill('surface')->stroke('line', 0.5)->radius('lg')->shadow('md'),
        Rectangle::create(374, 322, 36, 36)->fill('primary')->radius('md'),
        Rectangle::create(418, 322, 36, 36)->fill('subtle')->stroke('line', 0.5)->radius('md'),
        Rectangle::create(462, 322, 36, 36)->fill('ink')->radius('md'),
        TextBox::write("fill('primary'), stroke('line'), radius('lg'), shadow('md'): a name of the theme wherever a value would go.")
            ->at(374, 300)->size(151)->style('caption'),
    );
};

// ── The document ──────────────────────────────────────────────────────────────

$doc = PdfDocument::create();
$doc->setTitle('A theme');

// The theme in force when an element is added is the one it is drawn with: a
// document may change its theme on the way.
$doc->theme($house);
$draw($doc, 'house', 'The default theme', 'Everything on this page takes its look from the theme of the document.');

$doc->theme($client);
$draw($doc, 'client', 'A client\'s theme', 'The same page, after three colours, the radii and the body font were changed.');

$doc->theme($editorial);
$draw($doc, 'editorial', 'A preset', 'The same page again, under one of the themes that ship with the library.');

// A running footer is drawn when the document is written, on every page: it
// takes the theme in force then.
$doc->theme($house);
$doc->footer(static function (PdfPage $page, int $number, int $total): void {
    $page->add(
        Line::between(56, 52, 539, 52)->variant('default'),
        Text::write("A theme — page $number of $total")->at(56, 38)->style('caption'),
    );
});

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

$doc->save("$outDir/34_theme.pdf");
echo "Created: 34_theme.pdf\n";
