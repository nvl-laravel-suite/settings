<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Nvl\Settings\Contracts\SettingsAuditContextProvider;
use Nvl\Settings\Contracts\SettingsAuthorization;
use Nvl\Settings\Enums\SettingAbility;
use Nvl\Settings\Enums\SettingPruneStrategy;
use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Events\SettingChanged;
use Nvl\Settings\Exceptions\DuplicateSettingException;
use Nvl\Settings\Exceptions\InvalidDefinitionException;
use Nvl\Settings\Exceptions\SettingWriteRejectedException;
use Nvl\Settings\Exceptions\StaleSettingVersionException;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;
use Nvl\Settings\Support\SettingAuditContext;
use Nvl\Settings\Support\SettingRecord;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Events\DomainEventDispatcher;

/**
 * Owns authorized setting mutations and definition reconciliation.
 *
 * This service owns the transaction because definition alignment, override validation,
 * pruning, and cache invalidation form one reusable atomic write boundary.
 *
 * @api
 *
 * @phpstan-import-type Resolved from SettingRecord
 */
final readonly class SettingWriter
{
    public const int MAX_BATCH_SIZE = 500;

    /**
     * Create the stable settings synchronization boundary.
     */
    public function __construct(
        private DatabaseManager $database,
        private SettingValueValidator $values,
        private SettingCache $cache,
        private SettingCreator $creator,
        private DefinitionRepository $definitions,
        private SettingsAuthorization $authorization,
        private SettingsAuditContextProvider $auditContext,
        private DomainEventDispatcher $domainEvents,
        private SettingsActorResolver $actors,
    ) {}

    /**
     * Persist one typed override with optimistic concurrency. Existing rows require an exact revision.
     * Options accept only valid_from and valid_until; omission preserves an existing window and null clears it.
     *
     * @param  array{valid_from?: DateTimeInterface|string|null, valid_until?: DateTimeInterface|string|null}  $options
     * @return Resolved
     */
    public function set(
        string $key,
        mixed $value,
        Authenticatable|SystemActor $actor,
        ?int $expectedRevision = null,
        array $options = [],
    ): array {
        return $this->setValue($key, $value, $actor, $expectedRevision, $options);
    }

    /**
     * Persist up to 500 typed overrides atomically with per-key optimistic concurrency and sorted row locks.
     * Validates every key upfront and aggregates errors under each full setting key.
     * An optional cross-field callback runs inside the locked write boundary before persistence.
     *
     * @param  array<string, array{value: mixed, expected_revision?: int|null, valid_from?: DateTimeInterface|string|null, valid_until?: DateTimeInterface|string|null}>  $mutations
     * @param  (Closure(array<string, mixed>, array<string, Definition>): (array<string, list<string>|string>|null|void))|null  $validate
     * @return array<string, Resolved>
     */
    public function setMany(
        array $mutations,
        Authenticatable|SystemActor $actor,
        ?Closure $validate = null,
    ): array {
        if (count($mutations) > self::MAX_BATCH_SIZE) {
            throw new InvalidArgumentException('At most 500 setting mutations may be supplied.');
        }

        $actor = $this->actors->resolve($actor);

        if ($mutations === []) {
            return [];
        }

        $callerOrder = array_keys($mutations);

        foreach ($callerOrder as $key) {
            $this->authorization->authorize($actor, SettingAbility::Set, $key);
        }

        $prepared = [];
        $definitions = [];
        $validationErrors = [];

        foreach ($mutations as $key => $entry) {
            if (array_diff(array_keys($entry), ['value', 'expected_revision', 'valid_from', 'valid_until']) !== []) {
                throw new InvalidArgumentException('Unknown setting mutation option.');
            }

            $expectedRevision = $entry['expected_revision'] ?? null;
            if ($expectedRevision !== null && $expectedRevision < 0) {
                throw new InvalidArgumentException('Expected revision must be nonnegative.');
            }

            $prepared[$key] = [
                'value' => $entry['value'],
                'expected_revision' => $expectedRevision,
                'has_valid_from' => array_key_exists('valid_from', $entry),
                'raw_valid_from' => $entry['valid_from'] ?? null,
                'has_valid_until' => array_key_exists('valid_until', $entry),
                'raw_valid_until' => $entry['valid_until'] ?? null,
            ];
        }

        foreach ($callerOrder as $key) {
            $definitions[$key] = $this->definitions->get($key);
        }

        /** @var array<string, array{value: mixed, expected_revision: ?int, has_valid_from: bool, valid_from: ?CarbonImmutable, has_valid_until: bool, valid_until: ?CarbonImmutable}> $validated */
        $validated = [];

        foreach ($callerOrder as $key) {
            $definition = $definitions[$key];
            $item = $prepared[$key];
            $keyErrors = [];

            try {
                $this->values->validate($definition, $item['value'], $key);
            } catch (ValidationException $exception) {
                $keyErrors = [...$keyErrors, ...$this->flattenValidationMessages($exception)];
            }

            $providedFrom = null;
            if ($item['has_valid_from']) {
                try {
                    $providedFrom = $this->parseValidity('valid_from', $item['raw_valid_from']);
                } catch (ValidationException $exception) {
                    $keyErrors = [...$keyErrors, ...$this->flattenValidationMessages($exception)];
                }
            }

            $providedUntil = null;
            if ($item['has_valid_until']) {
                try {
                    $providedUntil = $this->parseValidity('valid_until', $item['raw_valid_until']);
                } catch (ValidationException $exception) {
                    $keyErrors = [...$keyErrors, ...$this->flattenValidationMessages($exception)];
                }
            }

            if ($definition->overrides !== null && ($providedFrom !== null || $providedUntil !== null)) {
                $keyErrors[] = 'Configuration overrides cannot use scheduled validity windows.';
            }

            if ($keyErrors !== []) {
                $validationErrors[$key] = $keyErrors;

                continue;
            }

            $validated[$key] = [
                'value' => $item['value'],
                'expected_revision' => $item['expected_revision'],
                'has_valid_from' => $item['has_valid_from'],
                'valid_from' => $providedFrom,
                'has_valid_until' => $item['has_valid_until'],
                'valid_until' => $providedUntil,
            ];
        }

        if ($validationErrors !== []) {
            throw ValidationException::withMessages($validationErrors);
        }

        $sortedKeys = $this->sortKeysForLocking($callerOrder, $definitions);
        $connection = $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName());

        /** @var array<string, Setting> $saved */
        $saved = $connection->transaction(function () use (
            $actor,
            $connection,
            $definitions,
            $sortedKeys,
            $validate,
            $validated,
        ): array {
            /** @var array<string, array{setting: ?Setting, valid_from: ?CarbonInterface, valid_until: ?CarbonInterface}> $locked */
            $locked = [];
            $windowErrors = [];
            $proposedValues = [];

            foreach ($sortedKeys as $key) {
                $definition = $definitions[$key];
                $item = $validated[$key];
                $setting = $this->identityQuery($definition)->lockForUpdate()->first();

                $validFrom = $item['has_valid_from'] ? $item['valid_from'] : $setting?->valid_from;
                $validUntil = $item['has_valid_until'] ? $item['valid_until'] : $setting?->valid_until;
                if ($definition->overrides !== null) {
                    $validFrom = null;
                    $validUntil = null;
                }

                try {
                    $this->validateWindow($validFrom, $validUntil);
                } catch (ValidationException $exception) {
                    $windowErrors[$key] = $this->flattenValidationMessages($exception);
                }

                $locked[$key] = [
                    'setting' => $setting,
                    'valid_from' => $validFrom,
                    'valid_until' => $validUntil,
                ];
                $proposedValues[$key] = $definition->type->deserialize($definition->type->serialize($item['value']));
            }

            if ($windowErrors !== []) {
                throw ValidationException::withMessages($windowErrors);
            }

            foreach ($sortedKeys as $key) {
                $setting = $locked[$key]['setting'];
                $expectedRevision = $validated[$key]['expected_revision'];

                if (! $setting instanceof Setting) {
                    if ($expectedRevision !== null && $expectedRevision !== 0) {
                        throw StaleSettingVersionException::forKey($key);
                    }
                } elseif ($expectedRevision === null || $setting->revision !== $expectedRevision) {
                    throw StaleSettingVersionException::forKey($key);
                }
            }

            if ($validate !== null) {
                $crossErrors = $validate($proposedValues, $definitions);
                if (is_array($crossErrors) && $crossErrors !== []) {
                    $normalized = [];
                    foreach ($crossErrors as $errorKey => $messages) {
                        $normalized[$errorKey] = is_array($messages)
                            ? $messages
                            : [$messages];
                    }

                    throw ValidationException::withMessages($normalized);
                }
            }

            $persisted = [];
            $changed = [];

            foreach ($sortedKeys as $key) {
                $definition = $definitions[$key];
                $item = $validated[$key];
                $state = $locked[$key];
                $result = $this->persistSetting(
                    $definition,
                    $key,
                    $item['value'],
                    $item['expected_revision'],
                    $state['setting'],
                    $state['valid_from'],
                    $state['valid_until'],
                );
                $persisted[$key] = $result['setting'];
                if ($result['changed']) {
                    $changed[] = $result['setting'];
                }
            }

            if ($changed !== []) {
                $this->cache->flushAfterCommit();
                foreach ($changed as $setting) {
                    $this->publishChange($setting, 'set', $actor, $connection);
                }
            }

            return $persisted;
        });

        $results = [];
        foreach ($callerOrder as $key) {
            $results[$key] = SettingRecord::resolved($definitions[$key], $saved[$key]);
        }

        return $results;
    }

    /**
     * Clear up to 500 overrides atomically with per-key optimistic concurrency and sorted row locks.
     *
     * @param  array<string, int>  $expectedRevisions  Map of full setting key => positive expected revision.
     * @return array<string, Resolved>
     */
    public function resetMany(
        array $expectedRevisions,
        Authenticatable|SystemActor $actor,
    ): array {
        if (count($expectedRevisions) > self::MAX_BATCH_SIZE) {
            throw new InvalidArgumentException('At most 500 setting resets may be supplied.');
        }

        $actor = $this->actors->resolve($actor);

        if ($expectedRevisions === []) {
            return [];
        }

        $callerOrder = array_keys($expectedRevisions);

        foreach ($callerOrder as $key) {
            $this->authorization->authorize($actor, SettingAbility::Reset, $key);
        }

        $revisions = [];

        foreach ($expectedRevisions as $key => $expectedRevision) {
            if ($expectedRevision < 1) {
                throw new InvalidArgumentException('Expected revision must be positive.');
            }
            $revisions[$key] = $expectedRevision;
        }

        $definitions = [];
        foreach ($callerOrder as $key) {
            $definitions[$key] = $this->definitions->get($key);
        }

        $sortedKeys = $this->sortKeysForLocking($callerOrder, $definitions);
        $connection = $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName());

        /** @var array<string, Setting> $saved */
        $saved = $connection->transaction(function () use (
            $actor,
            $connection,
            $definitions,
            $revisions,
            $sortedKeys,
        ): array {
            $locked = [];

            foreach ($sortedKeys as $key) {
                $setting = $this->identityQuery($definitions[$key])->lockForUpdate()->firstOrFail();
                if ($setting->revision !== $revisions[$key]) {
                    throw StaleSettingVersionException::forKey($key);
                }
                $locked[$key] = $setting;
            }

            $persisted = [];
            $changed = [];

            foreach ($sortedKeys as $key) {
                $definition = $definitions[$key];
                $setting = $locked[$key];

                if (! $setting->isCustomised()) {
                    $persisted[$key] = $setting;

                    continue;
                }

                $definitionChanged = $setting->definition_hash !== $definition->hash();
                $setting->fill([
                    'type' => $definition->type,
                    'value' => null,
                    'has_override' => false,
                    'fallback' => $definition->default,
                    'definition_hash' => $definition->hash(),
                    'orphaned_at' => null,
                    'valid_from' => null,
                    'valid_until' => null,
                ]);
                if ($definitionChanged) {
                    $setting->metadata = $definition->metadata;
                }
                if (! $setting->save()) {
                    throw SettingWriteRejectedException::forKey($key);
                }
                $setting->refresh();
                $persisted[$key] = $setting;
                $changed[] = $setting;
            }

            if ($changed !== []) {
                $this->cache->flushAfterCommit();
                foreach ($changed as $setting) {
                    $this->publishChange($setting, 'reset', $actor, $connection);
                }
            }

            return $persisted;
        });

        $results = [];
        foreach ($callerOrder as $key) {
            $results[$key] = SettingRecord::resolved($definitions[$key], $saved[$key]);
        }

        return $results;
    }

    /**
     * Preserve a verified legacy source identity on the first write, or reuse its exact staged row.
     *
     * @internal
     *
     * @param  array{id:string,created_at:?string,updated_at:?string}  $source
     */
    public function stageLegacyOverride(string $key, mixed $value, Authenticatable|SystemActor $actor, int $expectedRevision, array $source, ?DateTimeInterface $validFrom): void
    {
        $this->setValue($key, $value, $actor, $expectedRevision, ['valid_from' => $validFrom], $source);
    }

    /**
     * @param  array{valid_from?: DateTimeInterface|string|null, valid_until?: DateTimeInterface|string|null}  $options
     * @param  array{id:string,created_at:?string,updated_at:?string}|null  $source
     * @return Resolved
     */
    private function setValue(string $key, mixed $value, Authenticatable|SystemActor $actor, ?int $expectedRevision, array $options, ?array $source = null): array
    {
        $actor = $this->actors->resolve($actor);
        $this->authorization->authorize($actor, SettingAbility::Set, $key);
        if (array_diff(array_keys($options), ['valid_from', 'valid_until']) !== []) {
            throw new InvalidArgumentException('Unknown setting mutation option.');
        }
        if ($expectedRevision !== null && $expectedRevision < 0) {
            throw new InvalidArgumentException('Expected revision must be nonnegative.');
        }
        $definition = $this->definitions->get($key);
        $this->values->validate($definition, $value);
        $providedFrom = array_key_exists('valid_from', $options)
            ? $this->parseValidity('valid_from', $options['valid_from']) : null;
        $providedUntil = array_key_exists('valid_until', $options)
            ? $this->parseValidity('valid_until', $options['valid_until']) : null;
        if ($definition->overrides !== null && ($providedFrom !== null || $providedUntil !== null)) {
            throw ValidationException::withMessages(['valid_from' => ['Configuration overrides cannot use scheduled validity windows.']]);
        }

        $connection = $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName());
        $setting = $connection->transaction(function () use (
            $actor, $connection, $definition, $expectedRevision, $key, $options, $providedFrom, $providedUntil, $value, $source,
        ): Setting {
            $setting = $this->identityQuery($definition)->lockForUpdate()->first();
            $validFrom = array_key_exists('valid_from', $options) ? $providedFrom : $setting?->valid_from;
            $validUntil = array_key_exists('valid_until', $options) ? $providedUntil : $setting?->valid_until;
            if ($definition->overrides !== null) {
                $validFrom = null;
                $validUntil = null;
            }
            $this->validateWindow($validFrom, $validUntil);

            if ($source !== null && $setting instanceof Setting) {
                if (($expectedRevision !== 0 && $expectedRevision !== $setting->revision)
                    || $setting->getKey() !== $source['id']
                    || $setting->getRawOriginal('created_at') !== $source['created_at']
                    || $setting->getRawOriginal('updated_at') !== $source['updated_at']
                    || ! $setting->has_override
                    || $setting->definition_hash !== $definition->hash()
                    || $definition->type->serialize($setting->value) !== $definition->type->serialize($value)
                    || $setting->valid_from?->format('Y-m-d H:i:s') !== $validFrom?->format('Y-m-d H:i:s')
                    || $setting->valid_until !== null) {
                    throw StaleSettingVersionException::forKey($key);
                }

                return $setting;
            }

            $result = $this->persistSetting(
                $definition,
                $key,
                $value,
                $expectedRevision,
                $setting,
                $validFrom,
                $validUntil,
                $source,
            );
            if ($result['changed']) {
                $this->cache->flushAfterCommit();
                $this->publishChange($result['setting'], 'set', $actor, $connection);
            }

            return $result['setting'];
        });

        return SettingRecord::resolved($definition, $setting);
    }

    /**
     * Insert or update one already-locked setting row inside an active transaction.
     *
     * @param  array{id:string,created_at:?string,updated_at:?string}|null  $source
     * @return array{setting: Setting, changed: bool}
     */
    private function persistSetting(
        Definition $definition,
        string $key,
        mixed $value,
        ?int $expectedRevision,
        ?Setting $setting,
        ?CarbonInterface $validFrom,
        ?CarbonInterface $validUntil,
        ?array $source = null,
    ): array {
        $created = false;

        if (! $setting instanceof Setting) {
            if ($expectedRevision !== null && $expectedRevision !== 0) {
                throw StaleSettingVersionException::forKey($key);
            }
            $this->assertUnambiguousIdentity($definition, $key);
            $now = now();
            $inserted = $this->creator->insert([
                'id' => $source['id'] ?? (string) Str::uuid(),
                'namespace' => $definition->namespace,
                'scope' => $definition->scope,
                'key' => $definition->key,
                'type' => $definition->type->value,
                'value' => $definition->type->serialize($value),
                'has_override' => true,
                'fallback' => $definition->type->serialize($definition->default),
                'metadata' => json_encode($definition->metadata, JSON_THROW_ON_ERROR),
                'definition_hash' => $definition->hash(),
                'revision' => 1,
                'valid_from' => $validFrom?->format('Y-m-d H:i:s'),
                'valid_until' => $validUntil?->format('Y-m-d H:i:s'),
                'synced_at' => $now,
                'orphaned_at' => null,
                'created_at' => $source === null ? $now : $source['created_at'],
                'updated_at' => $source === null ? $now : $source['updated_at'],
            ]);
            if ($inserted === 0 && $source !== null) {
                throw StaleSettingVersionException::forKey($key);
            }
            $setting = $this->identityQuery($definition)->lockForUpdate()->firstOrFail();
            if ($inserted === 0 && $expectedRevision === 0) {
                throw StaleSettingVersionException::forKey($key);
            }
            $created = $inserted === 1;
        }
        if (! $created && ($expectedRevision === null || $setting->revision !== $expectedRevision)) {
            throw StaleSettingVersionException::forKey($key);
        }
        if (! $created) {
            // JSON storage may reorder metadata keys, so only a changed definition rewrites them.
            $definitionChanged = $setting->definition_hash !== $definition->hash();
            $setting->fill([
                'type' => $definition->type,
                'value' => $value,
                'has_override' => true,
                'fallback' => $definition->default,
                'definition_hash' => $definition->hash(),
                'orphaned_at' => null,
                'valid_from' => $validFrom,
                'valid_until' => $validUntil,
            ]);
            if ($definitionChanged) {
                $setting->metadata = $definition->metadata;
            }
            if ($setting->isDirty()) {
                $setting->synced_at = now();
                if (! $setting->save()) {
                    throw SettingWriteRejectedException::forKey($key);
                }
                $setting->refresh();
            }
        }

        return [
            'setting' => $setting,
            'changed' => $created || $setting->wasChanged(),
        ];
    }

    /**
     * Order setting keys canonically by unique index tuple (namespace, scope, key) for deadlock-free locking.
     *
     * @param  list<string>  $keys
     * @param  array<string, Definition>  $definitions
     * @return list<string>
     */
    private function sortKeysForLocking(array $keys, array $definitions): array
    {
        usort($keys, static fn (string $left, string $right): int => [
            $definitions[$left]->namespace,
            $definitions[$left]->scope,
            $definitions[$left]->key,
        ] <=> [
            $definitions[$right]->namespace,
            $definitions[$right]->scope,
            $definitions[$right]->key,
        ]);

        return $keys;
    }

    /**
     * Flatten every string message from a validation exception.
     *
     * @return list<string>
     */
    private function flattenValidationMessages(ValidationException $exception): array
    {
        $messages = [];

        foreach ($exception->errors() as $fieldMessages) {
            if (! is_array($fieldMessages)) {
                continue;
            }

            foreach ($fieldMessages as $message) {
                if (is_string($message)) {
                    $messages[] = $message;
                }
            }
        }

        return $messages !== [] ? $messages : [$exception->getMessage()];
    }

    /**
     * Clear an override only at its exact revision and return its resolved fallback metadata.
     * The row takes the current definition's type, fallback, hash and metadata, because definition
     * synchronization reconciles only the partition it runs in.
     *
     * @return Resolved
     */
    public function reset(string $key, Authenticatable|SystemActor $actor, int $expectedRevision): array
    {
        $actor = $this->actors->resolve($actor);
        $this->authorization->authorize($actor, SettingAbility::Reset, $key);
        if ($expectedRevision < 1) {
            throw new InvalidArgumentException('Expected revision must be positive.');
        }
        $definition = $this->definitions->get($key);
        $connection = $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName());
        $setting = $connection->transaction(function () use ($actor, $connection, $definition, $expectedRevision, $key): Setting {
            $setting = $this->identityQuery($definition)->lockForUpdate()->firstOrFail();
            if ($setting->revision !== $expectedRevision) {
                throw StaleSettingVersionException::forKey($key);
            }
            if (! $setting->isCustomised()) {
                return $setting;
            }
            $definitionChanged = $setting->definition_hash !== $definition->hash();
            $setting->fill([
                'type' => $definition->type,
                'value' => null,
                'has_override' => false,
                'fallback' => $definition->default,
                'definition_hash' => $definition->hash(),
                'orphaned_at' => null,
                'valid_from' => null,
                'valid_until' => null,
            ]);
            if ($definitionChanged) {
                $setting->metadata = $definition->metadata;
            }
            if (! $setting->save()) {
                throw SettingWriteRejectedException::forKey($key);
            }
            $setting->refresh();
            $this->cache->flushAfterCommit();
            $this->publishChange($setting, 'reset', $actor, $connection);

            return $setting;
        });

        return SettingRecord::resolved($definition, $setting);
    }

    /**
     * Reconcile source definitions as an explicit deployment operation, preserving valid overrides by default.
     * No arbitrary value or actor input is accepted by this infrastructure operation.
     * Delete pruning refuses to remove stored overrides when discovery found no definitions at all,
     * unless $force confirms that the empty definition set is intended.
     *
     * @return array{synchronized: int, orphans: int, failures: list<string>}
     */
    public function sync(
        ?string $provider = null,
        SettingPruneStrategy $prune = SettingPruneStrategy::Orphan,
        bool $dryRun = false,
        bool $force = false,
    ): array {
        if ($provider !== null && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $provider) !== 1) {
            throw new InvalidArgumentException('The provider namespace is invalid.');
        }
        $this->definitions->refresh();
        $definitions = array_filter($this->definitions->all(),
            static fn (Definition $definition): bool => $provider === null || $definition->namespace === $provider);

        return $dryRun
            ? $this->preview($definitions, $provider, $prune, $force)
            : $this->synchronize($definitions, $provider, $prune, $force);
    }

    /**
     * Report the current synchronization delta without mutating storage.
     *
     * @param  array<string, Definition>  $definitions
     * @return array{synchronized: int, orphans: int, failures: list<string>}
     */
    private function preview(
        array $definitions,
        ?string $provider,
        SettingPruneStrategy $prune,
        bool $force,
    ): array {
        $existing = $this->settingsByFullKey($this->existingQuery($provider)->get(), $definitions);
        $orphaned = $prune === SettingPruneStrategy::Ignore
            ? $existing->take(0)
            : $existing->reject(static fn (Setting $setting): bool => isset($definitions[$setting->fullKey()]));
        $failures = $this->storedValueFailures($definitions, $existing);
        $refusal = $this->emptyDiscoveryDeletionRefusal($orphaned, $prune, $force);
        if ($refusal !== null) {
            $failures[] = $refusal;
        }

        return ['synchronized' => count($definitions), 'orphans' => $orphaned->count(), 'failures' => $failures];
    }

    /**
     * Synchronize definitions and prune removed records atomically.
     *
     * @param  array<string, Definition>  $definitions
     * @return array{synchronized: int, orphans: int, failures: list<string>}
     *
     * @throws ValidationException
     */
    private function synchronize(
        array $definitions,
        ?string $provider,
        SettingPruneStrategy $prune,
        bool $force,
    ): array {
        $connection = $this->database->connection((SettingModelRegistry::newInstance())->getConnectionName());

        return $connection->transaction(function () use (
            $definitions,
            $provider,
            $prune,
            $force,
        ): array {
            $now = now();
            $existing = $this->settingsByFullKey($this->existingQuery($provider)->lockForUpdate()->get(), $definitions);
            $refusal = $this->emptyDiscoveryDeletionRefusal(
                $existing->reject(static fn (Setting $setting): bool => isset($definitions[$setting->fullKey()])),
                $prune,
                $force,
            );
            if ($refusal !== null) {
                throw new InvalidDefinitionException($refusal);
            }

            foreach ($definitions as $fullKey => $definition) {
                $setting = $existing->get($fullKey);

                if (! $setting instanceof Setting) {
                    $this->creator->insert([
                        'id' => (string) Str::uuid(),
                        'namespace' => $definition->namespace,
                        'scope' => $definition->scope,
                        'key' => $definition->key,
                        'type' => $definition->type->value,
                        'value' => null,
                        'has_override' => false,
                        'fallback' => $definition->type->serialize($definition->default),
                        'metadata' => json_encode($definition->metadata, JSON_THROW_ON_ERROR),
                        'definition_hash' => $definition->hash(),
                        'revision' => 1,
                        'valid_from' => null,
                        'valid_until' => null,
                        'synced_at' => $now,
                        'orphaned_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $setting = $this->identityQuery($definition)
                        ->lockForUpdate()
                        ->firstOrFail();
                }

                $rawValue = $setting->getRawOriginal('value');

                if (! is_string($rawValue) && $rawValue !== null) {
                    throw ValidationException::withMessages([
                        'value' => ["Stored value for [{$fullKey}] must be a string or null."],
                    ]);
                }

                $canonicalValue = $rawValue;

                if ($setting->has_override) {
                    try {
                        $canonicalValue = $this->values->validateStored(
                            $definition,
                            $rawValue,
                        );
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            'value' => [
                                "Stored override for [{$fullKey}] is invalid for "
                                ."[{$definition->type->value}]: "
                                .$this->firstValidationError($exception),
                            ],
                        ]);
                    }
                }

                $serializedFallback = $definition->type->serialize($definition->default);
                $definitionHash = $definition->hash();
                $definitionChanged = $setting->definition_hash !== $definitionHash;
                $restored = $setting->orphaned_at !== null;
                $revision = $setting->revision;

                if ($definitionChanged || $restored) {
                    $revision++;
                }

                $setting->setRawAttributes([...$setting->getAttributes(), ...[
                    'type' => $definition->type->value,
                    'value' => $canonicalValue,
                    'has_override' => $setting->has_override,
                    'fallback' => $serializedFallback,
                    'metadata' => json_encode($definition->metadata, JSON_THROW_ON_ERROR),
                    'definition_hash' => $definitionHash,
                    'revision' => $revision,
                    'valid_from' => $setting->getRawOriginal('valid_from'),
                    'valid_until' => $setting->getRawOriginal('valid_until'),
                    'synced_at' => $now,
                    'orphaned_at' => null,
                    'updated_at' => $now,
                ]]);
                $setting->saveQuietly();
            }

            $orphaned = $prune === SettingPruneStrategy::Ignore
                ? $existing->take(0)
                : $existing->reject(
                    static fn (Setting $setting): bool => isset($definitions[$setting->fullKey()]),
                );
            $this->applyPrune($orphaned, $prune, $now);
            $this->cache->flushAfterCommit();

            return ['synchronized' => count($definitions), 'orphans' => $orphaned->count(), 'failures' => []];
        });
    }

    /**
     * Return failures for stored overrides against current definitions.
     *
     * @param  array<string, Definition>  $definitions
     * @param  Collection<string, Setting>  $existing
     * @return list<string>
     */
    private function storedValueFailures(
        array $definitions,
        Collection $existing,
    ): array {
        $failures = [];

        foreach ($definitions as $fullKey => $definition) {
            $setting = $existing->get($fullKey);

            if (! $setting instanceof Setting || ! $setting->has_override) {
                continue;
            }

            $rawValue = $setting->getRawOriginal('value');

            try {
                if (! is_string($rawValue) && $rawValue !== null) {
                    throw ValidationException::withMessages([
                        'value' => ['Stored values must be strings or null.'],
                    ]);
                }

                $this->values->validateStored($definition, $rawValue);
            } catch (ValidationException $exception) {
                $failures[] = "Stored override for [{$fullKey}] is invalid for "
                    ."[{$definition->type->value}]: "
                    .$this->firstValidationError($exception);
            }
        }

        return $failures;
    }

    /**
     * Apply the configured behavior to definitions removed from source.
     *
     * @param  Collection<string, Setting>  $orphaned
     */
    private function applyPrune(
        Collection $orphaned,
        SettingPruneStrategy $prune,
        CarbonInterface $now,
    ): void {
        if ($prune === SettingPruneStrategy::Ignore || $orphaned->isEmpty()) {
            return;
        }

        if ($prune === SettingPruneStrategy::Delete) {
            foreach ($orphaned as $setting) {
                if ($setting->delete() !== true) {
                    throw SettingWriteRejectedException::forKey($setting->fullKey());
                }
            }

            return;
        }

        foreach ($orphaned as $setting) {
            if ($setting->orphaned_at !== null) {
                continue;
            }

            if (! $setting->forceFill([
                'orphaned_at' => $now,
                'revision' => $setting->revision + 1,
                'updated_at' => $now,
            ])->save()) {
                throw SettingWriteRejectedException::forKey($setting->fullKey());
            }
        }
    }

    /**
     * Explain why delete pruning must stop when discovery found nothing while stored overrides would be removed.
     *
     * @param  Collection<string, Setting>  $orphaned
     */
    private function emptyDiscoveryDeletionRefusal(
        Collection $orphaned,
        SettingPruneStrategy $prune,
        bool $force,
    ): ?string {
        if ($force || $prune !== SettingPruneStrategy::Delete || ! $this->definitions->discoveredNoDefinitions()) {
            return null;
        }

        $overrides = $orphaned->filter(static fn (Setting $setting): bool => $setting->has_override)->count();

        return $overrides === 0 ? null : "Settings discovery found no definitions; refusing to delete {$overrides} stored overrides. "
            .'Check nvl-settings.discovery.paths, or force the prune if every definition was removed intentionally.';
    }

    private function parseValidity(string $attribute, DateTimeInterface|string|null $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        try {
            $parsed = $value instanceof DateTimeInterface
                ? CarbonImmutable::instance($value)
                : SettingType::DateTime->deserialize($value);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$attribute => [$exception->getMessage()]]);
        }
        if (! $parsed instanceof CarbonImmutable || $parsed->format('u') !== '000000') {
            throw ValidationException::withMessages([$attribute => ['Validity timestamps require whole-second precision.']]);
        }

        return $parsed->setTimezone('UTC');
    }

    private function validateWindow(?CarbonInterface $validFrom, ?CarbonInterface $validUntil): void
    {
        if ($validFrom !== null && $validUntil !== null && ! $validUntil->isAfter($validFrom)) {
            throw ValidationException::withMessages(['valid_until' => ['The validity end must be after the validity start.']]);
        }
    }

    private function publishChange(Setting $setting, string $operation, Authenticatable|SystemActor $actor, Connection $connection): void
    {
        $this->domainEvents->dispatch(new SettingChanged(
            $setting->id,
            $setting->fullKey(),
            $setting->revision,
            $operation,
            SettingAuditContext::fromActor($actor, $this->auditContext->metadata()),
        ), $connection);
    }

    /**
     * Build the provider-bounded existing-record query.
     *
     * @return Builder<Setting>
     */
    private function existingQuery(?string $provider): Builder
    {
        return SettingModelRegistry::query()->when(
            $provider !== null,
            static fn (Builder $query): Builder => $query->where('namespace', $provider),
        );
    }

    /**
     * Build the exact identity query for one definition.
     *
     * @return Builder<Setting>
     */
    private function identityQuery(Definition $definition): Builder
    {
        return SettingModelRegistry::query()->where([
            'namespace' => $definition->namespace,
            'scope' => $definition->scope,
            'key' => $definition->key,
        ]);
    }

    private function assertUnambiguousIdentity(Definition $definition, string $key): void
    {
        $parts = $definition->scope === '' ? explode('.', $definition->key, 2) : ['', $definition->scope.'.'.$definition->key];
        if (count($parts) === 2 && SettingModelRegistry::query()->where([
            'namespace' => $definition->namespace, 'scope' => $parts[0], 'key' => $parts[1],
        ])->exists()) {
            throw new DuplicateSettingException("Setting [{$key}] conflicts with a stored setting under a different scope.");
        }
    }

    /**
     * @param  Collection<int, Setting>  $rows
     * @param  array<string,Definition>  $definitions
     * @return Collection<string,Setting>
     */
    private function settingsByFullKey(Collection $rows, array $definitions): Collection
    {
        $existing = $rows->keyBy(static fn (Setting $setting): string => $setting->fullKey());
        if ($rows->count() !== $existing->count()) {
            throw new DuplicateSettingException('Multiple stored setting identities resolve to the same full key.');
        }
        foreach ($existing as $key => $setting) {
            $definition = $definitions[$key] ?? null;
            if ($definition !== null && ($setting->scope !== $definition->scope || $setting->key !== $definition->key)) {
                throw new DuplicateSettingException("Setting [{$key}] conflicts with a stored setting under a different scope.");
            }
        }

        return $existing;
    }

    /**
     * Return the first string validation error.
     */
    private function firstValidationError(ValidationException $exception): string
    {
        foreach ($exception->errors() as $messages) {
            if (! is_array($messages)) {
                continue;
            }

            foreach ($messages as $message) {
                if (is_string($message)) {
                    return $message;
                }
            }
        }

        return $exception->getMessage();
    }
}
