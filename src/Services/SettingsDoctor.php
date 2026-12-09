<?php

declare(strict_types=1);

namespace Nvl\Settings\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Support\DefinitionRepository;
use Nvl\Settings\Support\SettingKey;
use Throwable;

/**
 * Inspects Settings schema and definition discovery without mutation.
 *
 * @phpstan-type Check array{key: string, severity: 'error'|'warning'|'info', passed: bool, message: string}
 *
 * @api
 */
final readonly class SettingsDoctor
{
    /**
     * Create the Settings readiness inspector.
     */
    public function __construct(
        private DefinitionRepository $definitions,
    ) {}

    /**
     * Return every Settings readiness check.
     *
     * @return list<Check>
     */
    public function inspect(): array
    {
        return [
            ...$this->schemaChecks(),
            $this->discoveryRootsCheck(),
            $this->definitionCheck(),
            $this->discoveryCacheCheck(),
        ];
    }

    /**
     * Inspect required columns, key type, indexes, and duplicate identities.
     *
     * @return list<Check>
     */
    private function schemaChecks(): array
    {
        $model = SettingModelRegistry::newInstance();
        $schema = Schema::connection($model->getConnectionName());
        $table = $model->getTable();

        try {
            $exists = $schema->hasTable($table);
        } catch (Throwable $exception) {
            return [$this->check(
                key: 'schema.connection',
                severity: 'error',
                passed: false,
                message: 'The configured Settings database is unavailable: '.$exception->getMessage(),
            )];
        }

        if (! $exists) {
            return [$this->check(
                key: 'schema.table',
                severity: 'error',
                passed: false,
                message: "Table [{$table}] is missing.",
            )];
        }

        $required = [
            'id', 'namespace', 'scope', 'key', 'type', 'value', 'fallback',
            'has_override', 'definition_hash', 'revision', 'metadata', 'valid_from',
            'valid_until', 'synced_at', 'orphaned_at', 'created_at', 'updated_at',
        ];
        $missing = array_values(array_filter(
            $required,
            static fn (string $column): bool => ! $schema->hasColumn($table, $column),
        ));
        $checks = [
            $this->check(
                key: 'schema.table',
                severity: 'error',
                passed: true,
                message: "Table [{$table}] exists.",
            ),
            $this->check(
                key: 'schema.compatibility',
                severity: 'error',
                passed: $missing === [],
                message: $missing === []
                    ? "Table [{$table}] matches the canonical NVL Settings v1 schema."
                    : "Table [{$table}] exists but is not the NVL Settings v1 schema; treat it as a legacy name collision and rename it to a staging table before migration or adoption.",
            ),
            $this->check(
                key: 'schema.columns',
                severity: 'error',
                passed: $missing === [],
                message: $missing === []
                    ? 'Required v1 columns exist.'
                    : 'Missing columns: '.implode(', ', $missing).'.',
            ),
        ];

        if ($missing !== []) {
            return $checks;
        }

        $idType = $schema->getColumnType($table, 'id');
        $checks[] = $this->check(
            key: 'schema.id-type',
            severity: 'error',
            passed: in_array($idType, ['uuid', 'guid', 'char', 'varchar', 'string'], true),
            message: "Settings identifier column uses [{$idType}].",
        );
        $identityColumns = ['namespace', 'scope', 'key'];
        $identityUnique = $this->hasCompleteUniqueIndex($schema->getConnection(), $table, $identityColumns);
        $checks[] = $this->check(
            key: 'schema.index.identity',
            severity: 'error',
            passed: $identityUnique,
            message: $identityUnique
                ? 'A complete unique index covers the required identity columns.'
                : 'The required identity index is missing, partial or not ready.',
        );
        $indexes = collect($schema->getIndexes($table));
        $requiredIndexes = [
            'namespace-scope' => [
                'columns' => ['namespace', 'scope'],
                'unique' => false,
            ],
            'sync-status' => [
                'columns' => ['orphaned_at', 'synced_at'],
                'unique' => false,
            ],
            'validity' => [
                'columns' => ['valid_from', 'valid_until'],
                'unique' => false,
            ],
        ];

        foreach ($requiredIndexes as $key => $requirement) {
            $index = $indexes->first(
                static fn (array $index): bool => $index['columns']
                    === $requirement['columns']
                    && $index['unique'] === $requirement['unique'],
            );
            $checks[] = $this->check(
                key: "schema.index.{$key}",
                severity: 'error',
                passed: is_array($index),
                message: is_array($index)
                    ? "Index [{$index['name']}] covers the required {$key} columns."
                    : "The required {$key} index is missing.",
            );
        }

        $duplicatesExist = SettingModelRegistry::query()
            ->select($identityColumns)
            ->groupBy($identityColumns)
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        $checks[] = $this->check(
            key: 'schema.duplicate-identities',
            severity: 'error',
            passed: ! $duplicatesExist,
            message: ! $duplicatesExist
                ? 'No duplicate setting identities exist.'
                : 'Duplicate setting identities must be resolved.',
        );
        $connection = DB::connection($model->getConnectionName());
        $query = $connection->table($table);
        // Patterns keep the reserved `key` column and a prefixed table out of raw SQL.
        $longer = str_repeat('_', DefinitionRepository::MAX_SEGMENT_LENGTH + 1).'%';
        $leafLonger = str_repeat('_', DefinitionRepository::MAX_LEAF_LENGTH + 1).'%';
        $invalidRowsExist = (clone $query)
            ->where(static function (Builder $query) use ($longer, $leafLonger): void {
                $query
                    ->whereNull('namespace')
                    ->orWhere('namespace', '')
                    ->orWhereNull('key')
                    ->orWhere('key', '')
                    ->orWhere('namespace', 'like', $longer)
                    ->orWhere('scope', 'like', $longer)
                    ->orWhere('key', 'like', $leafLonger)
                    ->orWhere('revision', '<', 1)
                    ->orWhereNull('definition_hash')
                    ->orWhereRaw('LENGTH(definition_hash) <> ?', [64])
                    ->orWhere(static function (Builder $query): void {
                        $query
                            ->where('has_override', false)
                            ->whereNotNull('value');
                    });
            })
            ->orWhereNotIn(
                'type',
                array_map(
                    static fn (SettingType $type): string => $type->value,
                    SettingType::cases(),
                ),
            )
            ->exists();
        $checks[] = $this->check(
            key: 'schema.row-integrity',
            severity: 'error',
            passed: ! $invalidRowsExist,
            message: $invalidRowsExist
                ? 'One or more setting rows have invalid identity, type, revision, or definition hashes.'
                : 'Persisted setting identities, types, revisions, and hashes are valid.',
        );
        $invalidCodec = false;
        $invalidIdentifier = false;

        foreach ((clone $query)->select([
            'namespace',
            'scope',
            'key',
            'type',
            'value',
            'has_override',
            'fallback',
        ])->orderBy('id')->cursor() as $record) {
            try {
                $namespace = $record->namespace;
                $scope = $record->scope;
                $key = $record->key;
                $typeValue = $record->type;
                $fallback = $record->fallback;
                $value = $record->value;

                if (! is_string($namespace)
                    || ! is_string($scope)
                    || ! is_string($key)
                    || ! SettingKey::segment($namespace)
                    || ($scope !== '' && ! SettingKey::segment($scope))
                    || ! SettingKey::leaf($key)) {
                    $invalidIdentifier = true;
                }
                if (! is_string($typeValue)) {
                    throw new InvalidArgumentException('Stored type must be a string.');
                }
                if (! is_string($fallback) && $fallback !== null) {
                    throw new InvalidArgumentException('Stored fallback must be a string or null.');
                }
                if (! is_string($value) && $value !== null) {
                    throw new InvalidArgumentException('Stored value must be a string or null.');
                }

                $type = SettingType::from($typeValue);
                $decodedFallback = $type->deserialize($fallback);

                if ($type->serialize($decodedFallback) !== $fallback) {
                    throw new InvalidArgumentException('Stored fallback is not canonical.');
                }

                if ((bool) $record->has_override) {
                    $decodedValue = $type->deserialize($value);

                    if ($type->serialize($decodedValue) !== $value) {
                        throw new InvalidArgumentException('Stored override is not canonical.');
                    }
                }
            } catch (Throwable) {
                $invalidCodec = true;
            }
        }
        $checks[] = $this->check(
            key: 'schema.value-codec',
            severity: 'error',
            passed: ! $invalidCodec,
            message: $invalidCodec
                ? 'One or more stored values are not canonical for their declared type.'
                : 'Stored fallbacks and overrides use canonical type encoding.',
        );
        $checks[] = $this->check(
            key: 'schema.identifiers',
            severity: 'error',
            passed: ! $invalidIdentifier,
            message: $invalidIdentifier
                ? 'One or more persisted identity segments contain unsafe characters.'
                : 'Persisted identity segments use the canonical character set.',
        );
        $invalidWindowsExist = (clone $query)
            ->whereNotNull('valid_from')
            ->whereNotNull('valid_until')
            ->whereColumn('valid_until', '<=', 'valid_from')
            ->exists();
        $checks[] = $this->check(
            key: 'schema.validity-windows',
            severity: 'error',
            passed: ! $invalidWindowsExist,
            message: $invalidWindowsExist
                ? 'One or more setting validity windows end before they start.'
                : 'Persisted setting validity windows are ordered correctly.',
        );

        return $checks;
    }

    /**
     * Report configured discovery roots that match no directory. This is advisory so that an install
     * without its default settings directory stays healthy under --strict; delete pruning refuses
     * to remove stored overrides when discovery finds no definitions at all.
     *
     * @return Check
     */
    private function discoveryRootsCheck(): array
    {
        $missing = $this->definitions->missingRoots();

        return $this->check(
            key: 'definitions.roots',
            severity: 'warning',
            passed: true,
            message: $missing === []
                ? 'Every configured discovery root exists.'
                : 'Configured discovery roots ['.implode(', ', $missing).'] match no directory and contribute no definitions.',
        );
    }

    /**
     * Validate every configured source definition.
     *
     * @return Check
     */
    private function definitionCheck(): array
    {
        try {
            $this->definitions->refresh();
            $count = count($this->definitions->all());

            return $this->check(
                key: 'definitions',
                severity: 'error',
                passed: true,
                message: "{$count} source definitions are valid.",
            );
        } catch (Throwable $exception) {
            return $this->check(
                key: 'definitions',
                severity: 'error',
                passed: false,
                message: $exception->getMessage(),
            );
        }
    }

    /**
     * Validate the optional bootstrap discovery cache.
     *
     * @return Check
     */
    private function discoveryCacheCheck(): array
    {
        if (! (bool) config('nvl-settings.discovery.cache', true)) {
            return $this->check(
                key: 'definitions.cache',
                severity: 'warning',
                passed: true,
                message: 'Definition discovery caching is disabled.',
            );
        }

        try {
            $path = $this->definitions->cachePath();
            $fresh = $this->definitions->refresh();
            $runtime = $this->definitions->map();
        } catch (Throwable $exception) {
            return $this->check(
                key: 'definitions.cache',
                severity: 'error',
                passed: false,
                message: $exception->getMessage(),
            );
        }

        $current = $fresh === $runtime;

        return $this->check(
            key: 'definitions.cache',
            severity: 'warning',
            passed: (! file_exists($path) || is_readable($path)) && $current,
            message: ! $current
                ? 'Definition cache is stale; rebuild it with nvl:settings:cache.'
                : (file_exists($path)
                    ? "Definition cache [{$path}] is readable and current."
                    : 'Definition cache is not built; discovery will scan configured roots.'),
        );
    }

    /**
     * Verify that a complete, non-partial unique index covers the given columns.
     *
     * @param  non-empty-list<string>  $columns
     */
    private function hasCompleteUniqueIndex(Connection $connection, string $table, array $columns): bool
    {
        $schema = $connection->getSchemaBuilder();
        foreach ($schema->getIndexes($table) as $index) {
            if (! $index['unique'] || $index['columns'] !== $columns) {
                continue;
            }
            [$namespace, $logicalTable] = $schema->parseSchemaAndTable($table, true);
            $physical = $connection->getTablePrefix().$logicalTable;
            $complete = match ($connection->getDriverName()) {
                'sqlite' => $connection->selectOne('SELECT name FROM pragma_index_list(?, ?) WHERE name = ? AND partial = 0 AND "unique" = 1', [$physical, $namespace ?? 'main', $index['name']], false) !== null,
                'pgsql' => $connection->selectOne('SELECT c.relname FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(?) AND c.relname = ? AND i.indisvalid AND i.indisready AND i.indpred IS NULL AND i.indexprs IS NULL', [$connection->getQueryGrammar()->wrapTable($table), $index['name']], false) !== null,
                default => true,
            };
            if ($complete) {
                return true;
            }
        }

        return false;
    }

    /** @return Check */
    private function check(string $key, string $severity, bool $passed, string $message): array
    {
        if (preg_match('/^[a-z][a-z0-9.-]{0,127}$/D', $key) !== 1
            || ! in_array($severity, ['error', 'warning', 'info'], true)) {
            throw new InvalidArgumentException('Settings doctor produced an invalid diagnostic identity.');
        }

        return [
            'key' => $key,
            'severity' => $severity,
            'passed' => $passed,
            'message' => mb_strcut($message, 0, 2048, 'UTF-8'),
        ];
    }
}
