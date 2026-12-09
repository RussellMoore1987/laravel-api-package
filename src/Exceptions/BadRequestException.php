<?php

namespace CoreIntegration\LaravelApi\Exceptions;

class BadRequestException extends ApiException
{
    public function status(): int
    {
        return 400;
    }
}
