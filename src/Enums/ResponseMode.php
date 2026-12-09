<?php

namespace CoreIntegration\LaravelApi\Enums;

enum ResponseMode: string
{
    case FullInfo = 'fullInfo';
    case ColumnData = 'columnData';
    case FormData = 'formData';
    case DataOnly = 'dataOnly';
    case DataOnlySlim = 'dataOnlySlim';

    /** Metadata-only modes never return records. */
    public function returnsRecords(): bool
    {
        return $this !== self::ColumnData && $this !== self::FormData;
    }

    public function includesRootInfo(): bool
    {
        return $this !== self::DataOnlySlim;
    }

    /**
     * Metadata sections included in each resource "info" block (pagination is handled separately).
     *
     * @return list<string>
     */
    public function metaSections(): array
    {
        return match ($this) {
            self::FullInfo => ['form', 'endpoint', 'columns', 'defaultParameters'],
            self::ColumnData => ['endpoint', 'columns', 'defaultParameters'],
            self::FormData => ['form'],
            self::DataOnly, self::DataOnlySlim => [],
        };
    }
}
