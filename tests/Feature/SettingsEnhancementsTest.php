<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Nvl\Settings\Contracts\SettingsAuthorization;
use Nvl\Settings\Enums\SettingAbility;
use Nvl\Settings\Enums\SettingFallbackPolicy;
use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Events\SettingChanged;
use Nvl\Settings\Exceptions\DuplicateSettingException;
use Nvl\Settings\Exceptions\InvalidDefinitionException;
use Nvl\Settings\Exceptions\StaleSettingVersionException;
use Nvl\Settings\Facades\Setting as SettingFacade;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Services\EffectiveValueResolver;
use Nvl\Settings\Services\PresentationCatalog;
use Nvl\Settings\Services\SettingCache;
use Nvl\Settings\Services\SettingReader;
use Nvl\Settings\Services\SettingsDoctor;
use Nvl\Settings\Services\SettingsSourceValidator;
use Nvl\Settings\Services\SettingWriter;
use Nvl\Settings\SettingManager;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;
use Nvl\Settings\Support\ScopeDefinition;
use Nvl\Settings\Support\SettingRecord;
use Nvl\Settings\Testing\InteractsWithSettings;
use Nvl\Settings\Tests\Fixtures\SettingsActor;
use Nvl\Settings\Tests\Fixtures\SettingsTestColor;
use Nvl\Settings\Tests\Fixtures\SettingsTestEmptyEnum;
use Nvl\Settings\Tests\SettingsCacheTestCase;
use Nvl\Support\Enums\SystemActor;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

uses(SettingsCacheTestCase::class, InteractsWithSettings::class);

