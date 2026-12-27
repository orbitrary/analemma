<?php

declare(strict_types=1);

use Orbitrary\Analemma\Bootstrap;

// Source checkouts keep their normal Composer workflow, including development dependencies.
if (is_file(__DIR__ . '/release.json')) {
    require_once dirname(__DIR__) . '/src/Bootstrap.php';
    try {
        Bootstrap::ensure(dirname(__DIR__));
    } catch (Throwable $failure) {
        error_log('Analemma startup failed. ' . $failure->getMessage());
        if (PHP_SAPI === 'cli') {
            exit(1);
        }
        http_response_code(503);
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=UTF-8');
        exit("Analemma is temporarily unavailable.\n");
    }
}

require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';
