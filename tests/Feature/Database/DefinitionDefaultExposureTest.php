<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Settings\Services\Definitions\DefinitionRegistry;

/*
 * The definitions listing must not publish the default of a sensitive setting.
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

it('does not publish the default of a sensitive definition', function (): void {
    $default = TestCredentials::secret('fallback');
    app(DefinitionRegistry::class)->define('api.endpoint')->sensitive()->withDefault($default)->register();

    expect($this->getJson('/api/settings/v1/stores/settings/definitions')->assertOk()->getContent())->not->toContain($default);
});
