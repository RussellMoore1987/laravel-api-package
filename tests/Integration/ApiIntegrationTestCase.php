<?php

namespace CoreIntegration\LaravelApi\Tests\Integration;

use CoreIntegration\LaravelApi\Tests\TestCase;
use Illuminate\Testing\TestResponse;

abstract class ApiIntegrationTestCase extends TestCase
{
    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = $this->actAsClient();
    }

    /** @return array<string, string> */
    protected function jsonServer(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token];
    }

    /** @param array<string, mixed> $body */
    protected function context(array $body): TestResponse
    {
        return $this->postJson('/api/v1/context', $body);
    }
}
