<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use DOMDocument;
use DOMElement;
use GdImage;
use Orbitrary\Analemma\Web\ImageRenderer;
use RuntimeException;

/**
 * Portable renderer for Analemma's static SVG subset, never arbitrary XML or external resources.
 * @phpstan-type Paths list<list<array{float,float}>>
 */
final class GdRasterizer
{
    /** @var array<string,DOMElement> */
    private array $ids = [];
    private int $points = 100000;
    private int $paints = 64;
    private int $bitmaps = 5;
    private int $layers = 64;
    private int $depth = 0;
    private int $ink = 64000000;

    private function __construct(DOMDocument $doc)
    {
        foreach ($doc->getElementsByTagName('*') as $node) {
            if ($node->hasAttribute('id')) {
                $this->ids[$node->getAttribute('id')] = $node;
            }
        }
    }

    public static function render(string $svg, int $size): string
    {
        $doc = new DOMDocument();
        if (!@$doc->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS) || $doc->doctype || !$doc->documentElement) {
            throw new RuntimeException('Invalid SVG document.');
        }
        // Supersample thin contours, with bounded memory even at the largest requested size.
        $side = min(1024, max(128, 4 * $size));
        $canvas = self::canvas($side);
        $renderer = new self($doc);
        $renderer->draw($doc->documentElement, $canvas, new Transform(), [], 1.0, $side);
        if ($size !== $side) {
            $result = self::canvas($size);
            imagecopyresampled($result, $canvas, 0, 0, 0, 0, $size, $size, $side, $side);
            $canvas = $result;
        }

        return ImageRenderer::encode($canvas, 'png');
    }

    public static function canvas(int $size): GdImage
    {
        if ($size < 1 || $size > 1024) {
            throw new RuntimeException('Invalid GD canvas size.');
        }
        $image = imagecreatetruecolor($size, $size);
        if (!$image) {
            throw new RuntimeException('Cannot create GD canvas.');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 0x7f000000);
        imagealphablending($image, true);

        return $image;
    }

    /** @param array<string,string> $style */
    private function draw(
        DOMElement $node,
        GdImage $out,
        Transform $matrix,
        array $style,
        float $alpha,
        ?int $root = null,
    ): void {
        $opacity = Paint::fraction($node->getAttribute('opacity'));
        $isolate = $alpha === 1.0 && $opacity < 1;
        $alpha *= $opacity;
        if ($alpha <= 0 || in_array($node->tagName, ['defs', 'title', 'desc', 'clipPath', 'mask'], true)) {
            return;
        }
        $matrix = $matrix->parse($node->getAttribute('transform'));
        if ($node->tagName === 'svg') {
            $matrix = $matrix->viewport($node, $root);
        }
        foreach ($node->attributes as $attr) {
            if (
                in_array($attr->name, ['color', 'fill', 'fill-rule', 'fill-opacity', 'stroke'], true)
                || str_starts_with($attr->name, 'stroke-')
            ) {
                $style[$attr->name] = trim($attr->value);
            }
        }
        if ($node->tagName === 'svg' || $node->tagName === 'g') {
            $clip = $this->reference($node->getAttribute('clip-path'))?->firstElementChild;
            $separate = $clip || $isolate;
            if ($separate && (--$this->layers < 0 || ++$this->depth > 4)) {
                throw new RuntimeException('Too many composited SVG layers.');
            }
            $size = imagesx($out);
            $target = $separate ? self::canvas($size) : $out;
            if ($isolate) {
                // Covering the same pixel twice in a translucent pattern must not darken it.
                imagealphablending($target, false);
            }
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $this->draw($child, $target, $matrix, $style, $alpha);
                }
            }
            if ($clip) {
                imagesettile($out, $target);
                $paths = (new Outline($matrix->scale()))->trace($clip);
                Brush::fill($out, $this->pixels($paths, $matrix), IMG_COLOR_TILED, true);
            } elseif ($isolate) {
                imagecopy($out, $target, 0, 0, 0, 0, $size, $size);
            }
            if ($separate) {
                --$this->depth;
            }

            return;
        }

        $mask = $this->reference($node->getAttribute('mask'))?->firstElementChild;
        if ($mask || $node->tagName === 'image') {
            if (--$this->bitmaps < 0) {
                throw new RuntimeException('Too many embedded images.');
            }
            $paint = $mask ? Paint::solid($style['fill'] ?? 'black', $alpha) : null;
            Bitmap::draw($out, $mask ?? $node, $matrix, $paint);

            return;
        }

        $paths = (new Outline($matrix->scale()))->trace($node);
        if ($paths) {
            $this->paint($out, $matrix, $paths, $style, $alpha);
        }
    }

    /**
     * @param Paths $paths
     * @param array<string,string> $style
     */
    private function paint(GdImage $out, Transform $matrix, array $paths, array $style, float $alpha): void
    {
        $pixels = $this->pixels($paths, $matrix);
        foreach (['fill' => 'black', 'stroke' => 'none'] as $kind => $default) {
            $paint = $style[$kind] ?? $default;
            if ($paint === 'none') {
                continue;
            }
            $opacity = $alpha * Paint::fraction($style[$kind . '-opacity'] ?? '');
            if (strtolower($paint) === 'currentcolor') {
                $paint = $style['color'] ?? 'black';
            }
            $gradient = $this->reference($paint);
            if ($gradient && --$this->paints < 0) {
                throw new RuntimeException('Too many SVG gradients.');
            }
            $color = $gradient ? Paint::gradient($out, $gradient, $paths, $matrix, $opacity)
                : Paint::solid($paint, $opacity);
            if ($kind === 'fill') {
                Brush::fill($out, $pixels, $color, ($style['fill-rule'] ?? '') === 'evenodd');
            } else {
                Brush::stroke($out, $pixels, $color, $style, $matrix->scale(), $this->ink);
            }
        }
    }

    private function reference(string $value): ?DOMElement
    {
        return str_starts_with($value, 'url(#') ? $this->ids[substr($value, 5, -1)] ?? null : null;
    }

    /**
     * @param Paths $paths
     * @return Paths
     */
    private function pixels(array $paths, Transform $matrix): array
    {
        foreach ($paths as $i => $path) {
            foreach ($path as $j => [$x, $y]) {
                [$u, $v] = $matrix->point($x, $y);
                if (--$this->points < 0 || !is_finite($u + $v) || max(abs($u), abs($v)) > 32768) {
                    throw new RuntimeException('Excessive SVG geometry.');
                }
                $paths[$i][$j] = [$u, $v];
            }
        }

        return $paths;
    }
}
