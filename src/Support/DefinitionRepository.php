<?php

declare(strict_types=1);

namespace Nvl\Settings\Support;

use BackedEnum;
use BadMethodCallException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use JsonException;
use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Exceptions\DuplicateSettingException;
use Nvl\Settings\Exceptions\InvalidDefinitionException;
use Nvl\Settings\Exceptions\UnknownSettingException;
use Nvl\Settings\Services\SettingValueValidator;
use Symfony\Component\Finder\Finder;
use TypeError;

/**
 * Discovers, validates, and caches file-backed setting definitions.
 *
 * @api
 */
final class DefinitionRepository
{
    public const int MAX_SEGMENT_LENGTH = 100;

    public const int MAX_LEAF_LENGTH = 255;

    public const int MAX_FULL_KEY_LENGTH = 2 * self::MAX_SEGMENT_LENGTH + self::MAX_LEAF_LENGTH + 2;

    /** @var array<string, Definition>|null  keyed by "namespace.scope.key" */
    protected ?array $definitions = null;

    /** @var array<string, ScopeDefinition>  keyed by "namespace" or "namespace.scope" */
    protected array $scopes = [];

    protected bool $faked = false;

    /**
     * Create the file-backed definition repository.
     */
    public function __construct(
        private readonly DefinitionFileLoader $files,
        private readonly Application $application,
    ) {}

    /**
     * Return all definitions keyed by canonical full key.
     *
     * @return array<string, Definition>
     */
    public function all(): array
    {
        return $this->definitions ??= $this->load();
    }

    /**
     * Return all source-defined scope presentations keyed by canonical scope key.
     *
     * @return array<string, ScopeDefinition>
     */
    public function scopes(): array
    {
        $this->all();

        return $this->scopes;
    }

    /**
     * Return one definition or fail for an unknown key.
     */
    public function get(string $fullKey): Definition
    {
        return $this->all()[$fullKey]
            ?? throw new UnknownSettingException("Setting [$fullKey] is not defined.");
    }

    /**
     * @return array<string, string|list<string>> namespace => absolute file path or sorted list of file paths
     */
    public function map(): array
    {
        if (config('nvl-settings.discovery.cache') && file_exists($path = $this->cachePath())) {
            $cached = require $path;

            if (! is_array($cached)) {
                throw new InvalidDefinitionException("Cached definition map [{$path}] must return an array.");
            }

            $normalized = [];

            foreach ($cached as $namespace => $source) {
                if (! is_string($namespace) || ! $this->validSegment($namespace)) {
                    throw new InvalidDefinitionException(
                        "Cached definition map [{$path}] contains an invalid source.",
                    );
                }

                if (is_string($source) && $source !== '') {
                    $normalized[$namespace] = $source;

                    continue;
                }

                if (is_array($source) && array_is_list($source) && $source !== []) {
                    $paths = [];

                    foreach ($source as $entry) {
                        if (! is_string($entry) || $entry === '') {
                            throw new InvalidDefinitionException(
                                "Cached definition map [{$path}] contains an invalid source.",
                            );
                        }

                        $paths[] = $entry;
                    }

                    sort($paths, SORT_STRING);
                    $normalized[$namespace] = count($paths) === 1 ? $paths[0] : $paths;

                    continue;
                }

                throw new InvalidDefinitionException(
                    "Cached definition map [{$path}] contains an invalid source.",
                );
            }

            ksort($normalized);

            return $normalized;
        }

        return $this->discover();
    }

    /**
     * Rediscover and validate source files without consulting an existing cache.
     *
     * @return array<string, string|list<string>> namespace => absolute file path or sorted list of file paths
     */
    public function refresh(): array
    {
        if ($this->faked) {
            return [];
        }

        $discovered = $this->discoverSources();
        $this->definitions = $this->load($discovered['map'], $discovered['loaded']);

        return $discovered['map'];
    }

