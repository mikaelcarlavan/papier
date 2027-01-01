<?php

declare(strict_types=1);

namespace Papier\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Papier\Elements\Color;
use Papier\Ui\{FontFamily, Shadow, Theme};

/**
 * A theme holds named values — colours, fonts, scales, shadows — text styles
 * and the default look of each kind of element.  It is data: it is read,
 * merged with another one and written back.
 *
 * What elements do with a theme is the matter of {@see ThemedElementsTest}
 * and {@see ThemedFieldsTest}.
 */
final class ThemeTest extends TestCase
{
    private const FONT = __DIR__ . '/../examples/Lato-Regular.ttf';

    /** @var string[]  Directories to remove after a test. */
    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (glob($directory . '/{,*/}*', GLOB_BRACE) ?: [] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            foreach (glob($directory . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
                @rmdir($sub);
            }
            @rmdir($directory);
        }
        $this->directories = [];
    }

    // ── Colours ───────────────────────────────────────────────────────────────

    public function testAColourIsAColorAHexStringOrAName(): void
    {
        $orange = Color::cmyk(0, 0.5, 1, 0);
        $theme  = Theme::create()->colors([
            'brand'  => '#1d4ed8',
            'accent' => 'brand',          // the name of another colour
            'paper'  => Color::white(),
        ]);

        $this->assertEquals(Color::hex('#1d4ed8'), $theme->resolveColor('brand'));
        $this->assertEquals(Color::hex('#1d4ed8'), $theme->resolveColor('accent'));
        $this->assertEquals(Color::white(), $theme->resolveColor('paper'));
        $this->assertEquals(Color::hex('#aabbcc'), $theme->resolveColor('#abc'), 'a hex string needs no name');
        $this->assertSame($orange, $theme->resolveColor($orange), 'a Color is taken as it is');
    }

    public function testNoColourIsWrittenNone(): void
    {
        $theme = Theme::default();

        $this->assertNull($theme->resolvePaint('none'));
        $this->assertNull($theme->resolvePaint(null));
        $this->assertEquals(Color::hex('#1d4ed8'), $theme->resolvePaint('primary'));
    }

    public function testAnUnknownNameSaysWhichNamesExist(): void
    {
        try {
            Theme::default()->resolveColor('primery');
            $this->fail('an unknown colour name was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown colour "primery".', $e->getMessage());
            $this->assertStringContainsString('Did you mean "primary"?', $e->getMessage());
            $this->assertStringContainsString('Defined: primary, ink, muted', $e->getMessage());
        }
    }

    public function testAColourDefinedByItselfIsRefused(): void
    {
        $theme = Theme::create()->colors(['a' => 'b', 'b' => 'a']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is defined by itself');
        $theme->resolveColor('a');
    }

    public function testAMalformedHexColourIsRefusedWhenItIsGiven(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"#12" is not a colour');
        Theme::create()->color('brand', '#12');
    }

    #[DataProvider('reservedColourNames')]
    public function testSomeNamesCannotBeThoseOfAColour(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be the name of a colour');
        Theme::create()->color($name, '#000000');
    }

    /** @return array<string, array{0: string}> */
    public static function reservedColourNames(): array
    {
        return ['an empty name' => [''], 'none' => ['none'], 'what reads as a hex colour' => ['#fff']];
    }

    public function testAColourIsWrittenAsHexWhenThatIsExact(): void
    {
        $data = Theme::create()->colors([
            'hex'   => Color::hex('#336699'),
            'rgb'   => Color::rgb(0.2, 0.41, 0.6),
            'gray'  => Color::gray(0.5),
            'cmyk'  => Color::cmyk(0, 0.5, 1, 0),
            'alias' => 'hex',
        ])->toArray()['colors'];

        $this->assertSame('#336699', $data['hex']);
        $this->assertSame(['rgb' => [0.2, 0.41, 0.6]], $data['rgb']);
        $this->assertSame(['gray' => 0.5], $data['gray']);
        $this->assertSame(['cmyk' => [0.0, 0.5, 1.0, 0.0]], $data['cmyk']);
        $this->assertSame('hex', $data['alias']);

        $back = Theme::fromArray(['colors' => $data]);
        $this->assertEquals(Color::rgb(0.2, 0.41, 0.6), $back->resolveColor('rgb'));
        $this->assertEquals(Color::gray(0.5), $back->resolveColor('gray'));
        $this->assertEquals(Color::cmyk(0, 0.5, 1, 0), $back->resolveColor('cmyk'));
        $this->assertEquals(Color::hex('#336699'), $back->resolveColor('alias'));
    }

    // ── Scales ────────────────────────────────────────────────────────────────

    public function testALengthIsANumberOfPointsOrAStepOfItsScale(): void
    {
        $theme = Theme::default();

        $this->assertSame(26.0, $theme->resolveLength('sizes', '3xl'));
        $this->assertSame(12.0, $theme->resolveLength('spacing', 'md'));
        $this->assertSame(4.0, $theme->resolveLength('radii', 'md'), 'each scale has its own names');
        $this->assertSame(0.5, $theme->resolveLength('borders', 'thin'));
        $this->assertSame(7.0, $theme->resolveLength('spacing', 7));
        $this->assertSame(2.5, $theme->resolveLength('spacing', 2.5));
    }

    public function testAnUnknownStepOfAScaleIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown spacing "huge".');
        Theme::default()->resolveLength('spacing', 'huge');
    }

