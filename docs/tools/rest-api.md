# REST API

A JSON API over every capability of the PHP API, in this package and off by default.

## Turning it on

```php
// config/laranail/settings.php
'http' => [
    'enabled'    => true,
    'prefix'     => 'api/settings',      // routes live under <prefix>/v1
    'middleware' => null,                // null: ['api', 'auth:sanctum'] with Sanctum, else ['api', 'auth']
    'rate_limit' => 60,                  // per minute, per user (or IP); 0 for none
    'routes'     => ['approvals' => false],   // switch groups off
],
```

No route is registered until `enabled` is true. The routes are declared in `routes/api.php`, and each controller method takes the action it runs as a parameter, so under Octane no request's actor, tenant or stores reach the next one. Routes are named `laranail-settings.api.<name>` (the owner form of a settings route adds `owners.`), run through `http.middleware` and the `laranail-settings` rate limiter, and every write runs through the idempotency middleware. The host's middleware authenticates; the configured actor resolver turns the request into an [actor](access-control.md) on the `rest` channel, so with the `guard` or `sanctum` resolver a token's `laranail-settings:<ability>` abilities are a ceiling on what it may do. A request nobody is authenticated for is refused (`401`), and so is one the resolver maps to the system actor: the API never runs as trusted code.

## Endpoints

All under `/{prefix}/v1`. `{owner}` is either nothing (the global value) or `owners/{alias}/{id}/`, an owner by morph alias and id.

| Method and path | Route name | Ability |
|---|---|---|
| `GET stores` | `stores.index` | `view` (stores the actor may not view are left out) |
| `GET stores/{store}/definitions` | `definitions.index` | `view` |
| `GET stores/{store}/{owner}settings` | `settings.index` | `view`; keys the actor may not view are left out |
| `GET stores/{store}/{owner}settings/{key}` | `settings.show` | `view` (`view_sensitive` for the value) |
| `PUT stores/{store}/{owner}settings/{key}` | `settings.update` | `update` |
| `DELETE stores/{store}/{owner}settings/{key}` | `settings.destroy` | `forget` |
| `POST`, `DELETE stores/{store}/{owner}settings/{key}/lock` | `settings.lock`, `settings.unlock` | `lock`, `unlock` |
| `GET stores/{store}/{owner}settings/{key}/explain` | `settings.explain` | `view` |
| `GET stores/{store}/{owner}settings/{key}/history` | `settings.history` | `view_history` |
| `POST stores/{store}/{owner}settings/{key}/rollback` | `settings.rollback` | `rollback` |
| `GET audit` | `audit.index` | `view_audit` |
| `GET`, `POST stores/{store}/changes` | `changes.index`, `changes.store` | `approve` to see all; the write's ability to propose |
| `GET stores/{store}/changes/{id}` | `changes.show` | as listing |
| `POST stores/{store}/changes/{id}/approve`, `/reject`, `/cancel` | `changes.approve`, … | `approve`; cancel: the requester |
| `GET`, `POST stores/{store}/categories`, `PATCH`, `DELETE …/{slug}` | `categories.*` | `view`, `manage_categories` |
| `GET configuration`, `PUT`, `DELETE configuration/{stores\|layers}/{name}` | `configuration.*` | `manage_stores` |
| `PUT`, `DELETE stores/{store}/definitions/{key}` | `definitions.update`, `definitions.destroy` | `manage_definitions` |
| `POST stores/{store}/export`, `/import`, `/diff` | `transfer.*` | `export` (`view_sensitive` for plaintext), `import` |

Every route, with request and response examples, status codes and problem types, is in the [REST API reference](rest-api-reference.md).

Each route runs the same action the PHP API runs, and a test reading the live router fails if a route names no controller method, a controller method is not routed, or one does not delegate to an action.

## How a request is handled

A write, end to end. A read takes the same path without the idempotency middleware, `If-Match`
or a change request.

```mermaid
sequenceDiagram
    autonumber
    participant Client
    participant Mw as http.middleware, throttle and IdempotentWrites
    participant Ctl as SettingsController
    participant Access as ApiActor and AccessGuard
    participant Action as SetSetting
    Client->>Mw: PUT /api/settings/v1/stores/settings/settings/site.name
    Mw->>Mw: authenticate, rate limit
    alt Idempotency-Key already answered
        Mw-->>Client: the stored response, Idempotent-Replayed true
    end
    Mw->>Ctl: the request
    Ctl->>Access: resolve the actor on the rest channel, 401 for nobody or the system actor
    Ctl->>Ctl: If-Match against the current ETag, 412 on a mismatch
    Ctl->>Action: handle the write with the actor and the expected version
    Action->>Access: token ability laranail-settings:update, then the authorizer, then step-up
    alt written
        Ctl-->>Mw: 200 with the setting and its new ETag
    else the setting needs approval
        Ctl-->>Mw: 202 with the change request
    else refused or invalid
        Ctl-->>Mw: problem+json, e.g. 403, 412, 422, 423 or 428
    end
    Mw->>Mw: store the response under the Idempotency-Key, unless it is a 5xx
    Mw-->>Client: the response
```

