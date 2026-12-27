<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use GdImage;
use RuntimeException;

/**
 * Draw already transformed outlines. A GD tile can supply a gradient or a clipped Orbit layer.
 * @phpstan-type Point array{float,float}
 */
final class Brush
{
    /** @param list<list<Point>> $paths */
    public static function fill(GdImage $image, array $paths, int $color, bool $evenOdd): void
    {
        $polygon = [];
        foreach ($paths as $points) {
            if (count($points) < 3) {
                continue;
            }
            $start = count($polygon);
            foreach ($points as [$x, $y]) {
                $polygon[] = (int) floor($x);
                $polygon[] = (int) floor($y);
            }
            if ($evenOdd) {
                // GD uses parity filling. Retrace the bridge between disjoint closed rings.
                array_push($polygon, $polygon[$start], $polygon[$start + 1], $polygon[0], $polygon[1]);
            } else {
                imagefilledpolygon($image, $polygon, $color);
                $polygon = [];
            }
        }
        if ($polygon) {
            imagefilledpolygon($image, $polygon, $color);
        }
    }

    /**
     * @param list<list<Point>> $paths
     * @param array<string,string> $style
     */
    public static function stroke(
        GdImage $image,
        array $paths,
        int $color,
        array $style,
        float $scale,
        int &$ink,
    ): void {
        $width = (float) ($style['stroke-width'] ?? 1) * $scale;
        if ($width <= 0) {
            return;
        }
        $radius = max(0.25, min(imagesx($image), $width - 0.75) / 2);
        $round = ($style['stroke-linecap'] ?? '') === 'round';
        $pattern = $style['stroke-dasharray'] ?? '';
        if (strlen($pattern) > 1024) {
            throw new RuntimeException('Excessive SVG dash pattern.');
        }
        $dash = Transform::numbers($pattern);
        if ($dash) {
            $dash = array_map(static fn ($n) => max(0.25, $n * $scale), $dash);
            if (count($dash) % 2 !== 0) {
                $dash = array_merge($dash, $dash);
            }
        }
        foreach ($paths as $points) {
            $phase = 0;
            $left = $dash[0] ?? 0;
            $last = count($points) - 1;
            for ($i = 1; $i <= $last; ++$i) {
                [$x, $y] = $points[$i - 1];
                [$u, $v] = $points[$i];
                $length = hypot($u - $x, $v - $y);
                if ($length < 0.001) {
                    continue;
                }
                // Bound overdraw across all paths, including very short dashes with wide round caps.
                $caps = $dash ? ceil($length / min($dash)) : 1;
                $ink -= (int) ceil($length * 2 * $radius + $caps * (64 + 4 * $radius ** 2));
                if ($ink < 0) {
                    throw new RuntimeException('Excessive SVG stroke detail.');
                }
                $dx = ($u - $x) / $length;
                $dy = ($v - $y) / $length;
                if (!$dash) {
                    self::line($image, $color, $x, $y, $u, $v, $dx, $dy, $radius);
                } else {
                    for ($at = 0.0; $at < $length; $at = $end) {
                        $end = min($length, $at + $left);
                        if ($phase % 2 === 0) {
                            $a = $x + $dx * $at;
                            $b = $y + $dy * $at;
                            $p = $x + $dx * $end;
                            $q = $y + $dy * $end;
                            self::line($image, $color, $a, $b, $p, $q, $dx, $dy, $radius);
                            if ($round) {
                                self::dot($image, $color, $a, $b, $radius);
                                self::dot($image, $color, $p, $q, $radius);
                            }
                        }
                        $left -= $end - $at;
                        if ($left < 0.001) {
                            $phase = ($phase + 1) % count($dash);
                            $left = $dash[$phase];
                        }
                    }
                    continue;
                }
                if ($i === 1 && $round) {
                    self::dot($image, $color, $x, $y, $radius);
                }
                if ($i !== $last || $round || $points[0] === $points[$last]) {
                    self::dot($image, $color, $u, $v, $radius);
                }
            }
        }
    }

    private static function line(
        GdImage $image,
        int $color,
        float $x,
        float $y,
        float $u,
        float $v,
        float $dx,
        float $dy,
        float $radius,
    ): void {
        $a = -$dy * $radius;
        $b = $dx * $radius;
        imagefilledpolygon($image, [
            (int) floor($x + $a), (int) floor($y + $b), (int) floor($u + $a), (int) floor($v + $b),
            (int) floor($u - $a), (int) floor($v - $b), (int) floor($x - $a), (int) floor($y - $b),
        ], $color);
    }

    private static function dot(GdImage $image, int $color, float $x, float $y, float $radius): void
    {
        $d = (int) ceil(2 * $radius);
        imagefilledellipse($image, (int) floor($x), (int) floor($y), $d, $d, $color);
    }
}
