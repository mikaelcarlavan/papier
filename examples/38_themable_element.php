<?php

/**
 * Example 38: An element of your own that reads the theme
 *
 * The elements of the library take their look from the theme through one
 * interface, `Papier\Elements\Themable`, and anything that implements it does
 * the same.  When the document has a theme, the page hands the element a
 * context just before it draws it.  The context gives the values behind the
 * names — a colour, a spacing, a text style, the settings of a variant — and
 * measures text with the font of a style.
 *
 * Two elements are written here:
 *
 *   - `Badge`, a word in a pill that is as wide as its text;
 *   - `Callout`, a tinted box with a title and a paragraph, as tall as the
 *     paragraph needs.
 *
 * Both are made of elements of the library, which they hand the context on
 * to.  Without a theme `applyTheme()` is never called, and what an element
 * does then is its own choice: these two refuse to be drawn.
 *
 * The theme is written from nothing, with `Theme::create()`: it holds what the
 * page and the two elements name, and nothing else.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Papier\PdfDocument;
use Papier\Content\ContentStream;
use Papier\Elements\{Element, Line, Rectangle, Text, TextBox, Themable};
use Papier\Structure\{PdfPage, PdfResources};
use Papier\Ui\{FontFamily, TextStyle, Theme};
use Papier\Ui\Layout\Context;

// ── Two elements ──────────────────────────────────────────────────────────────

/** A word in a pill.  Its colour is the name of a colour of the theme. */
final class Badge implements Element, Themable
{
    private float    $x       = 0.0;
    private float    $y       = 0.0;
    private ?Context $context = null;

    private function __construct(private readonly string $text, private readonly string $tone)
    {
    }

    public static function write(string $text, string $tone = 'primary'): self
    {
        return new self($text, $tone);
    }

    /** Lower-left corner of the pill. */
    public function at(float $x, float $y): self
    {
        $this->x = $x;
        $this->y = $y;
        return $this;
    }

    public function applyTheme(Context $context): void
    {
        $this->context = $context;
    }

    public function render(ContentStream $cs, PdfResources $resources): void
    {
        $context       = $this->context ?? throw new \LogicException('A Badge needs a document that has a theme.');
        $this->context = null;      // a context is good for one render() call

        $style  = $context->style('badge');
        $padX   = $context->space('sm');
        $height = $style->size + 2 * $context->space('xs') + 2;
        // The width of the text as the style writes it: in capitals, with its letter spacing.
        $width  = $context->textWidth($this->text, $style) + 2 * $padX;

        $parts = [
            // A radius larger than half the height is brought back to it: a pill.
            Rectangle::create($this->x, $this->y, $width, $height)->fill($this->tone)->radius($height),
            Text::write($this->text)->at($this->x + $padX, $this->y + ($height - 0.72 * $style->size) / 2)->style('badge'),
        ];
        foreach ($parts as $part) {
            $part->applyTheme($context);        // hand the context on…
            $part->render($cs, $resources);     // …and let the element draw itself
        }
    }
}

/** A tinted box with a coloured edge, a title and a paragraph. */
final class Callout implements Element, Themable
{
    private float    $x       = 0.0;
    private float    $top     = 0.0;
    private float    $width   = 240.0;
    private string   $tone    = 'primary';
    private ?Context $context = null;

    private function __construct(private readonly string $title, private readonly string $body)
    {
    }

    public static function write(string $title, string $body): self
    {
        return new self($title, $body);
    }

    /** Top-left corner: the box grows downwards, as far as its text needs. */
    public function at(float $x, float $top): self
    {
        $this->x   = $x;
        $this->top = $top;
        return $this;
    }

    public function width(float $width): self
    {
        $this->width = $width;
        return $this;
    }

    /** Name of the colour of the edge and of the title. */
    public function tone(string $color): self
    {
        $this->tone = $color;
        return $this;
    }

    public function applyTheme(Context $context): void
    {
        $this->context = $context;
    }

    public function render(ContentStream $cs, PdfResources $resources): void
    {
        $context       = $this->context ?? throw new \LogicException('A Callout needs a document that has a theme.');
        $this->context = null;

        // The settings of a box variant of the theme, names left as they are.
        $box    = $context->variant('box', 'callout');
        $pad    = $context->space($box['padding'] ?? 'md');
        $edge   = $context->border('thick');
        $title  = $context->style('strong');
        $body   = $context->style('small');
        $inner  = $this->width - $edge - 2 * $pad;
        $height = 2 * $pad + $context->lineHeight($title) + $context->textHeight($this->body, $body, $inner);
        $bottom = $this->top - $height;
        // How far under the top of its line the baseline of a style sits.
        $drop   = static fn(TextStyle $style): float => ($context->lineHeight($style) + 0.5 * $style->size) / 2;

        $parts = [
            Rectangle::create($this->x, $bottom, $this->width, $height)->variant('callout'),
            Rectangle::create($this->x, $bottom, $edge, $height)->fill($this->tone),
            Text::write($this->title)
                ->at($this->x + $edge + $pad, $this->top - $pad - $drop($title))
                ->style('strong')->color($this->tone),
            TextBox::write($this->body)
                ->at($this->x + $edge + $pad, $this->top - $pad - $context->lineHeight($title) - $drop($body))
                ->size($inner)->style('small'),
        ];
        foreach ($parts as $part) {
            $part->applyTheme($context);
            $part->render($cs, $resources);
        }
    }
}

