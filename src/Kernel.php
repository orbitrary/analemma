<?php

declare(strict_types=1);

namespace Orbitrary\Analemma;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** Unpacking a new release over the old one must not reuse its compiled service container. */
    public function getCacheDir(): string
    {
        $cache = parent::getCacheDir();
        $manifest = $this->getProjectDir() . '/bin/release.json';

        return is_file($manifest) ? $cache . '-' . substr((string) hash_file('sha256', $manifest), 0, 12) : $cache;
    }
}
