<?php

namespace CoreIntegration\LaravelApi\Http;

use Illuminate\Http\JsonResponse;

/**
 * Every API body goes through here so that markup characters are always \u-escaped. The JSON stays
 * identical for clients, but a response that is ever mis-rendered as HTML cannot carry a live tag.
 */
final class Json
{
    public const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    /**
     * @param  array<mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function response(array $body, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers, self::FLAGS);
    }
}