// ── A theme written from nothing ──────────────────────────────────────────────

$theme = Theme::create()
    ->colors([
        'ink'     => '#1f2933', 'muted'   => '#616e7c', 'line'   => '#cbd2d9',
        'subtle'  => '#f3f5f8', 'surface' => '#ffffff', 'primary' => '#3e4c59',
        'success' => '#2f8132', 'warning' => '#b44d12', 'danger' => '#ba2525', 'info' => '#186faf',
    ])
    // A role is given a family, and a text style names the role.
    ->font('body', FontFamily::files(regular: __DIR__ . '/Lato-Regular.ttf'))
    ->font('heading', FontFamily::standard('Helvetica'))
    ->sizes(['xs' => 7.5, 'sm' => 9.5, 'base' => 10.5, 'xl' => 22])
    ->spacing(['xs' => 3, 'sm' => 7, 'md' => 12])
    ->radii(['sm' => 3])
    ->borders(['thin' => 0.5, 'thick' => 3])
    ->text('body', font: 'body', size: 'base', lineHeight: 1.5, color: 'ink')
    ->text('small', extends: 'body', size: 'sm')
    ->text('caption', extends: 'body', size: 'xs', color: 'muted')
    ->text('strong', extends: 'small', font: 'heading', weight: 'bold')
    ->text('h1', font: 'heading', weight: 'bold', size: 'xl', color: 'ink')
    ->text('badge', font: 'heading', weight: 'bold', size: 'xs', color: 'surface', uppercase: true, tracking: 0.5)
    ->box('callout', background: 'subtle', radius: 'sm', padding: 'md')
    ->rule(color: 'line', width: 'thin');

// ── The page ──────────────────────────────────────────────────────────────────

$outDir = __DIR__ . '/output';
@mkdir($outDir, 0777, true);

$doc = PdfDocument::create()->theme($theme);
$doc->setTitle('Press check');

$page  = $doc->addPage(...PdfPage::SIZE_A4);
$left  = 56.0;
$right = 539.0;

$page->add(
    Text::write('Press check')->at($left, 772)->style('h1'),
    Text::write('Run 18, sheet 1 of 4 — 4 January 2027')->at($left, 754)->style('caption'),
    Line::between($left, 740, $right, 740)->variant('default'),
);

// A badge is placed like any element, and is as wide as its word.
$checks = [
    ['Pass', 'success', 'Paper: 120 g uncoated, long grain, as ordered.'],
    ['Pass', 'success', 'Colour: within tolerance on the four plates.'],
    ['Check', 'warning', 'Register: half a point off on the last sheet of the run.'],
    ['Stop', 'danger', 'Binding: the glue line is missing on the third signature.'],
    ['Note', 'info', 'The next run is set for Thursday morning.'],
];
$y = 708.0;
foreach ($checks as [$word, $tone, $line]) {
    $page->add(
        Badge::write($word, $tone)->at($left, $y),
        Text::write($line)->at($left + 62, $y + 4.5)->style('small'),
    );
    $y -= 24;
}

// Two callouts of the same width, starting at the same height: each is as
// tall as its own paragraph needs.
$page->add(
    Callout::write(
        'Before the next run',
        'Wash the blanket and check the register on a waste sheet before the first good one. '
        . 'The last sheets of this run drifted as the press warmed up: give it twenty sheets to settle, '
        . 'then measure again.',
    )->at($left, 572)->width(232)->tone('info'),
    Callout::write('Hold', 'The third signature does not leave the bindery.')
        ->at(307, 572)->width(232)->tone('danger'),
);

$page->add(
    Line::between($left, 52, $right, 52)->variant('default'),
    Text::write('Badge and Callout are written in this example: they read the theme as the elements of the library do.')
        ->at($left, 38)->style('caption'),
);

$doc->save("$outDir/38_themable_element.pdf");
echo "Created: 38_themable_element.pdf\n";

// Without a theme, these two elements refuse to be drawn.
try {
    PdfDocument::create()->addPage()->add(Badge::write('Pass', 'success'));
} catch (\LogicException $e) {
    echo '  Without a theme: ' . $e->getMessage() . "\n";
}