    // ── Text styles ───────────────────────────────────────────────────────────

    public function testATextStyleStartsFromTheStyleItExtends(): void
    {
        $theme = Theme::default();
        $h1    = $theme->resolveText('h1');
        $h2    = $theme->resolveText('h2');
        $label = $theme->resolveText('label');   // label extends caption, which extends body

        $this->assertSame(['heading', 'bold', 26.0, 1.1], [$h1->font, $h1->weight, $h1->size, $h1->lineHeight]);
        $this->assertSame(['heading', 'bold', 19.0, 1.1], [$h2->font, $h2->weight, $h2->size, $h2->lineHeight]);
        $this->assertSame([18.0, 8.0], [$h2->spaceBefore, $h2->spaceAfter]);

        $this->assertSame(['body', 'bold', 7.5], [$label->font, $label->weight, $label->size]);
        $this->assertSame([true, 0.4], [$label->uppercase, $label->tracking]);
        $this->assertSame(1.45, $label->lineHeight, 'from body, two styles up');
        $this->assertEquals(Color::hex('#64748b'), $label->color, 'the muted colour, from caption');

        $this->assertSame('TOTAL À RÉGLER', $label->transform('Total à régler'));
        $this->assertSame('Total à régler', $h1->transform('Total à régler'));
    }

    public function testATextStyleHasPlainValuesForWhatItDoesNotSay(): void
    {
        $style = Theme::create()->text('note', size: 8)->resolveText('note');

        $this->assertSame(
            ['body', 'normal', false, 8.0, 1.2, 'left', 0.0, 0.0, 0.0, false],
            [
                $style->font, $style->weight, $style->italic, $style->size, $style->lineHeight, $style->align,
                $style->spaceBefore, $style->spaceAfter, $style->tracking, $style->uppercase,
            ],
        );
        $this->assertEquals(Color::black(), $style->color);
    }

    public function testDefiningAStyleAgainAddsToIt(): void
    {
        $theme = Theme::default()->text('h1', size: 30, color: '#000000');
        $h1    = $theme->resolveText('h1');

        $this->assertSame(30.0, $h1->size);
        $this->assertSame('bold', $h1->weight, 'what the call does not mention is kept');
        $this->assertEquals(Color::hex('#000000'), $theme->resolveText('h3')->color, 'and the styles that extend it follow');
    }

    public function testATextStyleThatExtendsItselfIsRefused(): void
    {
        $theme = Theme::create()->text('a', extends: 'b')->text('b', extends: 'a');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('extends itself');
        $theme->resolveText('a');
    }

