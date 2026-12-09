<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;

/**
 * Reads only config-mapped records from the canonical platform store.
 *
 * @internal
 */
final readonly class PlatformSettingsReader
{
    /**
     * Create the guarded platform settings reader.
     */
    public function __construct(
        private DefinitionRepository $definitions,
    ) {}

    /**
     * Determine whether the platform settings table exists.
     */
    public function available(): bool
    {
        $setting = SettingModelRegistry::newInstance();
        $connection = $setting->getConnection();
        $schema = $connection->getSchemaBuilder();

        return $schema->hasTable($setting->getTable());
    }

    /**
     * Return platform rows limited to config-mapped definitions, or null when no platform store exists.
     * The store is inspected once per call, so callers must not pair this with available().
     *
     * @return Collection<int, Setting>|null
     */
    public function records(): ?Collection
    {
        if (! $this->available()) {
            return null;
        }

        $definitions = array_filter(
            $this->definitions->all(),
            static fn (Definition $definition): bool => $definition->overrides !== null,
        );

        if ($definitions === []) {
            return SettingModelRegistry::newInstance()->newCollection();
        }

        return SettingModelRegistry::query()
            ->useWritePdo()
            ->where(function (Builder $query) use ($definitions): void {
                foreach ($definitions as $definition) {
                    $query->orWhere(function (Builder $definitionQuery) use ($definition): void {
                        $definitionQuery
                            ->where('namespace', $definition->namespace)
                            ->where('scope', $definition->scope)
                            ->where('key', $definition->key);
                    });
                }
            })
            ->get();
    }
}
