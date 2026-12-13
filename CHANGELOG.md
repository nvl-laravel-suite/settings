# Changelog


All notable changes to `nvl/settings` are documented here.

## [Unreleased]

## [8.2.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- add suite-wide PostgreSQL morph safety, batch APIs, caching, and orphan/retention lifecycle
<!-- NVL GENERATED CHANGES END -->

## [8.1.0] - 2026-12-11

<!-- NVL GENERATED CHANGES START -->
### Changed

- add batch writes, request memoization, first-class options, inspection helpers, multi-file namespaces, and public testing trait
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.4.1] - 2026-12-07

### Fixed

- Delete pruning refuses to remove stored overrides when discovery finds no definitions at all, unless `nvl:settings:sync --force` (or `SettingWriter::sync(force: true)`) confirms it. A deploy without its settings directory can no longer prune every override.
- A configured discovery root or pattern that matches no directory is reported instead of passing silently: `nvl:settings:validate` prints a warning and lists it in `missing_roots`, and `nvl:settings:doctor` adds the advisory `definitions.roots` warning. Neither fails, so an install without the default `settings` directory stays healthy.
- The built-in config override denials (`app.key`, `app.debug`, `app.env`, `app.timezone`, `database.*`, `cache.*`, `nvl-settings.*`) always apply. A host `nvl-settings.overrides.denied` list, which Core merges by replacement, previously dropped them.
- `reset` stores the current definition's type, fallback, hash and metadata, so a reset owner override reads the current default instead of the stale fallback captured at its first write.
- Float decimals are stored as exact plain decimal text (`0.00001` instead of `1.0E-5`, `1234567.891234567` instead of the rounded `1234567.8912346`), for values and definition defaults.

### Changed

- `nvl-settings.overrides.denied` defaults to `[]` and only adds host patterns to the built-in denials.
- Documented that definition sync reconciles only the partition it runs in, that writes after `nvl:settings:sync` need the reader's current revision, and that observer vetoes apply to sync prunes, not to quiet reconciliation.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Waves 1-3 correctness, security, curl reuse, and skill fixes across 15 packages
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-17

### Fixed

- Text and enum settings reject values containing a NUL byte. PostgreSQL silently truncated such a value at the NUL while the write reported success.
- JSON settings keep the zero fraction of floats (`1.0` is stored as `1.0`, not `1`), so a value accepted under a float-sensitive rule reads back unchanged and still passes that rule during `nvl:settings:sync` reconciliation.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Fixed

- `SettingWriter` and the `nvl:adopt` settings adapter reload Eloquent actors through Core's `CanonicalActorResolver` on the write connection before every write and every adoption phase, so a lagging read replica, revoked, deleted or substituted actor cannot authorize. The writer's own actor resolver was removed.
- A vetoed `set`, `reset`, create or sync prune save now throws `SettingWriteRejectedException` before cache invalidation or `SettingChanged`, instead of reporting success.
- `SettingsDoctor` requires a complete, valid and ready unique index on the setting identity; a partial unique index no longer passes `schema.index.identity`.
- Resuming `nvl:adopt settings` re-reads the committed source prefix through `assertCheckpoint()` and refuses when a staged override behind the cursor was deleted or changed, for incomplete and completed steps alike.

### Added

- `Nvl\Settings\Exceptions\SettingWriteRejectedException`, a `SettingException` that maps to `operation_failed`.

### Changed

- Documented that definitions stay file-defined: dynamic runtime definitions are host-owned, and adoption imports only overrides of file-defined settings.

<!-- NVL GENERATED CHANGES START -->
### Changed

- implement the Final spec audit for one release
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

### Added

- Adoption runs through nvl:adopt with reviewed, checkpointed batches and an explicit activate step. Committed batches survive a failure. Keep writers stopped until verify and activate pass. SettingsAdopter::execute() stays atomic in 7.x. The `settings` adapter batches overrides by source (scope, key) through `SettingWriter`, skips overrides that already match on resume, and stores a digest of the written revisions with each checkpoint. `nvl:settings:adopt` is unchanged.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Highlights

- Adopt legacy settings, support dotted leaf keys, and resolve active overrides, configuration, and caller defaults in order.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close NVL consumer adoption and portability gaps
- Merge pull request #21 from nicolasvlachos/codex/consumer-postgresql-validation
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-13

### Changed

- Align database profile documentation and diagnostics with SQLite and PostgreSQL.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-11

### Fixed

