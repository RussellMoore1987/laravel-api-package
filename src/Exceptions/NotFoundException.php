<?php

namespace CoreIntegration\LaravelApi\Exceptions;

class NotFoundException extends ApiException
{
    public function status(): int
    {
        return 404;
    }
}
