<?php

namespace CoreIntegration\LaravelApi\Enums;

enum Operator: string
{
    case Eq = 'eq';
    case Neq = 'neq';
    case Gt = 'gt';
    case Gte = 'gte';
    case Lt = 'lt';
    case Lte = 'lte';
    case In = 'in';
    case NotIn = 'notIn';
    case Contains = 'contains';
    case StartsWith = 'startsWith';
    case EndsWith = 'endsWith';
    case Like = 'like';
    case Null = 'null';
    case NotNull = 'notNull';
    case Between = 'between';

    /** Operator names are case-sensitive; the spec defines one canonical spelling. */
    public static function tryFromInput(string $value): ?self
    {
        return self::tryFrom($value);
    }

    public function isList(): bool
    {
        return $this === self::In || $this === self::NotIn || $this === self::Between;
    }

    public function takesValue(): bool
    {
        return $this !== self::Null && $this !== self::NotNull;
    }

    public function appliesTo(FieldType $type): bool
    {
        return in_array($this, self::forType($type), true);
    }

    /** @return list<self> */
    public static function forType(FieldType $type): array
    {
        $nullChecks = [self::Null, self::NotNull];

        return match ($type) {
            FieldType::String, FieldType::Text => [
                self::Eq, self::Neq, self::In, self::NotIn, self::Contains, self::StartsWith,
                self::EndsWith, self::Like, self::Between, ...$nullChecks,
            ],
            FieldType::Integer, FieldType::Numeric => [
                self::Eq, self::Neq, self::Gt, self::Gte, self::Lt, self::Lte,
                self::In, self::NotIn, self::Between, ...$nullChecks,
            ],
            FieldType::Boolean => [self::Eq, self::Neq, ...$nullChecks],
            FieldType::Date, FieldType::DateTime => [
                self::Eq, self::Neq, self::Gt, self::Gte, self::Lt, self::Lte, self::Between, ...$nullChecks,
            ],
            FieldType::Json => $nullChecks,
        };
    }

    /** SQL comparison for the scalar comparison operators. */
    public function sqlComparison(): ?string
    {
        return match ($this) {
            self::Eq => '=',
            self::Neq => '!=',
            self::Gt => '>',
            self::Gte => '>=',
            self::Lt => '<',
            self::Lte => '<=',
            default => null,
        };
    }
}
