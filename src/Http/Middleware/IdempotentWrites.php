<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Http\Middleware;

use Closure;
use JsonException;
use Illuminate\Http\Request;
use Simtabi\Laranail\Settings\Data\Key;
use Simtabi\Laranail\Settings\Data\Actor;
use Simtabi\Laranail\Settings\Data\Locale;
use Simtabi\Laranail\Settings\Data\Subject;
use Simtabi\Laranail\Settings\Data\OwnerRef;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Settings\Data\StoreName;
use Simtabi\Laranail\Settings\Exceptions\AccessDenied;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Http\Response as IlluminateResponse;
use Simtabi\Laranail\Settings\Services\Access\AccessGuard;
use Simtabi\Laranail\Settings\Exceptions\SettingsException;
use Simtabi\Laranail\Settings\Contracts\TenantDiscriminator;
use Simtabi\Laranail\Settings\Support\LaravelValueEncrypter;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Replays the stored response to a REST write retried with the same `Idempotency-Key`, tenant,
 * actor, token abilities, host, method and path. A replay is given only while the actor still holds
 * every ability the first request was granted. A retry with a different body is refused with 422, and one sent while
 * the first is still running with 409. Server errors are not stored, so they can be retried, and
 * nothing is stored for a request with no actor.
 *
 * The stored response is encrypted, because it can hold the value of an encrypted setting.
 */
