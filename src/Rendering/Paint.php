<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use DOMElement;
use GdImage;

/** SVG paint values converted to GD's inverted seven-bit alpha channel. */
final class Paint
{
    private const NAMED = [
        'black' => '000000', 'white' => 'ffffff', 'red' => 'ff0000', 'lime' => '00ff00',
        'blue' => '0000ff', 'yellow' => 'ffff00', 'cyan' => '00ffff', 'magenta' => 'ff00ff',
        'gray' => '808080', 'grey' => '808080', 'silver' => 'c0c0c0', 'orange' => 'ffa500',
        'maroon' => '800000', 'green' => '008000', 'olive' => '808000', 'purple' => '800080',
        'teal' => '008080', 'navy' => '000080', 'aqua' => '00ffff', 'fuchsia' => 'ff00ff',
        'pink' => 'ffc0cb', 'gold' => 'ffd700', 'transparent' => '00000000',
    ];

    public static function fraction(string $value, float $default = 1): float
    {
        return $value === '' ? $default : (float) $value / (str_ends_with($value, '%') ? 100 : 1);
    }

    public static function solid(string $value, float $opacity): int
    {
        $value = strtolower($value);
        if (str_starts_with($value, 'rgb')) {
            $v = Transform::numbers($value);
            $factor = str_contains($value, '%') ? 2.55 : 1;
            [$r, $g, $b] = array_pad(array_map(static fn ($n) => (int) min(255, round($n * $factor)), $v), 3, 0);
            $rgb = ($r << 16) | ($g << 8) | $b;
            $opacity *= $v[3] ?? 1;
        } else {
            $hex = str_starts_with($value, '#') ? substr($value, 1) : (self::NAMED[$value] ?? '000000');
            if (strlen($hex) <= 4) {
                $hex = (string) preg_replace('/(.)/', '$1$1', $hex);
            }
            $rgb = (int) hexdec(substr($hex, 0, 6));
            if (strlen($hex) === 8) {
                $opacity *= hexdec(substr($hex, 6)) / 255;
            }
        }

        return $rgb | ((127 - (int) round(127 * min(1, max(0, $opacity)))) << 24);
    }

    /** @param list<list<array{float,float}>> $paths */
    public static function gradient(
        GdImage $canvas,
        DOMElement $node,
        array $paths,
        Transform $matrix,
        float $opacity,
    ): int {
        $palette = self::palette($node, $opacity);
        if ($node->getAttribute('gradientUnits') !== 'userSpaceOnUse') {
            $points = array_merge(...$paths);
            $xs = array_column($points, 0);
            $ys = array_column($points, 1);
            if (!$xs || !$ys) {
                return 0x7f000000;
            }
            $matrix = $matrix->then(new Transform(max($xs) - min($xs), 0, 0, max($ys) - min($ys), min($xs), min($ys)));
        }
        $matrix = $matrix->parse($node->getAttribute('gradientTransform'));
        $det = $matrix->a * $matrix->d - $matrix->b * $matrix->c;
        if (abs($det) < 1e-10) {
            return $palette[255];
        }
        $radial = $node->tagName === 'radialGradient';
        $x0 = $radial ? self::fraction($node->getAttribute('cx'), .5) : self::fraction($node->getAttribute('x1'), 0);
        $y0 = $radial ? self::fraction($node->getAttribute('cy'), .5) : self::fraction($node->getAttribute('y1'), 0);
        $dx = self::fraction($node->getAttribute('x2')) - $x0;
        $dy = self::fraction($node->getAttribute('y2'), 0) - $y0;
        $length = $radial ? self::fraction($node->getAttribute('r'), .5) : $dx * $dx + $dy * $dy;
        if ($length <= 0) {
            return $palette[255];
        }

        // Only the smooth color field is sampled on a smaller grid. Outlines keep their full resolution.
        $size = imagesx($canvas);
        $side = min(192, $size);
        $field = GdRasterizer::canvas($side);
        imagealphablending($field, false);
        $step = $size / $side;
        for ($y = 0; $y < $side; ++$y) {
            $v = ($y + 0.5) * $step - $matrix->y;
            $u = $step / 2 - $matrix->x;
            $a = ($matrix->d * $u - $matrix->c * $v) / $det - $x0;
            $b = ($matrix->a * $v - $matrix->b * $u) / $det - $y0;
            for ($x = 0; $x < $side; ++$x) {
                $ratio = ($radial ? sqrt($a * $a + $b * $b) : $a * $dx + $b * $dy) / $length;
                imagesetpixel($field, $x, $y, $palette[(int) min(255, max(0, $ratio * 255))]);
                $a += $matrix->d * $step / $det;
                $b -= $matrix->b * $step / $det;
            }
        }
        $tile = GdRasterizer::canvas($size);
        imagecopyresampled($tile, $field, 0, 0, 0, 0, $size, $size, $side, $side);
        imagesettile($canvas, $tile);

        return IMG_COLOR_TILED;
    }

    /** @return array<int,int> */
    private static function palette(DOMElement $node, float $opacity): array
    {
        $palette = [];
        $last = 0;
        $previous = null;
        foreach ($node->getElementsByTagName('stop') as $stop) {
            $offset = max($last, (int) round(255 * min(1, self::fraction($stop->getAttribute('offset'), 0))));
            $alpha = $opacity * self::fraction($stop->getAttribute('stop-opacity'));
            $next = self::solid($stop->getAttribute('stop-color'), $alpha);
            // Before the first stop the paint is constant, even when that stop is fully transparent.
            $previous ??= $next;
            for ($i = $last; $i < $offset; ++$i) {
                $ratio = ($i - $last) / ($offset - $last);
                $color = 0;
                foreach ([0, 8, 16, 24] as $shift) {
                    $a = ($previous >> $shift) & 255;
                    $b = ($next >> $shift) & 255;
                    $color |= (int) round($a + ($b - $a) * $ratio) << $shift;
                }
                $palette[$i] = $color;
            }
            $last = $offset;
            $previous = $next;
        }

        return array_pad($palette, 256, $previous ?? 0x7f000000);
    }
}
