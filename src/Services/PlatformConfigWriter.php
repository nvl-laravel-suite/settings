<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;

/**
 * Projects explicitly mapped platform setting values into Laravel configuration.
 *
 * Only source-controlled definitions that declare an `overrides` target are projected. The built-in
 * denylist always applies; `nvl-settings.overrides.denied` adds host patterns and cannot remove it.
 *
 * @internal
 */
final readonly class PlatformConfigWriter
{
    /** Configuration targets that are never projected, whatever the host denylist contains. */
    private const array BUILT_IN_DENIED = [
        'app.key', 'app.debug', 'app.env', 'app.timezone',
        'database.*', 'cache.*', 'nvl-settings.*',
    ];

    /**
     * Create the platform configuration writer.
     */
    public function __construct(private DefinitionRepository $definitions) {}

    /**
     * Apply every allowed definition mapping, including unsynchronized defaults.
     *
     * @param  Collection<int, Setting>  $records
     */
    public function apply(Collection $records): void
    {
        $records = $records->keyBy(static fn (Setting $setting): string => $setting->fullKey());

        foreach ($this->definitions->all() as $key => $definition) {
            if (! $this->mayOverride($definition)) {
                continue;
            }

            $record = $records->get($key);
            config([
                $definition->overrides => $record instanceof Setting
                    ? $record->resolved()
                    : $definition->default,
            ]);
        }
    }

    /** @return array<string, mixed> The current values of permitted, existing targets. */
    public function snapshot(): array
    {
        $values = [];
        foreach ($this->definitions->all() as $definition) {
            if ($this->mayOverride($definition) && $definition->overrides !== null) {
                $values[$definition->overrides] = config($definition->overrides);
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $values Restore only previously captured configuration targets. */
    public function restore(array $values): void
    {
        config($values);
    }

    /**
     * Determine whether one definition may override its target. A target that contains a denied key is denied too.
     */
    private function mayOverride(Definition $definition): bool
    {
        if ($definition->overrides === null || ! config()->has($definition->overrides)) {
            return false;
        }

        $configured = config('nvl-settings.overrides.denied', []);

        foreach ([...self::BUILT_IN_DENIED, ...(is_array($configured) ? $configured : [])] as $pattern) {
            if (is_string($pattern)
                && (Str::is($pattern, $definition->overrides) || str_starts_with($pattern, $definition->overrides.'.'))) {
                return false;
            }
        }

        return true;
    }
}
