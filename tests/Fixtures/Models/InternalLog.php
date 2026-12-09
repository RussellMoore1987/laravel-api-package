<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class InternalLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