final readonly class IdempotentWrites
{
    public function __construct(
        private Repository $cache,
        private AccessGuard $access,
        private LaravelValueEncrypter $encrypter,
        private int $ttl = 86400,
        private string $prefix = 'laranail-settings',
        private ?TenantDiscriminator $tenant = null,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        $actor = is_string($key) && $key !== '' && strlen($key) <= 255 ? $this->access->resolveActor($request) : null;

        if (! is_string($key) || ! $actor instanceof Actor) {
            /** @var Response */
            return $next($request);
        }

        $abilities = $actor->abilities;

        if ($abilities !== null) {
            sort($abilities);
        }

        $cacheKey = $this->prefix . ':idempotency:' . hash('sha256', implode('|', [
            // The tenant too: `user:1` in two tenants on one host is two people.
            $this->tenant?->current() ?? '', $actor->type->value, $actor->alias ?? '', $actor->id ?? '', json_encode($abilities), $request->getHost(), $request->method(), $request->path(), $key,
        ]));
        $fingerprint = hash('sha256', $request->getQueryString() . '|' . $request->getContent());
        $replay = $this->replay($actor, $cacheKey, $fingerprint);

        if ($replay instanceof Response) {
            return $replay;
        }

        // One request per key at a time: a retry sent while the first runs would write twice.
        $store = $this->cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock($cacheKey . ':lock', 60) : null;

        if ($lock !== null && ! $lock->get()) {
            throw new ConflictHttpException('A request with this Idempotency-Key is still being processed; retry once it has answered.');
        }

        try {
            // The first request may have finished between the read above and taking the lock.
            $replay = $this->replay($actor, $cacheKey, $fingerprint);

            if ($replay instanceof Response) {
                return $replay;
            }

            [$response, $granted] = $this->access->recording(static function () use ($next, $request): Response {
                /** @var Response $response */
                $response = $next($request);

                return $response;
            });

            if ($response->getStatusCode() < 500) {
                $this->store($cacheKey, $fingerprint, $response, $granted);
            }

            return $response;
        } finally {
            $lock?->release();
        }
    }

    /**
     * The stored response for this key, or null; a different body under the same key is 422.
     *
     * @throws AccessDenied when the actor no longer holds an ability the first request was granted
     */
    private function replay(Actor $actor, string $cacheKey, string $fingerprint): ?Response
    {
        $stored = $this->read($this->cache->get($cacheKey));

        if ($stored === null) {
            return null;
        }

        if ($stored['fingerprint'] !== $fingerprint) {
            throw new UnprocessableEntityHttpException('This Idempotency-Key was already used with a different request; send a new key.');
        }

        foreach ($stored['granted'] as [$ability, $subject]) {
            if ($this->access->decide($actor, $ability, $subject)->isDenied()) {
                // Refuses, logs and audits as the first request would have.
                $this->access->authorize($actor, $ability, $subject);
            }
        }

        return new IlluminateResponse($stored['body'], $stored['status'], $stored['headers'] + ['Idempotent-Replayed' => 'true']);
    }

    /** @param list<array{Ability, Subject}> $granted */
    private function store(string $cacheKey, string $fingerprint, Response $response, array $granted): void
    {
        // A streamed body (an export) cannot be kept, and a read needs no replay.
        $body = $response->getContent();

        if ($body === false) {
            return;
        }

        $entry = json_encode([
            'fingerprint' => $fingerprint,
            'status'      => $response->getStatusCode(),
            'body'        => $body,
            'headers'     => array_filter([
                'Content-Type' => $response->headers->get('Content-Type'),
                'ETag'         => $response->headers->get('ETag'),
            ], static fn (?string $value): bool => $value !== null),
            'granted' => array_map(self::encodeGrant(...), $granted),
        ], JSON_THROW_ON_ERROR);

        try {
            $this->cache->put($cacheKey, $this->encrypter->encrypt($entry), $this->ttl);
        } catch (SettingsException) {
            // No application key: the write is answered, but a retry runs it again.
        }
    }

    /**
     * @param array{Ability, Subject} $grant
     *
     * @return array<string, mixed>
     */
    private static function encodeGrant(array $grant): array
    {
        [$ability, $subject] = $grant;

        return [
            'ability'  => $ability->value,
            'store'    => $subject->store->value,
            'key'      => $subject->key?->value,
            'owner'    => $subject->owner instanceof OwnerRef ? [$subject->owner->alias, $subject->owner->id] : null,
            'locale'   => $subject->locale->value,
            'category' => $subject->category,
            'flags'    => [$subject->sensitive, $subject->requiresVerification, $subject->requiresApproval],
        ];
    }

    /**
     * Null for anything this class did not write, so that it is never replayed unchecked.
     *
     * @return array{Ability, Subject}|null
     */
    private static function decodeGrant(mixed $grant): ?array
    {
        if (! is_array($grant) || ! is_string($grant['ability'] ?? null) || ! is_string($grant['store'] ?? null) || ! is_string($grant['locale'] ?? null)) {
            return null;
        }

        $ability = Ability::tryFrom($grant['ability']);
        $key = $grant['key'] ?? null;
        $owner = $grant['owner'] ?? null;
        $category = $grant['category'] ?? null;
        $flags = $grant['flags'] ?? null;

        if (! $ability instanceof Ability || ! is_array($flags)) {
            return null;
        }

        return [$ability, new Subject(
            store: new StoreName($grant['store']),
            key: is_string($key) ? new Key($key) : null,
            owner: is_array($owner) && is_string($owner[0] ?? null) && is_string($owner[1] ?? null) ? new OwnerRef($owner[0], $owner[1]) : null,
            locale: new Locale($grant['locale']),
            category: is_string($category) ? $category : null,
            sensitive: ($flags[0] ?? false) === true,
            requiresVerification: ($flags[1] ?? false) === true,
            requiresApproval: ($flags[2] ?? false) === true,
        )];
    }

    /** @return array{fingerprint: string, status: int, body: string, headers: array<string, string>, granted: list<array{Ability, Subject}>}|null */
    private function read(mixed $stored): ?array
    {
        if (! is_string($stored)) {
            return null;
        }

        try {
            $entry = json_decode($this->encrypter->decrypt($stored), true, flags: JSON_THROW_ON_ERROR);
        } catch (SettingsException|JsonException) {
            return null;
        }

        if (! is_array($entry) || ! is_string($entry['fingerprint'] ?? null) || ! is_int($entry['status'] ?? null) || ! is_string($entry['body'] ?? null)) {
            return null;
        }

        $headers = is_array($entry['headers'] ?? null) ? array_filter($entry['headers'], is_string(...)) : [];

        if (! is_array($entry['granted'] ?? null)) {
            return null;
        }

        $granted = [];

        foreach ($entry['granted'] as $grant) {
            $decoded = self::decodeGrant($grant);

            if ($decoded === null) {
                return null;
            }

            $granted[] = $decoded;
        }

        /** @var array<string, string> $headers */
        return ['fingerprint' => $entry['fingerprint'], 'status' => $entry['status'], 'body' => $entry['body'], 'headers' => $headers, 'granted' => $granted];
    }
}
