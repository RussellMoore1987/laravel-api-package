<?php

namespace CoreIntegration\LaravelApi\Tests\Unit;

use CoreIntegration\LaravelApi\Actions\ResourceResult;
use CoreIntegration\LaravelApi\Enums\ResultKind;
use CoreIntegration\LaravelApi\Exceptions\ValidationFailedException;
use CoreIntegration\LaravelApi\Execution\ReferenceResolver;
use PHPUnit\Framework\TestCase;

class ReferenceResolverTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function resultOf(string $name, array $data, bool $success = true, ResultKind $kind = ResultKind::Record): ResourceResult
    {
        return new ResourceResult($name, $name, $success, 200, $data, kind: $kind);
    }

    public function test_it_finds_dependencies_anywhere_in_the_request(): void
    {
        $raw = [
            'customer_id' => '@customer.record.id',
            'data' => ['invoice_id' => '@invoice.record.id', 'note' => 'plain'],
            'filters' => ['or' => [['x' => ['operator' => 'in', 'value' => '@items.records.*.id']]]],
            'email' => 'me@example.com',
            'handle' => '@@literal',
        ];

        $this->assertEqualsCanonicalizing(['customer', 'invoice', 'items'], (new ReferenceResolver)->dependencies($raw));
    }

    public function test_dependencies_are_unique(): void
    {
        $this->assertSame(['a'], (new ReferenceResolver)->dependencies(['x' => '@a.record.id', 'y' => '@a.record.name']));
    }

    public function test_it_resolves_scalar_references(): void
    {
        $resolved = (new ReferenceResolver)->resolve(
            ['customer_id' => '@customer.record.id', 'data' => ['name' => '@customer.record.name']],
            ['customer' => $this->resultOf('customer', ['id' => 12, 'name' => 'Ada'])],
        );

        $this->assertSame(12, $resolved['customer_id']);
        $this->assertSame('Ada', $resolved['data']['name']);
    }

    public function test_it_resolves_collection_references_with_wildcards(): void
    {
        $resolved = (new ReferenceResolver)->resolve(
            ['invoice_id' => ['operator' => 'in', 'value' => '@invoices.records.*.id']],
            ['invoices' => $this->resultOf('invoices', [['id' => 1], ['id' => 2], ['id' => 3]], kind: ResultKind::Records)],
        );

        $this->assertSame([1, 2, 3], $resolved['invoice_id']['value']);
    }

    public function test_an_empty_collection_resolves_to_an_empty_list(): void
    {
        $resolved = (new ReferenceResolver)->resolve(
            ['invoice_id' => ['operator' => 'in', 'value' => '@invoices.records.*.id']],
            ['invoices' => $this->resultOf('invoices', [], kind: ResultKind::Records)],
        );

        $this->assertSame([], $resolved['invoice_id']['value']);
    }

    public function test_the_success_flag_is_addressable(): void
    {
        $resolved = (new ReferenceResolver)->resolve(['flag' => '@a.success'], ['a' => $this->resultOf('a', [])]);

        $this->assertTrue($resolved['flag']);
    }

    public function test_escaped_at_signs_become_literals(): void
    {
        $resolved = (new ReferenceResolver)->resolve(['data' => ['handle' => '@@ada.lovelace']], []);

        $this->assertSame('@ada.lovelace', $resolved['data']['handle']);
    }

    public function test_plain_strings_are_untouched(): void
    {
        $raw = ['email' => 'ada@example.com', 'note' => '@ not a reference', 'n' => 5, 'flag' => true];

        $this->assertSame($raw, (new ReferenceResolver)->resolve($raw, []));
    }

    public function test_unresolvable_references_fail_instead_of_becoming_null_filters(): void
    {
        $this->expectException(ValidationFailedException::class);

        (new ReferenceResolver)->resolve(['customer_id' => '@customer.record.id'], ['customer' => $this->resultOf('customer', ['name' => 'x'])]);
    }

    public function test_a_null_result_is_unresolvable(): void
    {
        $this->expectException(ValidationFailedException::class);

        (new ReferenceResolver)->resolve(['customer_id' => '@customer.record.id'], ['customer' => new ResourceResult('customer', 'customers', true, 200, null)]);
    }

    public function test_unknown_requests_are_unresolvable(): void
    {
        $this->expectException(ValidationFailedException::class);

        (new ReferenceResolver)->resolve(['customer_id' => '@ghost.record.id'], []);
    }

    public function test_legacy_data_reference_is_rejected_with_its_path(): void
    {
        $this->expectException(ValidationFailedException::class);
        $this->expectExceptionMessage("The reference '@customer.data.id' could not be resolved.");

        (new ReferenceResolver)->resolve(['id' => '@customer.data.id'], ['customer' => $this->resultOf('customer', ['id' => 1])]);
    }

    public function test_resolved_text_is_not_reinterpreted_as_operator_shorthand_in_filters(): void
    {
        $resolved = (new ReferenceResolver)->resolve(
            ['note' => '@a.record.note', 'data' => ['note' => '@a.record.note']],
            ['a' => $this->resultOf('a', ['note' => 'x::null'])],
        );

        $this->assertSame(['operator' => 'eq', 'value' => 'x::null'], $resolved['note']);
        $this->assertSame('x::null', $resolved['data']['note']);
    }

    public function test_verbose_filter_values_are_plain(): void
    {
        $resolved = (new ReferenceResolver)->resolve(
            ['filters' => [['field' => 'note', 'operator' => 'eq', 'value' => '@a.record.note']]],
            ['a' => $this->resultOf('a', ['note' => 'x::null'])],
        );

        $this->assertSame('x::null', $resolved['filters'][0]['value']);
    }
}
