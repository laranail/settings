# Changelog

All notable changes to `laranail/settings` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.0] - 2027-01-05


### Security

- Importing: an actor with `import` but not `view_sensitive` could export secrets as ciphertext and
  import them into an unencrypted key, which decrypted them. Ciphertext going anywhere but an
  encrypted setting now needs `view_sensitive`.
- Exports, diffs and dry-run imports: an actor without `view_sensitive` got the plain value of a
  sensitive, unencrypted setting in an export, and could confirm a guess of it with a diff. Such
  values are now left out of its exports and reported as `unknown` or `updated`.
- Comparing with a `plaintext` document now needs `view_sensitive`: it compared decrypted values,
  so `export` alone was enough to test guesses of a secret.
- REST: the definitions listing returned the default of a sensitive, unencrypted definition to
  anyone with `view`. It is now left out, and `has_default` is false, as for an encrypted one.
- REST: `If-Match` was checked before authorization, so an actor without access could learn a
  setting's version from 412 against 403. It now gets 403.
- The tests workflow now limits its token to `contents: read`.
- **Breaking:** the default `guard` actor resolver did not read Sanctum token abilities, so on the
  REST API's default `auth:sanctum` middleware a token limited to `view` could write whatever its
  user could. A token now needs `laranail-settings:<ability>` (or `laranail-settings:*`, `*`), and
  its actor is of type `token` in the audit trail.
- **Breaking:** an idempotent retry was answered from the cache without any authorization, so a
  user whose permission had been removed, or a token with fewer abilities, got the stored response,
  secrets included. A replay is now refused (`403`) unless the actor still holds every ability the
  first request was granted, and token abilities are part of the key. Responses cached by an earlier
  version are not replayed: a retry that spans the upgrade runs again.
- **Breaking:** `manage_stores` could save a `json` layer on any private disk at any relative path,
  and so write files anywhere on it. A saved json layer must now stay inside
  `configuration.json_paths` (default `['local' => 'laranail/settings']`); a saved row outside it is
  skipped and logged. Add your disk and directory there before upgrading if you use another.
- **Breaking:** REST `import` and `diff` accepted a document of any size. One over
  `http.max_document_bytes` (default 1 MiB, measured as JSON) is now refused with `422`; raise it,
  or set `0`, for larger stores. The PHP API and the console are not limited.

## [0.3.0] - 2026-12-30