    /**
     * Return configured discovery entries, including wildcard patterns, that match no directory.
     * Discovery skips them, so diagnostics report them instead of failing.
     *
     * @internal
     *
     * @return list<string>
     */
    public function missingRoots(): array
    {
        $missing = [];

        foreach ($this->configuredPaths() as $path) {
            if (! is_string($path) || $this->rootsFor($path) === []) {
                $missing[] = is_string($path) ? $path : get_debug_type($path);
            }
        }

        return $missing;
    }

    /**
     * Determine whether real discovery produced no definitions. A test fake is an explicit definition set.
     *
     * @internal
     */
    public function discoveredNoDefinitions(): bool
    {
        return ! $this->faked && $this->all() === [];
    }

    /**
     * Load and validate definitions from the discovery map.
     *
     * @param  array<string, string|list<string>>|null  $map
     * @param  array<string, array<string, mixed>>  $preloaded
     * @return array<string, Definition>
     */
    protected function load(?array $map = null, array $preloaded = []): array
    {
        $map ??= $this->map();
        $definitions = [];
        $discoveredScopes = [];

        foreach ($map as $ns => $entry) {
            $files = is_array($entry) ? $entry : [$entry];

            foreach ($files as $file) {
                $data = $preloaded[$file] ?? $this->files->load($file);
                $unknownSourceKeys = array_diff(
                    array_keys($data),
                    ['namespace', 'settings', 'scopes', 'presentation'],
                );

                if ($unknownSourceKeys !== []) {
                    throw new InvalidDefinitionException(
                        "Settings file [{$file}] contains unknown keys: "
                        .implode(', ', $unknownSourceKeys).'.',
                    );
                }

                $namespace = $data['namespace'] ?? $ns;

                if (! is_string($namespace) || ! $this->validSegment($namespace)) {
                    throw new InvalidDefinitionException("Settings file [{$file}] declares an invalid namespace.");
                }

                if ($namespace !== $ns) {
                    throw new InvalidDefinitionException(
                        "Settings file [{$file}] declares namespace [{$namespace}], "
                        ."which does not match mapped namespace [{$ns}].",
                    );
                }

                if (array_key_exists('presentation', $data)) {
                    foreach ($this->parsePresentation($namespace, $data['presentation'], $file) as $scopeKey => $scopeDefinition) {
                        if (isset($discoveredScopes[$scopeKey])) {
                            throw new DuplicateSettingException("Presentation scope [{$scopeKey}] is duplicated.");
                        }

                        $discoveredScopes[$scopeKey] = $scopeDefinition;
                    }
                }

                $scopes = $data['scopes'] ?? [];

                if (! is_array($scopes)) {
                    throw new InvalidDefinitionException("Settings file [{$file}] scopes must be an array.");
                }

                if (isset($data['settings'])) {
                    if (array_key_exists('', $scopes)) {
                        throw new InvalidDefinitionException(
                            "Settings file [{$file}] cannot declare both settings and an empty scope.",
                        );
                    }

                    if (! is_array($data['settings'])) {
                        throw new InvalidDefinitionException("Settings file [{$file}] settings must be an array.");
                    }

                    $scopes[''] = $data['settings'];
                }

                foreach ($scopes as $scope => $keys) {
                    if (! is_string($scope) || ($scope !== '' && ! $this->validSegment($scope))) {
                        throw new InvalidDefinitionException("Settings namespace [{$namespace}] declares an invalid scope.");
                    }

                    if (! is_array($keys)) {
                        throw new InvalidDefinitionException("Settings scope [{$namespace}.{$scope}] must be an array.");
                    }

                    foreach ($keys as $key => $config) {
                        if (! is_string($key) || ! SettingKey::leaf($key) || ! is_array($config)) {
                            throw new InvalidDefinitionException("Settings namespace [{$namespace}] contains an invalid key definition.");
                        }

                        $fullKey = SettingKey::full($namespace, $scope, $key);

                        if (isset($definitions[$fullKey])) {
                            throw new DuplicateSettingException("Setting [$fullKey] is duplicated.");
                        }

                        $unknownDefinitionKeys = array_diff(
                            array_keys($config),
                            [
                                'type', 'default', 'description', 'rules',
                                'position', 'overrides', 'tenant_override', 'metadata', 'config_key',
                                'options', 'nullable', 'item_rules',
                            ],
                        );

                        if ($unknownDefinitionKeys !== []) {
                            throw new InvalidDefinitionException(
                                "Setting [{$fullKey}] contains unknown keys: "
                                .implode(', ', $unknownDefinitionKeys).'.',
                            );
                        }

                        if (! array_key_exists('default', $config)) {
                            throw new InvalidDefinitionException(
                                "Setting [{$fullKey}] must declare an explicit default.",
                            );
                        }

                        $type = $this->settingType($config['type'] ?? null, $fullKey);
                        $isJsonFile = str_ends_with($file, '.settings.json');

                        $rules = $this->parseRuleList($fullKey, $config['rules'] ?? [], 'rules', $isJsonFile);
                        $itemRules = array_key_exists('item_rules', $config)
                            ? $this->parseItemRules($fullKey, $type, $config['item_rules'], $isJsonFile)
                            : [];
                        $options = array_key_exists('options', $config)
                            ? $this->parseOptions($fullKey, $type, $config['options'])
                            : null;
                        $nullable = $this->parseNullable($fullKey, $config['nullable'] ?? false);

                        if (isset($config['metadata']) && ! is_array($config['metadata'])) {
                            throw new InvalidDefinitionException(
                                "Setting [{$fullKey}] metadata must be an object.",
                            );
                        }

                        if (isset($config['overrides']) && (! is_string($config['overrides']) || trim($config['overrides']) === '')) {
                            throw new InvalidDefinitionException("Setting [$fullKey] overrides must be a non-empty config key.");
                        }

                        $description = $config['description'] ?? '';
                        $position = $config['position'] ?? 0;
                        $overrides = $config['overrides'] ?? null;
                        $tenantOverride = $config['tenant_override'] ?? false;

                        if (is_string($overrides) && ! config()->has($overrides)) {
                            throw new InvalidDefinitionException(
                                "Setting [{$fullKey}] targets unknown config key [{$overrides}].",
                            );
                        }
                        if (! is_bool($tenantOverride)) {
                            throw new InvalidDefinitionException("Setting [$fullKey] tenant_override must be boolean.");
                        }
                        if ($tenantOverride && is_string($overrides)) {
                            throw new InvalidDefinitionException("Setting [$fullKey] cannot allow tenant overrides and map process configuration.");
                        }
                        $this->validateRules($fullKey, $rules);
                        if ($itemRules !== []) {
                            $this->validateRules($fullKey, $itemRules);
                        }

                        if (! is_string($description) || ! is_int($position)) {
                            throw new InvalidDefinitionException("Setting [$fullKey] contains invalid metadata.");
                        }

                        $metadata = [];

                        foreach (is_array($config['metadata'] ?? null) ? $config['metadata'] : [] as $metadataKey => $metadataValue) {
                            if (! is_string($metadataKey)) {
                                throw new InvalidDefinitionException("Setting [$fullKey] metadata keys must be strings.");
                            }

                            $metadata[$metadataKey] = $metadataValue;
                        }

                        $this->validateDefault(
                            $fullKey,
                            $config['default'],
                            $type,
                            $rules,
                            $options,
                            $nullable,
                            $itemRules,
                        );

                        $definition = new Definition(
                            namespace: $namespace,
                            scope: $scope,
                            key: $key,
                            type: $type,
                            default: $type->deserialize($type->serialize($config['default'])),
                            description: $description,
                            rules: $rules,
                            position: $position,
                            overrides: $overrides,
                            tenantOverride: $tenantOverride,
                            metadata: $metadata,
                            source: $file,
                            configKey: $this->configKey($fullKey, $config['config_key'] ?? null),
                            options: $options,
                            nullable: $nullable,
                            itemRules: $itemRules,
                        );
                        $definition->hash();
                        $definitions[$fullKey] = $definition;
                    }
                }
            }
        }

        $this->scopes = $discoveredScopes;

        return $definitions;
    }

