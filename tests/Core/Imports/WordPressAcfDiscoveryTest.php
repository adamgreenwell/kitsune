<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

it('reports reviewed ACF JSON and literal PHP without running the inspected files', function (): void {
    $root = sys_get_temp_dir().'/kitsune-acf-'.bin2hex(random_bytes(8));
    mkdir($root.'/acf-json', 0700, true);
    mkdir($root.'/theme', 0700);
    $json = $root.'/acf-json/fields.json';
    $php = $root.'/theme/fields.php';
    $definition = <<<'JSON'
        {"key":"group_page","fields":[{"key":"field_caption","name":"caption","type":"text","label":"{\"inside\":true}"}],"location":[[{"param":"post_type","operator":"==","value":"page"}]]}
        JSON;
    file_put_contents($json, $definition);
    file_put_contents($php, <<<'SOURCE'
        <?php
        if (function_exists('acf_add_local_field_group')) {
            acf_add_local_field_group([
                'key' => 'group_post', 'fields' => [['key' => 'field_rating', 'name' => 'rating', 'type' => 'number']],
                'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            ]);
        }
        throw new RuntimeException('This file must never be executed.');
        SOURCE);

    $run = static fn (): Process => new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/inspect-wordpress-acf.php', $root, 'theme/fields.php']);
    try {
        $discovery = $run();
        expect($discovery->run())->toBe(0);
        $report = json_decode($discovery->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($report['blocked'])->toBeFalse()
            ->and(array_column($report['groups'], 'source_key'))->toBe(['group_page', 'group_post'])
            ->and($report['inputs'])->toBe(['acf-json/fields.json' => hash_file('sha256', $json), 'theme/fields.php' => hash_file('sha256', $php)]);

        file_put_contents($json, str_replace('"label":', '"\u006cabel":"conflict","label":', $definition));
        $ambiguous = $run();
        expect($ambiguous->run())->toBe(1);
        $report = json_decode($ambiguous->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($report['blocked'])->toBeTrue()
            ->and(array_column($report['findings'], 'code'))->toContain('invalid-json-definition')
            ->and(array_column($report['groups'], 'source_key'))->toBe(['group_post']);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
});

it('accepts field groups in the generated PHP hook and stock Local JSON shape', function (): void {
    $root = sys_get_temp_dir().'/kitsune-acf-'.bin2hex(random_bytes(8));
    mkdir($root.'/acf-json', 0700, true);
    $json = $root.'/acf-json/catalogue.json';
    $php = $root.'/fields.php';

    $defaults = [
        'aria-label' => '',
        'allow_in_bindings' => 0,
        'instructions' => '',
        'required' => 0,
        'conditional_logic' => 0,
        'wrapper' => ['width' => '', 'class' => '', 'id' => ''],
    ];
    $stock = [
        'key' => 'group_catalogue',
        'title' => 'Catalogue',
        'fields' => [
            $defaults + ['key' => 'field_label', 'name' => 'label', 'type' => 'text', 'default_value' => '', 'maxlength' => ''],
            $defaults + ['key' => 'field_note', 'name' => 'note', 'type' => 'textarea', 'rows' => '', 'new_lines' => ''],
            $defaults + ['key' => 'field_rating', 'name' => 'rating', 'type' => 'number', 'min' => '', 'max' => '', 'step' => ''],
            $defaults + ['key' => 'field_featured', 'name' => 'featured', 'type' => 'true_false', 'default_value' => 0, 'message' => '', 'ui' => 0, 'ui_on_text' => '', 'ui_off_text' => ''],
            $defaults + [
                'key' => 'field_cover', 'name' => 'cover', 'type' => 'image', 'return_format' => 'array',
                'preview_size' => 'medium', 'library' => 'all', 'mime_types' => '',
                'min_width' => '', 'min_height' => 0, 'min_size' => '', 'max_width' => 0, 'max_height' => '', 'max_size' => 0,
            ],
        ],
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
        'active' => true,
    ];

    $registration = <<<'SOURCE'
        <?php
        add_action('acf/include_fields', function () {
            if (! function_exists('acf_add_local_field_group')) {
                return;
            }
            acf_add_local_field_group(%s);
        });
        throw new RuntimeException('This file must never be executed.');
        SOURCE;
    $run = static function (int $status) use ($root): array {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3).'/bin/inspect-wordpress-acf.php', $root]);
        expect($process->run())->toBe($status);

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    };

    try {
        file_put_contents($json, json_encode($stock, JSON_THROW_ON_ERROR));
        $fromJson = $run(0);
        expect($fromJson['inputs'])->toBe(['acf-json/catalogue.json' => hash_file('sha256', $json)])
            ->and(array_column($fromJson['groups'][0]['fields'], 'proposed_kind'))
            ->toBe(['text', 'text', 'number', 'boolean', 'media-reference']);

        unlink($json);
        file_put_contents($php, sprintf($registration, var_export($stock, true)));
        $fromPhp = $run(0);
        expect($fromPhp['inputs'])->toBe(['fields.php' => hash_file('sha256', $php)])
            ->and($fromPhp['groups'][0]['fields'])->toBe($fromJson['groups'][0]['fields'])
            ->and($fromPhp['groups'][0]['post_types'])->toBe(['post']);

        $stock['fields'][0]['allow_in_bindings'] = 1;
        $stock['fields'][2]['min'] = 0;
        $stock['fields'][4]['library'] = 'uploadedTo';
        file_put_contents($php, sprintf($registration, var_export($stock, true)));
        $custom = $run(1);
        expect($custom['blocked'])->toBeTrue()
            ->and(array_column($custom['findings'], 'code'))->toBe(array_fill(0, 3, 'field-settings-need-review'))
            ->and(array_column($custom['findings'], 'settings'))->toBe([['allow_in_bindings'], ['min'], ['library']]);

        file_put_contents($php, str_replace('acf/include_fields', 'init', sprintf($registration, var_export($stock, true))));
        expect(array_column($run(1)['findings'], 'code'))->toContain('php-registration-needs-review');
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
});
