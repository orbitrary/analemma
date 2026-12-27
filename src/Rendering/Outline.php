<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use DOMElement;
use RuntimeException;

/**
 * Flatten the static paths used by SvgArtwork, with a bounded number of samples per curve.
 * @phpstan-type Point array{float,float}
 */
final class Outline
{
    private const ARITY = ['M' => 2, 'L' => 2, 'H' => 1, 'V' => 1, 'C' => 6, 'S' => 4, 'Q' => 4, 'T' => 2, 'A' => 7];
    /** @var list<list<Point>> */
    private array $paths = [];
    /** @var Point */
    private array $cursor = [0.0, 0.0];
    /** @var Point */
    private array $control = [0.0, 0.0];
    private string $previous = '';
    private int $samples = 0;

    public function __construct(private readonly float $scale)
    {
    }

    /** @return list<list<Point>> */
    public function trace(DOMElement $node): array
    {
        $path = match ($node->tagName) {
            'path' => $node->getAttribute('d'),
            'line' => sprintf('M%s %s L%s %s', ...self::values($node, ['x1', 'y1', 'x2', 'y2'])),
            'polyline', 'polygon' => 'M' . $node->getAttribute('points') . ($node->tagName === 'polygon' ? 'Z' : ''),
            'circle', 'ellipse' => self::ellipse($node),
            'rect' => self::rectangle($node),
            default => '',
        };
        if (strlen($path) > 65536) {
            throw new RuntimeException('Excessive SVG path.');
        }
        preg_match_all('/[a-z]|[-+]?(?:\d+\.?\d*|\.\d+)(?:e[-+]?\d+)?/i', $path, $parts);
        $tokens = $parts[0];
        $command = '';
        for ($i = 0, $n = count($tokens); $i < $n;) {
            if (ctype_alpha($tokens[$i])) {
                $command = $tokens[$i++];
            }
            $type = strtoupper($command);
            if ($type === 'Z' && $this->paths) {
                $this->append($this->paths[array_key_last($this->paths)][0]);
                $command = '';
            } else {
                $count = self::ARITY[$type] ?? 0;
                if (!$count || $i + $count > $n || (!$this->paths && $type !== 'M')) {
                    throw new RuntimeException('Malformed SVG path.');
                }
                $args = array_map('floatval', array_slice($tokens, $i, $count));
                $this->segment($type, $args, $command !== $type);
                $i += $count;
                if ($type === 'M') {
                    $command = $command === 'M' ? 'L' : 'l';
                }
            }
            $this->previous = $type;
        }

        return $this->paths;
    }

    /** @param list<string> $names
     *  @return list<float>
     */
    private static function values(DOMElement $node, array $names): array
    {
        return array_map(static fn ($name) => (float) $node->getAttribute($name), $names);
    }

    private static function ellipse(DOMElement $node): string
    {
        [$x, $y, $r, $rx, $ry] = self::values($node, ['cx', 'cy', 'r', 'rx', 'ry']);
        $a = $r ?: $rx;
        $b = $r ?: $ry;

        return 'M' . ($x - $a) . " $y A$a $b 0 1 1 " . ($x + $a) . " $y A$a $b 0 1 1 " . ($x - $a) . " $y Z";
    }

    private static function rectangle(DOMElement $node): string
    {
        [$x, $y, $w, $h, $rx, $ry] = self::values($node, ['x', 'y', 'width', 'height', 'rx', 'ry']);
        $a = min($w / 2, $rx ?: $ry);
        $b = min($h / 2, $ry ?: $rx);
        $right = $x + $w;
        $bottom = $y + $h;
        if ($a <= 0 || $b <= 0) {
            return "M$x $y H$right V$bottom H$x Z";
        }
        $arc = "a$a $b 0 0 1 ";

        return 'M' . ($x + $a) . " $y H" . ($right - $a) . "$arc$a $b V" . ($bottom - $b)
            . "$arc-$a $b H" . ($x + $a) . "$arc-$a -$b V" . ($y + $b) . "$arc$a -$b Z";
    }

