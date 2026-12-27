<?php

declare(strict_types=1);

use Orbitrary\Analemma\Kernel;

require_once dirname(__DIR__) . '/bin/bootstrap.php';

/** @param array{APP_ENV: string, APP_DEBUG: bool|string|int} $context */
return static fn (array $context): Kernel => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
