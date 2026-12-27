<?php

declare(strict_types=1);

namespace Orbitrary\Analemma\Rendering;

use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Native renderer shared by the web worker and the setup command. */
final class Resvg
{
    public static function target(string $os, string $machine): ?string
    {
        $system = match ($os) {
            'Linux' => 'linux',
            'Darwin' => 'macos',
            'Windows' => 'win',
            default => null,
        };
        $arch = match (strtolower($machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'arm64', 'aarch64' => 'aarch64',
            default => null,
        };

        return $system && $arch ? "$system-$arch/resvg" . ($system === 'win' ? '.exe' : '') : null;
    }

    public static function validSetting(string $value): bool
    {
        if (in_array($value, ['auto', 'gd', 'imagick', 'resvg'], true)) {
            return true;
        }

        return !str_contains($value, "\0") && (str_starts_with($value, '/') ||
            (PHP_OS_FAMILY === 'Windows' && preg_match('~^[a-z]:[/\\\\]~i', $value)))
            && in_array(strtolower(basename($value)), ['resvg', 'resvg.exe'], true)
            && @is_file($value) && @is_executable($value);
    }

    public static function canRun(): bool
    {
        return function_exists('proc_open') && function_exists('proc_get_status')
            && function_exists('proc_terminate') && function_exists('proc_close');
    }

    public static function system(): ?string
    {
        return self::canRun() ? (new ExecutableFinder())->find('resvg') : null;
    }

    /** Keep input, command lines and subprocess output out of exceptions and logs. */
    public static function render(string $file, string $svg, int $size): string
    {
        if (!self::canRun()) {
            throw new RuntimeException('PHP cannot start subprocesses.');
        }
        if ($file === '' || ($file !== 'resvg' && (!@is_file($file) || !@is_executable($file)))) {
            throw new RuntimeException('The configured resvg executable is missing or not executable.');
        }
        try {
            $process = new Process(
                [$file, '--skip-system-fonts', '--width', (string) $size, '-', '-c'],
                input: $svg,
                timeout: 5.0,
            );
            $exit = $process->run();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('resvg timed out.');
        } catch (ExceptionInterface) {
            throw new RuntimeException('PHP could not run resvg.');
        }
        if ($exit !== 0) {
            throw new RuntimeException("resvg exited with code $exit.");
        }

        return $process->getOutput();
    }
}