If a class of yours implements the `Settings` contract, read [Upgrading](docs/upgrading.md#from-02-to-03).

### Added

- **`only()`, `toArray()` and `toJson()` on the `Settings` contract.** `only($keys)` is an alias of `many()`, named as
  Laravel's `Arr::only()` is. `toArray($prefix)` is an alias of `all()`. `toJson($prefix, $flags)` is `all()` as a
  JSON object, so an empty result is `{}`; it throws `JsonException` on a value `json_encode()` refuses. A class that
  implements `Settings` itself must add the three methods; `SettingsManager`, `SettingsDecorator` and `SettingsFake`
  already do.

### Documentation

- **`isTransactional()` is false for an unmigrated database store only during an install.** The 0.2.0 notes, the
  contract docblock and `docs/tools/settings-api.md` said it was false whenever the tables did not exist. The code
  treats the database layer as inactive only while the `laranail.settings.bootstrap` flag or installer-headless reports
  an install, so on a fresh database outside one it returns true. The wording now says that, and the method is
  unchanged, so no caller sees a different answer.

### Fixed

- The database tests no longer trust a migration directory that merely exists. A run stopped between creating the
  shared temporary directory and copying the migration into it left an empty one, `migrate:fresh` over it created
  nothing, and 274 tests failed with "no such table" until it was deleted by hand. A directory now counts only when it
  holds the migration, and it is built privately and renamed into place.

## [0.2.0] - 2026-12-15

### Changed -- `laravel/framework` floor raised to 13.46

- `laravel/framework` now requires `^13.46`. Releases from 13.0.0 to 13.45.x are named by security
  advisories published on 2026-11-17, 2026-11-24, 2026-12-02 and 2026-12-09, and Composer's security
  blocking refuses them, so no installation could resolve to them anyway; the constraint now says so.

### Added

- **A guard separating a database that is unmigrated from one that is unreachable.** Both leave the
  store unready, and only one of them may serve defaults: an install in progress may, an outage may
  not. The existing coverage made that point with a connection pointed at a database file that does
  not exist, which is outage-shaped; the new case is a reachable connection whose tables were simply
  never migrated, which is what a fresh install looks like while `migrate` runs. Proven to fail in
  both directions — a gate that ignores the install evidence, and one that never skips.

- **`transaction()` and `isTransactional()` on the `Settings` contract.** `transaction()` runs
  several writes as one unit on the handle's own store connection, so a refusal part way through
  rolls the whole batch back; each inner write's transaction becomes a savepoint of it.
  `isTransactional()` reports whether that is honoured, which is false for a json, php or config
  store and for a database store whose tables do not exist yet. `setMany()` is unchanged and still
  not atomic.

### Documentation

- **`docs/recipes/migrating-from-qh-8-laravel-options.md` covers reading options during `migrate`.**
  The package it replaces tolerates its own table being absent, so an application arriving from it
  often has historical migrations that call the facade before these tables exist. Measured against
  the shipped defaults, a read there raises `DriverUnavailable` — correctly, since a store that is
  down must not read as a store that is empty. The recipe now points at bootstrap mode and
  `promote()` for the install window, and says why catching `DriverUnavailable` at the call site is
  the wrong fix: the catch cannot tell an install from an outage.

### Changed

- **The `autoload` column is documented as reserved.** It ships on both tables, carries a
  composite index and is written true on every record, and nothing reads it: partitioning a cached
  bag by it would turn a non-autoload value into a miss. The column, its index and its casts stay
  as they are, so enabling the partition later is a code change rather than a migration;
  `docs/tools/database.md` now records the decision and a test pins it.

### Fixed

- **`docs/tools/settings-api.md` no longer advises `DB::transaction()` for an atomic batch.** It
  opens a transaction on the *default* connection, while a store writes through
  `layers.<name>.connection` — so for a store on any other connection it rolled nothing back and
  reported no error. Use `transaction()`.

### Documentation

- A recipe for migrating from `qh-8/laravel-options`, covering the key-grammar gate, re-scoping its
  `{owner}:{prefix}:{key}` keys onto real owners, the `locked` and `autoload` mappings, and the
  three defects of that package this one does not inherit. It explains why no `--from=qh8` importer
  is offered: `ImportedKeys::document()` writes every value at `Scope::global()`, and
  `ImportedKeys::key()` refuses a colon key outright, so an import cannot express the re-scoping.

## [0.1.0] - 2026-11-18

The first public release. `Added` describes the package; `Changed`, `Removed`, `Fixed` and
`Security` matter only to a checkout taken before the first tag, and [Upgrading](docs/upgrading.md)
has the steps for one.

### Added

- **Settings engine.** The `Settings` contract, facade and namespaced `settings()` helper, for any
  owner: the application, or a model by morph alias and id (`OwnerRef`, `Settable`, and
  `HasSettings` with `withSettings()` eager loading and deletion with the owner). Immutable
  `store()`, `for()`, `locale()`, `as()`, `asSystem()`, `asCurrentActor()` and `because()`
  handles; `get`, `lookup`, `has`, `missing`, `many`, `all`, typed getters, `explain`, `set`,
  `setMany`, `forget`, `forgetMany`, `remember`, `lock`, `unlock`, `flush` and `preload`. A stored
  `null` is an answer, distinct from absence. Owners can inherit through their parents, then the
  global value.
- **Layered stores** that work before the database exists and after it does: the `database`,
  `json`, `php`, `config` and `array` drivers (`DriverType`), custom drivers through
  `DriverFactory::extend()`, and `make-store` for further stores. The database layer
  version-checks every write (`ConcurrentModification`; a plain `set()` retries once under a row
  lock), and reports an outage as `DriverUnavailable` or `DriverFailure`, never as a PDO error.
- **Bootstrap and promotion.** Bootstrap mode skips the database layer only on positive evidence of
  an install in progress (`bootstrap`, `stores.<name>.bootstrap`, or laranail/installer-headless).
  `promote()` and `laranail::settings.promote` copy runtime-written values (never shipped defaults)
  into the database under a lock and archive the file. `promote: auto` does it once, as soon as the
  database is ready; `include`/`owners` (and `--only`/`--owner`) promote part of the file;
  `promoteWhenReady()` and the fluent `promotion()` setters choose it per request.
- **Definitions** in code, config, typed classes or the definitions table (`definitions.sources`):
  type (caster aliases and registered enums), default, validation rules, encryption, sensitivity,
  locks, localisation, owner restrictions, categories, step-up verification and approval.
  `laranail::settings.sync-definitions`.
- **Typed settings** (`Typed\TypedSettings` with `#[Store]`, `#[Group]`, `#[Key]`, `#[Encrypted]`,
  `#[Type]`; `typed.classes`) and settings migrations (`Typed\SettingsMigration`: `rename`,
  `move`, `add`, `delete`).
- **Categories**: create, rename, move, delete, get and list, per store, with system categories
  and `DefaultCategoriesSeeder`.
- **Access control.** `Actor` (users, tokens, services and the system), actor resolvers (`guard`,
  `sanctum` with token abilities as a ceiling), authorizers (`gate` on
  `laranail-settings.<ability>`, `permissions`, closures, chains) over 18 abilities (`Ability`),
  deny-by-default for undefined abilities, `authorization.require_actor`, guarded locks with
  `override_lock`, `view_sensitive` redaction, and step-up verification (`password_confirmation`,
  `actor`, `none`, custom).
- **Audit trail** of every write, refusal and configuration change, never holding a value, through
  the `auto`, `database`, `log` and `null` sinks; `$settings->audit()` queries it, and
  `prune-audit` trims it.
- **History** of every value change on a database layer, written in the change's transaction:
  `$settings->history()`, `rollback()`, `historyDiff()`, `laranail::settings.history` and
  `prune-history`. Encrypted payloads stay encrypted, and payloads are removed for an actor without
  `view_sensitive`.
- **Approvals.** A write to a setting that needs approval opens a change request instead:
  `propose()`, `approvals()` (`approve`, `reject`, `cancel`, `find`, listings), minimum approvals,
  no self-approval by default, expiry, and `stale` when the setting changed meanwhile;
  `prune-changes`. The proposed value is stored as the values table would store it.
- **Encryption** at rest for encrypted definitions, in values, history and change requests;
  `laranail::settings.reencrypt` after a key change.
- **Caching** of each scope's rows in front of every database layer, invalidated by generation
  tokens after commit, with stale-while-revalidate (`cache.*`), `warm` and `clear-cache`.
- **Tenancy** (`tenancy.mode`: `none`, `column`, `database`) with a `TenantDiscriminator` that
  detects stancl/tenancy and spatie/laravel-multitenancy; in `column` mode every tenant-owned row
  and query carries the tenant.
- **Export, import and diff** of a store (`export`, `import`, `previewImport`, `compare`, and the
  `export`, `import`, `diff` commands), with encrypted values redacted unless asked for, and
  importers for spatie/laravel-settings, laranail/toolkit and akaunting/laravel-setting.
- **Persisted configuration** of stores, layers and definitions in the database
  (`configuration.persisted`), validated like configuration, gated and audited.
- **REST API**, off unless `http.enabled`: 39 routes under `http.prefix`/v1, named
  `laranail-settings.api.*`, running the same actions as the PHP API, with ETags and `If-Match`,
  `202` for approvals, cursor pages, `Idempotency-Key` replays, a rate limiter and RFC 9457
  problem details.
- **Events** for every change, refusal, approval, category, promotion and prune, carrying
  identifiers only; built-in listeners for alerts (mail, Slack, database notifications, throttled)
  and logging.
- **Commands** under `laranail::settings.*`: `install`, `doctor` (readiness, missing columns,
  configuration problems; `--fix`), `show`, `history`, `promote`, `make-store`, `sync-definitions`,
  `export`, `import`, `diff`, `reencrypt`, `rescope`, `warm`, `clear-cache`, `prune-audit`,
  `prune-history`, `prune-changes` and `prune-orphans`.
- **Testing**: `Settings::fake()` with assertions for writes, forgets and audit entries; Eloquent
  models and factories for every table.
- One migration for every table, tested on SQLite, MySQL 8.4 and PostgreSQL 17 in CI.
- `values.max_bytes` (default 1 MiB, `null` for no limit):
  every write path (the PHP API, REST, import, promotion, approvals) refuses a value whose encoded
  payload is larger, with `InvalidSettingValue` (REST `422 invalid-value`).
- **Runtime overrides.** `override()`, `forgetOverride()`, `hasOverride()`, `clearOverrides()` and
  `withOverrides()` on the `Settings` handle hold a value in memory for the current request or job,
  ahead of every stored layer. An override is keyed like a stored value (store, owner, key, locale)
  and follows the same owner, parents and global walk, so a global override reaches every owner
  that has none of its own. It is validated and cast as a write is (including `values.max_bytes`),
  never written, cached, audited, versioned or encrypted, needs no write ability, wins over locks
  and precedence, and is not exposed over the REST API. `explain()` reports the layer `override`,
  `laranail::settings.show` marks it, typed settings `load()` reads it and `save()` never persists
  it, and the fake supports it. The new `Services\Resolution\Overrides` is bound scoped, so Octane
  and the queue worker drop overrides between requests and jobs. See
  `docs/tools/runtime-overrides.md`.
- **Importers read from filesystem disks.** `laranail::settings.import --disk=<name>` reads an
  export file, or the `toolkit` importer's JSON file, from any configured disk, with the source as
  the path on it; local paths work as before. In PHP, the new `Contracts\DiskImporter` adds
  `readFromDisk(?string $disk, ?string $path, StoreName $store)`, which `ToolkitJsonImporter`
  implements through the injected filesystem factory. With no source, the `toolkit` importer reads
  toolkit's own file from `laranail.toolkit.settings`' disk and path when that config is loaded,
  otherwise `laranail/settings.json` on `local`; toolkit itself is not needed. The command's
  `source` argument is now optional. The REST import takes a document, so it has no disk option.
- `SettingsError`, an interface every exception the package throws implements, so one
  `catch (SettingsError $e)` takes them all.
- `SettingsMisuse`, a `LogicException` that also implements `SettingsError`, for a call the package
  cannot serve: `value()` on a missing or redacted lookup, `flush()` without `for($owner)`,
  `Settings::fake()` with no application, and a settings migration before the provider is
  registered. These threw a plain `LogicException` before; a `catch (LogicException $e)` still
  catches them, and the messages are unchanged.
- **The settings configurator.** An application sets the package up in one class of its own that
  implements `Contracts\SettingsConfigurator`, registered once from a service provider's
  `register()` with `Settings::useConfigurator()`. It runs while the application boots, after
  every provider has registered, so it applies to requests, jobs, Artisan, migrations and
  `config:cache` alike, and may depend on any binding. `SettingsSetup` and its sub-setups set the
  table names and prefix, stores, layers, cache, tenancy, seeding, value limits, HTTP API, audit
  and history retention, approvals, logging, alerts, bootstrap, promotion and persisted
  configuration, each validated where it is called, naming the method and the config path.
  A second registration, or one from `boot()` or a deferred provider, throws naming the call
  sites; a change after the application has booted throws and is reported. With config cached,
  the cached values (captured from the same configurator) stand. `Settings::configuratorRegistration()`
  says where it was registered.
- **Package and module contributors.** A package implements `Contracts\PackageSettingsContributor`
  (identified by its Composer name) and a module `Contracts\ModuleSettingsContributor` (identified
  by `moduleName()`); either registers with `Settings::register()`, which also accepts the
  application's configurator. In the default `Loose` mode packages apply first, then modules, then
  the application; in `Strict` mode (`$settings->mode(ConfiguratorMode::Strict)`) only the
  application applies, and each refused contributor is reported. Every name has one owner: a store
  or layer, or any other setting path, declared by two owners throws naming both, whoever runs
  later. Tables, tenancy, HTTP, the default store, the mode and exclusions are the application's
  alone, and the application can leave a contributor out with `exclude(package:)` or
  `exclude(module:)` to take its names.
- **Behaviour from the configurator.** `driver()`, `caster()`, `importer()`, `define()`,
  `authorizeUsing()`, `verifyUsing()`, `resolveActorsUsing()`, `requireActor()`, `auditTo()` and
  `logTo()` set what config cannot hold (closures, objects, classes built through the container) for
  every request, job and command, and still apply with config cached. Each is used ahead of config,
  and a request's `configuration()` still wins over it. Driver, caster, definition and verifier names
  have one owner like any other entry; audit sinks from every owner add up in order; the authorizer,
  the actor resolver and `requireActor()` are the application's alone.
- **Composition from the configurator.** `decorate()` wraps the settings in a decorator extending
  the new abstract `Configurator\SettingsDecorator`, which forwards every call and wraps again each
  handle `store()`, `for()`, `as()` and the others return, so it survives a chain; the last added
  wraps outermost. `pipe(Stage::BeforeWrite|Stage::AfterRead, …)` adds value stages at the only two
  positions: the caller's value before validation, casting and encryption, and the read value after
  decryption and casting, before redaction. `on()` listens to the package's events, `macro()` and
  `mixin()` add methods to every handle (`SettingsManager` is now `Macroable`; macros are static, so
  the test case flushes them), and `doctorCheck()` adds a check to `laranail::settings.doctor`.
  Decorators, stages, listeners and checks from every owner add up in order; a macro name has one
  owner.
- **`laranail::settings.configurator`.** Shows the application's configurator (class, file and the
  `useConfigurator()` call site), every package and module contributor with what became of it
  (applied, refused in strict mode, excluded by the application), and every configuration key with
  its value, secrets redacted, and its source: `default`, `config`, `configurator` with the owning
  identity, or `persisted`. `--key`, `--owner` and `--scope` narrow it; `--json` is for scripts.
  `laranail::settings.doctor` reports whether the setup ran, warns about each refused or excluded
  contributor, and warns about any `LARANAIL_SETTINGS_*` variable still set, naming the configurator
  method that replaces it; it reads the environment directly, so it works with config cached.

