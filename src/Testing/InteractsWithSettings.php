<?php

declare(strict_types=1);

namespace Nvl\Settings\Testing;

use BackedEnum;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Nvl\Settings\Enums\SettingType;
use Nvl\Settings\Models\Setting;
use Nvl\Settings\Services\SettingCache;
use Nvl\Settings\Services\SettingCreator;
use Nvl\Settings\Services\SettingModelRegistry;
use Nvl\Settings\Services\SettingValueValidator;
use Nvl\Settings\Support\Definition;
use Nvl\Settings\Support\DefinitionRepository;
use Nvl\Settings\Support\ScopeDefinition;

/**
 * Provides deterministic in-memory definitions and override seeding helpers for package consumers' tests.
 *
 * @api
 */
trait InteractsWithSettings
{
    /**
     * Replace registered setting definitions for the current test.
     *
     * @param  array<string, array{type: SettingType, default?: mixed, scope?: string, description?: string, rules?: array<int, mixed>, position?: int, overrides?: string|null, tenant_override?: bool, metadata?: array<string, mixed>, config_key?: string|null, options?: list<bool|float|int|string|BackedEnum>|class-string<BackedEnum>|null, nullable?: bool, item_rules?: array<int, mixed>}>  $definitions
     * @param  list<ScopeDefinition>  $scopes
     */
    public function defineSettings(array $definitions, array $scopes = []): void
    {
        app(DefinitionRepository::class)->fake($definitions, $scopes);
        app(SettingCache::class)->flush();
    }

    /**
     * Seed validated database overrides for tests without constructing an actor or looking up revisions.
     *
     * @param  array<string, mixed>  $overrides  Map of full setting key => typed value.
     */
    public function setSettingOverrides(array $overrides): void
    {
        if ($overrides === []) {
            return;
        }

        $definitions = app(DefinitionRepository::class);
        $validator = app(SettingValueValidator::class);
        $creator = app(SettingCreator::class);

        /** @var array<string, Definition> $resolvedDefinitions */
        $resolvedDefinitions = [];
        $errors = [];

        foreach ($overrides as $key => $value) {
            $definition = $definitions->get($key);
            $resolvedDefinitions[$key] = $definition;

            try {
                $validator->validate($definition, $value, $key);
            } catch (ValidationException $exception) {
                $messages = [];
                foreach ($exception->errors() as $fieldMessages) {
                    if (is_array($fieldMessages)) {
                        foreach ($fieldMessages as $message) {
                            if (is_string($message)) {
                                $messages[] = $message;
                            }
                        }
                    }
                }
                $errors[$key] = $messages !== [] ? $messages : [$exception->getMessage()];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $now = now();

        foreach ($overrides as $key => $value) {
            $definition = $resolvedDefinitions[$key];
            $setting = SettingModelRegistry::query()
                ->where([
                    'namespace' => $definition->namespace,
                    'scope' => $definition->scope,
                    'key' => $definition->key,
                ])
                ->first();

            if (! $setting instanceof Setting) {
                $creator->insert([
                    'id' => (string) Str::uuid(),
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
                    'valid_from' => null,
                    'valid_until' => null,
                    'synced_at' => $now,
                    'orphaned_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }

            $setting->fill([
                'type' => $definition->type,
                'value' => $value,
                'has_override' => true,
                'fallback' => $definition->default,
                'metadata' => $definition->metadata,
                'definition_hash' => $definition->hash(),
                'valid_from' => null,
                'valid_until' => null,
                'orphaned_at' => null,
                'synced_at' => $now,
            ]);
            $setting->save();
        }

        app(SettingCache::class)->flush();
    }
}