## Requests and responses

A setting:

```http
PUT /api/settings/v1/stores/settings/settings/site.name
Content-Type: application/json
If-Match: "4f1c…"
Idempotency-Key: 6c0d1e8e-…

{"value": "Acme Ltd", "reason": "INC-7"}
```

```json
{"data": {"store": "settings", "scope": "global", "key": "site.name", "locale": "", "found": true,
          "layer": "database", "from": "global", "version": 2, "redacted": false, "value": "Acme Ltd"}}
```

- **ETags.** Every setting response carries an `ETag` derived from store, scope, key, locale and version. Send it back as `If-Match` and the write or delete applies only at that version; a mismatch answers `412`.
- **Approvals.** A write to a setting that needs approval answers `202 Accepted` with the change request.
- **Lists** are `{"data": [...], "meta": {"next_cursor": …}}`; pass `?cursor=` for the next page and `?limit=` (1-200). A cursor the list did not hand out answers `422`.
- **Locales**: `?locale=fr`.
- **Values the actor may not view** are left out, not masked: a list skips the key, a single setting answers `"redacted": true` without `value`.
- **Idempotency.** A write with an `Idempotency-Key` header is answered from cache when retried (same tenant, actor, host, method, path and key) for `http.idempotency.ttl` seconds (24 hours), with `Idempotent-Replayed: true`. A retry with the same key and a different body is refused with `422` and applies nothing; one sent while the first request with that key is still running is refused with `409`, so the write runs once (the idempotency cache store must support locks for this, as Laravel's `redis`, `database`, `file` and `array` stores do). A replay is given only while the actor still holds every ability the first request was granted (`403` otherwise, logged and audited as a refusal), and a token with other abilities has its own keys. The stored response is encrypted with the application key, since it can hold an encrypted setting's value; without an application key, or without an actor, nothing is stored.

## Errors

RFC 9457 problem details, `application/problem+json`:

```json
{"type": "https://opensource.simtabi.com/documentation/laranail/settings/tools/exceptions#locked", "title": "Locked", "status": 423,
 "detail": "Setting [theme] in store [settings] is locked for scope [user:1].", "instance": "/api/settings/v1/…"}
```

| Status | Raised by |
|---|---|
| 401 | no authenticated actor (`actor-required`, `unauthenticated`) |
| 403 | `AccessDenied` |
| 404 | `UnknownStore`, `UnknownSetting`, `UnknownOwner`, `UnknownCategory`, `UnknownChangeRequest` |
| 409 | `ApprovalUnavailable`, `ChangeRequestClosed`, `OwnerNotAllowed`, `StoreNotWritable`, `HistoryUnavailable` |
| 412 | `ConcurrentModification` (`If-Match`) |
| 422 | invalid values, identifiers, imports, definitions or configuration, and request validation (with `errors`) |
| 423 | `LockedSetting` |
| 428 | `VerificationRequired` |
| 429 | the rate limit |
| 503 | `DriverUnavailable` |

## Owners

`owners/{alias}/{id}` resolves through `Owners\MorphMapOwnerResolver`: the alias comes from `http.owners` (alias => class) or the morph map; an alias in neither is `404`, never a class name from the URL. A `Settable` model is loaded, so its parents take part in reads; a missing record is `404`.

## Avoiding route collisions

Laravel keeps the last route registered for a method and URI, and says nothing about the one it
replaced. If the application already serves anything under `/api/settings`, move the API with
`http.prefix` (or `http()->prefix()` in your settings configurator), for example to `internal/config`, which puts
every route under `/internal/config/v1`. An empty prefix mounts the API at `/v1`. Route names do not
change with the prefix, so `route('laranail-settings.api.settings.show', [...])` follows it.

## Response shapes

Every response is a JSON resource (`Http\Resources\*`) wrapped in `data`, whatever the
application sets for its own resources; lists add `meta.next_cursor`. The package's tests validate
each response against its shape. See [Call the REST API with Sanctum](../recipes/calling-the-rest-api-with-sanctum.md).

---

[← Docs index](../../README.md#documentation)