### Changed

- Sanctum token abilities are vendor-scoped: `laranail-settings:<ability>` and
  `laranail-settings:*`, in place of `settings:<ability>` and `settings:*`.
- The table shape is fixed, with `tenancy.mode` as the one switch: ULID keys, a unique `uid` per
  values row, `string(36)` owner ids, JSON title maps, and the definitions, history, change
  requests and persisted configuration tables always created.
- The default store's layers are `['database', 'runtime', 'shipped']`, and `audit.sinks` defaults to
  `['auto']`.
- `definitions.sources` defaults to `['code', 'config']`; add `database` to read definitions saved
  at runtime.
- REST listings read `http.page_size` (default 50, 1 to 200) when no `?limit=` is given.
- Problem `type` URIs point at sections of the exceptions reference.
- Configuration is read with typed getters: a value of the wrong type is an error, not the default.
- Typed settings classes listed in `typed.classes` are bound at boot; one not listed resolves
  unloaded.
- The settings cache reads the time through `Support\Clock`, like the rest of the package, instead of
  the global `now()` helper. Behaviour is unchanged: both read Laravel's date seam, so `travelTo()`
  still applies. An architecture test now refuses `now()` and `today()` outside the providers and
  facades.
- The package's tables carry a `laranail_` prefix by default (`tables.prefix`), so a fresh install
  sits beside an application's own `settings` table with no configuration. To keep the bare names
  of an earlier install, set the prefix to empty with `tables(prefix: '')`; see Upgrading.
