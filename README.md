# NVL Settings

Source controlled, typed definitions with owner scoped runtime overrides for Laravel 13. Requires PHP 8.4 and `nvl/core`; `nvl/ownership` is optional. Definitions live in configured `*.settings.php` or `*.settings.json` roots. No Settings route or middleware is registered by the package.

Install with `composer require nvl/settings` in a Laravel 13 application.

## Configured models

Configure `nvl-settings.models.setting` before providers boot to replace `Nvl\Settings\Models\Setting` with a concrete subclass. `SettingModelRegistry` freezes that choice and retains the native morph identity, UUID key, required casts, ownership scope and persistence hooks. The native revision hook and resource ownership declaration cannot be overridden. Native writes, reads, primitive cache hydration, observers, factories and queued model restoration use the configured class; definitions and `settings.values` ownership classification remain package controlled. Extra compatible schema columns and host presentation methods are supported; native mutation payloads keep their existing allowlist. Package storage configuration remains available. A subclass may select another source connection or compatible table, but the host must provision that schema; native transactions, rollback, cache invalidation and events follow that root's actual connection.

## Quickstart

Configure `nvl-settings.discovery.paths`, then register a definition such as `settings/site.settings.php`:

```php
use Nvl\Settings\Enums\SettingType;

return [
    'namespace' => 'site',
    'settings' => [
        'title' => ['type' => SettingType::Text, 'default' => 'My site'],
    ],
];
```

```php
use Nvl\Settings\Contracts\SettingRepository;
use Nvl\Settings\Services\SettingReader;

$value = app(SettingRepository::class)->get('site.title');
$record = app(SettingReader::class)->get('site.title');
```

`SettingRepository` and the `Setting` facade are read only runtime access (`get`, `has`). `SettingReader::get` returns the typed `value`, `source` (`definition` or `database`), `type`, `revision`, definition hash, override/orphan flags and validity window. A persisted row's type, value and hash remain together until successful definition reconciliation. A definition default is returned in the same runtime type as a stored fallback, so a decimal default of `0.2` reads as `'0.2'` and a date string as a date object. A float decimal is stored as its exact shortest decimal text without exponent notation (`0.00001` stays `'0.00001'`); pass a string when a value must keep its written digits. `getMany` accepts a list of at most 500 keys and returns these records in input order with one scoped data query. `paginate` accepts only `namespace`, `scope`, `search`, `page`, and `per_page`; each item has a `definition` and `value` record. Consumers own their HTTP routes, DTOs and Actions.

Namespaces and scopes remain explicit single segments. A leaf may be dotted, such as `invites.reminder.enabled` inside the `bookings` namespace and `reviews` scope. Each segment permits 100 characters and the complete leaf permits 255. Two definitions that produce the same full key fail discovery. Test fakes can supply `scope: ''` for a dotted leaf without a scope.

Use `EffectiveValueResolver::get($key, $default)` to read active overrides, then a definition's `config_key` or the requested config path, then the caller's default. Explicit null, false and zero are values at each step. Pass `SettingFallbackPolicy::DefinitionDefault` to use the definition default when its config path is absent. The resolver also supports config-only paths.

`PresentationCatalog::scopes()` and `fields('bookings.reviews')` expose deterministic scope and field ordering. Define optional field `group`, `label` and `hint` under `metadata`, with `position` controlling order. Supply `ScopeDefinition` entries to customize scope labels, hints and sort order. Applications own translation and routing.

## Management writes

```php
use Nvl\Settings\Services\SettingReader;
use Nvl\Settings\Services\SettingWriter;

$writer = app(SettingWriter::class);
$current = app(SettingReader::class)->get('site.title');
$updated = $writer->set('site.title', 'New title', $actor, expectedRevision: $current['revision']);
$reset = $writer->reset('site.title', $actor, expectedRevision: $updated['revision']);
```

`$actor` is an explicit Laravel `Authenticatable` or `SystemActor`. Host code binds `SettingsAuthorization`, or sets `nvl-settings.management.authorization_ability` for a Gate checked with the supplied authenticated actor. The default binding denies system actors; background writes need an explicit host authorization binding. A system enum value or nullable principal never grants authority by itself.

