<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRiskyAllowed(true) // declare_strict_types is a risky rule
    ->setRules([
        '@PER-CS3.0' => true,
        'declare_strict_types' => true,
        // Multiline argument lists keep one argument on each line.
        'method_argument_space' => ['after_heredoc' => false, 'on_multiline' => 'ensure_fully_multiline'],
        // Keep (new Foo())->bar(): PHPMD/PDepend cannot parse the PHP 8.4 form without parentheses.
        'new_expression_parentheses' => ['use_parentheses' => true],
        // Import handling like PhpStorm "Optimize imports".
        'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
        'fully_qualified_strict_types' => ['import_symbols' => true],
        'no_unused_imports' => true,
        'ordered_imports' => [
            'imports_order' => ['class', 'function', 'const'],
            'sort_algorithm' => 'alpha',
        ],
    ])
    ->setFinder(
        Finder::create()
            ->in([
                __DIR__ . '/src',
                __DIR__ . '/tests',
                __DIR__ . '/config',
            ])
            ->exclude(['vendor', 'var'])
            ->notName('reference.php')
            ->append([__FILE__]),
    );
