# Migrate from qh-8/laravel-options

Move `qh-8/laravel-options`' `options` table into this package, re-scoping its owner-prefixed keys
onto real owners.

`qh-8/laravel-options` is unmaintained: its last release is v2.4.0 (2023-08-04) and it supports no
Laravel past 10.

## Why there is no `--apply --from=qh8`

The [importers](../tools/importers.md) read another package's table with one command, and there is
deliberately no source for this one. Two things in the importer framework rule it out, and both are
properties of the framework rather than gaps:

- `ImportedKeys::document()` writes every value at `Scope::global()`, so an import cannot produce an
  owner-scoped value at all.
- `ImportedKeys::key()` refuses a key it cannot make valid. Measured on `b4eaead`:
  `4711:notifications:email_enabled` raises `InvalidImport` — *"use dot notation of `[a-z0-9_]`
  segments"* — rather than flattening the colons into a legal-looking global key.

That is the right failure. A vendor key like `{account}:{prefix}:{key}` is not a key that needs
renaming, it is an **owner** that needs re-scoping, and nothing can infer that mapping from the
string. So this migration is a migration you write, and the rest of this page is its shape.

If your `options` table holds global rows only, `akaunting` is the closest shipped source — but
check first, because one owner-prefixed row aborts the whole import.

## 1. Install beside it

The tables do not collide: the vendor owns `options`, this package owns `laranail_settings` and its
siblings. Install and keep both until the switch has been through a release.

```bash
php artisan laranail::settings.install
php artisan migrate
```

## 2. Gate on the key grammar before you move anything

A settings key is `^[a-z0-9_]+(\.[a-z0-9_]+)*$`, at most 191 characters. The vendor has no grammar
at all, so run this as a **read-only dry run** and read the buckets before writing a migration:

```php
$rows = DB::table('options')->pluck('name');

abort_if($rows->isEmpty(), 500, 'Refusing: inspected 0 rows, so this proves nothing.');

$buckets = $rows->groupBy(fn (string $name): string => match (true) {
    preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/', $name) === 1 => 'global',
    preg_match('/^(.+?):([a-z0-9_]+):(.+)$/', $name) === 1    => 'owner-prefixed',
    default                                                   => 'unrecognised',
});
```

Two rules, and the first is the one that gets skipped:

- **A run that inspects zero rows must fail, not pass.** A query against the wrong connection, or a
  table already renamed, otherwise reports a clean migration of nothing.
- **A non-empty `unrecognised` bucket stops the work.** Name every key in it and decide each one by
  hand. A migration that drops a row it did not recognise is indistinguishable from one that had
  nothing to do.

Scan the live table, not the call sites. A literal-key scan of your code cannot see rows written by
earlier code or by hand, which is where the surprising shapes live.

## 3. Partition, do not rename

One migration, three buckets:

| Row | Destination |
|---|---|
| a legal key | global scope, key unchanged |
| `{owner}:{prefix}:{key}`, owner alive | `Settings::for($owner)`, key `"{$prefix}.{$key}"` |
| anything else | **abort**, naming every offending key |

```php
// One transaction per store: Settings::transaction() opens it on the handle's own store
// connection, so split the loop by store if your owners use dedicated ones.
Settings::transaction(function () use ($rows): void {
    foreach ($rows as $row) {
        // ... legal keys to the global scope, owner-prefixed keys to their owner
    }
});
```

Carry `locked` to `is_locked`, and `payload` to `value`. Discard `options.id`: this package mints
its own ULIDs, and nothing referenced the vendor's ids.

**An owner-prefixed row whose owner is gone is an orphan.** Report it and leave it in `options`.
Migrating it invents an owner; deleting it is a removal nobody asked for.

Do not assume the owner id is an integer. A `uuid` or `ulid` primary key is just as likely, and a
pattern anchored on `^(\d+):` silently reclassifies every one of those rows as `unrecognised` — or,
worse, as global.

## 4. Re-scope the code, and delete the wildcard teardown

The vendor has no owner concept, so an application interpolates one into the key and tears an
owner's settings down with a `LIKE`:

```php
// Before: a raw wildcard delete through the Eloquent escape hatch.
Option::model()->newQuery()->where('name', 'LIKE', "{$account->id}:%")->delete();

// After.
Settings::for($account)->flush();
```

Put `HasSettings` on the owner model and the teardown stops being yours to remember: it flushes with
the owner on force-delete.

