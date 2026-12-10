# Upgrading NVL Settings to Light

## NVL Light: family 8 (8.0.0)

Light requires PHP 8.4, Laravel 13 and `nvl/core:^8.0`. Upgrade the coordinated NVL package family together to `^8.0`.

- Multi-tenant `nvl/ownership` integration and `OwnershipJobEnvelope` capture on `SettingChanged` have been removed; settings operate in global application scope.
- Boolean environment flags in `config/nvl-settings.php` (`NVL_SETTINGS_CONFIG_OVERRIDES`, `NVL_SETTINGS_CACHE`, `NVL_SETTINGS_DISCOVERY_CACHE`) are parsed strictly with `FILTER_VALIDATE_BOOL`.
- Requires the Core release that adds `AdoptionAdapter::assertCheckpoint()`, which the settings adoption adapter implements to refuse resuming over deleted or changed staged overrides.
- Eloquent actors are reloaded from the write connection in `SettingWriter` and in every `nvl:adopt settings` phase. Authorization failures carry Core's messages (`A persisted canonical actor is required.`, `The actor is unavailable.`); match on `AuthorizationException`, not its message.
- A model observer or listener that returns `false` from `saving`, `updating`, `creating` or `deleting` on a setting makes `set`, `reset` and a `sync` prune (orphan or delete) throw `SettingWriteRejectedException` and roll back. Definition reconciliation saves quietly.
- `nvl:settings:doctor` fails `schema.index.identity` for a partial, invalid or not-ready unique identity index.
- `nvl:settings:sync --prune` and `sync.prune=delete` refuse to delete stored overrides when discovery finds no definitions at all unless `--force` (`force: true`) is passed.
- The config override denials `app.key`, `app.debug`, `app.env`, `app.timezone`, `database.*`, `cache.*` and `nvl-settings.*` are built in and always apply; `nvl-settings.overrides.denied` defaults to `[]` and only adds host patterns.
- `reset` refreshes the row's type, fallback, definition hash and metadata from the current definition. Float decimals serialize as exact shortest plain decimal text, text/enum values reject NUL bytes, and JSON floats preserve their zero fraction (`1.0`).

The package does not require Spatie Laravel Data, TypeScript Transformer, or Tenancy at runtime. Refresh the package lockfile and use a no-dev Composer install to verify a production host.

## Replace management integrations

| Retired package API | Light API |
| --- | --- |
| `GetSettingAction`, `GetManySettingsAction`, `ListSettingsAction` and their contracts | `SettingReader::get`, `getMany`, `paginate` |
| `SetSettingAction`, `ResetSettingAction`, manager `set`/`setMany`/`reset` | `SettingWriter::set`, `reset` with an explicit actor and expected revision |
| `SettingSynchronizer`, `SettingManager::sync` | `SettingWriter::sync` for definition reconciliation only |
| `ValidateSettingsSourcesAction` | `SettingsSourceValidator::inspect` |
| `AdoptSettingsAction` | `SettingsAdopter::execute` or the adoption command with a reviewed manifest |
| Package `Data` classes, management controller, route and middleware | Consumer owned DTOs, Actions, HTTP transport and response mapping |
| Package `Testing\InteractsWithSettings` | Consumer fixture or `DefinitionRepository::fake` |

`SettingRepository` remains a read only runtime contract (`get`, `has`). Replace old mutation calls directly; there are no forwarding aliases. For existing overrides, pass the exact current revision on every write. A missing expected revision is stale. Revision `0` is the create expectation. The writer accepts explicit `Authenticatable|SystemActor` and invokes `SettingsAuthorization` with that same principal. Set `nvl-settings.management.authorization_ability` for Gate backed human writes or bind a host policy; background system writes require a host binding.

Move request metadata collection into a consumer `SettingsAuditContextProvider`. The default is empty. `SettingChanged` uses native `SettingAuditContext` and `SettingSubjectReference`, with no Tenancy envelope, tenant ID, or Data object. Update queued listeners and event caches after draining old serialized payloads.

## Definition sync and staged imports

`nvl:settings:validate`, `nvl:settings:sync --dry-run`, and `nvl:settings:sync` keep their deployment purpose. Sync reconciles definitions and preserves valid live overrides. It cannot act as an unversioned override writer. Do not use an old `setMany` or manager mutation method for imports.

Version 1 adoption manifests require an `expected_revisions` object keyed by every mapped canonical target. Use `0` for an absent row and the exact revision for an existing row. `--apply` passes `SystemActor::Background`; bind `SettingsAuthorization` to admit that operation explicitly. The import validates source values, writes through `SettingWriter` in one target transaction and reconciles before commit. Any failure rolls back all targets. The plan is read only and returns counts without values.

### Checkpointed adoption through nvl:adopt

Adoption runs through `nvl:adopt` with reviewed, checkpointed batches and an explicit activate step. Committed batches survive a failure. Keep writers stopped until verify and activate pass. `SettingsAdopter::execute()` stays atomic. Run `php artisan nvl:adopt settings plan|apply|verify|activate <manifest.json>` with the same manifest `nvl:settings:adopt` takes; `apply` and `activate` require the reviewed `--fingerprint`, and a failed `apply` resumes with `--run`. Each batch writes its overrides through `SettingWriter` at the reviewed expected revision and commits with its checkpoint, so cache invalidation and `SettingChanged` fire once per committed write. A target that changed after it was staged blocks the plan instead of being overwritten. Publish and run the Core adoption migration (`nvl-core.adoption.migrations.enabled`) first. Batching happens only through `nvl:adopt`; `nvl:settings:adopt` and `SettingsAdopter::execute()` still roll back every target on any failure.

## Platform configuration and overrides

Settings operate in global application scope; multi-tenant `nvl/ownership` and the retired Tenancy bridge are removed. Opt into `nvl-settings.overrides.enabled` to project config-mapped definitions, and wrap request work in `PlatformSettingsRuntime::run` where required. Job hooks restore the preceding configuration after success, nested execution or failure. Settings does not install management routes or middleware automatically; recreate only your host's authorized HTTP surface.

## Validity window storage

SQLite and PostgreSQL already store these validity windows without session time-zone conversion. Retain the validity migration filename in published migration histories.

See [README](README.md) for current service signatures and [events](docs/events.md) for event fields.
