<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Settings\Services\Definitions\DefinitionRegistry;

/*
 * A plaintext diff compares decrypted values, so it needs `view_sensitive` like a plaintext export.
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

function transferDiffOracleTransfer(string $action, array $data = []): TestResponse
{
    return test()->postJson('/api/settings/v1/stores/settings/' . $action, $data);
}

/** @param list<array<string, mixed>> $entries */
function transferDiffOracleDocument(string $mode, array $entries): array
{
    return ['format' => 'laranail/settings', 'version' => 1, 'store' => 'settings', 'mode' => $mode, 'categories' => [], 'settings' => $entries];
}

it('does not confirm a guessed secret through a plaintext diff', function (): void {
    transferDiffOracleTransfer('diff', ['document' => transferDiffOracleDocument('plaintext', [
        ['scope' => 'global', 'key' => 'mail.password', 'locale' => '', 'value' => $this->password, 'encrypted' => true],
    ])])->assertForbidden();
});
