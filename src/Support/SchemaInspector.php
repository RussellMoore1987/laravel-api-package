<?php

namespace CoreIntegration\LaravelApi\Support;

use CoreIntegration\LaravelApi\Enums\FieldType;
use Illuminate\Database\Eloquent\Model;

/** Reads column metadata from the database schema (cached per instance). */
class SchemaInspector
{
    /** @var array<string, array<string, ColumnInfo>> */
    private array $cache = [];

    /** @return array<string, ColumnInfo> */
    public function columns(Model $model): array
    {
        $connection = $model->getConnection();
        $key = $connection->getName().'.'.$model->getTable();

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $columns = [];

        foreach ($connection->getSchemaBuilder()->getColumns($model->getTable()) as $column) {
            $info = $this->describe($column);
            $columns[$info->name] = $info;
        }

        return $this->cache[$key] = $columns;
    }

    public function flush(): void
    {
        $this->cache = [];
    }

    /** @param array<string, mixed> $column */
    private function describe(array $column): ColumnInfo
    {
        $typeName = strtolower((string) ($column['type_name'] ?? ''));
        $fullType = strtolower((string) ($column['type'] ?? $typeName));

        $length = null;
        if (preg_match('/\((\d+)\)/', $fullType, $m) === 1 && in_array($typeName, ['varchar', 'char'], true)) {
            $length = (int) $m[1];
        }

        $options = [];
        if ($typeName === 'enum' && preg_match_all("/'((?:[^']|'')*)'/", $fullType, $m) > 0) {
            $options = array_map(fn (string $v) => str_replace("''", "'", $v), $m[1]);
        }

        return new ColumnInfo(
            name: (string) $column['name'],
            type: $this->mapType($typeName, $fullType),
            nullable: (bool) ($column['nullable'] ?? false),
            hasDefault: ($column['default'] ?? null) !== null,
            autoIncrement: (bool) ($column['auto_increment'] ?? false),
            length: $length,
            options: $options,
        );
    }

    private function mapType(string $typeName, string $fullType): FieldType
    {
        if ($typeName === 'tinyint' && str_contains($fullType, '(1)')) {
            return FieldType::Boolean;
        }

        return match (true) {
            in_array($typeName, ['bool', 'boolean', 'bit'], true) => FieldType::Boolean,
            in_array($typeName, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8'], true) => FieldType::Integer,
            in_array($typeName, ['decimal', 'numeric', 'float', 'double', 'real', 'float4', 'float8'], true) => FieldType::Numeric,
            $typeName === 'date' => FieldType::Date,
            in_array($typeName, ['datetime', 'timestamp', 'timestamptz', 'timestamp without time zone'], true) => FieldType::DateTime,
            in_array($typeName, ['text', 'tinytext', 'mediumtext', 'longtext'], true) => FieldType::Text,
            in_array($typeName, ['json', 'jsonb'], true) => FieldType::Json,
            default => FieldType::String,
        };
    }
}
