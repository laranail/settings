<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Database\Schema\Blueprint;
use Simtabi\Laranail\Settings\Enums\Ability;
use Illuminate\Database\Migrations\Migration;
use Simtabi\Laranail\Settings\Tests\TestCase;
use Simtabi\Laranail\Settings\Contracts\Settings;
use Simtabi\Laranail\Settings\Audit\InMemoryAuditSink;
use Simtabi\Laranail\Settings\Tests\Fixtures\TestUser;
use Simtabi\Laranail\Settings\Exceptions\SettingsException;
use Simtabi\Laranail\Settings\Services\Drivers\DriverFactory;
use Simtabi\Laranail\DbTools\Schema\Contracts\SchemaReadinessInterface;

// Feature tests boot the application; Unit and Arch tests deliberately do not, so a unit
// that quietly relies on the container fails instead of passing.
uses(TestCase::class)->in('Feature');
// Everything that touches a real database; CI runs this group again on MySQL and Postgres.
// On MySQL and Postgres the database outlives a test, so each starts from an empty schema.
uses()->group('database')->beforeEach(function (): void {
    Schema::dropAllTables();
})->in('Feature/Database');

function settings(): Settings
{
    return app(Settings::class);
}

/**
 * Write a shipped-defaults PHP file and point the `shipped` layer at it.
 *
 * @param array<string, mixed> $values
 */
function shipDefaults(array $values): void
{
    $path = sys_get_temp_dir() . '/laranail-settings-' . bin2hex(random_bytes(6)) . '.php';
    file_put_contents($path, '<?php return ' . var_export($values, true) . ';');
    config()->set('laranail.settings.layers.shipped.path', $path);
}

/** An unsaved user the access tests act as. */
function user(int $id = 1): TestUser
{
    return TestUser::make($id);
}

/** Define the `laranail-settings.<ability>` gate for each ability, allowing every user. */
function allowGates(Ability ...$abilities): void
{
    foreach ($abilities as $ability) {
        Gate::define($ability->gateName(), static fn (TestUser $user): bool => true);
    }
}

/** Record audit entries in memory for this request. */
function auditInMemory(): InMemoryAuditSink
{
    $sink = new InMemoryAuditSink;
    settings()->configuration()->auditTo($sink);

    return $sink;
}

/**
 * Put the default store on the database (database, runtime, shipped), with any store
 * overrides, and run the package's migration, as an application would after
 * `install`. On MySQL and Postgres the schema is dropped first, so every test starts empty.
 *
 * @param array<string, mixed> $config extra `laranail.settings.*` values, set before migrating
 * @param list<string> $stores further stores whose values table to create (as make-store would)
 * @param array<string, string> $ownerTables tables to create first (name => bigint|uuid|ulid key), for dedicated stores
 */
function useDatabase(array $config = [], array $stores = [], array $ownerTables = []): void
{
    config()->set('laranail.settings.stores.settings.layers', ['database', 'runtime', 'shipped']);

    foreach ($config as $key => $value) {
        config()->set('laranail.settings.' . $key, $value);
    }

    app()->forgetInstance(DriverFactory::class);
    app()->forgetScopedInstances();

    Artisan::call('migrate:fresh', ['--path' => migrationDirectory($stores, $ownerTables), '--realpath' => true]);
    migrated();
}

/**
 * Where the migration files for one set of stores and owner tables live: one directory per
 * distinct set, shared by every test in the run.
 *
 * @param list<string> $stores
 * @param array<string, string> $ownerTables
 */
function migrationDirectoryPath(array $stores, array $ownerTables): string
{
    $migration = (string) file_get_contents(__DIR__ . '/../database/migrations/create_laranail_settings_tables.php');

    return sys_get_temp_dir() . '/laranail-settings-migrations-' . sha1(serialize([$migration, $stores, $ownerTables]));
}

/**
 * The directory of migration files for one set of stores and owner tables, built when it is
 * missing or incomplete. The migrator requires each file, and PHP keeps every compiled file for
 * the life of the process, so one directory per distinct set is reused rather than a fresh path
 * per call, which would leak a migration's worth of memory per test.
 *
 * A directory counts only when it holds the migration. It used to count when it merely existed:
 * `mkdir` then `copy` are two steps, so a run stopped between them, or a second process reading
 * in between, left an empty directory that every later run trusted. `migrate:fresh` over an empty
 * directory creates nothing, and 274 database tests then failed with "no such table". The files
 * are written to a private directory and renamed into place, so the shared one is never half built.
 *
 * @param list<string> $stores further stores whose values table to create
 * @param array<string, string> $ownerTables tables to create first (name => bigint|uuid|ulid key)
 */
function migrationDirectory(array $stores, array $ownerTables): string
{
    $directory = migrationDirectoryPath($stores, $ownerTables);
    $migrationFile = '2026_01_01_000000_create_laranail_settings_tables.php';

    if (is_file($directory . '/' . $migrationFile)) {
        return $directory;
    }

    $building = $directory . '.building-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($building);

    copy(__DIR__ . '/../database/migrations/create_laranail_settings_tables.php', $building . '/' . $migrationFile);

    if ($ownerTables !== []) {
        file_put_contents($building . '/2025_01_01_000000_create_owner_tables.php', '<?php return new class extends ' . Migration::class . ' {
            public function up(): void
            {
                foreach (' . var_export($ownerTables, true) . (' as $name => $type) {
                    ' . Schema::class . '::create($name, static function (' . Blueprint::class . ' $table) use ($type): void {
                        match ($type) {
                            "uuid"  => $table->char("id", 36)->primary(),
                            "ulid"  => $table->char("id", 26)->primary(),
                            default => $table->bigIncrements("id"),
                        };
                        $table->string("name")->nullable();
                    });
                }
            }
        };'));
    }

    foreach ($stores as $index => $store) {
        $source = (string) file_get_contents(__DIR__ . '/../database/migrations/create_laranail_settings_tables.php');
        file_put_contents(
            sprintf('%s/2026_01_01_0001%02d_create_settings_%s_table.php', $building, $index, $store),
            str_replace('private ?string $only = null;', "private ?string \$only = '{$store}';", $source),
        );
    }

    // A stale empty directory is replaced; when another process finished first, its copy stands.
    if (! @rename($building, $directory)) {
        foreach (glob($building . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($building);
    }

    return $directory;
}

/**
 * After a migration run: the package syncs definitions on `migrate`, which resolves the store
 * registry and other request-scoped services under the config at that moment. Drop them, so a test
 * that changes config afterwards reads it fresh, as a new request would.
 */
function migrated(): void
{
    app(SchemaReadinessInterface::class)->flush();
    app()->forgetScopedInstances();
}

/**
 * The problem type of every exception that names one (the base's `settings-error` aside), read
 * from the exception classes themselves.
 *
 * @return list<string>
 */
function problemTypes(): array
{
    $types = [];

    foreach (glob(__DIR__ . '/../src/Exceptions/*.php') ?: [] as $file) {
        $class = 'Simtabi\\Laranail\\Settings\\Exceptions\\' . basename($file, '.php');

        if (is_subclass_of($class, SettingsException::class) && $class::TYPE !== SettingsException::TYPE) {
            $types[] = $class::TYPE;
        }
    }

    return array_values(array_unique($types));
}
