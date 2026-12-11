<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;
use UnexpectedValueException;

/**
 * Caches setting records as primitive attributes and invalidates them after commits.
 *
 * @internal
 */
final class SettingCache
{
    /** @var array<string, Definition>|null */
    private ?array $definitionSet = null;

    private string $definitionFingerprint = '';

    /** @var array<string, string> */
    private array $memoryGenerations = [];

    /** @var array<string, array<string, ?Setting>> */
    private array $memoryRecords = [];

    /** @var array<string, array<string, Setting>> */
    private array $memorySnapshots = [];

    /**
     * Create the settings record cache.
     */
    public function __construct(
        private readonly Factory $cache,
        private readonly DatabaseManager $database,
        private readonly DefinitionRepository $definitions,
    ) {}

    /**
     * Return all persisted setting records through the configured cache.
     *
     * @return Collection<int, Setting>
     */
    public function records(): Collection
    {
        if (! $this->usesCache()) {
            return $this->fetch();
        }

        $identity = $this->identity();
        $generation = $this->generation($identity);
        $slot = $this->memorySlot($identity, $generation);

        if (! isset($this->memorySnapshots[$slot])) {
            $payload = $this->payload(new SettingCacheIdentity(
                $identity->store,
                $identity->key.':'.$generation.':records',
            ));
            $snapshot = [];

            foreach ($payload as $attributes) {
                $setting = $this->hydrate($attributes);
                $snapshot[$this->tupleKey($setting->namespace, $setting->scope, $setting->key)] = $setting;
            }

            $this->memorySnapshots[$slot] = $snapshot;
        }

        return collect(array_values($this->memorySnapshots[$slot]));
    }

    /** Return one record without hydrating the rest of the cached catalog unless snapshot strategy is configured. */
    public function record(string $key): ?Setting
    {
        $definition = $this->definitions->get($key);
        if (! $this->usesCache()) {
            return SettingModelRegistry::query()
                ->where('namespace', $definition->namespace)
                ->where('scope', $definition->scope)
                ->where('key', $definition->key)
                ->first();
        }

        $identity = $this->identity();
        $generation = $this->generation($identity);
        $slot = $this->memorySlot($identity, $generation);
        $tuple = $this->tupleKey($definition->namespace, $definition->scope, $definition->key);

        if (isset($this->memorySnapshots[$slot])) {
            return $this->memorySnapshots[$slot][$tuple] ?? null;
        }

        if ($this->strategy() === 'snapshot') {
            $this->records();

            return $this->memorySnapshots[$slot][$tuple] ?? null;
        }

        if (array_key_exists($key, $this->memoryRecords[$slot] ?? [])) {
            return $this->memoryRecords[$slot][$key];
        }

        $payload = $this->payload(
            new SettingCacheIdentity($identity->store, $identity->key.':'.$generation.':'.hash('sha256', $key)),
            $definition,
        );
        $record = isset($payload[0]) ? $this->hydrate($payload[0]) : null;
        $this->memoryRecords[$slot][$key] = $record;

        return $record;
    }

    /**
     * Return records for a bounded set of defined keys, batching database reads when cache is bypassed.
     *
     * @param  array<string, Definition>  $definitions
     * @return array<string, Setting>
     */
    public function recordsFor(array $definitions): array
    {
        if ($definitions === []) {
            return [];
        }

        if (! $this->usesCache()) {
            return SettingModelRegistry::query()
                ->where(static function (Builder $query) use ($definitions): void {
                    foreach ($definitions as $definition) {
                        $query->orWhere(static function (Builder $identity) use ($definition): void {
                            $identity->where('namespace', $definition->namespace)
                                ->where('scope', $definition->scope)
                                ->where('key', $definition->key);
                        });
                    }
                })
                ->get()
                ->keyBy(static fn (Setting $setting): string => $setting->fullKey())
                ->all();
        }

        $records = [];
        foreach (array_keys($definitions) as $key) {
            $record = $this->record($key);
            if ($record instanceof Setting) {
                $records[$key] = $record;
            }
        }

        return $records;
    }

    /**
     * Clear the in-memory request/process cache without touching the shared cache store.
     * Useful for long-lived workers (such as Octane) or explicit test isolation.
     */
    public function flushMemory(): void
    {
        $this->memoryGenerations = [];
        $this->memoryRecords = [];
        $this->memorySnapshots = [];
    }

    /** Return the generation-qualified cache identity for one defined setting. */
    public function recordIdentity(string $key): SettingCacheIdentity
    {
        $this->definitions->get($key);

        return $this->entryIdentity($key);
    }

    /** Capture one atomic cache generation before any database fill begins. */
    private function entryIdentity(?string $key = null): SettingCacheIdentity
    {
        $identity = $this->identity();
        $generation = $this->generation($identity);

        return new SettingCacheIdentity($identity->store, $identity->key.':'.$generation.':'.($key === null ? 'records' : hash('sha256', $key)));
    }

