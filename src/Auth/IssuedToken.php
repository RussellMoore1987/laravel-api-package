<?php

namespace CoreIntegration\LaravelApi\Auth;

use Laravel\Sanctum\PersonalAccessToken;

/** A freshly created token. The plain text value is only available at creation time. */
final readonly class IssuedToken
{
    public function __construct(
        public string $plainText,
        public PersonalAccessToken $token,
    ) {}
}