it('persists atomic batch mutations with single actor reload, aggregated errors, CAS, cross-field validation, and resetMany', function (): void {
    Schema::create('settings_test_actors', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $this->defineSettings([
        'bookings.limits.max_days' => ['type' => SettingType::Integer, 'default' => 30, 'rules' => ['min:1', 'max:365']],
        'bookings.limits.min_days' => ['type' => SettingType::Integer, 'default' => 1, 'rules' => ['min:1', 'max:365']],
        'bookings.limits.enabled' => ['type' => SettingType::Boolean, 'default' => false],
    ]);

    app()->instance(SettingsAuthorization::class, new class implements SettingsAuthorization
    {
        public function authorize(Authenticatable|SystemActor $actor, SettingAbility $ability, ?string $key = null): void {}
    });

    $actor = SettingsActor::query()->create(['name' => 'Batch Admin']);
    $writer = app(SettingWriter::class);

    // 1. Aggregated validation errors across all invalid keys before any write
    try {
        $writer->setMany([
            'bookings.limits.max_days' => ['value' => 999, 'expected_revision' => 0],
            'bookings.limits.min_days' => ['value' => 0, 'expected_revision' => 0],
            'bookings.limits.enabled' => ['value' => true, 'expected_revision' => 0],
        ], $actor);
        test()->fail('Expected ValidationException.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKeys([
            'bookings.limits.max_days',
            'bookings.limits.min_days',
        ])->not->toHaveKey('bookings.limits.enabled');
    }

    expect(Setting::query()->count())->toBe(0);

    // 2. Successful atomic batch set with single canonical actor reload and per-changed events
    Event::fake([SettingChanged::class]);
    DB::enableQueryLog();
    DB::flushQueryLog();

    $created = $writer->setMany([
        'bookings.limits.max_days' => ['value' => 60, 'expected_revision' => 0],
        'bookings.limits.min_days' => ['value' => 2, 'expected_revision' => 0],
        'bookings.limits.enabled' => ['value' => true, 'expected_revision' => 0],
    ], $actor);

    $actorQueries = array_values(array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains((string) $entry['query'], 'settings_test_actors'),
    ));
    DB::disableQueryLog();

    expect($actorQueries)->toHaveCount(1)
        ->and(array_keys($created))->toBe([
            'bookings.limits.max_days',
            'bookings.limits.min_days',
            'bookings.limits.enabled',
        ])
        ->and($created['bookings.limits.max_days']['value'])->toBe(60)
        ->and($created['bookings.limits.max_days']['revision'])->toBe(1)
        ->and($created['bookings.limits.min_days']['value'])->toBe(2)
        ->and($created['bookings.limits.enabled']['value'])->toBeTrue();

    Event::assertDispatched(SettingChanged::class, 3);

    // 3. Cross-field validation callback receives canonical typed values and rolls back when violated
    expect(fn () => $writer->setMany([
        'bookings.limits.max_days' => ['value' => '5', 'expected_revision' => 1],
        'bookings.limits.min_days' => ['value' => '10', 'expected_revision' => 1],
    ], $actor, static function (array $values): array {
        expect($values['bookings.limits.min_days'])->toBeInt()
            ->and($values['bookings.limits.max_days'])->toBeInt();
        if ($values['bookings.limits.min_days'] > $values['bookings.limits.max_days']) {
            return ['bookings.limits.min_days' => 'Minimum days cannot exceed maximum days.'];
        }

        return [];
    }))->toThrow(ValidationException::class);

    expect(app(SettingReader::class)->get('bookings.limits.max_days')['value'])->toBe(60)
        ->and(app(SettingReader::class)->get('bookings.limits.min_days')['value'])->toBe(2);

    // 4. Stale revision on second key rolls back first key atomically
    expect(fn () => $writer->setMany([
        'bookings.limits.max_days' => ['value' => 90, 'expected_revision' => 1],
        'bookings.limits.min_days' => ['value' => 3, 'expected_revision' => 99],
    ], $actor))->toThrow(StaleSettingVersionException::class);

    expect(app(SettingReader::class)->get('bookings.limits.max_days')['value'])->toBe(60);

    // 5. Equivalent write emits no SettingChanged event for unchanged key
    Event::fake([SettingChanged::class]);
    $partial = $writer->setMany([
        'bookings.limits.max_days' => ['value' => 60, 'expected_revision' => 1],
        'bookings.limits.min_days' => ['value' => 5, 'expected_revision' => 1],
    ], $actor);

    expect($partial['bookings.limits.max_days']['revision'])->toBe(1)
        ->and($partial['bookings.limits.min_days']['revision'])->toBe(2);
    Event::assertDispatched(SettingChanged::class, 1);

    // 6. Outer host transaction rollback discards batch writes and events
    Event::fake([SettingChanged::class]);
    DB::beginTransaction();
    $writer->setMany([
        'bookings.limits.max_days' => ['value' => 120, 'expected_revision' => 1],
    ], $actor);
    DB::rollBack();

    expect(SettingFacade::int('bookings.limits.max_days'))->toBe(60);
    Event::assertNothingDispatched();

    // 7. resetMany rolls back on stale revision and resets atomically when valid
    expect(fn () => $writer->resetMany([
        'bookings.limits.max_days' => 1,
        'bookings.limits.min_days' => 99,
    ], $actor))->toThrow(StaleSettingVersionException::class);

    expect(app(SettingReader::class)->get('bookings.limits.max_days')['has_override'])->toBeTrue();

    Event::fake([SettingChanged::class]);
    $reset = $writer->resetMany([
        'bookings.limits.max_days' => 1,
        'bookings.limits.min_days' => 2,
    ], $actor);

    expect($reset['bookings.limits.max_days']['has_override'])->toBeFalse()
        ->and($reset['bookings.limits.max_days']['value'])->toBe(30)
        ->and($reset['bookings.limits.min_days']['has_override'])->toBeFalse()
        ->and($reset['bookings.limits.min_days']['value'])->toBe(1);
    Event::assertDispatched(SettingChanged::class, 2);

    // Already-reset row is a no-op with zero events
    Event::fake([SettingChanged::class]);
    $writer->resetMany([
        'bookings.limits.max_days' => $reset['bookings.limits.max_days']['revision'],
    ], $actor);
    Event::assertNothingDispatched();
});

