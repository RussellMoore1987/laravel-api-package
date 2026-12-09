<?php

namespace CoreIntegration\LaravelApi\Exceptions;

class ForbiddenException extends ApiException
{
    public function status(): int
    {
        return 403;
    }
}