    /**
     * Discover definition files from configured paths.
     *
     * @return array<string, string|list<string>>
     */
    protected function discover(): array
    {
        return $this->discoverSources()['map'];
    }

    /**
     * Discover definition files and return both the canonical map and preloaded file payloads.
     *
     * @return array{map: array<string, string|list<string>>, loaded: array<string, array<string, mixed>>}
     */
    private function discoverSources(): array
    {
        /** @var array<string, list<string>> $grouped */
        $grouped = [];
        /** @var array<string, array<string, mixed>> $loaded */
        $loaded = [];
        /** @var array<string, bool> $seenPaths */
        $seenPaths = [];
        $paths = $this->configuredPaths();
        $configuredPatterns = config('nvl-settings.discovery.patterns', [
            '*.settings.php',
            '*.settings.json',
        ]);
        $patterns = is_array($configuredPatterns)
            ? array_values(array_filter(
                $configuredPatterns,
                static fn (mixed $pattern): bool => is_string($pattern) && $pattern !== '',
            ))
            : [];
        $patterns = $patterns !== []
            ? $patterns
            : ['*.settings.php', '*.settings.json'];
        $recursive = (bool) config('nvl-settings.discovery.recursive', true);
        $followLinks = (bool) config('nvl-settings.discovery.follow_links', false);
        $maximumFiles = config('nvl-settings.discovery.maximum_files', 1_000);
        $maximumFiles = is_int($maximumFiles) && $maximumFiles > 0 ? $maximumFiles : 1_000;
        sort($paths);
        $count = 0;

        foreach ($paths as $glob) {
            if (! is_string($glob)) {
                continue;
            }

            foreach ($this->rootsFor($glob) as $root) {
                $finder = Finder::create()
                    ->files()
                    ->in($root)
                    ->name($patterns)
                    ->sortByName();

                if (! $recursive) {
                    $finder->depth('== 0');
                }

                if ($followLinks) {
                    $finder->followLinks();
                }

                foreach ($finder as $file) {
                    $realPath = $file->getRealPath();

                    if (! is_string($realPath)
                        || $realPath === ''
                        || (! $followLinks && is_link($file->getPathname()))
                        || ! str_starts_with($realPath, $root.DIRECTORY_SEPARATOR)) {
                        throw new InvalidDefinitionException(
                            "Settings definition path [{$file->getPathname()}] escapes its configured root.",
                        );
                    }

                    if (isset($seenPaths[$realPath])) {
                        continue;
                    }
                    $seenPaths[$realPath] = true;

                    $count++;
                    if ($count > $maximumFiles) {
                        throw new InvalidDefinitionException(
                            "Settings discovery exceeds the configured {$maximumFiles}-file limit.",
                        );
                    }

                    $data = $this->files->load($realPath);
                    $loaded[$realPath] = $data;

                    if (array_key_exists('namespace', $data)) {
                        $ns = $data['namespace'];
                        if (! is_string($ns) || ! $this->validSegment($ns)) {
                            throw new InvalidDefinitionException("Settings file [{$realPath}] declares an invalid namespace.");
                        }
                    } else {
                        $ns = $this->namespaceFor($realPath);
                    }

                    $grouped[$ns][] = $realPath;
                }
            }
        }

        $map = [];

        foreach ($grouped as $ns => $filePaths) {
            sort($filePaths, SORT_STRING);
            $map[$ns] = count($filePaths) === 1 ? $filePaths[0] : $filePaths;
        }

        ksort($map);

        return ['map' => $map, 'loaded' => $loaded];
    }

