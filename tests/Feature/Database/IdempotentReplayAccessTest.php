<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Simtabi\Laranail\Settings\Enums\Ability;
use Illuminate\Database\Eloquent\Relations\Relation;
use Simtabi\Laranail\Settings\Tests\Fixtures\TestUser;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Settings\Services\Definitions\DefinitionRegistry;

/*
 * A stored response is an answer like any other: it goes only to an actor who may still have it.
 */

beforeEach(function (): void {
    $this->rebootWith([
        'laranail.settings.http.enabled'    => true,
        'laranail.settings.http.middleware' => ['api', 'auth'],
    ]);
    useDatabase(['stores.settings.owners' => ['user'], 'verification.driver' => 'none']);
    Relation::morphMap(['user' => TestUser::class]);
    allowGates(...Ability::cases());
    $this->actingAs(user(1));
});

function replayPut(string $key, mixed $value): TestResponse
{
    return test()->putJson('/api/settings/v1/stores/settings/settings/' . $key, ['value' => $value], ['Idempotency-Key' => 'retry']);
}

it('refuses a replay once the actor may no longer write', function (): void {
    replayPut('site.name', 'Acme')->assertOk();
    Gate::define(Ability::Update->gateName(), static fn (): bool => false);

    replayPut('site.name', 'Acme')->assertForbidden()->assertHeaderMissing('Idempotent-Replayed');
});

it('does not replay a secret once the actor may no longer view it', function (): void {
    app(DefinitionRegistry::class)->define('mail.password')->encrypted()->register();
    $secret = TestCredentials::secret('smtp');

    replayPut('mail.password', $secret)->assertOk()->assertJsonPath('data.value', $secret);
    Gate::define(Ability::ViewSensitive->gateName(), static fn (): bool => false);

    expect(replayPut('mail.password', $secret)->assertForbidden()->getContent())->not->toContain($secret);
});

it('does not replay the answer of a token to a token with other abilities', function (): void {
    $user = user(1);
    $user->tokenAbilities = ['*'];
    $this->actingAs($user);
    replayPut('site.name', 'Acme')->assertOk();

    $user->tokenAbilities = ['laranail-settings:view'];

    replayPut('site.name', 'Acme')->assertForbidden()->assertHeaderMissing('Idempotent-Replayed');
});

it('still replays to an actor who may make the request', function (): void {
    replayPut('site.name', 'Acme')->assertOk();

    replayPut('site.name', 'Acme')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
});

it('checks the owner and locale of the first request again', function (): void {
    $uri = '/api/settings/v1/stores/settings/owners/user/1/settings/site.name?locale=fr';
    test()->putJson($uri, ['value' => 'Acme'], ['Idempotency-Key' => 'owned'])->assertOk();

    test()->putJson($uri, ['value' => 'Acme'], ['Idempotency-Key' => 'owned'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');
});
