<?php
declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

// The code style of src/, tests/ and spec/tools/: PER Coding Style 2.0 as the code is written — declare(strict_types=1)
// right below the opening tag, empty bodies on two lines, `fn ()` and `new class ()` with a space.
return (new Config())
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        'blank_line_after_opening_tag' => false,
        'single_line_empty_body' => false,
        'function_declaration' => ['closure_fn_spacing' => 'one', 'closure_function_spacing' => 'one'],
        'new_with_parentheses' => ['anonymous_class' => true],
        'class_definition' => ['space_before_parenthesis' => true],
        'linebreak_after_opening_tag' => true,
        'declare_strict_types' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const'], 'sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'single_quote' => true,
        'trailing_comma_in_multiline' => ['elements' => ['arguments', 'arrays', 'match', 'parameters']],
    ])
    ->setFinder((new Finder())->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/spec/tools'])->append([__FILE__]));
