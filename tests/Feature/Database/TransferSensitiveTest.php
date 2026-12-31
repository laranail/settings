<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\Settings\Services\Definitions\DefinitionRegistry;

/*
 * An actor without `view_sensitive` must not reach a sensitive value through a transfer.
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

function transferSensitiveTransfer(string $action, array $data = []): TestResponse
{
    return test()->postJson('/api/settings/v1/stores/settings/' . $action, $data);
}

/** @param list<array<string, mixed>> $entries */
function transferSensitiveDocument(string $mode, array $entries): array
{
    return ['format' => 'laranail/settings', 'version' => 1, 'store' => 'settings', 'mode' => $mode, 'categories' => [], 'settings' => $entries];
}

it('does not export a sensitive value without view_sensitive', function (): void {
    foreach (['redacted', 'ciphertext'] as $mode) {
        $body = transferSensitiveTransfer('export', ['mode' => $mode])->assertOk()->streamedContent();

        expect($body)->not->toContain($this->host);
    }

    expect(settings()->as(user(1))->export()->toJson())->not->toContain($this->host)
        ->and(settings()->export()->toJson())->toContain($this->host);
});

it('does not confirm a guessed sensitive value through a diff or a dry-run import', function (): void {
    $document = transferSensitiveDocument('redacted', [['scope' => 'global', 'key' => 'mail.host', 'locale' => '', 'value' => $this->host]]);

    expect(transferSensitiveTransfer('diff', ['document' => $document])->assertOk()->json('data.unchanged'))->toBe([])
        ->and(transferSensitiveTransfer('import', ['document' => $document])->assertOk()->json('data.unchanged'))->toBe([]);
});