    /** Resolve or initialize the cache generation for one identity, memoized in memory when caching is active. */
    private function generation(SettingCacheIdentity $identity): string
    {
        $bucket = $this->memoryBucket($identity);
        $cacheActive = $this->usesCache();

        if ($cacheActive && isset($this->memoryGenerations[$bucket])) {
            return $this->memoryGenerations[$bucket];
        }

        $store = $this->cache->store($identity->store);
        $generationKey = $identity->key.':generation';
        $generation = $store->get($generationKey);
        if (! is_string($generation) || $generation === '') {
            $store->add($generationKey, (string) Str::uuid(), $this->ttl());
            $generation = $store->get($generationKey);
        }
        if (! is_string($generation) || $generation === '') {
            $generation = (string) Str::uuid();
        }

        if ($cacheActive) {
            $this->memoryGenerations[$bucket] = $generation;
        }

        return $generation;
    }

    /** Return the configured cache strategy ('record' or 'snapshot'). */
    private function strategy(): string
    {
        return config('nvl-settings.cache.strategy', 'record') === 'snapshot'
            ? 'snapshot'
            : 'record';
    }

    /** Build the in-memory partition key for one storage identity. */
    private function memoryBucket(SettingCacheIdentity $identity): string
    {
        return ($identity->store ?? '')."\0".$identity->key;
    }

    /** Build the generation-qualified in-memory key for one storage identity. */
    private function memorySlot(SettingCacheIdentity $identity, string $generation): string
    {
        return $this->memoryBucket($identity)."\0".$generation;
    }

    /** Build an exact (namespace, scope, key) lookup key so snapshot reads honor scope boundaries. */
    private function tupleKey(string $namespace, string $scope, string $key): string
    {
        return $namespace."\0".$scope."\0".$key;
    }

    /** Return a finite cache lifetime, including for obsolete generations. */
    private function ttl(): int
    {
        $ttl = config('nvl-settings.cache.ttl', 300);

        return is_int($ttl) && $ttl > 0 ? $ttl : 300;
    }