Eloquent actors are reloaded from their canonical storage on the write connection before authorization, through Core's `CanonicalActorResolver`. Modified in-memory permissions, a lagging read replica, deleted principals and substituted actor storage cannot grant access. Custom non-Eloquent principals remain the host policy's responsibility.

A model observer or listener that vetoes a `set`, `reset` or sync prune save throws `SettingWriteRejectedException`. The transaction rolls back, and no cache invalidation or `SettingChanged` event is published.

Existing rows require their exact revision for `set` and `reset`; `null` cannot bypass compare and swap. Revision `0` is the create expectation. `nvl:settings:sync` creates a row at revision 1 for every definition, so pass the revision `SettingReader::get` reports (0 only when no row exists) instead of assuming 0. `reset` also refreshes the row's type, fallback, hash and metadata from the current definition. Equivalent writes and resets of uncustomized rows produce no event. Setting `valid_from` or `valid_until` to `null` clears that bound, while omitting a bound preserves it. Validity instants are stored as UTC seconds, including when input has an offset; an equivalent instant is a no-op. Windows are unavailable for config mapped definitions. The writer validates values, performs the scoped transaction and schedules cache invalidation and value free events after the actual outer commit. A rolled back transaction publishes neither.

`SettingWriter::sync` reconciles source definitions and existing rows without replacing live overrides. It is infrastructure reconciliation, not a management write path. It reconciles only the partition of the context it runs in (central, or global when unowned); owner rows take the current definition on their next `set` or `reset`. A configured discovery root or pattern that matches no directory contributes no definitions; `nvl:settings:validate` warns about it and lists it in `missing_roots`, and the doctor reports it in the advisory `definitions.roots` warning. Delete pruning refuses to remove stored overrides when discovery finds no definitions at all; pass `force: true` (`nvl:settings:sync --prune --force`) only when every definition was removed deliberately. Use `nvl:settings:validate`, `nvl:settings:sync --dry-run`, then `nvl:settings:sync` in deployments. `SettingsDoctor::inspect()` returns bounded diagnostic arrays (`key`, `severity`, `passed`, `message`); run `nvl:settings:doctor --strict --format=json` for schema and discovery diagnostics.

## Ownership and platform configuration

Unowned installs operate in the global scope. When native Ownership is enabled and adopted, all reader and writer value queries use admitted owner scope; unresolved ownership cannot read or write. Settings registers its native ownership resource and context participant when Ownership is installed. The retired Tenancy bridge does not supply authority.

Config overrides are opt in with `nvl-settings.overrides.enabled`. Only a source-controlled definition that declares `overrides` maps a central setting to that explicit Laravel config key; there is no separate allowlist. A built-in denylist (`app.key`, `app.debug`, `app.env`, `app.timezone`, `database.*`, `cache.*`, `nvl-settings.*`) always applies, and `nvl-settings.overrides.denied` adds host patterns without replacing it. A target that contains a denied key, such as `app` or `database`, is denied too. `PlatformSettingsRuntime::run` applies the central snapshot for an explicit request or operation and restores the previous config even after failure. The provider manages the same lifecycle around jobs. Never map owner values into global config. Rebuild definition cache after source changes and restart long running workers after changing config mapped values.

Values, fallbacks and cache payloads are plaintext. Keep credentials and secrets in their owning secret systems, and review every definition's config target; the default denylist is not a classification of all sensitive `mail`, `services`, `session` or `auth` settings. Existing rows retain their synced fallback until successful definition synchronization. Build config caches on the deployment path, since configured discovery paths may be absolute.

## Definitions are file-defined

Definitions come only from configured source files or `DefinitionRepository::fake` in tests. Unknown keys throw, and `reset` clears an override; it never deletes a definition. The package has no runtime API to create, rename, retype or delete definitions. An application that manages arbitrary settings at runtime keeps that lifecycle and its table host-owned. Adoption imports only overrides of file-defined settings: map each legacy key to a definition you have added to source, and keep host-defined dynamic settings out of the manifest.

