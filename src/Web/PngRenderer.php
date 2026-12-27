<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Web;

use InvalidArgumentException;
use Orbitrary\Analemma\Rendering\GdRasterizer;
use Orbitrary\Analemma\Rendering\Resvg;
use Orbitrary\Analemma\Rendering\ResvgInstaller;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final readonly class PngRenderer
{
    public function __construct(
        public string $binary = 'auto',
        private ?ResvgInstaller $installer = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array{?string,?string} Native executable and optional diagnostic key. */
    public function prepare(bool $retry = false): array
    {
        return match ($this->binary) {
            'auto' => $this->installer?->resolve($retry) ?? [Resvg::system(), null],
            'gd', 'imagick' => [null, null],
            default => [$this->binary, null],
        };
    }

    /** Rasterize catalogue art or sanitized uploads. Never disclose renderer details in public responses. */
    public function render(string $svg, int $size): string
    {
        if ($size < AvatarQuery::MIN_SIZE || $size > AvatarQuery::MAX_SIZE) {
            throw new InvalidArgumentException('Avatar size is out of range.');
        }

        try {
            return $this->rasterize($svg, $size)[0];
        } catch (RuntimeException $error) {
            $this->logger?->error('Avatar rendering failed. ' . $error->getMessage());
            throw new ServiceUnavailableHttpException(
                30,
                'Avatar rendering is temporarily unavailable.',
                headers: ['Cache-Control' => 'no-store'],
            );
        }
    }

    /**
     * Probe the actual worker. CLI and PHP-FPM can have different permissions and extensions.
     * @return array{engine:string, reasons:list<string>}
     */
    public function status(bool $retry = false): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8" viewBox="0 0 8 8">'
            . '<rect width="8" height="8"/></svg>';
        try {
            [, $engine, $reasons] = $this->rasterize($svg, 8, $retry);

            return ['engine' => $engine, 'reasons' => $reasons];
        } catch (RuntimeException $error) {
            $this->logger?->error('Avatar renderer test failed. ' . $error->getMessage());

            return ['engine' => 'unavailable', 'reasons' => []];
        }
    }

    /** @return array{string,string,list<string>} PNG bytes, active engine and fallback reasons. */
    private function rasterize(string $svg, int $size, bool $retry = false): array
    {
        [$file, $reason] = $this->prepare($retry);
        $reasons = $reason ? [$reason] : [];
        if ($file !== null) {
            try {
                $png = Resvg::render($file, $svg, $size);

                return [self::validate($png, $size), 'resvg', []];
            } catch (RuntimeException $error) {
                if ($this->binary !== 'auto') {
                    throw $error;
                }
                $reasons[] = 'resvg_failed';
                $this->logger?->warning('Falling back from resvg. ' . $error->getMessage());
            }
        }
        if ($this->binary !== 'gd') {
            if (class_exists(\Imagick::class)) {
                try {
                    $png = self::imagick($svg, $size);

                    return [self::validate($png, $size), 'imagick', $reasons];
                } catch (\Exception) {
                    $reasons[] = 'imagick_failed';
                }
            } else {
                $reasons[] = 'imagick_missing';
            }
        }

        return [GdRasterizer::render($svg, $size), 'gd', $reasons];
    }

    private static function imagick(string $svg, int $size): string
    {
        // ImageMagick's built-in MSVG reader silently drops transformed layers and Orbit masks.
        if (!\Imagick::queryFormats('RSVG')) {
            throw new RuntimeException('ImageMagick needs its librsvg delegate.');
        }
        $image = new \Imagick();
        $image->setBackgroundColor('transparent');
        $image->setFormat('RSVG');
        // A re-uploaded Comet SVG has the same viewBox but a normalized 1024 px viewport.
        $image->readImageBlob((new ImageSource('svg', $svg))->svg(AvatarQuery::MAX_SIZE));
        if ($image->getImageWidth() !== $size || $image->getImageHeight() !== $size) {
            $image->resizeImage($size, $size, \Imagick::FILTER_LANCZOS, 1);
        }
        $image->stripImage();
        $image->setOption('png:exclude-chunk', 'date,time');
        $image->setFormat('png32');
        $image->setImageFormat('png32');

        return $image->getImageBlob();
    }

    private static function validate(string $png, int $size): string
    {
        $info = @getimagesizefromstring($png);
        if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] !== $size || $info[1] !== $size) {
            throw new RuntimeException('The renderer returned an invalid image.');
        }

        return $png;
    }
}