it('authorizes all keys upfront in setMany and enforces the 500-key ceiling', function (): void {
    $this->defineSettings([
        'app.public' => ['type' => SettingType::Text, 'default' => 'a'],
        'app.restricted' => ['type' => SettingType::Text, 'default' => 'b'],
    ]);

    app()->instance(SettingsAuthorization::class, new class implements SettingsAuthorization
    {
        public function authorize(Authenticatable|SystemActor $actor, SettingAbility $ability, ?string $key = null): void
        {
            if ($key === 'app.restricted') {
                throw new AccessDeniedHttpException('Denied.');
            }
        }
    });

    $writer = app(SettingWriter::class);

    expect(fn () => $writer->setMany([
        'app.public' => ['value' => 'changed', 'expected_revision' => 0],
        'app.restricted' => ['value' => 'blocked', 'expected_revision' => 0, 'unknown' => true],
    ], SystemActor::Background))->toThrow(AccessDeniedHttpException::class)
        ->and(Setting::query()->count())->toBe(0);

    $tooMany = [];
    for ($i = 0; $i < 501; $i++) {
        $tooMany["app.k{$i}"] = ['value' => 'x'];
    }

    expect(fn () => $writer->setMany($tooMany, SystemActor::Background))
        ->toThrow(InvalidArgumentException::class, 'At most 500')
        ->and(fn () => $writer->resetMany(array_fill_keys(array_keys($tooMany), 1), SystemActor::Background))
        ->toThrow(InvalidArgumentException::class, 'At most 500');
});

it('memoizes settings in memory per request, supports snapshot strategy, and resets via flushMemory', function (): void {
    $this->defineSettings([
        'app.alpha' => ['type' => SettingType::Text, 'default' => 'a'],
        'app.beta' => ['type' => SettingType::Text, 'default' => 'b'],
        'app.gamma' => ['type' => SettingType::Text, 'default' => 'c'],
    ]);
    $this->setSettingOverrides([
        'app.alpha' => 'A1',
        'app.beta' => 'B1',
        'app.gamma' => 'C1',
    ]);

    config()->set([
        'nvl-settings.cache.enabled' => true,
        'nvl-settings.cache.store' => 'array',
        'nvl-settings.cache.strategy' => 'record',
    ]);

    $cache = app(SettingCache::class);
    $cache->flush();

    // First read populates store and memory; next 9 reads hit memory (0 DB queries, same hydrated record)
    DB::enableQueryLog();
    DB::flushQueryLog();
    $first = $cache->record('app.alpha');
    $afterFirst = count(DB::getQueryLog());

    for ($i = 0; $i < 9; $i++) {
        expect($cache->record('app.alpha'))->toBe($first);
    }
    expect(count(DB::getQueryLog()))->toBe($afterFirst);

    // flushMemory clears in-memory references without flushing shared cache store
    $cache->flushMemory();
    $afterFlushMemory = $cache->record('app.alpha');
    expect($afterFlushMemory)->not->toBe($first)
        ->and($afterFlushMemory?->value)->toBe('A1')
        ->and(count(DB::getQueryLog()))->toBe($afterFirst);

    // Snapshot strategy fetches all records in one snapshot query
    config()->set('nvl-settings.cache.strategy', 'snapshot');
    $cache->flush();
    DB::flushQueryLog();

    expect(SettingFacade::string('app.alpha'))->toBe('A1')
        ->and(SettingFacade::string('app.beta'))->toBe('B1')
        ->and(SettingFacade::string('app.gamma'))->toBe('C1')
        ->and(DB::getQueryLog())->toHaveCount(1);

    // Snapshot cache respects exact (namespace, scope, key) tuple boundaries
    $this->defineSettings([
        'bookings.reviews.invites.enabled' => ['type' => SettingType::Boolean, 'default' => false],
    ]);
    $this->setSettingOverrides(['bookings.reviews.invites.enabled' => true]);
    expect(SettingFacade::bool('bookings.reviews.invites.enabled'))->toBeTrue();

    $this->defineSettings([
        'bookings.reviews.invites.enabled' => ['type' => SettingType::Boolean, 'default' => false, 'scope' => ''],
    ]);
    expect(SettingFacade::bool('bookings.reviews.invites.enabled'))->toBeFalse();

    DB::disableQueryLog();
});