    /**
     * Return the configured discovery path entries.
     *
     * @return array<array-key, mixed>
     */
    private function configuredPaths(): array
    {
        $paths = config('nvl-settings.discovery.paths', []);

        return is_array($paths) ? $paths : [];
    }

    /**
     * Resolve one configured path or glob to existing real directories.
     *
     * @return list<string>
     */
    private function rootsFor(string $glob): array
    {
        $roots = [];

        foreach (glob($glob, GLOB_ONLYDIR) ?: [] as $directory) {
            $root = realpath($directory);

            if ($root !== false && is_dir($root)) {
                $roots[] = $root;
            }
        }

        return $roots;
    }

    /**
     * Infer a namespace from a definition filename.
     */
    protected function namespaceFor(string $path): string
    {
        $namespace = preg_replace('/\.settings\.(?:php|json)$/', '', basename($path));

        if (! is_string($namespace) || ! $this->validSegment($namespace)) {
            throw new InvalidDefinitionException(
                "Settings definition file [{$path}] has an invalid filename namespace.",
            );
        }

        return $namespace;
    }

    /**
     * Return the application bootstrap cache path.
     */
    public function cachePath(): string
    {
        $configured = config('nvl-settings.discovery.cache_path');

        if ($configured === null) {
            $configured = $this->application->bootstrapPath('cache/nvl-settings.php');
        }

        if (! is_string($configured) || $configured === '') {
            throw new InvalidDefinitionException(
                'settings.discovery.cache_path must be an absolute path below bootstrap/cache.',
            );
        }

        $directory = realpath(dirname($configured));
        $bootstrapCache = realpath($this->application->bootstrapPath('cache'));

        if ($directory === false
            || $bootstrapCache === false
            || ($directory !== $bootstrapCache
                && ! str_starts_with($directory, $bootstrapCache.DIRECTORY_SEPARATOR))) {
            throw new InvalidDefinitionException(
                'settings.discovery.cache_path must remain below bootstrap/cache.',
            );
        }

        return $directory.DIRECTORY_SEPARATOR.basename($configured);
    }

