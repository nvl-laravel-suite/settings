<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Nvl\Settings\Exceptions\DuplicateSettingException;
use Nvl\Settings\Exceptions\InvalidDefinitionException;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Services\SettingsDoctor;
use Nvl\Settings\Support\DefinitionRepository;
use Nvl\Settings\Tests\TestCase;

uses(TestCase::class);

/** Create an isolated temporary discovery root and return its real path. */
function settingsDiscoveryRoot(): string
{
    $root = sys_get_temp_dir().'/nvl-settings-discovery-'.Str::uuid();
    app(Filesystem::class)->makeDirectory($root);

    return (string) realpath($root);
}

/** Store one override for a fixture definition through the native writer. */
function settingsStoredFixtureOverride(): Setting
{
    settingsSetForTest('interface.theme', 'dark');

    return Setting::query()->where('key', 'theme')->firstOrFail();
}

it('warns about a missing discovery root and refuses to prune overrides when it leaves no definitions', function (): void {
    $override = settingsStoredFixtureOverride();
    $missing = sys_get_temp_dir().'/nvl-settings-missing-'.Str::uuid();
    config()->set('nvl-settings.discovery.paths', [__DIR__.'/Fixtures/settings', $missing]);

    $this->artisan('nvl:settings:validate')
        ->expectsOutputToContain("Settings discovery root [{$missing}] matches no directory")
        ->expectsOutputToContain('Validated 2 definitions from 2 source files.')
        ->assertSuccessful();
    $this->artisan('nvl:settings:validate', ['--format' => 'json'])
        ->expectsOutputToContain('"missing_roots"')
        ->assertSuccessful();
    $checks = collect(app(SettingsDoctor::class)->inspect())->keyBy('key');
    expect($checks['definitions.roots']['severity'])->toBe('warning')
        ->and($checks['definitions.roots']['message'])->toContain("[{$missing}] match no directory")
        ->and($checks['definitions']['passed'])->toBeTrue();
    $this->artisan('nvl:settings:doctor', ['--strict' => true])
        ->expectsOutputToContain("[{$missing}] match no directory")
        ->assertSuccessful();

    config()->set('nvl-settings.discovery.paths', [$missing]);
    $this->artisan('nvl:settings:sync', ['--prune' => true])
        ->expectsOutputToContain('refusing to delete 1 stored overrides')
        ->assertFailed();

    expect(Setting::query()->whereKey($override->getKey())->firstOrFail()->has_override)->toBeTrue();
});

it('refuses to delete stored overrides when an existing discovery root holds no definitions', function (): void {
    $override = settingsStoredFixtureOverride();
    $root = settingsDiscoveryRoot();
    config()->set('nvl-settings.discovery.paths', [$root]);

    try {
        $this->artisan('nvl:settings:validate')
            ->expectsOutputToContain('Validated 0 definitions from 0 source files.')
            ->assertSuccessful();
        $this->artisan('nvl:settings:sync', ['--prune' => true, '--dry-run' => true])
            ->expectsOutputToContain('refusing to delete 1 stored overrides')
            ->assertFailed();
        $this->artisan('nvl:settings:sync', ['--prune' => true])
            ->expectsOutputToContain('refusing to delete 1 stored overrides')
            ->assertFailed();
        config()->set('nvl-settings.sync.prune', 'delete');
        $this->artisan('nvl:settings:sync')
            ->expectsOutputToContain('refusing to delete 1 stored overrides')
            ->assertFailed();

        expect(Setting::query()->whereKey($override->getKey())->firstOrFail()->has_override)->toBeTrue();

        $this->artisan('nvl:settings:sync', ['--prune' => true, '--force' => true])
            ->assertSuccessful();

        expect(Setting::query()->whereKey($override->getKey())->exists())->toBeFalse();
    } finally {
        app(Filesystem::class)->deleteDirectory($root);
    }
});

it('rejects symlinked definitions and followed links that escape their configured root', function (): void {
    $root = settingsDiscoveryRoot();
    $outside = settingsDiscoveryRoot();
    $filesystem = app(Filesystem::class);
    $filesystem->put($outside.'/site.settings.json', '{"namespace":"site","settings":{"title":{"type":"string","default":"Site"}}}');
    config()->set('nvl-settings.discovery.paths', [$root]);

    try {
        symlink($outside.'/site.settings.json', $root.'/site.settings.json');
        expect(fn () => app(DefinitionRepository::class)->refresh())
            ->toThrow(InvalidDefinitionException::class, 'escapes its configured root');

        unlink($root.'/site.settings.json');
        symlink($outside, $root.'/linked');
        expect(array_keys(app(DefinitionRepository::class)->refresh()))->toBe([]);

        config()->set('nvl-settings.discovery.follow_links', true);
        expect(fn () => app(DefinitionRepository::class)->refresh())
            ->toThrow(InvalidDefinitionException::class, 'escapes its configured root');
    } finally {
        $filesystem->delete($root.'/linked');
        $filesystem->deleteDirectory($root);
        $filesystem->deleteDirectory($outside);
    }
});

it('bounds JSON definition nesting by the configured maximum depth', function (): void {
    $root = settingsDiscoveryRoot();
    app(Filesystem::class)->put($root.'/site.settings.json', json_encode([
        'namespace' => 'site',
        'settings' => [
            'layout' => ['type' => 'json', 'default' => ['grid' => ['columns' => ['width' => 12]]]],
        ],
    ], JSON_THROW_ON_ERROR));
    config()->set('nvl-settings.discovery.paths', [$root]);

    try {
        expect(app(DefinitionRepository::class)->refresh())->toHaveKey('site');

        config()->set('nvl-settings.discovery.maximum_json_depth', 5);

        expect(fn () => app(DefinitionRepository::class)->refresh())
            ->toThrow(InvalidDefinitionException::class, 'contains invalid JSON: Maximum stack depth exceeded');
    } finally {
        app(Filesystem::class)->deleteDirectory($root);
    }
});

it('rejects duplicate setting keys declared across two discovery roots', function (): void {
    $first = settingsDiscoveryRoot();
    $second = settingsDiscoveryRoot();
    $source = '{"namespace":"site","settings":{"title":{"type":"string","default":"Site"}}}';
    app(Filesystem::class)->put($first.'/site.settings.json', $source);
    app(Filesystem::class)->put($second.'/site.settings.json', $source);
    config()->set('nvl-settings.discovery.paths', [$first, $second]);

    try {
        expect(fn () => app(DefinitionRepository::class)->refresh())
            ->toThrow(DuplicateSettingException::class, 'Setting [site.title] is duplicated.');
    } finally {
        app(Filesystem::class)->deleteDirectory($first);
        app(Filesystem::class)->deleteDirectory($second);
    }
});