    /** @param list<float> $v */
    private function segment(string $type, array $v, bool $relative): void
    {
        [$x, $y] = $this->cursor;
        $dx = $relative ? $x : 0;
        $dy = $relative ? $y : 0;
        $end = match ($type) {
            'H' => [$v[0] + $dx, $y],
            'V' => [$x, $v[0] + $dy],
            default => [$v[count($v) - 2] + $dx, $v[count($v) - 1] + $dy],
        };
        if ($type === 'M') {
            $this->paths[] = [];
        } elseif ($type === 'A') {
            $this->arc($v, $end);
        } elseif (in_array($type, ['C', 'S', 'T', 'Q'], true)) {
            $cubic = $type === 'C' || $type === 'S';
            $first = [$v[0] + $dx, $v[1] + $dy];
            if ($type === 'S' || $type === 'T') {
                $first = $this->previous !== '' && str_contains($cubic ? 'CS' : 'QT', $this->previous)
                    ? [2 * $x - $this->control[0], 2 * $y - $this->control[1]] : $this->cursor;
            }
            $this->control = $cubic ? [$v[count($v) - 4] + $dx, $v[count($v) - 3] + $dy] : $first;
            $this->bezier($first, $end, $cubic);
        }
        $this->append($end);
    }

    /** @param Point $point */
    private function append(array $point): void
    {
        if (++$this->samples > 16384) {
            throw new RuntimeException('Excessive SVG path detail.');
        }
        if (!$this->paths) {
            throw new RuntimeException('Expected an SVG move command.');
        }
        $this->paths[array_key_last($this->paths)][] = $this->cursor = $point;
    }

    /**
     * @param Point $first
     * @param Point $end
     */
    private function bezier(array $first, array $end, bool $cubic): void
    {
        [$x, $y] = $this->cursor;
        [$a, $b] = $first;
        [$c, $d] = $this->control;
        [$u, $v] = $end;
        $length = hypot($a - $x, $b - $y) + hypot($c - $a, $d - $b) + hypot($u - $c, $v - $d);
        $steps = (int) min(96, ceil(sqrt($length * $this->scale * 2)));
        for ($i = 1; $i < $steps; ++$i) {
            $t = $i / $steps;
            $s = 1 - $t;
            $this->append($cubic ? [
                $s ** 3 * $x + 3 * $s * $t * ($s * $a + $t * $c) + $t ** 3 * $u,
                $s ** 3 * $y + 3 * $s * $t * ($s * $b + $t * $d) + $t ** 3 * $v,
            ] : [
                $s * $s * $x + 2 * $s * $t * $a + $t * $t * $u,
                $s * $s * $y + 2 * $s * $t * $b + $t * $t * $v,
            ]);
        }
    }

    /**
     * SVG 2 implementation notes B.2.4, normalized to the unit circle.
     * @param list<float> $args
     * @param Point $end
     */
    private function arc(array $args, array $end): void
    {
        [$rx, $ry, $angle, $large, $sweep] = $args;
        if (!$rx || !$ry || $end === $this->cursor) {
            return;
        }
        [$x, $y] = $this->cursor;
        [$u, $v] = $end;
        $c = cos(deg2rad($angle));
        $s = sin(deg2rad($angle));
        $a = ($c * ($x - $u) + $s * ($y - $v)) / (2 * $rx);
        $b = ($c * ($y - $v) - $s * ($x - $u)) / (2 * $ry);
        $r = hypot($a, $b);
        if ($r <= 0 || !is_finite($r)) {
            return;
        }
        $offset = ($large === $sweep ? -1 : 1) * sqrt(max(0, 1 - $r * $r)) / $r;
        $cx = $offset * $b;
        $cy = -$offset * $a;
        $start = atan2($b - $cy, $a - $cx);
        $span = atan2(-$b - $cy, -$a - $cx) - $start;
        if (($span < 0 && $sweep) || ($span > 0 && !$sweep)) {
            $span += $sweep ? 2 * M_PI : -2 * M_PI;
        }
        $r = max(1, $r);
        $steps = (int) min(128, ceil(abs($span) * sqrt(max(abs($rx), abs($ry)) * $r * $this->scale)));
        for ($i = 1; $i < $steps; ++$i) {
            $angle = $start + $span * $i / $steps;
            $p = $rx * ($cx + $r * cos($angle));
            $q = $ry * ($cy + $r * sin($angle));
            $this->append([($x + $u) / 2 + $c * $p - $s * $q, ($y + $v) / 2 + $s * $p + $c * $q]);
        }
    }
}
