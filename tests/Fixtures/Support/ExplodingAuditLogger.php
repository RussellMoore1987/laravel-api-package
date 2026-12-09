<?php

namespace CoreIntegration\LaravelApi\Tests\Fixtures\Support;

use CoreIntegration\LaravelApi\Audit\AuditRecord;
use CoreIntegration\LaravelApi\Contracts\AuditLogger;
use RuntimeException;

class ExplodingAuditLogger implements AuditLogger
{
    public function log(AuditRecord $record): void
    {
        throw new RuntimeException('audit storage is down');
    }
}
