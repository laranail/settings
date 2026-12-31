<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Settings\Services\Definitions\DefinitionRegistry;

/*
 * An actor with `import` but not `view_sensitive` must not have an exported secret decrypted
 * into a setting it can read.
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

function transferDecryptionTransfer(string $action, array $data = []): TestResponse
{
    return test()->postJson('/api/settings/v1/stores/settings/' . $action, $data);
}

/** @param list<array<string, mixed>> $entries */
function transferDecryptionDocument(string $mode, array $entries): array
{
    return ['format' => 'laranail/settings', 'version' => 1, 'store' => 'settings', 'mode' => $mode, 'categories' => [], 'settings' => $entries];
}

it('does not decrypt an exported secret into a setting the actor can read', function (): void {
    $export = json_decode(transferDecryptionTransfer('export', ['mode' => 'ciphertext'])->assertOk()->streamedContent(), true)['data'];
    $ciphertext = collect($export['settings'])->firstWhere('key', 'mail.password')['ciphertext'];

    $response = transferDecryptionTransfer('import', ['apply' => true, 'document' => transferDecryptionDocument('ciphertext', [
        ['scope' => 'global', 'key' => 'leak.here', 'locale' => '', 'ciphertext' => $ciphertext, 'encrypted' => true],
    ])]);

    $response->assertForbidden();
    expect(settings()->get('leak.here'))->toBeNull();
});

it('still restores a secret into the encrypted setting it came from', function (): void {
    $export = json_decode(transferDecryptionTransfer('export', ['mode' => 'ciphertext'])->assertOk()->streamedContent(), true)['data'];
    $entry = collect($export['settings'])->firstWhere('key', 'mail.password');
    settings()->set('mail.password', TestCredentials::secret('replacement'));

    transferDecryptionTransfer('import', ['apply' => true, 'document' => transferDecryptionDocument('ciphertext', [$entry])])->assertOk();

    expect(settings()->get('mail.password'))->toBe($this->password);
});