    /**
     * Return a deterministic checksum of discovered paths and source contents.
     *
     * @param  array<string, string|list<string>>|null  $map
     */
    public function checksum(?array $map = null): string
    {
        $sources = [];

        foreach ($map ?? $this->map() as $namespace => $entry) {
            if (is_array($entry)) {
                $paths = $entry;
                sort($paths, SORT_STRING);
                $digests = [];

                foreach ($paths as $path) {
                    $digests[] = $this->hashFile($path);
                }

                $sources[$namespace] = count($digests) === 1 ? $digests[0] : $digests;
            } else {
                $sources[$namespace] = $this->hashFile($entry);
            }
        }

        return hash('sha256', (string) json_encode($sources, JSON_THROW_ON_ERROR));
    }

    /**
     * Replace discovered definitions for a test.
     *
     * @param  array<string, array{type: SettingType, default?: mixed, scope?: string, description?: string, rules?: array<int, mixed>, position?: int, overrides?: string|null, tenant_override?: bool, metadata?: array<string, mixed>, config_key?: string|null, options?: list<bool|float|int|string|BackedEnum>|class-string<BackedEnum>|null, nullable?: bool, item_rules?: array<int, mixed>}>  $definitions
     * @param  list<ScopeDefinition>  $scopes
     */
    public function fake(array $definitions, array $scopes = []): void
    {
        $prepared = [];

        foreach ($definitions as $fullKey => $config) {
            $parts = explode('.', $fullKey);
            $namespace = $parts[0];
            $scope = $config['scope'] ?? (count($parts) > 2 ? $parts[1] : '');
            $prefix = $scope === '' ? $namespace.'.' : $namespace.'.'.$scope.'.';
            $key = substr($fullKey, strlen($prefix));

            if (! $this->validSegment($namespace)
                || ($scope !== '' && ! $this->validSegment($scope))
                || ! str_starts_with($fullKey, $prefix)
                || ! SettingKey::leaf($key)) {
                throw new InvalidDefinitionException(
                    "Fake setting [{$fullKey}] must contain valid namespace, optional scope, and key segments.",
                );
            }

            $rules = array_values($config['rules'] ?? []);
            $itemRules = array_key_exists('item_rules', $config)
                ? $this->parseItemRules($fullKey, $config['type'], $config['item_rules'], false)
                : [];
            $options = array_key_exists('options', $config)
                ? $this->parseOptions($fullKey, $config['type'], $config['options'])
                : null;
            $nullable = $this->parseNullable($fullKey, $config['nullable'] ?? false);

            $this->validateRules($fullKey, $rules);
            if ($itemRules !== []) {
                $this->validateRules($fullKey, $itemRules);
            }
            $this->validateDefault(
                $fullKey,
                $config['default'] ?? null,
                $config['type'],
                $rules,
                $options,
                $nullable,
                $itemRules,
            );
            $definition = new Definition(
                namespace: $namespace,
                scope: $scope,
                key: $key,
                type: $config['type'],
                default: $config['type']->deserialize($config['type']->serialize($config['default'] ?? null)),
                description: $config['description'] ?? '',
                rules: $rules,
                position: $config['position'] ?? 0,
                overrides: $config['overrides'] ?? null,
                tenantOverride: $config['tenant_override'] ?? false,
                metadata: is_array($config['metadata'] ?? null) ? $config['metadata'] : [],
                source: 'fake',
                configKey: $this->configKey($fullKey, $config['config_key'] ?? null),
                options: $options,
                nullable: $nullable,
                itemRules: $itemRules,
            );
            $definition->hash();
            $prepared[$fullKey] = $definition;
        }

        $fakedScopes = [];
        foreach ($scopes as $scopeDefinition) {
            if (isset($fakedScopes[$scopeDefinition->key()])) {
                throw new DuplicateSettingException("Presentation scope [{$scopeDefinition->key()}] is duplicated.");
            }
            $fakedScopes[$scopeDefinition->key()] = $scopeDefinition;
        }

        $this->faked = true;
        $this->definitions = $prepared;
        $this->scopes = $fakedScopes;
    }

