<?php

declare(strict_types=1);

use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Services\ConfigOverrideApplier;
use Nvl\Settings\Services\PlatformSettingsReader;
use Nvl\Settings\Tests\Fixtures\InteractsWithSettings;

uses(InteractsWithSettings::class);

test('config override applier projects mapped defaults and persisted overrides', function (): void {
    $this->defineSettings([
        'branding.name' => ['type' => SettingType::Text, 'default' => 'Platform name', 'overrides' => 'app.name'],
    ]);
    config()->set('nvl-settings.overrides.enabled', true);
    config()->set('app.name', 'Original');
    app(ConfigOverrideApplier::class)->apply();
    expect(config('app.name'))->toBe('Platform name');

    settingsSetForTest('branding.name', 'Persisted platform');
    app(ConfigOverrideApplier::class)->apply();
    expect(config('app.name'))->toBe('Persisted platform');
});

test('platform reader returns only records with explicit configuration mappings', function (): void {
    $this->defineSettings([
        'branding.name' => ['type' => SettingType::Text, 'default' => 'Platform name', 'overrides' => 'app.name'],
        'branding.internal' => ['type' => SettingType::Text, 'default' => 'Internal'],
    ]);
    settingsSetForTest('branding.name', 'Persisted platform');
    settingsSetForTest('branding.internal', 'Private platform value');

    expect(app(PlatformSettingsReader::class)->records()->map->fullKey()->all())->toBe(['branding.name']);
});

test('runtime override services receive fresh context dependencies after scope reset', function (): void {
    $first = app(ConfigOverrideApplier::class);
    app()->forgetScopedInstances();

    expect(app(ConfigOverrideApplier::class))->not->toBe($first);
});
