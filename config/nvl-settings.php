<?php

declare(strict_types=1);

use Nvl\Settings\Definitions\Tables\SettingsTables;
use Nvl\Settings\Models\Setting;

/** Complete runtime defaults; publication sections are declared in ../resources/config/sections.json. */
return [
    'models' => [
        'setting' => Setting::class,
    ],

    'discovery' => [
        'paths' => [
            base_path('settings'),
        ],
        'patterns' => [
            '*.settings.php',
            '*.settings.json',
        ],
        'recursive' => true,
        'follow_links' => false,
        'maximum_files' => 1_000,
        'maximum_file_bytes' => 262_144,
        'maximum_json_depth' => 64,
        'cache' => filter_var(env('NVL_SETTINGS_DISCOVERY_CACHE', true), FILTER_VALIDATE_BOOL),
        'cache_path' => null,
    ],

    'sync' => [
        'prune' => 'orphan', // orphan | delete | ignore
    ],

    'migrations' => [
        'enabled' => true,
    ],

    'adoption' => [
        'maximum_manifest_bytes' => 1_048_576,
        'maximum_records' => 10_000,
    ],

    'management' => [
        'authorization_ability' => null,
    ],

    'cache' => [
        'enabled' => filter_var(env('NVL_SETTINGS_CACHE', true), FILTER_VALIDATE_BOOL),
        'store' => null,
        'key' => 'nvl:settings:v2',
        'ttl' => 300,
        'strategy' => 'record', // record | snapshot
    ],

    'overrides' => [
        'enabled' => filter_var(env('NVL_SETTINGS_CONFIG_OVERRIDES', false), FILTER_VALIDATE_BOOL),
        // Host patterns added to the built-in denials, which always apply:
        // app.key, app.debug, app.env, app.timezone, database.*, cache.* and nvl-settings.*.
        'denied' => [],
    ],
    'connection' => null,
    'tables' => ['settings' => SettingsTables::Settings],
];