    /**
     * Hash one definition file with SHA-256.
     */
    private function hashFile(string $path): string
    {
        $digest = hash_file('sha256', $path);

        if (! is_string($digest)) {
            throw new InvalidDefinitionException(
                "Settings definition file [{$path}] could not be hashed.",
            );
        }

        return $digest;
    }

    /**
     * Parse and validate one source file's optional presentation block.
     *
     * @return array<string, ScopeDefinition>
     */
    private function parsePresentation(string $namespace, mixed $presentation, string $file): array
    {
        if (! is_array($presentation)) {
            throw new InvalidDefinitionException("Settings file [{$file}] presentation must be an array.");
        }

        if ($presentation === []) {
            return [];
        }

        if ($this->isFlatScopePresentation($presentation)) {
            $presentation = ['' => $presentation];
        }

        $parsed = [];

        foreach ($presentation as $scope => $config) {
            if (! is_string($scope) || ($scope !== '' && ! $this->validSegment($scope))) {
                throw new InvalidDefinitionException("Settings file [{$file}] presentation declares an invalid scope.");
            }

            if (! is_array($config)) {
                throw new InvalidDefinitionException("Settings file [{$file}] presentation for scope [{$scope}] must be an array.");
            }

            $unknownKeys = array_diff(array_keys($config), ['label', 'hint', 'order', 'metadata']);
            if ($unknownKeys !== []) {
                throw new InvalidDefinitionException(
                    "Settings file [{$file}] presentation for scope [{$scope}] contains unknown keys: "
                    .implode(', ', $unknownKeys).'.',
                );
            }

            $label = $config['label'] ?? null;
            $hint = $config['hint'] ?? null;
            $order = $config['order'] ?? 0;
            $rawMetadata = $config['metadata'] ?? [];

            if (($label !== null && ! is_string($label))
                || ($hint !== null && ! is_string($hint))
                || ! is_int($order)
                || ! is_array($rawMetadata)) {
                throw new InvalidDefinitionException(
                    "Settings file [{$file}] presentation for scope [{$scope}] contains invalid values.",
                );
            }

            $metadata = [];
            foreach ($rawMetadata as $metaKey => $metaValue) {
                if (! is_string($metaKey)) {
                    throw new InvalidDefinitionException(
                        "Settings file [{$file}] presentation metadata keys must be strings.",
                    );
                }
                $metadata[$metaKey] = $metaValue;
            }

            $scopeDefinition = new ScopeDefinition(
                namespace: $namespace,
                scope: $scope,
                label: $label,
                hint: $hint,
                order: $order,
                metadata: $metadata,
            );
            $parsed[$scopeDefinition->key()] = $scopeDefinition;
        }

        return $parsed;
    }