    /** Use shared committed records only outside a transaction on this source. */
    private function usesCache(): bool
    {
        return (bool) config('nvl-settings.cache.enabled', true)
            && $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName())->transactionLevel() === 0;
    }

    /** @return list<array<string, bool|float|int|string|null>> */
    private function payload(SettingCacheIdentity $identity, ?Definition $definition = null): array
    {
        $store = $this->cache->store($identity->store);
        $key = $identity->key;
        $payload = $store->get($key);

        if (! $this->isValidPayload($payload) || ($definition !== null && ! $this->matchesDefinition($payload, $definition))) {
            if ($payload !== null) {
                $store->forget($key);
            }

            $payload = $store->remember(
                $key,
                $this->ttl(),
                fn (): array => $this->fetchPayload($definition),
            );
        }

        if (! $this->isValidPayload($payload) || ($definition !== null && ! $this->matchesDefinition($payload, $definition))) {
            throw new UnexpectedValueException('The settings cache could not supply a valid primitive record payload.');
        }

        return $payload;
    }

    /** @param array<string, bool|float|int|string|null> $attributes */
    private function hydrate(array $attributes): Setting
    {
        $setting = SettingModelRegistry::newInstance();
        $setting->setRawAttributes($attributes, true);
        $setting->exists = true;

        return $setting;
    }

    /**
     * Forget the cached records immediately.
     */
    public function flush(): void
    {
        $this->flushIdentity($this->identity());
    }

    /** Return the immutable identity for the current storage partition. */
    public function identity(): SettingCacheIdentity
    {
        return $this->makeIdentity(SettingModelRegistry::newInstance(), $this->definitionHash());
    }

    /** Derive a stable identity directly from a persisted row. */
    public function identityFor(Setting $setting): SettingCacheIdentity
    {
        return $this->makeIdentity($setting, $this->definitionHash());
    }

    /** Forget one previously captured cache identity. */
    public function flushIdentity(SettingCacheIdentity $identity): void
    {
        $this->cache->store($identity->store)->forget($identity->key.':generation');

        $bucket = $this->memoryBucket($identity);
        unset($this->memoryGenerations[$bucket]);

        $prefix = $bucket."\0";
        foreach (array_keys($this->memoryRecords) as $slot) {
            if (str_starts_with($slot, $prefix)) {
                unset($this->memoryRecords[$slot]);
            }
        }
        foreach (array_keys($this->memorySnapshots) as $slot) {
            if (str_starts_with($slot, $prefix)) {
                unset($this->memorySnapshots[$slot]);
            }
        }
    }

    /**
     * Forget the cached records after the active outer transaction commits.
     */
    public function flushAfterCommit(): void
    {
        $connection = $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName());
        $identity = $this->identity();

        if ($connection->transactionLevel() === 0) {
            $this->flushIdentity($identity);

            return;
        }

        $connection->afterCommit(fn () => $this->flushIdentity($identity));
    }

    /**
     * Fetch settings from storage without hiding database failures.
     *
     * @return Collection<int, Setting>
     */
    private function fetch(): Collection
    {
        return SettingModelRegistry::query()->get();
    }

    /**
     * Fetch primitive cache payloads from storage.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchPayload(?Definition $definition = null): array
    {
        $query = SettingModelRegistry::query();
        if ($definition !== null) {
            $query->where('namespace', $definition->namespace)
                ->where('scope', $definition->scope)
                ->where('key', $definition->key)
                ->limit(1);
        }

        return array_values($query->get()
            ->map(static fn (Setting $setting): array => $setting->getAttributes())
            ->values()
            ->all());
    }

    /**
     * Determine whether a cached value is a safe primitive setting payload.
     *
     * @phpstan-assert-if-true list<array<string, bool|float|int|string|null>> $payload
     */
    private function isValidPayload(mixed $payload): bool
    {
        if (! is_array($payload) || ! array_is_list($payload)) {
            return false;
        }

        $required = [
            'id',
            'namespace',
            'scope',
            'key',
            'type',
            'value',
            'has_override',
            'fallback',
            'metadata',
            'definition_hash',
            'revision',
            'valid_from',
            'valid_until',
            'synced_at',
            'orphaned_at',
            'created_at',
            'updated_at',
        ];

        foreach ($payload as $attributes) {
            if (! is_array($attributes)
                || array_diff($required, array_keys($attributes)) !== []) {
                return false;
            }

            foreach ($attributes as $attribute => $value) {
                if (! is_string($attribute)
                    || (! is_scalar($value) && $value !== null)) {
                    return false;
                }
            }

            if (! is_string($attributes['id'])
                || ! is_string($attributes['namespace'])
                || ! is_string($attributes['scope'])
                || ! is_string($attributes['key'])
                || ! is_string($attributes['type'])
                || ! is_string($attributes['definition_hash'])
                || (! is_string($attributes['value']) && $attributes['value'] !== null)
                || (! is_string($attributes['fallback']) && $attributes['fallback'] !== null)
                || (! is_string($attributes['metadata']) && $attributes['metadata'] !== null)
                || ! in_array(
                    $attributes['has_override'],
                    [false, true, 0, 1, '0', '1'],
                    true,
                )
                || (is_int($attributes['revision']) && $attributes['revision'] < 1)
                || (! is_int($attributes['revision'])
                    && (! is_string($attributes['revision'])
                        || preg_match('/^[1-9]\d*$/', $attributes['revision']) !== 1))) {
                return false;
            }

            foreach ([
                'valid_from',
                'valid_until',
                'synced_at',
                'orphaned_at',
                'created_at',
                'updated_at',
            ] as $timestamp) {
                if (! is_string($attributes[$timestamp])
                    && $attributes[$timestamp] !== null) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param list<array<string, bool|float|int|string|null>> $payload */
    private function matchesDefinition(array $payload, Definition $definition): bool
    {
        return $payload === [] || (count($payload) === 1
            && $payload[0]['namespace'] === $definition->namespace
            && $payload[0]['scope'] === $definition->scope
            && $payload[0]['key'] === $definition->key);
    }

    /** Rehash definitions only when their immutable object set changes. */
    private function definitionHash(): string
    {
        $definitions = $this->definitions->all();
        if ($this->definitionSet !== $definitions) {
            $hashes = array_map(static fn (Definition $definition): string => $definition->hash(), $definitions);
            sort($hashes);
            $this->definitionFingerprint = hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR));
            $this->definitionSet = $definitions;
        }

        return $this->definitionFingerprint;
    }

    /**
     * Return the optional validated cache store.
     */
    private function store(): ?string
    {
        $store = config('nvl-settings.cache.store');

        return is_string($store) && $store !== '' ? $store : null;
    }

    /**
     * Return the validated settings cache key.
     */
    private function key(): string
    {
        $key = config('nvl-settings.cache.key', 'nvl:settings:v2');

        return is_string($key) && $key !== '' ? $key : 'nvl:settings:v2';
    }

    /**
     * Build one deterministic cache key without consulting ambient context.
     *
     * @param  string  $definitionHash  Fingerprint of the current immutable definition set.
     */
    private function makeIdentity(Setting $setting, string $definitionHash): SettingCacheIdentity
    {
        $connection = $setting->getConnection();

        return new SettingCacheIdentity($this->store(), implode(':', [
            $this->key(),
            hash('sha256', json_encode([
                $setting::class,
                $connection->getName(),
                $connection->getDriverName(),
                $connection->getConfig('host'),
                $connection->getConfig('port'),
                $connection->getConfig('username'),
                $connection->getDatabaseName(),
                $connection->getConfig('search_path'),
                $connection->getConfig('schema'),
                $connection->getTablePrefix().$setting->getTable(),
                $definitionHash,
            ], JSON_THROW_ON_ERROR)),
        ]));
    }
}
