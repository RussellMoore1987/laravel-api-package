<?php

namespace CoreIntegration\LaravelApi\Enums;

enum Action: string
{
    case Read = 'read';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case Restore = 'restore';
    case Custom = 'custom';

    /** "get" is accepted as an alias of "read" (Context API spec). */
    public static function fromInput(string $value): ?self
    {
        return match (strtolower(trim($value))) {
            'get', 'read' => self::Read,
            'create' => self::Create,
            'update' => self::Update,
            'delete' => self::Delete,
            'restore' => self::Restore,
            'custom' => self::Custom,
            default => null,
        };
    }

    public function isWrite(): bool
    {
        return $this !== self::Read;
    }
}
