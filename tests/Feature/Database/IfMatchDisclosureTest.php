<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Settings\Services\Definitions\DefinitionRegistry;

/*
 * `If-Match` must not answer an actor the write would refuse.
 */

beforeEach(function (): void {
    $this->rebootWith([
        'laranail.settings.http.enabled'    => true,
        'laranail.settings.http.middleware' => ['api', 'auth'],
    ]);
    useDatabase(['verification.driver' => 'none']);
    allowGates(...Ability::cases());
    Gate::define(Ability::ViewSensitive->gateName(), static fn (): bool => false);
    $this->actingAs(user(1));

    app(DefinitionRegistry::class)->define('mail.password')->encrypted()->register();
    app(DefinitionRegistry::class)->define('mail.host')->sensitive()->register();

    $this->password = TestCredentials::secret('smtp');
    $this->host = TestCredentials::secret('host');
    settings()->set('mail.password', $this->password);
    settings()->set('mail.host', $this->host);
});

it('does not tell an actor without access whether a version matches', function (): void {
    foreach (Ability::cases() as $ability) {
        Gate::define($ability->gateName(), static fn (): bool => false);
    }

    $this->deleteJson('/api/settings/v1/stores/settings/settings/mail.host', [], ['If-Match' => '"guess"'])->assertForbidden();
    $this->putJson('/api/settings/v1/stores/settings/settings/mail.host', ['value' => 'x'], ['If-Match' => '"guess"'])->assertForbidden();
});