    public function testAnUnknownTextStyleIsRefused(): void
    {
        $this->assertTrue(Theme::default()->hasText('body'));
        $this->assertFalse(Theme::create()->hasText('body'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown text style "bodi". Did you mean "body"?');
        Theme::default()->resolveText('bodi');
    }

    // ── Variants ──────────────────────────────────────────────────────────────

    public function testAVariantStartsFromTheVariantItExtends(): void
    {
        $striped = Theme::default()->resolveVariant('table', 'striped');

        $this->assertSame('subtle', $striped['altRowBg']);
        $this->assertSame(0.0, $striped['innerBorderWidth'], 'its own value, not the hairline of the default variant');
        $this->assertSame('primary', $striped['headerBg'], 'from the default variant');
        $this->assertArrayNotHasKey('extends', $striped);
    }

    public function testWithoutANameAVariantIsTheDefaultOneOrNothing(): void
    {
        $this->assertSame('primary', Theme::default()->resolveVariant('table')['headerBg']);
        $this->assertSame('primary', Theme::default()->resolveVariant('button')['background'], 'buttons are solid by default');
        $this->assertSame([], Theme::create()->resolveVariant('table'));
        $this->assertSame([], Theme::create()->resolveVariant('field'));
    }

    public function testAnUnknownVariantIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown table variant "stripped". Did you mean "striped"?');
        Theme::default()->resolveVariant('table', 'stripped');
    }

    public function testTheMethodsOfAThemeDefineItsVariants(): void
    {
        $theme = Theme::create()
            ->table(headerBg: '#000000', paddingY: 5)
            ->table('striped', extends: 'default', altRowBg: Color::gray(0.95))
            ->field(background: '#ffffff', borderStyle: 'underline')
            ->button(background: '#000000')
            ->box('card', radius: 6, shadow: 'none')
            ->rule(color: '#cccccc', width: 0.5, dash: [2, 2]);

        $this->assertSame(['headerBg' => '#000000', 'paddingY' => 5.0], $theme->resolveVariant('table'));
        $this->assertEquals(Color::gray(0.95), $theme->resolveVariant('table', 'striped')['altRowBg']);
        $this->assertSame('underline', $theme->resolveVariant('field')['borderStyle']);
        $this->assertSame(['background' => '#000000'], $theme->resolveVariant('button'), 'the first argument of button() is "solid"');
        $this->assertSame(['radius' => 6.0, 'shadow' => 'none'], $theme->resolveVariant('box', 'card'));
        $this->assertSame(['color' => '#cccccc', 'width' => 0.5, 'dash' => [2.0, 2.0]], $theme->resolveVariant('rule'));
    }

    // ── Fonts ─────────────────────────────────────────────────────────────────

    public function testAFontRoleFallsBackOnAStandardFamily(): void
    {
        $theme = Theme::create();

        $this->assertSame('Helvetica', $theme->resolveFont('body')->face(false, false)['font']);
        $this->assertSame('Helvetica-Bold', $theme->resolveFont('heading')->face(true, false)['font']);
        $this->assertSame('Courier', $theme->resolveFont('mono')->face(false, false)['font']);

        $theme->font('body', FontFamily::standard('Times'));
        $this->assertSame('Times-Bold', $theme->resolveFont('heading')->face(true, false)['font'], 'headings follow the body');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown font role "display".');
        $theme->resolveFont('display');
    }

    #[DataProvider('standardFaces')]
    public function testAStandardFamilyHasFourFaces(string $family, bool $bold, bool $italic, string $font): void
    {
        $this->assertSame(['font' => $font, 'subset' => false], FontFamily::standard($family)->face($bold, $italic));
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool, 3: string}> */
    public static function standardFaces(): array
    {
        return [
            'Helvetica'             => ['Helvetica', false, false, 'Helvetica'],
            'Helvetica bold'        => ['Helvetica', true, false, 'Helvetica-Bold'],
            'Helvetica italic'      => ['Helvetica', false, true, 'Helvetica-Oblique'],
            'Helvetica bold italic' => ['Helvetica', true, true, 'Helvetica-BoldOblique'],
            'Times'                 => ['Times', false, false, 'Times-Roman'],
            'Times bold italic'     => ['Times', true, true, 'Times-BoldItalic'],
            'Times by its own name' => ['Times-Roman', false, true, 'Times-Italic'],
            'Courier bold'          => ['Courier', true, false, 'Courier-Bold'],
        ];
    }

    public function testAnUnknownStandardFamilyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown standard font family "Arial"');
        FontFamily::standard('Arial');
    }

