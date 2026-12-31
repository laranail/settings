<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Simtabi\Laranail\Settings\Exceptions\UnknownStore;
use Simtabi\Laranail\Settings\Exceptions\InvalidConfiguration;

/*
 * A persisted json layer is written by whoever holds manage_stores, and the driver writes files.
 * It may only name the disks and directories the configuration file allows.
 */

beforeEach(function (): void {
    useDatabase(['configuration.persisted' => true, 'verification.driver' => 'none']);
    config()->set('filesystems.disks.backups', ['driver' => 'local', 'root' => storage_path('backups')]);
});

it('refuses a persisted json layer outside the allowed disks and directories', function (string $disk, string $path): void {
    $editor = settings()->persistedConfiguration();

    expect(fn () => $editor->saveLayer('scratch', ['driver' => 'json', 'disk' => $disk, 'path' => $path]))->toThrow(InvalidConfiguration::class, 'configuration.json_paths')
        ->and(DB::table('settings_stores')->count())->toBe(0);
})->with([
    'another disk'      => ['backups', 'laranail/settings/{store}.json'],
    'another directory' => ['local', 'exports/{store}.json'],
    'a sibling prefix'  => ['local', 'laranail/settings-other/{store}.json'],
    'traversal'         => ['local', 'laranail/settings/../../{store}.json'],
    'backslash'         => ['local', 'laranail/settings/..\\..\\{store}.json'],
]);

it('saves a persisted json layer inside an allowed directory', function (): void {
    settings()->persistedConfiguration()->saveLayer('scratch', ['driver' => 'json', 'disk' => 'local', 'path' => 'laranail/settings/scratch/{store}.json']);

    expect(DB::table('settings_stores')->count())->toBe(1);
});

it('takes the allowed disks and directories from the configuration file', function (): void {
    useDatabase(['configuration.persisted' => true, 'configuration.json_paths' => ['backups' => 'settings'], 'verification.driver' => 'none']);

    settings()->persistedConfiguration()->saveLayer('scratch', ['driver' => 'json', 'disk' => 'backups', 'path' => 'settings/{store}.json']);

    expect(DB::table('settings_stores')->count())->toBe(1);
});

it('skips a saved row that points outside them', function (): void {
    DB::table('settings_stores')->insert([
        ['id' => '01J00000000000000000000001', 'kind' => 'layer', 'name' => 'outside', 'config' => '{"driver":"json","disk":"local","path":"exports/{store}.json"}', 'created_at' => now(), 'updated_at' => now()],
        ['id' => '01J00000000000000000000002', 'kind' => 'store', 'name' => 'extra', 'config' => '{"layers":["outside"]}', 'created_at' => now(), 'updated_at' => now()],
    ]);
    app()->forgetScopedInstances();

    expect(fn (): mixed => settings()->store('extra')->get('a'))->toThrow(UnknownStore::class);
});
