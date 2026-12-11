<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Nvl\Settings\Enums\SettingFallbackPolicy;
use Nvl\Settings\Exceptions\UnknownSettingException;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;
use Nvl\Settings\Support\SettingRecord;
use UnexpectedValueException;

/**
 * Opt-in runtime lookup with host configuration fallbacks.
 *
 * @api
 *
 * @phpstan-import-type Resolved from SettingRecord
 */
final readonly class EffectiveValueResolver
{
    public const int MAX_KEYS = 500;

    public function __construct(
        private DefinitionRepository $definitions,
        private SettingCache $cache,
        private Repository $config,
    ) {}

    /** Read an active override, then config, then the fallback selected by the caller. */
    public function get(string $key, mixed $default = null, SettingFallbackPolicy $policy = SettingFallbackPolicy::CallerDefault): mixed
    {
        try {
            $definition = $this->definitions->get($key);
        } catch (UnknownSettingException) {
            return $this->config->get($key, $default);
        }

        $record = $this->cache->record($key);

        return $this->resolveValue($definition, $record, $key, $default, $policy)['value'];
    }

    /**
     * Read up to 500 effective runtime values keyed by setting key.
     *
     * @param  array<array-key, mixed>  $keys  Must be a list of at most 500 strings.
     * @return array<string, mixed>
     */
    public function getMany(
        array $keys,
        mixed $default = null,
        SettingFallbackPolicy $policy = SettingFallbackPolicy::CallerDefault,
    ): array {
        $keys = $this->validateKeyList($keys);
        if ($keys === []) {
            return [];
        }

        /** @var array<string, Definition> $defined */
        $defined = [];
        foreach ($keys as $key) {
            try {
                $defined[$key] = $this->definitions->get($key);
            } catch (UnknownSettingException) {
                // Unknown keys fall back to configuration lookup below.
            }
        }

        $records = $this->cache->recordsFor($defined);
        $values = [];

        foreach ($keys as $key) {
            if (! isset($defined[$key])) {
                $values[$key] = $this->config->get($key, $default);

                continue;
            }

            $values[$key] = $this->resolveValue(
                $defined[$key],
                $records[$key] ?? null,
                $key,
                $default,
                $policy,
            )['value'];
        }

        return $values;
    }

    /**
     * Inspect one defined setting's effective runtime value along with its exact source and revision metadata.
     *
     * @return Resolved
     */
    public function inspect(
        string $key,
        SettingFallbackPolicy $policy = SettingFallbackPolicy::DefinitionDefault,
        mixed $default = null,
    ): array {
        $definition = $this->definitions->get($key);
        $record = $this->cache->record($key);
        $resolved = $this->resolveValue($definition, $record, $key, $default, $policy);

        return SettingRecord::effective($definition, $record, $resolved['value'], $resolved['source']);
    }

    /**
     * Inspect up to 500 defined settings with their effective runtime value, source, and revision metadata.
     *
     * @param  array<array-key, mixed>  $keys  Must be a list of at most 500 strings.
     * @return array<string, Resolved>
     */
    public function inspectMany(
        array $keys,
        SettingFallbackPolicy $policy = SettingFallbackPolicy::DefinitionDefault,
        mixed $default = null,
    ): array {
        $keys = $this->validateKeyList($keys);
        if ($keys === []) {
            return [];
        }

        /** @var array<string, Definition> $definitions */
        $definitions = [];
        foreach ($keys as $key) {
            $definitions[$key] = $this->definitions->get($key);
        }

        $records = $this->cache->recordsFor($definitions);
        $inspected = [];

        foreach ($keys as $key) {
            $definition = $definitions[$key];
            $record = $records[$key] ?? null;
            $resolved = $this->resolveValue($definition, $record, $key, $default, $policy);
            $inspected[$key] = SettingRecord::effective($definition, $record, $resolved['value'], $resolved['source']);
        }

        return $inspected;
    }

    /** Read an effective setting value strictly as bool. */
    public function bool(string $key, ?bool $default = null, ?SettingFallbackPolicy $policy = null): bool
    {
        $value = $this->get($key, $default, $this->typedFallbackPolicy($default, $policy));

        if (! is_bool($value)) {
            throw new UnexpectedValueException("Setting [{$key}] could not be read as bool.");
        }

        return $value;
    }

    /** Read an effective setting value as int. */
    public function int(string $key, ?int $default = null, ?SettingFallbackPolicy $policy = null): int
    {
        $value = $this->get($key, $default, $this->typedFallbackPolicy($default, $policy));

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }

        throw new UnexpectedValueException("Setting [{$key}] could not be read as int.");
    }

    /** Read an effective setting value as finite float (accepting numeric decimal strings and ints). */
    public function float(string $key, ?float $default = null, ?SettingFallbackPolicy $policy = null): float
    {
        $value = $this->get($key, $default, $this->typedFallbackPolicy($default, $policy));

        if (is_float($value) && is_finite($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                return $float;
            }
        }

        throw new UnexpectedValueException("Setting [{$key}] could not be read as float.");
    }

    /** Read an effective setting value strictly as string. */
    public function string(string $key, ?string $default = null, ?SettingFallbackPolicy $policy = null): string
    {
        $value = $this->get($key, $default, $this->typedFallbackPolicy($default, $policy));

        if (! is_string($value)) {
            throw new UnexpectedValueException("Setting [{$key}] could not be read as string.");
        }

        return $value;
    }

    /**
     * Read an effective setting value strictly as array.
     *
     * @param  array<mixed>|null  $default
     * @return array<mixed>
     */
    public function array(string $key, ?array $default = null, ?SettingFallbackPolicy $policy = null): array
    {
        $value = $this->get($key, $default, $this->typedFallbackPolicy($default, $policy));

        if (! is_array($value)) {
            throw new UnexpectedValueException("Setting [{$key}] could not be read as array.");
        }

        return $value;
    }

    /**
     * Resolve effective value and winning source for one defined setting.
     *
     * @return array{value: mixed, source: 'database'|'config'|'definition'|'caller'}
     */
    private function resolveValue(
        Definition $definition,
        ?Setting $record,
        string $key,
        mixed $default,
        SettingFallbackPolicy $policy,
    ): array {
        if ($record?->hasActiveOverride()) {
            return ['value' => $record->value, 'source' => 'database'];
        }

        $configKey = $definition->configKey ?? $key;
        if ($this->config->has($configKey)) {
            return ['value' => $this->config->get($configKey), 'source' => 'config'];
        }

        if ($policy === SettingFallbackPolicy::DefinitionDefault) {
            return ['value' => $definition->default, 'source' => 'definition'];
        }

        return ['value' => $default, 'source' => 'caller'];
    }

    /**
     * Validate a bounded list of string keys and deduplicate preserving first-seen order.
     *
     * @param  array<array-key, mixed>  $keys
     * @return list<string>
     */
    private function validateKeyList(array $keys): array
    {
        if (! array_is_list($keys) || count($keys) > self::MAX_KEYS) {
            throw new InvalidArgumentException('At most 500 setting keys must be supplied as a list.');
        }

        $validated = [];
        foreach ($keys as $key) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Setting keys must be strings.');
            }
            $validated[] = $key;
        }

        return array_values(array_unique($validated));
    }

    private function typedFallbackPolicy(mixed $default, ?SettingFallbackPolicy $policy): SettingFallbackPolicy
    {
        return $policy ?? ($default === null ? SettingFallbackPolicy::DefinitionDefault : SettingFallbackPolicy::CallerDefault);
    }
}