- Inspect the platform settings store once per config projection instead of twice, and read its columns in one schema query.
- Return a definition default with the runtime type of its stored fallback (decimal text, integers, date objects) before the first synchronization.
- Deny a config mapping whose target contains a denied key, such as `app` when `app.key` is denied.
- Keep an equivalent `SettingWriter::set` a no-op when stored JSON reorders definition metadata keys.
- Store decimal text without the surrounding whitespace that numeric strings permit.
- Run the row checks of `nvl:settings:doctor` on a connection with a table prefix.

<!-- NVL GENERATED CHANGES START -->
### Changed

- store setting validity as datetime and harden reads
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.

## [6.0.0] - 2026-10-20

### Changed

- Support native owned values under explicit admission and immutable definition catalogs. Preserve scoped configuration projection and restore host configuration after each boundary.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Changed

- SettingRepository keeps its scoped lifetime using scopedIf. The Setting facade continues through the alias of this same contract. InteractsWithSettings retains definition-only scope. Document contract substitution and truthful host fixtures in Testing your app.
- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Default database config overrides to off and apply explicitly enabled projection only during request/job execution.
- Restore projected configuration at lifecycle boundaries; discovery and config caching perform no settings queries.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/settings` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.0.1] - 2026-09-22

### Added

- Added mixed platform/tenant setting ownership, immutable opt-in definitions,
  captured cache identities, package adoption, and tenant-aware diagnostics.

### Fixed

- Bypass shared caching during settings-connection transactions so reads see pending writes without caching values that can still roll back.
- Exercise cache serialization and invalidation with real commits in a dedicated test case.

## [2.0.0] - 2026-08-29

### Changed

- Established `SettingRepository`, typed Actions, value-free event subjects,
  and the Setting facade as the 2.0 consumer boundary; direct consumer
  Setting-model queries now fail Suite audit.

## [1.0.7] - 2026-08-22

### Changed

- Aligned the documented runtime requirement with the PHP 8.4+ package
  baseline.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Added a manifest-driven, dry-run-first legacy adoption API/command with
  explicit key replacements, definition/codec validation, exact count
  reconciliation, idempotent writes, and same-name schema collision checks.
- Added replaceable, value-free actor and request context to after-commit
  `SettingChanged` events.
- Added portable typed integer list/map rules for JSON setting definitions and
  fixed dotted canonical keys bypassing root value validation.
- Excluded tests and development-only analysis configuration from release
  archives, and expanded consumer operational-contract coverage.
- Consolidated the complete source-defined v1 storage schema into the clean-install create migration.
- Added deterministic, bounded `*.settings.php` and `*.settings.json`
  discovery through one validation and synchronization pipeline.
- Added source checksums, `nvl:settings:validate`, isolatable synchronization,
  and source status DTO/API output.
- Added validated, independently configurable management API path and route
  name prefix.
- Added bounded management pagination, revision-0 create semantics, scheduled
  validity windows, effective-source reporting, and concurrent create
  protection.
- Injected the Laravel application contract into definition discovery and added
  the documented `settings-migrations` publish tag.
- Hardened uncached source validation/synchronization, atomic cache refresh,
  removed-namespace orphaning, exact reset behavior, schema adoption, and
  doctor diagnostics.
- Added explicit nullable override state to the consolidated clean-install
  schema.
- Replaced permissive value casting with canonical boolean, integer, JSON,
  date, and timezone-aware date-time encoding.
- Made synchronization preserve locked live overrides and monotonic revisions
  instead of upserting a stale pre-transaction snapshot.
- Switched value caching to primitive arrays with after-commit invalidation and
  a versioned Laravel 13-safe cache key.
- Added one-query bulk reads, definition-only config mappings, stable management
  API 404/409 error envelopes, and column-based custom-table diagnostics.
- Tightened the repository to definition-owned fallbacks plus explicit
  `setMany`, and added `hasOverride` to public value contracts.
- Made canonical repeat writes idempotent, hardened primitive cache hydration,
  normalized definition hash failures, and made invalid synchronization dry
  runs fail.
- Preserved accepted date-time microseconds while requiring storage-compatible
  whole-second precision for scheduled validity windows, and rejected
  non-UTF-8 text before persistence.
- Extracted the atomic synchronization capability from its console adapter and
  tightened schema diagnostics for index uniqueness and multi-row failures.

## [1.0.0] - 2026-08-08

- Added source-controlled definitions, registered scopes, and typed runtime overrides.
- Added effective-value and source DTOs, revisions, synchronization, orphan handling, and events.
- Added safe optional Laravel config overrides and unavailable-database boot behavior.
- Added schema diagnostics and opt-in management routes.
