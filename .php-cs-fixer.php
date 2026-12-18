<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__)
    ->exclude('vendor')
    ->exclude('var')
    ->exclude('node_modules')
    ->exclude('build')
    ->exclude('dist');

return (new PhpCsFixer\Config())
    ->setRules([
        '@PSR12' => true,
        'strict_param' => true,
        'declare_strict_types' => true,
        'array_syntax' => ['syntax' => 'short'],
        'ordered_imports' => true,
        'no_unused_imports' => true,
    ])
    ->setRiskyAllowed(true)
    // The code targets PHP 8.1 syntax; this only lets the fixer start on a PHP newer than it knows (8.6 on dev machines).
    ->setUnsupportedPhpVersionAllowed(true)
    ->setFinder($finder);
