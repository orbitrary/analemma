<?php

declare(strict_types=1);

namespace Orbitrary\Analemma;

use RuntimeException;
use ZipArchive;

/** Release-only recovery. All of this code must work before Composer is available. */
final readonly class Bootstrap
{
    /** @param array<string,string> $hashes */
    private function __construct(private string $root, private array $hashes)
    {
    }

    public static function ensure(string $root): void
    {
        $json = file_get_contents($root . '/bin/release.json');
        $manifest = json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
        $release = new self($root, $manifest);
        if ($release->ready($root . '/vendor')) {
            return;
        }
        if (!$release->matches('composer.lock') || !$release->matches('composer.json')) {
            throw new RuntimeException('The dependency manifest does not match this release.');
        }
        $release->repair();
    }

    private function matches(string $name): bool
    {
        return isset($this->hashes[$name]) && @hash_file('sha256', $this->root . '/' . $name) === $this->hashes[$name];
    }

    private function ready(string $directory): bool
    {
        foreach ($this->hashes as $name => $hash) {
            if (str_starts_with($name, 'vendor/') && @hash_file('sha256', $directory . substr($name, 6)) !== $hash) {
                return false;
            }
        }

        return isset($this->hashes['vendor/autoload.php'], $this->hashes['vendor/autoload_runtime.php']);
    }

    private function repair(): void
    {
        $var = $this->root . '/var';
        if (!is_dir($var) && !@mkdir($var, 0755, true) && !is_dir($var)) {
            throw new RuntimeException('Cannot create private storage.');
        }
        $lock = @fopen($var . '/repair.lock', 'c+');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock dependency recovery.');
        }
        $vendor = $this->root . '/vendor';
        $id = bin2hex(random_bytes(8));
        // A sibling keeps Composer's generated paths valid after the rename.
        $stage = $this->root . '/.vendor-' . $id;
        try {
            clearstatcache();
            if ($this->ready($vendor)) {
                return;
            }
            if (is_link($vendor) || !is_writable($this->root)) {
                throw new RuntimeException('Cannot safely replace the vendor directory.');
            }
            if (@filemtime($var . '/repair.failed') > time() - 60) {
                throw new RuntimeException('Waiting to retry dependency recovery.');
            }
            if (!$this->restore($stage)) {
                self::discard($stage);
                if (!$this->install($stage)) {
                    @touch($var . '/repair.failed');
                    throw new RuntimeException('Offline recovery and the locked Composer install failed.');
                }
            }

            // Keep the previous directory intact. Never delete an operator's vendor tree.
            $backup = $var . '/vendor-before-repair-' . $id;
            if (file_exists($vendor) && !@rename($vendor, $backup)) {
                throw new RuntimeException('Cannot move the incomplete dependencies.');
            }
            if (!@rename($stage, $vendor)) {
                if (is_dir($backup)) {
                    rename($backup, $vendor);
                }
                throw new RuntimeException('Cannot activate the repaired dependencies.');
            }
            @unlink($var . '/repair.failed');
        } finally {
            self::discard($stage);
            fclose($lock);
        }
    }

    private function restore(string $stage): bool
    {
        if (!class_exists(ZipArchive::class) || !$this->matches('bin/vendor.zip')) {
            return false;
        }
        $zip = new ZipArchive();
        if ($zip->open($this->root . '/bin/vendor.zip', ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            return @$zip->extractTo($stage) && $this->ready($stage);
        } finally {
            $zip->close();
        }
    }

    private function install(string $stage): bool
    {
        if (!function_exists('proc_open') || !function_exists('proc_close') || !$this->matches('bin/composer')) {
            return false;
        }
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $environment = [
            'PATH' => getenv('PATH') ?: PHP_BINDIR,
            'COMPOSER_HOME' => $this->root . '/var/composer',
            'COMPOSER_VENDOR_DIR' => $stage,
        ];
        $log = tmpfile();
        if (!$log) {
            return false;
        }
        $process = @proc_open([
            $php, $this->root . '/bin/composer', 'install', '--no-dev', '--no-interaction', '--no-scripts',
            '--no-progress', '--prefer-dist', '--optimize-autoloader', '--quiet',
        ], [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes, $this->root, $environment);
        if (!is_resource($process)) {
            return false;
        }
        fclose($pipes[0]);

        return proc_close($process) === 0 && $this->ready($stage);
    }

    /** Only remove the staging directory created by this request. Do not follow symlinks. */
    private static function discard(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach (new \DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                self::discard($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
