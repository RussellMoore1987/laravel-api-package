<?php

namespace CoreIntegration\LaravelApi\Parsing;

use CoreIntegration\LaravelApi\Enums\Action;
use CoreIntegration\LaravelApi\Exceptions\BadRequestException;
use Illuminate\Http\Request;
use JsonException;

/** Translates an HTTP request into the same property bag that a Context request uses. */
class RestRequestParser
{
    /** Query parameters that are controls; everything else is a shorthand filter. */
    public const RESERVED = [
        'page', 'perPage', 'columns', 'fields', 'orderBy', 'sort', 'include', 'relationships', 'limit', 'offset',
        'filter', 'filters', 'responseMode', 'responseMeta', 'methodCalls', 'whereHas', 'trashed',
    ];

    private const RESPONSE_CONTROLS = ['responseMode', 'responseMeta'];

    public function __construct(private readonly RequestBody $body) {}

    /** @return array<string, mixed> */
    public function read(Request $request, ?string $id = null): array
    {
        $raw = [];
        $shorthand = [];

        foreach ($request->query() as $key => $value) {
            $key = (string) $key;

            if (in_array($key, self::RESPONSE_CONTROLS, true)) {
                continue;
            }

            if (in_array($key, self::RESERVED, true)) {
                $raw[$key] = $value;
            } else {
                $shorthand[$key] = $value;
            }
        }

        $explicit = $raw['filter'] ?? [];
        if (! is_array($explicit)) {
            throw BadRequestException::because('filter', 'filter must be an object, e.g. filter[status]=active.');
        }

        // Context-only names such as "id" or "action" are plain column filters in REST.
        $raw['filter'] = array_merge($shorthand, $explicit);

        if (isset($raw['filters']) && is_string($raw['filters'])) {
            $raw['filters'] = $this->decodeFilters($raw['filters']);
        }

        if ($id !== null) {
            $raw['id'] = $id;
        }

        return $raw;
    }

    /** @return array<string, mixed> */
    public function write(Request $request, Action $action, ?string $id = null, ?string $customAction = null, bool $replace = false): array
    {
        $raw = ['action' => $action->value];

        if ($replace) {
            $raw['replace'] = true;
        }

        if ($id !== null) {
            $raw['id'] = $id;
        }

        if ($customAction !== null) {
            $raw['customAction'] = $customAction;
        }

        if (in_array($action, [Action::Create, Action::Update, Action::Custom], true)) {
            $raw['data'] = $this->body->decode($request);
        }

        return $raw;
    }

    /** @return array<string, mixed> */
    public function bulk(Request $request, Action $action): array
    {
        $body = $this->body->decode($request);

        $raw = ['action' => $action->value, 'bulk' => true];

        foreach (['allOrNothing', 'data', 'ids'] as $key) {
            if (array_key_exists($key, $body)) {
                $raw[$key] = $body[$key];
            }
        }

        return $raw;
    }

    /**
     * Response presets requested on the query string.
     *
     * @return array<string, mixed>
     */
    public function responseOptions(Request $request): array
    {
        return array_filter([
            'responseMode' => $request->query('responseMode'),
            'responseMeta' => $request->query('responseMeta'),
        ], fn ($value) => $value !== null);
    }

    /** @return array<mixed> */
    private function decodeFilters(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw BadRequestException::because('filters', 'The filters parameter must be valid JSON.');
        }

        if (! is_array($decoded)) {
            throw BadRequestException::because('filters', 'The filters parameter must be a JSON object.');
        }

        return $decoded;
    }
}
