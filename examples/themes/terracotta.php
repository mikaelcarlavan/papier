<?php

/**
 * A theme kept as a PHP file, read by examples/36_theme_files.php.
 *
 * It returns the same array as a JSON theme holds, and may hold what JSON
 * cannot: a colour, a font family or a shadow built in PHP, and values that
 * are computed.
 *
 * Theme::fromFile() runs a PHP file to read it: keep themes written in PHP for
 * files you trust.
 */

declare(strict_types=1);

use Papier\Elements\Color;
use Papier\Ui\{FontFamily, Shadow};

$clay = Color::hex('#9a3412');

return [
    'colors' => [
        'primary' => $clay,
        'ink'     => '#292524',
        'muted'   => '#78716c',
        'line'    => '#d6c3b5',
        'subtle'  => '#faf1ea',
    ],
    'fonts' => [
        'body'    => FontFamily::standard('Times'),
        'heading' => FontFamily::standard('Times'),
    ],
    'sizes' => ['base' => 11.5, 'sm' => 10, 'lg' => 13],
    'radii' => ['sm' => 0, 'md' => 0, 'lg' => 0],
    // A hard shadow: one opaque layer, shifted, in the colour named `primary`.
    'shadows' => [
        'sm' => Shadow::layer(dx: 3, dy: 3, color: 'primary', opacity: 1.0),
    ],
    'table' => [
        'default' => [
            'headerBg' => 'none', 'headerColor' => 'primary',
            'border' => 'primary', 'borderWidth' => 1, 'innerBorder' => 'line',
        ],
    ],
    'box' => [
        'card' => ['border' => 'primary', 'borderWidth' => 1],
    ],
];
