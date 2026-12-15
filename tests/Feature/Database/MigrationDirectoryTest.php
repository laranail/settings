<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/*
 * A run stopped between `mkdir` and `copy` used to leave an empty migration directory that every
 * later run trusted: `migrate:fresh` over it created nothing, and each database test failed with
 * "no such table". The directory counts only when it holds the migration.
 */
it('rebuilds a migration directory that an interrupted run left empty', function (): void {
    $directory = migrationDirectoryPath([], []);

    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }

    if (! is_dir($directory)) {
        mkdir($directory);
    }

    expect(glob($directory . '/*'))->toBe([]);

    useDatabase();

    expect(Schema::hasTable('settings_definitions'))->toBeTrue()
        ->and(is_file($directory . '/2026_01_01_000000_create_laranail_settings_tables.php'))->toBeTrue();
});

it('leaves no half-built directory behind', function (): void {
    useDatabase();

    expect(glob(sys_get_temp_dir() . '/laranail-settings-migrations-*.building-*'))->toBe([]);
});