it('supports first-class options, item_rules, and nullable on definitions and validation', function (): void {
    $this->defineSettings([
        'ui.theme' => [
            'type' => SettingType::Enum,
            'default' => 'light',
            'options' => SettingsTestColor::class,
        ],
        'ui.legacy_enum' => [
            'type' => SettingType::Enum,
            'default' => 'compact',
            'rules' => ['in:compact,comfortable'],
        ],
        'ui.channels' => [
            'type' => SettingType::Json,
            'default' => ['email'],
            'options' => ['email', 'sms', 'push'],
        ],
        'ui.tags' => [
            'type' => SettingType::Json,
            'default' => ['news'],
            'item_rules' => ['string', 'min:2', 'max:10'],
        ],
        'ui.subtitle' => [
            'type' => SettingType::Text,
            'default' => null,
            'nullable' => true,
            'rules' => ['max:50'],
        ],
        'ui.empty_allowed' => [
            'type' => SettingType::Text,
            'default' => '',
            'nullable' => false,
        ],
    ]);

    $definitions = app(DefinitionRepository::class);
    $themeDef = SettingRecord::definition($definitions->get('ui.theme'));
    $subtitleDef = SettingRecord::definition($definitions->get('ui.subtitle'));

    expect($themeDef['options'])->toBe(['light', 'dark', 'system'])
        ->and($themeDef['nullable'])->toBeFalse()
        ->and($subtitleDef['nullable'])->toBeTrue()
        ->and($subtitleDef['options'])->toBeNull();

    // Valid overrides pass
    $this->setSettingOverrides([
        'ui.theme' => 'dark',
        'ui.legacy_enum' => 'comfortable',
        'ui.channels' => ['email', 'push'],
        'ui.tags' => ['alpha', 'beta'],
        'ui.subtitle' => null,
        'ui.empty_allowed' => '',
    ]);

    expect(SettingFacade::string('ui.theme'))->toBe('dark')
        ->and(SettingFacade::array('ui.channels'))->toBe(['email', 'push'])
        ->and(SettingFacade::get('ui.subtitle'))->toBeNull()
        ->and(SettingFacade::string('ui.empty_allowed'))->toBe('');

    // Invalid option / item_rule / non-nullable null rejected
    expect(fn () => $this->setSettingOverrides(['ui.theme' => 'neon']))->toThrow(ValidationException::class)
        ->and(fn () => $this->setSettingOverrides(['ui.channels' => ['email', 'fax']]))->toThrow(ValidationException::class)
        ->and(fn () => $this->setSettingOverrides(['ui.tags' => ['x']]))->toThrow(ValidationException::class)
        ->and(fn () => $this->setSettingOverrides(['ui.empty_allowed' => null]))->toThrow(ValidationException::class);

    // Invalid definition declarations fail fast
    expect(fn () => $this->defineSettings([
        'bad.empty_options' => ['type' => SettingType::Enum, 'default' => 'a', 'options' => []],
    ]))->toThrow(InvalidDefinitionException::class, 'must not be empty')
        ->and(fn () => $this->defineSettings([
            'bad.empty_enum' => ['type' => SettingType::Enum, 'default' => 'a', 'options' => SettingsTestEmptyEnum::class],
        ]))->toThrow(InvalidDefinitionException::class, 'must not be empty')
        ->and(fn () => $this->defineSettings([
            'bad.item_rules' => ['type' => SettingType::Text, 'default' => 'a', 'item_rules' => ['string']],
        ]))->toThrow(InvalidDefinitionException::class, 'json settings')
        ->and(fn () => $this->defineSettings([
            'bad.bool_options' => ['type' => SettingType::Boolean, 'default' => true, 'options' => [true, false]],
        ]))->toThrow(InvalidDefinitionException::class, 'not supported');

    // Hash stability when new optional properties stay at defaults
    $base = new Definition('ns', '', 'k', SettingType::Text, 'v', '', [], 0, null, false, [], 'fake');
    $same = new Definition('ns', '', 'k', SettingType::Text, 'v', '', [], 0, null, false, [], 'fake', null, null, false, []);
    $withNullable = new Definition('ns', '', 'k', SettingType::Text, 'v', '', [], 0, null, false, [], 'fake', null, null, true, []);
    expect($same->hash())->toBe($base->hash())
        ->and($withNullable->hash())->not->toBe($base->hash());
});

