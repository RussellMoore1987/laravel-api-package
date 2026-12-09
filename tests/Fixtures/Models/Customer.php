<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'is_admin' => 'boolean',
            'lifetime_value' => 'decimal:2',
            'last_order_at' => 'datetime',
        ];
    }

    /** @return HasMany<Address, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<InternalLog, $this> */
    public function internalLogs(): HasMany
    {
        return $this->hasMany(InternalLog::class);
    }

    public function fullName(): string
    {
        return $this->first_name.' '.$this->last_name;
    }

    public function lifetimeValueTotal(): float
    {
        return (float) $this->lifetime_value;
    }
}
