<?php

namespace CoreIntegration\LaravelApi\Exceptions;

class ValidationFailedException extends ApiException
{
    public function status(): int
    {
        return 422;
    }
}
