<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use DOMElement;
use GdImage;
use Orbitrary\Analemma\Style\PngArtwork;
use RuntimeException;

/** Embedded, previously validated PNGs only. Never resolve a file name or URL. */
final class Bitmap
{
    public static function draw(GdImage $out, DOMElement $node, Transform $matrix, ?int $paint = null): void
    {
        $uri = $node->getAttributeNS('http://www.w3.org/1999/xlink', 'href');
        if (!str_starts_with($uri, PngArtwork::PREFIX)) {
            throw new RuntimeException('Invalid embedded picture.');
        }
        $bytes = base64_decode(substr($uri, strlen(PngArtwork::PREFIX)), true);
        $source = $bytes === false ? false : @imagecreatefromstring($bytes);
        if (!$source) {
            throw new RuntimeException('Could not decode embedded picture.');
        }
        if ($paint !== null) {
            self::tint($source, $paint);
        }
        $x = (float) $node->getAttribute('x');
        $y = (float) $node->getAttribute('y');
        [$x1, $y1] = $matrix->point($x, $y);
        [$x2, $y2] = $matrix->point(
            $x + (float) $node->getAttribute('width'),
            $y + (float) $node->getAttribute('height'),
        );
        $w = (int) round(abs($x2 - $x1));
        $h = (int) round(abs($y2 - $y1));
        if ($w < 1 || $h < 1 || max($w, $h) > 4096) {
            throw new RuntimeException('Invalid embedded picture size.');
        }
        if ($x2 < $x1) {
            imageflip($source, IMG_FLIP_HORIZONTAL);
        }
        if ($y2 < $y1) {
            imageflip($source, IMG_FLIP_VERTICAL);
        }
        if (imageistruecolor($source) === false) {
            imagepalettetotruecolor($source);
        }
        $left = (int) round(min($x1, $x2));
        $top = (int) round(min($y1, $y2));
        if ($w === imagesx($source) && $h === imagesy($source)) {
            imagecopy($out, $source, $left, $top, 0, 0, $w, $h);

            return;
        }
        imagecopyresampled(
            $out,
            $source,
            $left,
            $top,
            0,
            0,
            $w,
            $h,
            imagesx($source),
            imagesy($source),
        );
    }

    private static function tint(GdImage $mask, int $color): void
    {
        // The bundled masks have just two palette entries. Custom sets can use full RGBA masks.
        if (!imageistruecolor($mask)) {
            for ($i = 0; $i < imagecolorstotal($mask); ++$i) {
                $c = imagecolorsforindex($mask, $i);
                $alpha = self::alpha($c['red'], $c['green'], $c['blue'], $c['alpha'], $color >> 24);
                imagecolorset($mask, $i, $color >> 16 & 255, $color >> 8 & 255, $color & 255, $alpha);
            }

            return;
        }
        imagealphablending($mask, false);
        for ($y = 0, $h = imagesy($mask); $y < $h; ++$y) {
            for ($x = 0, $w = imagesx($mask); $x < $w; ++$x) {
                $c = (int) imagecolorat($mask, $x, $y);
                $alpha = self::alpha($c >> 16 & 255, $c >> 8 & 255, $c & 255, $c >> 24, $color >> 24);
                imagesetpixel($mask, $x, $y, ($color & 0xffffff) | ($alpha << 24));
            }
        }
    }

    /** @return int<0,127> */
    private static function alpha(int $red, int $green, int $blue, int $alpha, int $tint): int
    {
        $luminance = ($red * 0.2126 + $green * 0.7152 + $blue * 0.0722) / 255;

        return max(0, min(127, 127 - (int) round((127 - $alpha) * $luminance * (127 - $tint) / 127)));
    }
}