    /**
     * Detect whether a presentation block uses the root-scope flat shorthand.
     *
     * @param  array<array-key, mixed>  $presentation
     */
    private function isFlatScopePresentation(array $presentation): bool
    {
        if (array_diff(array_keys($presentation), ['label', 'hint', 'order', 'metadata']) !== []) {
            return false;
        }

        if (array_key_exists('label', $presentation) && ! is_array($presentation['label'])) {
            return true;
        }

        if (array_key_exists('hint', $presentation) && ! is_array($presentation['hint'])) {
            return true;
        }

        if (array_key_exists('order', $presentation) && ! is_array($presentation['order'])) {
            return true;
        }

        if (array_key_exists('metadata', $presentation) && count($presentation) === 1 && is_array($presentation['metadata'])) {
            return array_diff(array_keys($presentation['metadata']), ['label', 'hint', 'order', 'metadata']) !== []
                || $presentation['metadata'] === [];
        }

        return false;
    }

    /**
     * Validate and normalize a rules or item_rules array.
     *
     * @return list<mixed>
     */
    private function parseRuleList(string $fullKey, mixed $raw, string $field, bool $isJsonFile): array
    {
        if (! is_array($raw)) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] {$field} must be an array.",
            );
        }

        if ($isJsonFile) {
            if (! array_is_list($raw)) {
                throw new InvalidDefinitionException(
                    "JSON setting [{$fullKey}] {$field} must be a list.",
                );
            }

            foreach ($raw as $rule) {
                if (! is_string($rule)) {
                    throw new InvalidDefinitionException(
                        "JSON setting [{$fullKey}] may only use string validation rules.",
                    );
                }
            }
        }

        return array_values($raw);
    }

    /**
     * Validate and normalize JSON item_rules.
     *
     * @return list<mixed>
     */
    private function parseItemRules(string $fullKey, SettingType $type, mixed $raw, bool $isJsonFile): array
    {
        if ($type !== SettingType::Json) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] item_rules may only be declared for json settings.",
            );
        }

        return $this->parseRuleList($fullKey, $raw, 'item_rules', $isJsonFile);
    }

    /**
     * Validate and normalize first-class allowed options for Enum, Json, and scalar settings.
     *
     * @return list<bool|float|int|string>|null
     */
    private function parseOptions(string $fullKey, SettingType $type, mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (! in_array($type, [
            SettingType::Enum,
            SettingType::Json,
            SettingType::Text,
            SettingType::Integer,
            SettingType::Decimal,
        ], true)) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] options are not supported for type [{$type->value}].",
            );
        }

        if (is_string($raw)) {
            if (! is_subclass_of($raw, BackedEnum::class)) {
                throw new InvalidDefinitionException(
                    "Setting [{$fullKey}] options must be a non-empty list of scalars or a BackedEnum class.",
                );
            }

            $cases = $raw::cases();
            if ($cases === []) {
                throw new InvalidDefinitionException(
                    "Setting [{$fullKey}] options must not be empty.",
                );
            }

            $values = array_map(
                static fn (BackedEnum $case): int|string => $case->value,
                $cases,
            );
        } elseif (is_array($raw) && array_is_list($raw)) {
            if ($raw === []) {
                throw new InvalidDefinitionException(
                    "Setting [{$fullKey}] options must not be empty.",
                );
            }

            $values = [];
            foreach ($raw as $item) {
                if ($item instanceof BackedEnum) {
                    $values[] = $item->value;

                    continue;
                }

                if (! is_scalar($item)) {
                    throw new InvalidDefinitionException(
                        "Setting [{$fullKey}] options must contain only scalar values or BackedEnum cases.",
                    );
                }

                $values[] = $item;
            }
        } else {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] options must be a non-empty list of scalars or a BackedEnum class.",
            );
        }

        foreach ($values as $option) {
            $valid = match ($type) {
                SettingType::Enum, SettingType::Text => is_string($option),
                SettingType::Integer => is_int($option),
                SettingType::Decimal => is_int($option) || (is_float($option) && is_finite($option)) || (is_string($option) && is_numeric($option)),
                SettingType::Json => true,
            };

            if (! $valid) {
                throw new InvalidDefinitionException(
                    "Setting [{$fullKey}] options contain a value incompatible with type [{$type->value}].",
                );
            }
        }

        return $values;
    }

    /**
     * Validate the optional boolean nullable flag.
     */
    private function parseNullable(string $fullKey, mixed $raw): bool
    {
        if (! is_bool($raw)) {
            throw new InvalidDefinitionException("Setting [{$fullKey}] nullable must be boolean.");
        }

        return $raw;
    }

    /**
     * Determine whether a canonical key segment is safe and unambiguous.
     */
    private function validSegment(string $segment): bool
    {
        return SettingKey::segment($segment);
    }

    private function configKey(string $fullKey, mixed $key): ?string
    {
        if ($key !== null && (! is_string($key) || ! SettingKey::leaf($key))) {
            throw new InvalidDefinitionException("Setting [{$fullKey}] declares an invalid config_key.");
        }

        return $key;
    }

    /**
     * Resolve a portable string or native enum setting type.
     */
    private function settingType(mixed $value, string $fullKey): SettingType
    {
        $type = $value instanceof SettingType
            ? $value
            : (is_string($value) ? SettingType::tryFrom($value) : null);

        if (! $type instanceof SettingType) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] must declare a valid SettingType or enum value.",
            );
        }

        return $type;
    }

    /**
     * Ensure the source-controlled fallback satisfies its declared runtime rules.
     * Callers then keep its codec round trip, so a definition default has the runtime type of a stored fallback.
     *
     * @param  list<mixed>  $rules
     * @param  list<bool|float|int|string>|null  $options
     * @param  list<mixed>  $itemRules
     */
    private function validateDefault(
        string $fullKey,
        mixed $default,
        SettingType $type,
        array $rules,
        ?array $options = null,
        bool $nullable = false,
        array $itemRules = [],
    ): void {
        try {
            $validator = Validator::make(
                ['value' => $default],
                SettingValueValidator::rulesFor($type, $rules, $options, $nullable, $itemRules),
            );
        } catch (BadMethodCallException|InvalidArgumentException|TypeError $exception) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] declares invalid validation rules.",
                previous: $exception,
            );
        }

        if ($validator->fails()) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] has an invalid default: "
                .$validator->errors()->first(),
            );
        }

        try {
            $type->serialize($default);
        } catch (InvalidArgumentException|JsonException $exception) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] has an invalid default: {$exception->getMessage()}",
                previous: $exception,
            );
        }
    }

    /**
     * Ensure custom validation rules can be compiled independently of a default value.
     *
     * @param  list<mixed>  $rules
     */
    private function validateRules(string $fullKey, array $rules): void
    {
        try {
            Validator::make(
                ['value' => '__nvl_settings_rule_probe__'],
                ['value' => $rules],
            )->passes();
        } catch (BadMethodCallException|InvalidArgumentException|TypeError $exception) {
            throw new InvalidDefinitionException(
                "Setting [{$fullKey}] declares invalid validation rules.",
                previous: $exception,
            );
        }
    }
}
