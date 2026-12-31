<?php

declare(strict_types=1);

use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Settings\Services\Access\AccessGuard;

/*
 * The REST API runs behind `auth:sanctum` by default, while the default actor resolver is `guard`.
 * A token must still be limited by its abilities there.
 */

beforeEach(function (): void {
    $this->rebootWith([
        'laranail.settings.http.enabled'    => true,
        'laranail.settings.http.middleware' => ['api', 'auth'],
    ]);
    useDatabase(['verification.driver' => 'none']);
    allowGates(...Ability::cases());
});

it('limits a token to its abilities with the default guard resolver', function (): void {
    $user = user(1);
    $user->tokenAbilities = ['laranail-settings:view'];
    $this->actingAs($user);

    $this->getJson('/api/settings/v1/stores/settings/settings/site.name')->assertOk();
    $this->putJson('/api/settings/v1/stores/settings/settings/site.name', ['value' => 'Acme'])->assertForbidden();

    expect(settings()->get('site.name'))->not->toBe('Acme')
        ->and(app(AccessGuard::class)->resolveActor()?->abilities)->toBe(['laranail-settings:view']);
});

it('does not limit a session without a token', function (): void {
    $this->actingAs(user(1));

    $this->putJson('/api/settings/v1/stores/settings/settings/site.name', ['value' => 'Acme'])->assertOk();
});
