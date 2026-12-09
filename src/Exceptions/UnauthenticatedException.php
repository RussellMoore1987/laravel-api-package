<?php

namespace CoreIntegration\LaravelApi\Exceptions;

class UnauthenticatedException extends ApiException
{
    public function status(): int
    {
        return 401;
    }
}