it('exposes effective-value inspection and typed read helpers across resolver, manager, and facade', function (): void {
    $this->defineSettings([
        'billing.tax.rate' => ['type' => SettingType::Decimal, 'default' => '24.5', 'config_key' => 'test-billing.tax_rate'],
        'billing.tax.enabled' => ['type' => SettingType::Boolean, 'default' => true, 'config_key' => 'test-billing.enabled'],
        'billing.tax.retries' => ['type' => SettingType::Integer, 'default' => 3, 'config_key' => 'test-billing.retries'],
        'billing.tax.label' => ['type' => SettingType::Text, 'default' => 'VAT', 'config_key' => 'test-billing.label'],
        'billing.tax.countries' => ['type' => SettingType::Json, 'default' => ['GR', 'DE']],
    ]);

    config()->set([
        'test-billing.enabled' => false,
        'test-billing.retries' => 0,
    ]);

    $resolver = app(EffectiveValueResolver::class);

    $inspected = $resolver->inspectMany([
        'billing.tax.rate',
        'billing.tax.enabled',
        'billing.tax.retries',
        'billing.tax.label',
        'billing.tax.countries',
    ]);

    expect($inspected['billing.tax.rate']['source'])->toBe('definition')
        ->and($inspected['billing.tax.rate']['value'])->toBe('24.5')
        ->and($inspected['billing.tax.rate']['has_override'])->toBeFalse()
        ->and($inspected['billing.tax.rate']['revision'])->toBe(0)
        ->and($inspected['billing.tax.enabled']['source'])->toBe('config')
        ->and($inspected['billing.tax.enabled']['value'])->toBeFalse()
        ->and($inspected['billing.tax.retries']['source'])->toBe('config')
        ->and($inspected['billing.tax.retries']['value'])->toBe(0);

    // CallerDefault inspection reports 'caller' when neither DB nor config holds a value
    $callerInspect = $resolver->inspect('billing.tax.label', SettingFallbackPolicy::CallerDefault, 'Fallback Label');
    expect($callerInspect['source'])->toBe('caller')
        ->and($callerInspect['value'])->toBe('Fallback Label');

    // Typed helpers on EffectiveValueResolver (including Decimal -> float!)
    expect($resolver->float('billing.tax.rate'))->toBe(24.5)
        ->and($resolver->bool('billing.tax.enabled'))->toBeFalse()
        ->and($resolver->int('billing.tax.retries'))->toBe(0)
        ->and($resolver->string('billing.tax.label'))->toBe('VAT')
        ->and($resolver->string('billing.tax.label', 'Custom'))->toBe('Custom')
        ->and($resolver->array('billing.tax.countries'))->toBe(['GR', 'DE'])
        ->and($resolver->getMany(['billing.tax.enabled', 'billing.tax.retries', 'missing.cfg'], 'fallback'))->toBe([
            'billing.tax.enabled' => false,
            'billing.tax.retries' => 0,
            'missing.cfg' => 'fallback',
        ]);

    // DB override wins over config and reports source => 'database'
    $this->setSettingOverrides(['billing.tax.enabled' => true, 'billing.tax.rate' => '19.25']);

    $afterOverride = $resolver->inspect('billing.tax.enabled');
    expect($afterOverride['source'])->toBe('database')
        ->and($afterOverride['value'])->toBeTrue()
        ->and($afterOverride['has_override'])->toBeTrue()
        ->and($afterOverride['revision'])->toBe(1);

    // Future scheduled DB override falls back to config while still reporting has_override and revision
    $future = now()->addHour()->startOfSecond()->utc();
    settingsSetForTest('billing.tax.retries', 9, 0, ['valid_from' => $future]);
    $scheduled = $resolver->inspect('billing.tax.retries');
    expect($scheduled['source'])->toBe('config')
        ->and($scheduled['value'])->toBe(0)
        ->and($scheduled['has_override'])->toBeTrue()
        ->and($scheduled['revision'])->toBe(1)
        ->and($scheduled['valid_from'])->not->toBeNull();

    // Typed helpers on SettingManager and Setting facade
    $manager = app(SettingManager::class);
    expect($manager->float('billing.tax.rate'))->toBe(19.25)
        ->and(SettingFacade::float('billing.tax.rate'))->toBe(19.25)
        ->and(SettingFacade::bool('billing.tax.enabled'))->toBeTrue()
        ->and(SettingFacade::int('billing.tax.retries'))->toBe(3)
        ->and(SettingFacade::string('billing.tax.label'))->toBe('VAT')
        ->and(SettingFacade::array('billing.tax.countries'))->toBe(['GR', 'DE'])
        ->and(SettingFacade::getMany(['billing.tax.rate', 'billing.tax.label']))->toBe([
            'billing.tax.rate' => '19.25',
            'billing.tax.label' => 'VAT',
        ])
        ->and(fn () => $resolver->bool('billing.tax.label'))->toThrow(UnexpectedValueException::class)
        ->and(fn () => SettingFacade::int('billing.tax.label'))->toThrow(UnexpectedValueException::class);
});

