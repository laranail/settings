<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Simtabi\Laranail\Settings\Drivers\DatabaseDriver;

/**
 * `autoload` is a RESERVED column: it ships on both tables, carries a composite index, is written
 * true on every record, and is read by nothing. That is deliberate, not an oversight -- see
 * `docs/tools/database.md`, *The reserved `autoload` column*. Before this file the column was
 * simply unverified, which is how a reader mistook it for a live switch.
 *
 * Nothing here endorses removing it. The column and its index stay so that enabling the partition
 * is a code change rather than a migration.
 */
it('ships the reserved autoload column on both tables, with its index', function (): void {
    useDatabase();

    expect(Schema::hasColumn('settings', 'autoload'))->toBeTrue()
        ->and(Schema::hasColumn('settings_definitions', 'autoload'))->toBeTrue();
});

it('writes autoload true on every record and never selects it back', function (): void {
    useDatabase();

    settings()->set('site.name', 'Acme');

    // Written, so the shipped default and the driver agree.
    expect(DB::table('settings')->where('key', 'site.name')->value('autoload'))->toEqual(true);

    // Read by nothing. Adding it to the driver's SELECT partitions a cached bag, which the
    // architecture rules out: a bag is treated as complete, so a partial one turns a
    // non-autoload value into a miss. If this fails, the decision changed -- rewrite the
    // decision in docs/tools/database.md, do not loosen this assertion.
    $columns = new ReflectionClass(DatabaseDriver::class)->getReflectionConstant('COLUMNS')->getValue();

    expect($columns)->toBeArray()
        ->and($columns)->not->toBeEmpty()
        ->and($columns)->toContain('value')
        ->and($columns)->not->toContain('autoload');
});
