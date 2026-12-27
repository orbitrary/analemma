<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use PharData;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use ZipArchive;

/** Shared by the first web request and the optional setup command. Never download a user-supplied URL. */
final readonly class ResvgInstaller
{
    private const VERSION = '0.51.0';
    private const RELEASE = 'https://github.com/linebender/resvg/releases/download/v' . self::VERSION;
    /** SHA-256 of each official archive, followed by its one executable. */
    private const HASHES = [
        'linux-x86_64' => [
            'e2a3e1fd663fe4d1bb9569b8080dd86115194a47cdf3462c98bdcb2f1c453bb8',
            'fa6d8b1fb091c23cb1528fb42a2f747a0d406887dca199d1d31e216aed0550ce',
        ],
        'linux-aarch64' => [
            '1446361095f6adec060b7fdab67aa41c3fc223d370fb99e3974d117c5dbe24cd',
            '90a93a3dbd7565341c06710a82b74d77d68a4a679fdb82b60b578331c44b6fe1',
        ],
        'macos-x86_64' => [
            '7456793302f49bafba1f7438c4e6d23e86c9596d1d3fa017c9b0e6afc4c25b1b',
            'a77189b151dfbe9ad7f6df94592828661482b97445b3e84b2222b8091177640e',
        ],
        'macos-aarch64' => [
            '6720c6c1cea5ea65297571a49f765183c3074977a9e84554cdc036296c5c7b57',
            '83b83a7cceeb6266d4915d9af3062c228bdd4a0234715ac7cd06bd702c9cf9d6',
        ],
        'win-x86_64' => [
            'a8cf69ee6452141d1014db2474de27bdcbcc7c2c3f0985c30006282bce580762',
            '8073a55ddd245b317338e6ad6fdbbfc70a0b46976c25c2a16068dc60f2c27d46',
        ],
        'win-aarch64' => [
            '78814927982412274e0f26367a29c7e725cdf2c8c7da67dfb969bc8208172a41',
            'd45cd032e6576c0c49788764237f5b5bee163c9de4309e45590bd92293e0b46c',
        ],
    ];

    public function __construct(
        private HttpClientInterface $http,
        private string $directory,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array{?string,?string} Executable or a diagnostic key for the administrator. */
    public function resolve(bool $retry = false): array
    {
        if (!Resvg::canRun()) {
            return [null, 'process'];
        }
        $target = Resvg::target(PHP_OS_FAMILY, function_exists('php_uname') ? php_uname('m') : '');
        $platform = $target ? dirname($target) : '';
        $file = $this->directory . '/resvg-' . self::VERSION . '-' . $target;
        if ($target && @is_file($file) && @hash_file('sha256', $file) === self::HASHES[$platform][1]) {
            return @is_executable($file) ? [$file, null] : [null, 'permissions'];
        }
        if ($system = Resvg::system()) {
            return [$system, null];
        }
        if (!$target) {
            return [null, 'platform'];
        }

        return $this->install($file, $platform, $retry);
    }

    /** @return array{?string,?string} */
    private function install(string $file, string $platform, bool $retry): array
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return [null, 'permissions'];
        }
        $lock = @fopen($dir . '/setup.lock', 'c+');
        if (!$lock) {
            return [null, 'permissions'];
        }
        try {
            // Other requests keep serving images while one worker installs the renderer.
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return [null, 'installing'];
            }
            $marker = $dir . '/failed';
            if (!$retry && @filemtime($marker) > time() - 3600) {
                $reason = @file_get_contents($marker);
                return [null, in_array($reason, ['checksum', 'archive', 'permissions'], true) ? $reason : 'download'];
            }
            $reason = $this->fetch($platform, $file);
            if ($reason === null) {
                @unlink($marker);

                return [$file, null];
            }
            @file_put_contents($marker, $reason);
            $this->logger?->warning('Automatic resvg setup failed (' . $reason . ').');

            return [null, $reason];
        } finally {
            fclose($lock);
        }
    }

    /** Verify before opening the archive and publish the executable by a same-directory rename. */
    private function fetch(string $platform, string $file): ?string
    {
        $extension = str_starts_with($platform, 'linux-') ? 'tar.gz' : 'zip';
        $temporary = dirname($file) . '/' . bin2hex(random_bytes(8));
        $archive = "$temporary.$extension";
        $reason = 'download';
        try {
            $bytes = $this->http->request('GET', self::RELEASE . "/resvg-$platform.$extension", [
                'timeout' => 3,
                'max_duration' => 6,
                'on_progress' => static function (int $received): void {
                    if ($received > 3_000_000) {
                        throw new \RuntimeException('Renderer archive exceeds the download limit.');
                    }
                },
            ])->getContent();
            if (hash('sha256', $bytes) !== self::HASHES[$platform][0]) {
                return 'checksum';
            }
            if (@file_put_contents($archive, $bytes) !== strlen($bytes)) {
                return 'permissions';
            }
            $reason = 'archive';
            if ($extension === 'zip') {
                $zip = new ZipArchive();
                if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
                    return $reason;
                }
                $binary = $zip->getFromName(basename($file));
                $zip->close();
            } elseif (class_exists(PharData::class)) {
                $binary = (new PharData($archive))['resvg']->getContent();
            } else {
                return $reason;
            }
            if (!$binary || hash('sha256', $binary) !== self::HASHES[$platform][1]) {
                return 'checksum';
            }
            if (
                @file_put_contents($temporary, $binary) !== strlen($binary)
                || (PHP_OS_FAMILY !== 'Windows' && (!function_exists('chmod') || !@chmod($temporary, 0755)))
                || !@rename($temporary, $file) || !@is_executable($file)
            ) {
                return 'permissions';
            }

            return null;
        } catch (\Exception) {
            return $reason;
        } finally {
            @unlink($temporary);
            @unlink($archive);
        }
    }
}
