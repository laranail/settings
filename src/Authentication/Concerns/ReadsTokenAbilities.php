<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Authentication\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;

/** Reads the abilities of the Sanctum token a request authenticated with. */
trait ReadsTokenAbilities
{
    /** @return list<string>|null the token's abilities, or null for a session without a token */
    private function abilitiesOf(Authenticatable $user): ?array
    {
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        if (! is_object($token) || ! isset($token->abilities) || ! is_array($token->abilities)) {
            return null;
        }

        return array_values(array_filter($token->abilities, is_string(...)));
    }
}
