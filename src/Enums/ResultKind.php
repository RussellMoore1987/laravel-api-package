<?php

namespace CoreIntegration\LaravelApi\Enums;

enum ResultKind: string
{
    case Records = 'records';
    case Record = 'record';
    case Result = 'result';
}
