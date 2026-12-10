<?php

declare(strict_types=1);

use Simtabi\Laranail\Settings\Exceptions\InvalidKey;
use Simtabi\Laranail\Settings\Exceptions\LockedSetting;
use Simtabi\Laranail\Settings\Services\Drivers\DriverFactory;

/**
 * `transaction()` is the atomic batch, and `isTransactional()` is how a caller learns whether it
 * will be honoured. Both halves are asserted here on purpose. The degradation on a store with no
 * ACTIVE database layer is deliberate and silent, so a file that only proved the rollback would
 * leave the contract promising atomicity it cannot deliver on three of the five drivers -- and
 * `setMany()` on its own stays non-atomic, which is pinned below so the new path cannot be
 * mistaken for a change to the old one.
 */
it('rolls a whole batch back when a write part way through is refused', function (): void {
    useDatabase();

    settings()->set('site.name', 'Acme');
    settings()->lock('site.name');

    expect(settings()->isTransactional())->toBeTrue();

    $batch = fn (): mixed => settings()->transaction(fn () => settings()->setMany([
        'site.tagline' => 'Written first',
        'site.name'    => 'Refused second',
    ]));

    expect($batch)->toThrow(LockedSetting::class)
        ->and(settings()->missing('site.tagline'))->toBeTrue()
        ->and(settings()->get('site.name'))->toBe('Acme');
});

it('keeps setMany on its own non-atomic, exactly as the contract documents', function (): void {
    useDatabase();

    settings()->set('site.name', 'Acme');
    settings()->lock('site.name');

    $batch = function (): void {
        settings()->setMany([
            'site.tagline' => 'Written first',
            'site.name'    => 'Refused second',
        ]);
    };

    expect($batch)->toThrow(LockedSetting::class)
        ->and(settings()->get('site.tagline'))->toBe('Written first');
});

it('reports a store with no database layer as not transactional, and does not pretend to roll back', function (): void {
    config()->set('laranail.settings.stores.settings.layers', ['runtime', 'shipped']);
    app()->forgetInstance(DriverFactory::class);
    app()->forgetScopedInstances();

    expect(settings()->isTransactional())->toBeFalse();

    // An illegal key refuses before it writes, which behaves the same on every driver -- so the
    // only difference between this case and the first is whether a transaction was available.
    $batch = fn (): mixed => settings()->transaction(fn () => settings()->setMany([
        'site.tagline' => 'Written first',
        'Not-A-Key'    => 'Refused second',
    ]));

    expect($batch)->toThrow(InvalidKey::class)
        ->and(settings()->get('site.tagline'))->toBe('Written first');
});

it('reports a database layer whose tables do not exist yet as not transactional', function (): void {
    // Bootstrap mode: the layer is configured, its tables are not there, so there is nothing to
    // open a transaction on and isTransactional() must not claim otherwise.
    expect(settings()->isTransactional())->toBeFalse();
});