`flush()` is also narrower than the `LIKE` it replaces, which matters if your ids are variable
length. With ids `7` and `71`, `LIKE '7:%'` cannot reach `71:` — but `LIKE` has no idea that `7:` is
an id boundary, and a different id scheme makes that luck rather than design.

## 5. Batch writes

The vendor buffers every `set()` and flushes them in one `upsert()` on `save()`, so a settings form
either lands or does not. Here each `set()` writes immediately. Wrap a batch to get the old
guarantee back:

```php
$settings = Settings::for($account);

$settings->transaction(fn () => $settings->setMany($values));
```

Check [`isTransactional()`](../tools/settings-api.md#istransactional) if all-or-nothing matters: a
store with no active database layer runs the callback unwrapped and says nothing.

## 6. What `autoload` and `locked` map to

| Vendor | Here |
|---|---|
| `locked` | `is_locked`, through `lock()` / `unlock()`. A locked write **throws** `LockedSetting` rather than returning silently |
| `autoload` | nothing. The column of that name here is [reserved and unread](../tools/database.md#the-reserved-autoload-column) — an `autoload` argument from a vendor adapter is accepted and ignored |
| `payload` | `value`, with a `type` column; `ValueEncoder` handles the encoding |
| `options.id` | discarded; this package mints ULIDs |

## 7. Three vendor defects you stop inheriting

Worth testing for explicitly, because code may depend on the broken behaviour:

- **An empty string could not round-trip.** The vendor's `get()` treats `''` and `null` alike and
  returns the default, so neither could be stored and read back. Here `lookup()` and `missing()`
  tell a stored `null` from an absent key, so both round-trip. Include a key whose value is `''` and
  one that is `null` in your round-trip check: this is where the improvement shows, and where a
  naive migration quietly changes behaviour.
- **`unset($options['k'])` did not delete.** The vendor's `offsetUnset()` called `set($offset)`,
  writing null.
- **A write to a locked option returned silently.** No exception, no signal. Here it throws, is
  audited, and can be allowed per actor with the `override_lock` ability.

## 8. If a migration reads or writes options

`qh-8/laravel-options` tolerates its own table being absent, so an application migrating away from
it often has historical migrations that call the facade — and those run before this package's
tables exist. Reading there is the one case the steps above do not cover.

Out of the box the read fails rather than guessing. Measured against the shipped defaults, with
the database layer configured and no tables migrated, `settings()->get('site.name', 'fallback')`
raises `DriverUnavailable`; so do `has()` and `all()`. That is deliberate — a store that is down
must not read as a store that is empty, or an outage silently serves defaults.

Turn on bootstrap mode for the install window instead of catching the exception:

```php
// config/laranail/settings.php
'bootstrap' => true,                       // evidence that an install is in progress
'stores' => [
    'settings' => ['bootstrap' => true],   // this store skips its database layer while that holds
],
```

With both set and the tables still absent, a read returns its default, `has()` is false and
`all()` is empty, and the database layer dispatches `LayerSkipped` once so the skip is visible.
A write is not swallowed: it lands in the runtime file, and `settings()->promote()` carries those
values into the database after `migrate`, archiving the file it read them from.

Two things to keep straight:

- **Bootstrap mode is not an outage switch.** It skips the database layer only while there is
  evidence of an install — the flag above, or installer-headless reporting `isInstalling()`.
  After the install, a database that is down still raises `DriverUnavailable`, with no fallback to
  files. That distinction is the whole point of the mode, and it is why catching
  `DriverUnavailable` yourself is the wrong fix: the catch cannot tell the two apart.
- **Turn it off when the install finishes**, and run `promote()`. Leaving it on means a missing
  table reads as an empty store for ever.

The flow is pinned by `tests/Feature/Database/BootstrapAndPromotionTest.php` — the skip, the
`LayerSkipped` event, the runtime-file write, and promotion carrying the values over.

## 9. Verify, then stop

- Round-trip every key: snapshot `options`, migrate, and assert each key reads back with the same
  value **and type**. Assert the row counts match step 2's buckets.
- Prove `down()`: migrate, roll back, and assert this package holds none of the migrated rows while
  `options` is byte-identical to the snapshot. Delete only the rows the migration created, matched
  by key and scope — never `truncate`, since other sources may have written by then.
- Flush one owner and assert another is untouched. The hand-rolled `LIKE` never had that test.
- Keep `options` populated until the switch has shipped. Dropping it is a separate decision.

---

[← Docs index](../../README.md#documentation)
