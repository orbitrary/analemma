<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Tests\Web;

use Orbitrary\Analemma\Rendering\Resvg;
use Orbitrary\Analemma\Rendering\ResvgInstaller;
use Orbitrary\Analemma\Style\StyleArchive;
use Orbitrary\Analemma\Web\ImageRenderer;
use Orbitrary\Analemma\Web\ImageSource;
use Orbitrary\Analemma\Web\PngRenderer;
use Orbitrary\Comet\AvatarCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class PortableRendererTest extends TestCase
{
    public function testSelectsOnlyMatchingBinaries(): void
    {
        self::assertSame('linux-x86_64/resvg', Resvg::target('Linux', 'x86_64'));
        self::assertSame('linux-aarch64/resvg', Resvg::target('Linux', 'aarch64'));
        self::assertSame('macos-x86_64/resvg', Resvg::target('Darwin', 'x86_64'));
        self::assertSame('macos-aarch64/resvg', Resvg::target('Darwin', 'arm64'));
        self::assertSame('win-x86_64/resvg.exe', Resvg::target('Windows', 'AMD64'));
        self::assertSame('win-aarch64/resvg.exe', Resvg::target('Windows', 'ARM64'));
        self::assertNull(Resvg::target('Linux', 'armv7l'));
        self::assertNull(Resvg::target('BSD', 'amd64'));
    }

    public function testChangingTheRendererOnlyInvalidatesRasterizedArtwork(): void
    {
        $gd = new ImageRenderer(new PngRenderer('gd'));
        $native = new ImageRenderer(new PngRenderer('auto'));
        $svg = new ImageSource('svg', AvatarCatalog::svg('sample'));
        $upload = new ImageSource('png', 'personal upload');
        self::assertNotSame($gd->cacheKey($svg, 'png', 42), $native->cacheKey($svg, 'png', 42));
        self::assertNotSame($gd->cacheKey($svg, 'jpg', 42), $native->cacheKey($svg, 'jpg', 42));
        self::assertSame($gd->cacheKey($svg, 'svg', 42), $native->cacheKey($svg, 'svg', 42));
        self::assertSame($gd->cacheKey($upload, 'png', 42), $native->cacheKey($upload, 'png', 42));
    }

    /** @return iterable<string, array{string}> */
    public static function styles(): iterable
    {
        foreach (['comet', ...array_keys(StyleArchive::BUNDLED)] as $style) {
            yield $style => [$style];
        }
    }

    #[DataProvider('styles')]
    public function testRendersWithoutAnExecutable(string $style): void
    {
        $svg = $style === 'comet' ? AvatarCatalog::svg('mint') : StyleArchive::bundled($style)->draw('mint');
        $renderer = new PngRenderer('gd');
        $png = $renderer->render($svg, 137);
        self::assertSame($png, $renderer->render($svg, 137));
        $image = imagecreatefromstring($png);
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame([137, 137], [imagesx($image), imagesy($image)]);
        $colors = [];
        for ($i = 0; $i < 137; ++$i) {
            $colors[imagecolorat($image, $i, $i)] = true;
        }
        self::assertGreaterThan(10, count($colors));
    }

    public function testPreservesTransparencyViewBoxAndGroupTransforms(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100" viewBox="10 10 100 100">'
            . '<g transform="translate(110 10) scale(-1 1)" fill="#f00"><rect width="30" height="30"/></g></svg>';
        $image = imagecreatefromstring((new PngRenderer('gd'))->render($svg, 100));
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(0xff0000, imagecolorat($image, 85, 15));
        self::assertSame(127, imagecolorat($image, 15, 15) >> 24);
    }

    public function testUsesTheFirstGradientStopBeforeItsOffset(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            . '<defs><linearGradient id="sky"><stop offset=".4" stop-color="#fc0"/>'
            . '<stop offset=".9" stop-color="#036"/></linearGradient></defs>'
            . '<rect width="64" height="64" fill="url(#sky)"/></svg>';
        $image = imagecreatefromstring((new PngRenderer('gd'))->render($svg, 64));
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(0xffcc00, imagecolorat($image, 2, 2));
        self::assertSame(0x003366, imagecolorat($image, 61, 2));
    }

    public function testBoundsTheNumberOfWideDashedStrokes(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">'
            . '<path d="M0 0L512 512" stroke="#fff" stroke-dasharray=".1" stroke-width="500"/></svg>';
        $this->expectException(ServiceUnavailableHttpException::class);
        (new PngRenderer('gd'))->render($svg, 512);
    }

    public function testAnIncompleteImageMagickInstallationFallsBackToGd(): void
    {
        $renderer = new PngRenderer('imagick');
        $status = $renderer->status();
        if (!class_exists(\Imagick::class) || !\Imagick::queryFormats('RSVG')) {
            self::assertSame('gd', $status['engine']);
            self::assertNotEmpty($status['reasons']);
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256" viewBox="0 0 256 256">'
            . '<svg width="256" height="256" viewBox="0 0 128 128">'
            . '<g transform="translate(64 64)"><rect width="64" height="64" fill="#f00"/></g></svg></svg>';
        $image = imagecreatefromstring($renderer->render($svg, 64));
        self::assertInstanceOf(\GdImage::class, $image);
        self::assertSame(0xff0000, imagecolorat($image, 48, 48));
        self::assertSame(127, imagecolorat($image, 16, 16) >> 24);
    }

    public function testRejectsUnverifiedDownloadsAndDoesNotRetryOnEachRequest(): void
    {
        if (!Resvg::canRun() || !function_exists('php_uname') || !Resvg::target(PHP_OS_FAMILY, php_uname('m'))) {
            self::markTestSkipped('No native renderer for this platform.');
        }
        $http = new MockHttpClient([new MockResponse('invalid archive'), new MockResponse('', ['http_code' => 503])]);
        $dir = sys_get_temp_dir() . '/analemma-tools-' . bin2hex(random_bytes(6));
        $installer = new ResvgInstaller($http, $dir);
        $path = getenv('PATH');
        putenv("PATH=$dir");
        try {
            self::assertSame([null, 'checksum'], $installer->resolve());
            $renderer = new PngRenderer('auto', $installer);
            self::assertContains('checksum', $renderer->status()['reasons']);
            self::assertSame(1, $http->getRequestsCount());
            self::assertSame([null, 'download'], $installer->resolve(true));
            self::assertSame(2, $http->getRequestsCount());
            self::assertSame([], glob($dir . '/*/resvg*'));
            $status = $renderer->status();
            self::assertContains('download', $status['reasons']);
            self::assertContains($status['engine'], ['gd', 'imagick']);
            self::assertSame(2, $http->getRequestsCount());
        } finally {
            putenv($path === false ? 'PATH' : "PATH=$path");
            (new Filesystem())->remove($dir);
        }
    }
}
