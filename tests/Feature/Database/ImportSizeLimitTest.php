<?php

declare(strict_types=1);

use Simtabi\Laranail\Settings\Enums\Ability;

/*
 * The document of an import or a diff is parsed, validated and written key by key, so its size is
 * bounded before any of that starts.
 */

beforeEach(function (): void {
    $this->rebootWith([
        'laranail.settings.http.enabled'    => true,
        'laranail.settings.http.middleware' => ['api', 'auth'],
    ]);
    useDatabase(['verification.driver' => 'none']);
    allowGates(...Ability::cases());
    $this->actingAs(user(1));
    settings()->set('site.name', 'Acme');
});

/** @return array<string, mixed> an exported document, padded past the given size */
function oversizedDocument(int $bytes): array
{
    $document = test()->postJson('/api/settings/v1/stores/settings/export')->assertOk()->json('data');
    $document['padding'] = str_repeat('a', $bytes);

    return $document;
}

it('refuses a document over the default limit', function (string $route): void {
    $this->postJson('/api/settings/v1/stores/settings/' . $route, ['document' => oversizedDocument(1_100_000)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('document');
})->with(['import', 'diff']);

it('takes the limit from http.max_document_bytes', function (): void {
    $document = oversizedDocument(2_000);
    config()->set('laranail.settings.http.max_document_bytes', 1_000);

    $this->postJson('/api/settings/v1/stores/settings/import', ['document' => $document])->assertUnprocessable()->assertJsonValidationErrors('document');

    config()->set('laranail.settings.http.max_document_bytes', 0);

    $this->postJson('/api/settings/v1/stores/settings/import', ['document' => $document])->assertOk();
});