## Database caching and adoption

`SettingCache` uses the configured key as a prefix, isolating entries by model, database source, table, ownership and definition hashes in both owned and unowned installations. Single-value runtime reads fetch and hydrate only the requested record. Cache entries include a partition generation captured before the database read; committed invalidation changes the generation so an in-flight stale fill cannot be reused. `nvl-settings.cache.ttl` defaults to 300 seconds and bounds the lifetime of obsolete generations. A transaction on the Settings connection reads its own writes without shared cache. Cache invalidation occurs after the real outer commit. `nvl:settings:cache` rebuilds discovery, while `nvl:settings:clear` clears its cache.

`nvl:settings:adopt <manifest>` plans an import from a staged legacy table; `--apply` requires a host `SettingsAuthorization` binding for `SystemActor::Background`. A version 1 manifest names `source_table`, `expected_count`, explicit `key_replacements`, and `expected_revisions` for every mapped target. Use revision `0` for absent targets and the exact current revision for existing rows. Apply uses `SettingWriter::set` for each target inside one target connection transaction, then reconciles all targets before commit. A stale revision or mismatch rolls back the whole import. The plan returns counts, never setting values. This is a staged import workflow, not automatic legacy schema conversion.

For a legacy `(scope, key)` table, set `scope_column` and group `key_replacements` as `{"source_scope":{"source_key":"target.full.key"}}`. Set `value_encoding: "json"` for JSON values or use the default `"target_codec"`. `preserve_identity: true` requires source UUIDs and preserves `created_at` and `updated_at` at whole-second UTC precision. Use `valid_from_column` to carry a legacy validity start. An `orphan_policy` of `"report"` includes each unmapped source identity and leaves its legacy row in place. Set `expected_count` to the total source count including reported orphans.

Freeze legacy writes while staging. For extended manifests, copy the plan's `fingerprint` into the reviewed manifest before `--apply`. A preserved target row that matches its source can be reused after retrying. Run `--verify` with the reviewed fingerprint before switching application reads. The schema, source rows and target definitions contribute to the fingerprint.

Source reads stop after the declared count plus one sentinel row, rejecting oversized staging tables without loading all their values into application memory.

For large sources, run `php artisan nvl:adopt settings plan|apply|verify|activate <manifest.json>` with the same manifest. It needs the Core adoption tables (`nvl-core.adoption.migrations.enabled`). `apply` and `activate` take the reviewed `--fingerprint`; a failed `apply` resumes with `--run`. Each committed batch writes through `SettingWriter` at the reviewed revision and survives a later failure, so keep legacy writers stopped until verify and activate pass. Before it accepts a stored checkpoint, `apply` re-reads the committed source prefix and refuses to resume if any override it already staged was deleted or changed; it never rewinds or rewrites that row. `nvl:settings:adopt` keeps its all-or-nothing transaction.

## Setting change subject reference

`SettingChanged` contains a string ID, canonical key, revision, operation, `SettingAuditContext`, and scalar `SettingSubjectReference` (`type` is `nvl_setting`). It contains no setting value or model. The explicit principal supplies audit actor identity. An optional consumer supplied `SettingsAuditContextProvider` can add bounded request metadata; the package default supplies none and never reads ambient Request or Auth. See [event schema](docs/events.md).

## Testing your app

Bind `SettingsAuthorization` in host tests, register definitions via `DefinitionRepository::fake`, and exercise `SettingReader` and `SettingWriter` with a real test database. Build consumer HTTP controllers and DTOs in the host; the package's HTTP fixture tests demonstrate 404/409 mapping without package routes. Test cache, outer transaction rollback, exact revisions, and owner admission at the service boundary. `nvl/settings` does not require Spatie Data, TypeScript Transformer, or Tenancy at runtime.

## License

MIT.

Shared [service contracts, model extensions and composition](https://github.com/nvl-laravel-suite/laravel-suite/blob/main/docs/consumer-api.md) apply alongside the package-specific rules above.
