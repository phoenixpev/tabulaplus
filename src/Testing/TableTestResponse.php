<?php

declare(strict_types=1);

namespace Tabula\Testing;

use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fluent PHPUnit assertion wrapper for Tabula HTTP and hydrated payload responses.
 */
final class TableTestResponse
{
    private readonly TestResponse $response;

    /**
     * @param  TestResponse<Response>  $response
     */
    public function __construct(TestResponse $response)
    {
        $this->response = $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload, int $status = 200): self
    {
        $jsonResponse = new JsonResponse($payload, $status);

        /** @var TestResponse<Response> $wrapped */
        $wrapped = TestResponse::fromBaseResponse($jsonResponse);

        return new self($wrapped);
    }

    /**
     * @return TestResponse<Response>
     */
    public function baseResponse(): TestResponse
    {
        return $this->response;
    }

    public function assertOk(): self
    {
        $this->response->assertOk();

        return $this;
    }

    public function assertStatus(int $status): self
    {
        $this->response->assertStatus($status);

        return $this;
    }

    public function assertForbidden(): self
    {
        $this->response->assertForbidden();

        return $this;
    }

    public function assertUnauthorized(): self
    {
        $this->response->assertUnauthorized();

        return $this;
    }

    public function assertNotFound(): self
    {
        $this->response->assertNotFound();

        return $this;
    }

    public function assertUnprocessable(): self
    {
        $this->response->assertUnprocessable();

        return $this;
    }

    /**
     * @param  list<string>|string  $keys
     */
    public function assertJsonValidationErrors(array|string $keys): self
    {
        $this->response->assertJsonValidationErrors($keys);

        return $this;
    }

    public function assertRowCount(int $expected): self
    {
        Assert::assertCount(
            $expected,
            $this->rows(),
            sprintf('Expected [%d] table rows, got [%d].', $expected, count($this->rows())),
        );

        return $this;
    }

    public function assertTotalCount(int $expected): self
    {
        $meta = $this->meta();
        Assert::assertArrayHasKey('total', $meta, 'Pagination meta does not contain [total].');
        Assert::assertSame($expected, $meta['total']);

        return $this;
    }

    public function assertFirstRowHas(string $key, mixed $expected): self
    {
        return $this->assertRowHas(0, $key, $expected);
    }

    public function assertRowHas(int $index, string $key, mixed $expected): self
    {
        $rows = $this->rows();
        Assert::assertArrayHasKey($index, $rows, "Table row index [{$index}] does not exist.");

        $row = $rows[$index];
        $actual = str_starts_with($key, '_')
            ? ($row[$key] ?? null)
            : ($row['cells'][$key] ?? null);

        Assert::assertSame($expected, $actual, "Failed asserting row [{$index}] field [{$key}] matches expected value.");

        return $this;
    }

    public function assertRowContains(string $key, mixed $expected): self
    {
        foreach ($this->rows() as $row) {
            $actual = str_starts_with($key, '_')
                ? ($row[$key] ?? null)
                : ($row['cells'][$key] ?? null);

            if ($actual === $expected) {
                Assert::assertTrue(true);

                return $this;
            }
        }

        Assert::fail("Failed asserting table rows contain [{$key}] matching expected value.");
    }

    public function assertRowMissing(string $key, mixed $unexpected): self
    {
        foreach ($this->rows() as $row) {
            $actual = str_starts_with($key, '_')
                ? ($row[$key] ?? null)
                : ($row['cells'][$key] ?? null);

            if ($actual === $unexpected) {
                Assert::fail("Unexpected row found with [{$key}] matching forbidden value.");
            }
        }

        Assert::assertTrue(true);

        return $this;
    }

    public function assertActionSucceeded(?string $expectedMessage = null): self
    {
        $status = $this->response->getStatusCode();
        Assert::assertTrue(
            in_array($status, [200, 201, 202], true),
            "Expected action success status (200/201/202), got [{$status}].",
        );

        $data = $this->toArray();

        if (array_key_exists('ok', $data)) {
            Assert::assertTrue((bool) $data['ok'], 'Expected action payload ok=true.');
        }

        if ($expectedMessage !== null) {
            $message = (string) ($data['message'] ?? '');
            Assert::assertTrue(
                $message === $expectedMessage || str_contains($message, $expectedMessage),
                "Expected action message [{$expectedMessage}], got [{$message}].",
            );
        }

        return $this;
    }

    public function assertActionQueued(): self
    {
        $this->response->assertStatus(202);
        Assert::assertSame('queued', $this->json('mode'));

        return $this;
    }

    public function assertTabCount(string $tabKey, int $expected): self
    {
        $counts = $this->tabCounts();
        Assert::assertArrayHasKey($tabKey, $counts, "Tab count for [{$tabKey}] is missing.");
        Assert::assertSame($expected, $counts[$tabKey]);

        return $this;
    }

    public function assertSummaryEquals(string $columnKey, string $summaryKey, mixed $expected): self
    {
        $entries = $this->summaries()[$columnKey] ?? [];

        foreach ($entries as $entry) {
            if (($entry['key'] ?? null) === $summaryKey) {
                Assert::assertSame($expected, $entry['value'] ?? null);

                return $this;
            }
        }

        Assert::fail("Summary [{$columnKey}.{$summaryKey}] not found.");
    }

    public function assertViewMode(string $expectedMode): self
    {
        Assert::assertSame($expectedMode, $this->json('state.mode'));

        return $this;
    }

    public function assertGroupCount(string $groupKey, int $expectedCount): self
    {
        foreach ($this->groups() as $group) {
            if (($group['key'] ?? null) === $groupKey) {
                Assert::assertSame($expectedCount, $group['count'] ?? null);

                return $this;
            }
        }

        Assert::fail("Group [{$groupKey}] not found in response.");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function groups(): array
    {
        $groups = $this->json('groups', []);

        return is_array($groups) ? array_values($groups) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function charts(): array
    {
        $charts = $this->json('charts', []);

        return is_array($charts) ? $charts : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $data = $this->json('data', []);

        return is_array($data) ? array_values($data) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        $meta = $this->json('meta', []);

        return is_array($meta) ? $meta : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function schema(): ?array
    {
        $schema = $this->json('schema');

        return is_array($schema) ? $schema : null;
    }

    /**
     * @return array<string, int>
     */
    public function tabCounts(): array
    {
        $counts = $this->json('dynamic.tab_counts', []);

        return is_array($counts) ? $counts : [];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function summaries(): array
    {
        $summaries = $this->json('summaries', []);

        return is_array($summaries) ? $summaries : [];
    }

    public function json(?string $key = null, mixed $default = null): mixed
    {
        $decoded = $this->response->json();

        if ($key === null) {
            return $decoded;
        }

        return data_get($decoded, $key, $default);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $decoded = $this->response->json();

        return is_array($decoded) ? $decoded : [];
    }

    public function toJson(int $options = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | $options);
    }

    /**
     * @param  list<mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        $result = $this->response->{$method}(...$arguments);

        return $result === $this->response ? $this : $result;
    }
}
