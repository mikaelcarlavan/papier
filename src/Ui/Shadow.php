<?php

declare(strict_types=1);

namespace Papier\Ui;

use Papier\Elements\Color;

/**
 * A drop shadow.
 *
 * PDF has no blur.  A sharp shadow is one translucent copy of the shape,
 * shifted; a soft one is a stack of such copies, each a little larger than
 * the one before, so that the shadow fades out in steps.
 *
 *   Shadow::layer(dy: 1, opacity: 0.2)            // one sharp layer
 *   Shadow::soft(dy: 3, blur: 8, opacity: 0.14)   // a soft shadow
 *   Shadow::soft(dy: 1, blur: 2)->plus(Shadow::soft(dy: 6, blur: 14, opacity: 0.1))
 *
 * A colour is a {@see Color}, `'#rrggbb'`, or the name of a colour of the
 * theme.  Shadows are immutable.
 */
final class Shadow
{
    /**
     * @param list<array<string, mixed>> $parts  What the shadow is made of, as given: `layer` or `soft` parts.
     */
    private function __construct(private readonly array $parts)
    {
    }

    /** No shadow. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * One sharp layer.
     *
     * A layer that is spread is the outline that many points away from the
     * shape: its corners are rounded by the spread, on top of the radius the
     * shape has.  A negative spread makes the layer smaller than the shape.
     *
     * @param float        $dx       Shift to the right, in points.
     * @param float        $dy       Shift downwards, in points.
     * @param float        $spread   How far the layer reaches beyond the shape, in points.
     * @param Color|string $color    Colour of the layer.
     * @param float        $opacity  0.0 = invisible, 1.0 = opaque.
     */
    public static function layer(
        float $dx = 0.0,
        float $dy = 1.0,
        float $spread = 0.0,
        Color|string $color = 'ink',
        float $opacity = 0.12,
    ): self {
        return new self([[
            'kind' => 'layer', 'dx' => $dx, 'dy' => $dy, 'spread' => $spread,
            'color' => $color, 'opacity' => self::unit($opacity),
        ]]);
    }

    /**
     * A soft shadow: $steps layers, from a little smaller than the shape to a
     * little larger, that add up to $opacity under the shape and fade out
     * over $blur points around its edge.
     *
     * @param float        $dy       Shift downwards, in points.
     * @param float        $blur     Width of the fading edge, in points.
     * @param Color|string $color    Colour of the shadow.
     * @param float        $opacity  Opacity where every layer overlaps.
     * @param int          $steps    Number of layers (1 to 32).
     */
    public static function soft(
        float $dy = 2.0,
        float $blur = 6.0,
        Color|string $color = 'ink',
        float $opacity = 0.16,
        int $steps = 6,
    ): self {
        return new self([[
            'kind' => 'soft', 'dy' => $dy, 'blur' => max(0.0, $blur),
            'color' => $color, 'opacity' => self::unit($opacity), 'steps' => max(1, min(32, $steps)),
        ]]);
    }

    /** This shadow with the layers of $shadow on top of it. */
    public function plus(self $shadow): self
    {
        return new self([...$this->parts, ...$shadow->parts]);
    }

    /** Whether there is nothing to draw. */
    public function isNone(): bool
    {
        return $this->parts === [];
    }

    /**
     * The sharp layers to draw, bottom one first.
     *
     * @internal
     *
     * @return list<array{dx: float, dy: float, spread: float, color: Color|string, opacity: float}>
     */
    public function layers(): array
    {
        $layers = [];
        foreach ($this->parts as $part) {
            if ($part['kind'] === 'layer') {
                $layers[] = [
                    'dx' => $part['dx'], 'dy' => $part['dy'], 'spread' => $part['spread'],
                    'color' => $part['color'], 'opacity' => $part['opacity'],
                ];
                continue;
            }
            // n layers of the same opacity a cover a point with 1 - (1 - a)^n:
            // solve it for the opacity asked for where all of them overlap.
            $steps = $part['steps'];
            $each  = 1.0 - (1.0 - $part['opacity']) ** (1.0 / $steps);
            for ($i = $steps - 1; $i >= 0; $i--) {
                $layers[] = [
                    'dx' => 0.0, 'dy' => $part['dy'],
                    'spread' => $part['blur'] * (($i + 0.5) / $steps - 0.5),
                    'color' => $part['color'], 'opacity' => $each,
                ];
            }
        }
        return $layers;
    }

    /**
     * The shadow as plain data: a list of parts, each either
     * `['dx' => …, 'dy' => …, 'spread' => …, 'color' => …, 'opacity' => …]` or
     * `['soft' => ['dy' => …, 'blur' => …, 'color' => …, 'opacity' => …, 'steps' => …]]`.
     *
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        $data = [];
        foreach ($this->parts as $part) {
            $kind = $part['kind'];
            unset($part['kind']);
            $part['color'] = Theme::colorToData($part['color']);
            $data[]        = $kind === 'soft' ? ['soft' => $part] : $part;
        }
        return $data;
    }

    /**
     * A shadow from the data {@see self::toArray()} gives.
     *
     * @param array<mixed> $data
     *
     * @throws \InvalidArgumentException  If a part is not a layer or a soft shadow.
     */
    public static function fromArray(array $data): self
    {
        $shadow = self::none();
        foreach ($data as $part) {
            if (!is_array($part)) {
                throw new \InvalidArgumentException('A shadow is a list of layers.');
            }
            $soft   = isset($part['soft']) && is_array($part['soft']);
            $values = $soft ? $part['soft'] : $part;
            $known  = $soft ? ['dy', 'blur', 'color', 'opacity', 'steps'] : ['dx', 'dy', 'spread', 'color', 'opacity'];
            $extra  = array_diff(array_keys($values), $known);
            if ($extra !== []) {
                throw new \InvalidArgumentException(
                    'Unknown shadow setting "' . implode('", "', $extra) . '": expected ' . implode(', ', $known) . '.'
                );
            }
            $color = Theme::colorFromData($values['color'] ?? 'ink');
            $shadow = $shadow->plus($soft
                ? self::soft(
                    (float) ($values['dy'] ?? 2.0),
                    (float) ($values['blur'] ?? 6.0),
                    $color,
                    (float) ($values['opacity'] ?? 0.16),
                    (int) ($values['steps'] ?? 6),
                )
                : self::layer(
                    (float) ($values['dx'] ?? 0.0),
                    (float) ($values['dy'] ?? 1.0),
                    (float) ($values['spread'] ?? 0.0),
                    $color,
                    (float) ($values['opacity'] ?? 0.12),
                ));
        }
        return $shadow;
    }

    private static function unit(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }
}
