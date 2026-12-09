<?php

namespace CoreIntegration\LaravelApi\Contracts;

use CoreIntegration\LaravelApi\Audit\AuditRecord;

/** Extension point: receives one record per handled API request. */
interface AuditLogger
{
    public function log(AuditRecord $record): void;
}