- `migrate` syncs the definitions declared in code and config into the definitions table, so a
  fresh install needs no separate `sync-definitions` step. It runs only when code or config
  declares definitions, so an application without any gets no audit entry per deploy.
- The published migration follows Laravel's stock Pint preset, so it passes an application's own
  lint as published. The package's other files keep the shared laranail style, and
  `composer pint` checks both.

### Removed

- **The 20 `LARANAIL_SETTINGS_*` environment variables**, which an earlier cut of this `v0.1.0` tag read (owner decision D4): `config/settings.php`
  now holds literal defaults, and each setting is set from the configurator instead. The variable
  and its replacement are listed in [Upgrading](docs/upgrading.md#environment-variables), and
  `laranail::settings.doctor` and `laranail::settings.configurator` warn about any still set.

Each of the following was removed before the first tag; none was in a tagged release.

- Config keys `schema.path`, `identity.mode`, `ids.type`, `ids.owner_key`, `translations.mode`,
  `categories.soft_deletes`, `definitions.table`, `history.enabled` and `approvals.table`, with the
  `database/settings-schema.php` file, `SchemaShape`, `StoreSchema`, `SchemaShapeRepository` and the
  `IdentityMode`, `OwnerKeyType` and `TranslationsMode` enums: the shape is fixed.
- `Http\ApiRoutes`, `Enums\Capability`, the OpenAPI generator and `laranail::settings.openapi`:
  routes are declared in `routes/api.php`.
- The seven action bundles (`SettingActions`, `StoreActions`, `HistoryActions`, `ApprovalActions`,
  `TransferActions`, `ConfigurationActions`, `CategoryActions`): inject the action.
- The `CategoryRepository`, `DefinitionsRepository`, `AuditRepository`, `HistoryRepository` and
  `ChangeRequestRepository` services: the queries live on the models and in the actions.
- `Http\Middleware\FreshControllers`, `Http\Requests\BodyRequest`, `Data\Http\BodyInput`,
  `Http\Support\ListResponse`, `Support\Messages`, `Support\ConfigValues`, and the
  single-implementation contracts `ReadinessProbe`, `ValueValidator`, `ValueEncrypter`,
  `BootstrapEvidence` and `OwnerResolver`: inject the concrete class or db-tools'
  `SchemaReadinessInterface`.
- The pre-`Services\` class names and their aliases, `PruneOrphans::find()` (use `FindOrphans`) and
  `DatabaseDefinitions::localised()` (use `Support\Translations::nullableText()`).
- The four migration stubs, replaced by `create_laranail_settings_tables.php`.

### Fixed

- A malformed record in a `json` layer's file (bad key, locale, date or version) is reported as
  `DriverFailure` naming the file, instead of an `InvalidKey`, `InvalidIdentifier` or Carbon
  exception.
- `DELETE` with `If-Match` (and `ForgetSetting` with an expected version) forgets only at that
  version, re-checked under a row lock, so a change made after the check answers `412` instead of
  being deleted.
- Two approvals recorded at once both count: the request is re-read under a row lock before an
  approval is added.
- A REST `cursor` the listing did not hand out answers `422` instead of the first page.
- An `Idempotency-Key` retry sent while the first request is still running answers `409` instead
  of running the write a second time. (SP-04)
- An actor without `approve` saw an empty page of change requests when other people's newer
  requests filled the page; their own are now filtered in the query. (SP-05)
- `sync-definitions` read each definition's row and category one query at a time; it now reads
  them once per store. (SP-06)
- Every write (set, forget, lock, unlock, and so each row of an import) read all the rows of its
  scope, twice, to check one; it now reads that row only. (SP-07)
- The JSON driver lost updates under concurrent writers. A write now holds an exclusive `flock`
  on a sidecar `<file>.lock` (local disks) for its read-modify-write, and is version-checked like
  the database layer, so a stale writer gets `ConcurrentModification`. (SP-09)
- `laranail::settings.export` and `POST /stores/{store}/export` stream the document, 500 rows per
  query, instead of building the whole store in memory; the output bytes are unchanged.
  The `StreamExport` action is new; `export()` still returns the `ExportDocument`. (SP-10)
- Two overlapping `sync-definitions` runs no longer fail on each other's rows: the second waits up
  to five seconds for a cache lock, then reports `busy` and changes nothing. (SP-11)
- **Importers no longer overwrite colliding keys in silence.** Source keys that normalise to the
  same settings key (differing by case, `-`, `_` or spaces, or toolkit's nested and dotted spelling
  of one path) made the later one win with no report. The `spatie`, `toolkit` and `akaunting`
  importers now fail with `InvalidImport` naming every colliding group
  (`[Mail-Host, mail_host] -> mail_host`) before anything is written, in a dry run and when
  applied. Input without collisions imports exactly as before. `ImportedKeys::values()` applies the
  same check for a custom importer.
- Documentation checked page by page against the code, and 30 statements corrected: stale counts
  (18 commands, 29 `SettingsException` subclasses, six models), features described as unreleased
  that ship (approvals, re-encryption, persisted configuration), global overrides reaching owners
  only when the setting inherits, encrypted history payloads answered as `null`, recipe snippets
  that missed a gate, an import or a `register()` call, and the stated reason SQL Server is not
  supported. `make-store --connection`'s help now names every shared table it creates.
- When install refuses over a same-named table, its message now names the fix that needs no
  config file, `tables(prefix:)` in the settings configurator, and the publish command for renaming single
  tables; it used to point at config keys in a file that had not been published yet. The
  installation guide says the same, warns that a partly published config replaces the whole
  `tables` array, and lists `sync-definitions` after `migrate`.
- A published config that sets only some keys of a section keeps the defaults of the rest:
  `'tables' => ['prefix' => 'acme_']` no longer drops every other table name. Lists and the maps
  an application names itself (`stores`, `layers`, `importers`, `seed.categories`) are taken as
  written.

### Security

- A change request is found only in the store that holds it. Before, `approve`, `reject` and
  `cancel` through another store's handle or route were authorized against that store and applied
  the value to it.
- Persisted configuration refuses `php` and `config` layers, saved or read back. A `php` layer
  requires the file it names, so an actor with `manage_stores` could run any PHP file on the server
  through the REST API; a `config` layer exposes application configuration.
- REST idempotency replays are keyed by the resolved actor and host as well as the method, path and
  key, so two actors the guard cannot tell apart never share a replay. A retry with a different
  body is refused with `422` instead of being answered with the first response, and the stored
  response is encrypted, since it can hold an encrypted setting's value.
- An audit query without a store filter returns entries of the stores the actor may audit only,
  and is refused (`403`) when there is none. Before, it was authorized against the default store
  and returned every store's entries.
- A persisted layer may not redefine a layer the configuration file defines, saved or read back;
  it could otherwise move a configured store onto another connection, table or driver.
- A value stored encrypted is sensitive whatever its definition now says. Redefining or deleting a
  runtime definition (`manage_definitions`) used to make the stored secret readable in plaintext
  by any actor with `view`, over REST and PHP. Reads now also check the stored row: without
  `view_sensitive`, `get()` throws `AccessDenied`, `explain()` and REST redact, listings omit it.
  `Lookup::isEncrypted()` is new. (SP-01)
- The REST API refuses a request whose actor resolver returns the system actor (`401`
  `actor-required`), which used to skip every check. (SP-02)
- An API token counts as its user in approvals: it can no longer approve its user's own change
  request, and a user and their token are one approval towards `min_approvals`. Approvals
  recorded under `token:` before this release are read as their user's. (SP-03)
- Idempotent replays are keyed by tenant as well as actor: in `column` or `database` tenancy,
  `user:1` of one tenant reusing a key used by `user:1` of another received that tenant's stored
  response. (SP-08)
