<?php

namespace CoreIntegration\LaravelApi\Exceptions;

class TooManyRequestsException extends ApiException
{
    public function status(): int
    {
        return 429;
    }
}
