<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = new Finder()
    ->in([
        __DIR__ . '/bundle/src',
        __DIR__ . '/bundle/tests',
        __DIR__ . '/bundle/config',
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/config',
        __DIR__ . '/bin',
        __DIR__ . '/public',
    ])
    // Both are rewritten by Symfony (Flex, cache warm-up): fixing them only produces churn.
    ->notPath(['bundles.php', 'reference.php'])
    ->append([
        __FILE__,
        __DIR__ . '/bin/console',
    ])
;

return new Config()
    ->setRiskyAllowed(true)
    ->setRules([
        '@PhpCsFixer' => true,
        '@PhpCsFixer:risky' => true,
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'declare_strict_types' => true,
        'php_unit_data_provider_name' => false,
        'php_unit_data_provider_return_type' => true,
        'php_unit_data_provider_static' => true,
        'php_unit_dedicate_assert' => true,
        'php_unit_dedicate_assert_internal_type' => true,
        'php_unit_expectation' => true,
        'php_unit_fqcn_annotation' => true,
        'php_unit_internal_class' => false,
        'php_unit_method_casing' => true,
        'php_unit_mock_short_will_return' => true,
        'php_unit_namespaced' => true,
        'php_unit_no_expectation_annotation' => true,
        'php_unit_set_up_tear_down_visibility' => true,
        'php_unit_strict' => false,
        'php_unit_test_annotation' => ['style' => 'prefix'],
        'php_unit_test_case_static_method_calls' => false,
        'php_unit_test_class_requires_covers' => false,
        'phpdoc_to_comment' => false,
        'void_return' => true,
        'concat_space' => ['spacing' => 'one'],
        'nullable_type_declaration' => true,
        // "@type" is a JSON-LD keyword in this codebase's prose, not an alias of @var.
        'phpdoc_no_alias_tag' => ['replacements' => ['property-read' => 'property', 'property-write' => 'property', 'link' => 'see']],
        // unset() on a decoded \stdClass removes the member; assigning null would keep it.
        'no_unset_on_property' => false,
        // Adds a third argument to in_array(), base64_decode()…: a behaviour change, to be made by hand.
        'strict_param' => false,
    ])
    ->setFinder($finder)
;