    public function testAFamilyOfFilesFallsBackOnItsRegularFace(): void
    {
        $family = FontFamily::files(regular: 'Brand-Regular.ttf', bold: 'Brand-Bold.ttf');

        $this->assertSame(['font' => 'Brand-Regular.ttf', 'subset' => true], $family->face(false, false));
        $this->assertSame('Brand-Bold.ttf', $family->face(true, false)['font']);
        $this->assertSame('Brand-Regular.ttf', $family->face(false, true)['font'], 'no italic face: the regular one');
        $this->assertSame('Brand-Regular.ttf', $family->face(true, true)['font']);
        $this->assertFalse(FontFamily::files('Brand-Regular.ttf', subset: false)->face(false, false)['subset']);
    }

    // ── Shadows ───────────────────────────────────────────────────────────────

    public function testASoftShadowIsAStackOfLayersThatAddUpToItsOpacity(): void
    {
        $layers = Shadow::soft(dy: 3, blur: 8, color: '#000000', opacity: 0.14, steps: 6)->layers();

        $this->assertCount(6, $layers);

        // Light that crosses every layer is dimmed by the opacity asked for.
        $through = 1.0;
        foreach ($layers as $layer) {
            $through *= 1.0 - $layer['opacity'];
            $this->assertSame([0.0, 3.0, '#000000'], [$layer['dx'], $layer['dy'], $layer['color']]);
        }
        $this->assertEqualsWithDelta(0.14, 1.0 - $through, 1e-9);

        // The layers go from the largest to the smallest, half of them inside
        // the outline of the shape and half outside, within the blur.
        $spreads = array_column($layers, 'spread');
        $sorted  = $spreads;
        rsort($sorted);
        $this->assertSame($sorted, $spreads, 'largest first');
        $this->assertEqualsWithDelta(0.0, array_sum($spreads), 1e-9);
        $this->assertLessThan(4.0, max($spreads));
        $this->assertGreaterThan(-4.0, min($spreads));
    }

    public function testShadowsAddUp(): void
    {
        $shadow = Shadow::layer(dy: 1, opacity: 0.2)->plus(Shadow::soft(steps: 3));

        $this->assertCount(4, $shadow->layers());
        $this->assertSame(0.2, $shadow->layers()[0]['opacity'], 'the first one is drawn first');
        $this->assertFalse($shadow->isNone());
        $this->assertTrue(Shadow::none()->isNone());
        $this->assertSame([], Shadow::none()->layers());
        $this->assertSame(1.0, Shadow::layer(opacity: 2.0)->layers()[0]['opacity'], 'an opacity stays between 0 and 1');
    }

    public function testAShadowOfAThemeIsNamed(): void
    {
        $theme = Theme::default();

        $this->assertCount(6, $theme->resolveShadow('sm')->layers());
        $this->assertTrue($theme->resolveShadow('none')->isNone());
        $given = Shadow::layer();
        $this->assertSame($given, $theme->resolveShadow($given));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown shadow "big".');
        $theme->resolveShadow('big');
    }

    // ── A theme is data ───────────────────────────────────────────────────────

    public function testAnEmptyThemeHoldsNothing(): void
    {
        $this->assertSame([], Theme::create()->toArray());
    }

    #[DataProvider('presetNames')]
    public function testAThemeSurvivesARoundTripThroughJson(string $preset): void
    {
        $theme = Theme::preset($preset);
        $json  = json_encode($theme->toArray(), JSON_THROW_ON_ERROR);
        $back  = Theme::fromArray(json_decode($json, true, 64, JSON_THROW_ON_ERROR));

        $this->assertSame($theme->toArray(), $back->toArray());
        $this->assertEquals($theme->resolveText('label'), $back->resolveText('label'));
        $this->assertEquals($theme->resolveShadow('md')->layers(), $back->resolveShadow('md')->layers());
    }

