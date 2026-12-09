<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Support;

use CoreIntegration\LaravelApi\Audit\AuditRecord;
use CoreIntegration\LaravelApi\Contracts\AuditLogger;

class MemoryAuditLogger implements AuditLogger
{
    /** @var list<AuditRecord> */
    public static array $records = [];

    public function log(AuditRecord $record): void
    {
        self::$records[] = $record;
    }
}
