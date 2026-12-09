<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Actions;

use CoreIntegration\LaravelApi\Contracts\MethodCall;
use Illuminate\Database\Eloquent\Model;

class OrderCountCall implements MethodCall
{
    public function handle(Model $record): mixed
    {
        return $record->orders()->count();
    }
}
