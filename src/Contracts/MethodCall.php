<?php

namespace CoreIntegration\LaravelApi\Contracts;

use Illuminate\Database\Eloquent\Model;

/** Computed per-record data exposed through the "methodCalls" request control. */
interface MethodCall
{
    public function handle(Model $record): mixed;
}
