<?php

namespace CoreIntegration\LaravelApi\Audit;

use CoreIntegration\LaravelApi\Contracts\AuditLogger;

class NullAuditLogger implements AuditLogger
{
    public function log(AuditRecord $record): void {}
}