    /** @return array<string, array{0: string}> */
    public static function presetNames(): array
    {
        return ['default' => ['default'], 'slate' => ['slate'], 'editorial' => ['editorial']];
    }

    public function testAThemeIsReadFromAJsonOrAPhpFile(): void
    {
        $dir = $this->directory();
        file_put_contents("$dir/theme.json", json_encode(Theme::default()->toArray(), JSON_THROW_ON_ERROR));
        file_put_contents(
            "$dir/theme.php",
            '<?php return ' . var_export(['colors' => ['brand' => '#336699'], 'text' => ['body' => ['size' => 11]]], true) . ';',
        );

        $this->assertSame(Theme::default()->toArray(), Theme::fromFile("$dir/theme.json")->toArray());

        $fromPhp = Theme::fromFile("$dir/theme.php");
        $this->assertEquals(Color::hex('#336699'), $fromPhp->resolveColor('brand'));
        $this->assertSame(11.0, $fromPhp->resolveText('body')->size);
    }

    public function testTheFontFilesOfAThemeFileAreReadFromItsDirectory(): void
    {
        $dir = $this->directory();
        mkdir("$dir/fonts");
        copy(self::FONT, "$dir/fonts/Brand.ttf");
        file_put_contents("$dir/theme.json", json_encode([
            'fonts' => ['body' => ['files' => ['regular' => 'fonts/Brand.ttf', 'bold' => 'fonts/Missing.ttf'], 'subset' => false]],
        ], JSON_THROW_ON_ERROR));

        $family = Theme::fromFile("$dir/theme.json")->resolveFont('body');

        $this->assertSame(
            ['font' => $dir . DIRECTORY_SEPARATOR . 'fonts/Brand.ttf', 'subset' => false],
            $family->face(false, false),
        );
        $this->assertSame('fonts/Missing.ttf', $family->face(true, false)['font'], 'a path that leads nowhere is left as it is');
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('wrongThemeFiles')]
    public function testAFileThatHoldsNoThemeIsRefused(string $name, ?string $content, string $exception, string $message): void
    {
        $dir = $this->directory();
        if ($content !== null) {
            file_put_contents("$dir/$name", $content);
        }

        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        Theme::fromFile("$dir/$name");
    }

    /** @return array<string, array{0: string, 1: ?string, 2: class-string<\Throwable>, 3: string}> */
    public static function wrongThemeFiles(): array
    {
        return [
            'a file that does not exist' => ['missing.json', null, \RuntimeException::class, 'Cannot read the theme file'],
            'another kind of file'       => ['theme.yaml', 'colors: {}', \InvalidArgumentException::class, 'is a .json or a .php file'],
            'JSON that does not parse'   => ['theme.json', '{"colors": ', \InvalidArgumentException::class, 'is not valid JSON'],
            'JSON that holds no array'   => ['theme.json', '"default"', \InvalidArgumentException::class, 'does not hold an array'],
            'PHP that returns no array'  => ['theme.php', '<?php return 12;', \InvalidArgumentException::class, 'does not hold an array'],
        ];
    }

    public function testExtendingAThemeLeavesItAsItIs(): void
    {
        $house  = Theme::default();
        $before = $house->toArray();

        $client = $house->extend([
            'colors' => ['primary' => '#9d174d'],
            'text'   => ['h1' => ['size' => 30]],
            'table'  => ['default' => ['headerBg' => 'ink']],
        ]);

        $this->assertSame($before, $house->toArray(), 'the theme that is extended does not change');
        $this->assertEquals(Color::hex('#9d174d'), $client->resolveColor('primary'));
        $this->assertEquals(Color::hex('#0f172a'), $client->resolveColor('ink'), 'the other colours are kept');
        $this->assertSame(30.0, $client->resolveText('h1')->size);
        $this->assertSame('bold', $client->resolveText('h1')->weight, 'the other settings of the style are kept');
        $this->assertSame('ink', $client->resolveVariant('table')['headerBg']);
        $this->assertSame('surface', $client->resolveVariant('table')['headerColor']);

        $black = $house->extend(Theme::create()->color('primary', '#000000'));
        $this->assertEquals(Color::hex('#000000'), $black->resolveColor('primary'), 'a theme extends with another theme');
        $this->assertSame($before, $house->toArray());
    }

