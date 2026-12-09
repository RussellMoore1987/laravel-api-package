<?php

namespace CoreIntegration\LaravelApi\Audit;

use CoreIntegration\LaravelApi\Contracts\AuditLogger;
use CoreIntegration\LaravelApi\Models\AuditLog;

class DatabaseAuditLogger implements AuditLogger
{
    public function log(AuditRecord $record): void
    {
        AuditLog::query()->create([
            'api_client_id' => $record->apiClientId,
            'user_id' => $record->userId === null ? null : (string) $record->userId,
            'token_id' => $record->tokenId,
            'token_name' => $record->tokenName,
            'permission_group_id' => $record->permissionGroupId,
            'http_method' => $record->httpMethod,
            'path' => mb_substr($record->path, 0, 2048),
            'version' => $record->version,
            'resources' => $record->resources,
            'operations' => $record->operations,
            'response_status' => $record->responseStatus,
            'ip_address' => $record->ipAddress,
            'duration_ms' => $record->durationMs,
            'rate_limit_remaining' => $record->rateLimitRemaining,
            'quota_used' => $record->quotaUsed,
            'payload' => $record->payload,
            'requested_at' => $record->requestedAt,
        ]);
    }
}
