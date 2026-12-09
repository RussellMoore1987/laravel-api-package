<?php

namespace CoreIntegration\LaravelApi\Parsing;

use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use Illuminate\Http\Request;
use JsonException;

class RequestBody
{
    private const MAX_DEPTH = 64;

    /** @return array<mixed> */
    public function decode(Request $request): array
    {
        $content = $request->getContent();

        if ($content === '') {
            return $request->post();
        }

        $trimmed = ltrim($content);

        if (! $request->isJson() && ! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            return $request->post();
        }

        try {
            $decoded = json_decode($content, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw BadRequestException::because('body', 'The request body must be valid JSON.');
        }

        if (! is_array($decoded)) {
            throw BadRequestException::because('body', 'The request body must be a JSON object.');
        }

        return $decoded;
    }
}