    public function testThePresetsChangeTheDefaultTheme(): void
    {
        $editorial = Theme::preset('editorial');
        $this->assertSame('Times-Bold', $editorial->resolveFont('heading')->face(true, false)['font']);
        $this->assertSame('none', $editorial->resolveVariant('table')['headerBg']);
        $this->assertSame(0.0, $editorial->resolveLength('radii', 'md'));
        $this->assertTrue($editorial->resolveShadow('sm')->isNone());
        $this->assertSame(26.0, $editorial->resolveText('h1')->size, 'what a preset does not change is the default');

        $this->assertEquals(Color::hex('#1f2937'), Theme::preset('slate')->resolveColor('primary'));

        Theme::default()->color('primary', '#000000');
        $this->assertEquals(Color::hex('#1d4ed8'), Theme::default()->resolveColor('primary'), 'each call gives a theme of its own');
    }

    public function testAnUnknownPresetIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown preset "slat". Did you mean "slate"?');
        Theme::preset('slat');
    }

    /**
     * @param array<mixed> $tokens
     */
    #[DataProvider('wrongThemes')]
    public function testWhatIsNotAThemeIsRefused(array $tokens, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Theme::fromArray($tokens);
    }

    /** @return array<string, array{0: array<mixed>, 1: string}> */
    public static function wrongThemes(): array
    {
        return [
            'a section a theme does not have' => [
                ['colours' => []],
                'Unknown theme section "colours". Did you mean "colors"?',
            ],
            'a section that is not an array' => [
                ['colors' => 'red'],
                'The theme section "colors" must be an array.',
            ],
            'a setting a text style does not have' => [
                ['text' => ['h1' => ['colour' => '#000000']]],
                'Unknown setting of "text" "colour". Did you mean "color"?',
            ],
            'a weight that does not exist' => [
                ['text' => ['h1' => ['weight' => 'heavy']]],
                'The theme value "text.weight" must be one of normal, bold, got "heavy".',
            ],
            'a size that is neither a number nor a name' => [
                ['text' => ['h1' => ['size' => true]]],
                'The theme value "text.size" must be a number of points or a name, got bool.',
            ],
            'a step of a scale that is not a number' => [
                ['sizes' => ['lg' => '12pt']],
                'The theme value "sizes.lg" must be a number of points.',
            ],
            'a colour that is not one' => [
                ['colors' => ['brand' => ['hsl' => [210, 50, 40]]]],
                'The theme value "colors.brand" is not a colour',
            ],
            'a border style that does not exist' => [
                ['field' => ['default' => ['borderStyle' => 'dotted']]],
                'must be one of solid, dashed, underline, got "dotted".',
            ],
            'a font that is not a family' => [
                ['fonts' => ['body' => 'Helvetica']],
                'The theme font "body" must be a font family.',
            ],
            'a shadow setting that does not exist' => [
                ['shadows' => ['sm' => [['blur' => 3]]]],
                'Unknown shadow setting "blur"',
            ],
            'a variant that is not an array of settings' => [
                ['box' => ['card' => 'rounded']],
                'The theme entry "box.card" must be an array of settings.',
            ],
            'margins that are neither one number nor four' => [
                ['page' => ['margins' => [10, 20]]],
                'one number, or four: top, right, bottom, left',
            ],
        ];
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** A new, empty directory, removed after the test. */
    private function directory(): string
    {
        $dir = sys_get_temp_dir() . '/papier_theme_' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($dir, 0777, true), "could not create $dir");
        return $this->directories[] = $dir;
    }
}
