<?php

declare(strict_types=1);

namespace Nvl\Settings;

use InvalidArgumentException;
use Nvl\Settings\Contracts\SettingRepository;
use Nvl\Settings\Exceptions\UnknownSettingException;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Services\SettingCache;
use Nvl\Settings\Support\DefinitionRepository;
use UnexpectedValueException;

/** Read-only runtime settings access for configuration and bootstrap consumers. */
final readonly class SettingManager implements SettingRepository
{
    public const int MAX_KEYS = 500;

    public function __construct(
        private DefinitionRepository $definitions,
        private SettingCache $cache,
    ) {}

    /** Return the effective typed value of a defined setting. */
    public function get(string $key): mixed
    {
        $definition = $this->definitions->get($key);
        $record = $this->cache->record($key);

        return $record instanceof Setting ? $record->resolved() : $definition->default;
    }

    /**
     * Return effective typed values for up to 500 defined settings keyed by setting key.
     *
     * @param  array<array-key, mixed>  $keys  Must be a list of at most 500 strings.
     * @return array<string, mixed>
     */
    public function getMany(array $keys): array
    {
        if (! array_is_list($keys) || count($keys) > self::MAX_KEYS) {
            throw new InvalidArgumentException('At most 500 setting keys must be supplied as a list.');
        }

        $definitions = [];
        $uniqueKeys = [];

        foreach ($keys as $key) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Setting keys must be strings.');
            }
            if (! isset($definitions[$key])) {
                $definitions[$key] = $this->definitions->get($key);
                $uniqueKeys[] = $key;
            }
        }

        if ($definitions === []) {
            return [];
        }

        $records = $this->cache->recordsFor($definitions);
        $values = [];

        foreach ($uniqueKeys as $key) {
            $record = $records[$key] ?? null;
            $values[$key] = $record instanceof Setting ? $record->resolved() : $definitions[$key]->default;
        }

        return $values;
    }

    /** Check whether a source-controlled definition exists. */
    public function has(string $key): bool
    {
        try {
            $this->definitions->get($key);

            return true;
        } catch (UnknownSettingException) {
            return false;
        }
    }

    /** Return one defined setting value strictly as bool. */
    public function bool(string $key): bool
    {
        $value = $this->get($key);

        if (! is_bool($value)) {
            throw new UnexpectedValueException("Setting [{$key}] could not be read as bool.");
        }

        return $value;
    }

    /** Return one defined setting value as int. */
    public function int(string $key): int
    {
        $value = $this->get($key);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }

        throw new UnexpectedValueException("Setting [{$key}] could not be read as int.");
    }

    /** Return one defined setting value as finite float (accepting numeric decimal strings and ints). */
    public function float(string $key): float
    {
        $value = $this->get($key);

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

    /** Return one defined setting value strictly as string. */
    public function string(string $key): string
    {
        $value = $this->get($key);

        if (! is_string($value)) {
            throw new UnexpectedValueException("Setting [{$key}] could not be read as string.");
        }

        return $value;
    }

    /**
     * Return one defined setting value strictly as array.
     *
     * @return array<mixed>
     */
    public function array(string $key): array
    {
        $value = $this->get($key);

        if (! is_array($value)) {
            throw new UnexpectedValueException("Setting [{$key}] could not be read as array.");
        }

        return $value;
    }
}
