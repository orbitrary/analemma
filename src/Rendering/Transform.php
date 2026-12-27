<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use DOMElement;
use RuntimeException;

/** SVG affine transform, including the square viewport of each nested style layer. */
final readonly class Transform
{
    public function __construct(
        public float $a = 1,
        public float $b = 0,
        public float $c = 0,
        public float $d = 1,
        public float $x = 0,
        public float $y = 0,
    ) {
    }

    /** @return array{float,float} */
    public function point(float $x, float $y): array
    {
        return [$this->a * $x + $this->c * $y + $this->x, $this->b * $x + $this->d * $y + $this->y];
    }

    public function scale(): float
    {
        return sqrt(abs($this->a * $this->d - $this->b * $this->c));
    }

    public function then(self $other): self
    {
        [$x, $y] = $this->point($other->x, $other->y);

        return new self(
            $this->a * $other->a + $this->c * $other->b,
            $this->b * $other->a + $this->d * $other->b,
            $this->a * $other->c + $this->c * $other->d,
            $this->b * $other->c + $this->d * $other->d,
            $x,
            $y,
        );
    }

    public function viewport(DOMElement $node, ?int $edge = null): self
    {
        [$left, $top, $w, $h] = array_pad(self::numbers($node->getAttribute('viewBox')), 4, 0.0);
        if (min($w, $h) <= 0) {
            throw new RuntimeException('Invalid SVG viewport.');
        }
        $width = $edge ?? (float) $node->getAttribute('width');
        $height = $edge ?? (float) $node->getAttribute('height');
        $scale = max($width / $w, $height / $h);
        $x = ($width - $w * $scale) / 2 - $left * $scale + (float) $node->getAttribute('x');
        $y = ($height - $h * $scale) / 2 - $top * $scale + (float) $node->getAttribute('y');

        return $this->then(new self($scale, 0, 0, $scale, $x, $y));
    }

    public function parse(string $value): self
    {
        if ($value === '') {
            return $this;
        }
        if (strlen($value) > 4096) {
            throw new RuntimeException('Excessive SVG transform.');
        }
        preg_match_all('/(\w+)\s*\(([^()]*)\)/', $value, $matches, PREG_SET_ORDER);
        $matrix = $this;
        foreach ($matches as [, $kind, $raw]) {
            $args = self::numbers($raw);
            [$a, $b, $c, $d, $x, $y] = array_pad($args, 6, 0.0);
            $matrix = $matrix->then(match ($kind) {
                'translate' => new self(x: $a, y: $b),
                'scale' => new self(a: $a, d: $args[1] ?? $a),
                'rotate' => self::rotation(deg2rad($a), $b, $c),
                'matrix' => new self($a, $b, $c, $d, $x, $y),
                'skewX' => new self(c: tan(deg2rad($a))),
                'skewY' => new self(b: tan(deg2rad($a))),
                default => new self(),
            });
        }

        return $matrix;
    }

    private static function rotation(float $angle, float $x, float $y): self
    {
        $cos = cos($angle);
        $sin = sin($angle);

        return new self($cos, $sin, -$sin, $cos, $x - $cos * $x + $sin * $y, $y - $sin * $x - $cos * $y);
    }

    /** @return list<float> */
    public static function numbers(string $value): array
    {
        preg_match_all('/[-+]?(?:\d*\.?\d+|\d+\.)(?:[eE][-+]?\d+)?/', $value, $parts);

        return array_map('floatval', $parts[0]);
    }
}