it('loads multi-file namespaces, self-contained scope presentation, and single-query SettingReader::forScope()', function (): void {
    $filesystem = app(Filesystem::class);
    $root = sys_get_temp_dir().'/nvl-settings-multifile-'.Str::uuid();
    $cacheFile = app()->bootstrapPath('cache/nvl-settings-multifile-'.Str::uuid().'.php');
    $filesystem->makeDirectory($root.'/orders', 0755, true);

    $filesystem->put($root.'/orders/shipping.settings.php', <<<'PHP'
<?php

use Nvl\Settings\Enums\SettingType;

return [
    'namespace' => 'orders',
    'presentation' => [
        'shipping' => [
            'label' => 'Shipping',
            'hint' => 'Delivery rates and cutoffs',
            'order' => 20,
            'metadata' => ['icon' => 'truck', 'visible' => true, 'route_alias' => 'order-shipping'],
        ],
    ],
    'scopes' => [
        'shipping' => [
            'free_threshold' => [
                'type' => SettingType::Decimal,
                'default' => '50.00',
                'position' => 2,
            ],
            'carrier' => [
                'type' => SettingType::Enum,
                'default' => 'dhl',
                'options' => ['dhl', 'ups', 'fedex'],
                'position' => 1,
            ],
        ],
    ],
];
PHP);

    $filesystem->put($root.'/orders/refunds.settings.php', <<<'PHP'
<?php

use Nvl\Settings\Enums\SettingType;

return [
    'namespace' => 'orders',
    'presentation' => [
        'refunds' => [
            'label' => 'Refunds',
            'hint' => 'Return window rules',
            'order' => 10,
            'metadata' => ['icon' => 'rotate-ccw'],
        ],
    ],
    'scopes' => [
        'refunds' => [
            'window_days' => [
                'type' => SettingType::Integer,
                'default' => 14,
                'position' => 1,
            ],
        ],
    ],
];
PHP);

    config()->set([
        'nvl-settings.discovery.paths' => [$root],
        'nvl-settings.discovery.cache' => true,
        'nvl-settings.discovery.cache_path' => $cacheFile,
    ]);
    app()->forgetInstance(DefinitionRepository::class);

    try {
        $repository = app(DefinitionRepository::class);
        $map = $repository->refresh();

        expect($map)->toHaveKey('orders')
            ->and($map['orders'])->toBeArray()->toHaveCount(2)
            ->and($repository->all())->toHaveKeys([
                'orders.shipping.free_threshold',
                'orders.shipping.carrier',
                'orders.refunds.window_days',
            ]);

        // Scope presentation from files is ordered and carries metadata
        $catalog = new PresentationCatalog($repository);
        $scopes = $catalog->scopes();
        expect($scopes)->toHaveCount(2)
            ->and($scopes[0]->key())->toBe('orders.refunds')
            ->and($scopes[0]->label)->toBe('Refunds')
            ->and($scopes[0]->metadata)->toBe(['icon' => 'rotate-ccw'])
            ->and($scopes[1]->key())->toBe('orders.shipping')
            ->and($scopes[1]->label)->toBe('Shipping')
            ->and($scopes[1]->metadata)->toBe(['icon' => 'truck', 'visible' => true, 'route_alias' => 'order-shipping']);

        // Explicit constructor ScopeDefinition overrides file presentation
        $overriddenCatalog = new PresentationCatalog($repository, [
            new ScopeDefinition('orders', 'shipping', 'Custom Shipping', 'Overridden', 1, ['icon' => 'box']),
        ]);
        expect($overriddenCatalog->scopes()[0]->key())->toBe('orders.shipping')
            ->and($overriddenCatalog->scopes()[0]->label)->toBe('Custom Shipping')
            ->and($overriddenCatalog->scopes()[0]->metadata)->toBe(['icon' => 'box']);

        // Discovery cache, source validator, and doctor all work with multi-file namespaces
        $this->artisan('nvl:settings:cache')->assertSuccessful();
        app()->forgetInstance(DefinitionRepository::class);
        $cachedRepo = app(DefinitionRepository::class);
        expect($cachedRepo->map()['orders'])->toHaveCount(2)
            ->and($cachedRepo->checksum())->toMatch('/^[a-f0-9]{64}$/');

        $validated = app(SettingsSourceValidator::class)->inspect();
        expect($validated['source_count'])->toBe(2)
            ->and($validated['definition_count'])->toBe(3)
            ->and($validated['namespaces'])->toBe(['orders'])
            ->and($validated['source_files'])->toBe(['refunds.settings.php', 'shipping.settings.php']);

        $checks = collect(app(SettingsDoctor::class)->inspect())->keyBy('key');
        expect($checks['definitions']['passed'])->toBeTrue()
            ->and($checks['definitions.cache']['passed'])->toBeTrue();

        // SettingReader::forScope hydrates ordered definitions + values in ONE query
        $this->setSettingOverrides(['orders.shipping.carrier' => 'ups']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $scopeFields = app(SettingReader::class)->forScope('orders', 'shipping');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($queries)->toHaveCount(1)
            ->and($scopeFields)->toHaveCount(2)
            ->and($scopeFields[0]['definition']['key'])->toBe('orders.shipping.carrier')
            ->and($scopeFields[0]['definition']['options'])->toBe(['dhl', 'ups', 'fedex'])
            ->and($scopeFields[0]['value']['value'])->toBe('ups')
            ->and($scopeFields[0]['value']['has_override'])->toBeTrue()
            ->and($scopeFields[1]['definition']['key'])->toBe('orders.shipping.free_threshold')
            ->and($scopeFields[1]['value']['value'])->toBe('50.00')
            ->and($scopeFields[1]['value']['has_override'])->toBeFalse();

        // Duplicate full key across two files in the same namespace is still rejected
        $filesystem->put($root.'/orders/duplicate.settings.php', <<<'PHP'
<?php

use Nvl\Settings\Enums\SettingType;

return [
    'namespace' => 'orders',
    'scopes' => [
        'refunds' => [
            'window_days' => ['type' => SettingType::Integer, 'default' => 30],
        ],
    ],
];
PHP);
        expect(fn () => app(DefinitionRepository::class)->refresh())
            ->toThrow(DuplicateSettingException::class, 'Setting [orders.refunds.window_days] is duplicated.');
    } finally {
        $filesystem->delete($cacheFile);
        $filesystem->deleteDirectory($root);
    }
});
