<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Tabula\Ai\Triage\AiTriageHandoffTokenCodec;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Tests\TestCase;

final class AiTriageHandoffTokenCodecTest extends TestCase
{
    public function test_encodes_and_verifies_aad_bound_handoff_token(): void
    {
        $codec = new AiTriageHandoffTokenCodec;
        $targetQuery = [
            'tab' => 'pending_my_approval',
            'filters' => [
                'approval_status' => 'overdue',
                'amount_cents' => ['min' => 1000000],
            ],
        ];

        $token = $codec->encode(
            actorId: 'user:42',
            tenantScope: 'tenant-a',
            tableName: 'expenses',
            routeScope: '',
            chainKey: 'expense_approval',
            actionKey: 'review_approval',
            targetQuery: $targetQuery,
            ttlSeconds: 300,
        );

        $this->assertStringStartsWith('tb_ai_trg_', $token);

        // Key order in nested associative array does not break canonical target_query_hash verification.
        $reorderedQuery = [
            'filters' => [
                'amount_cents' => ['min' => 1000000],
                'approval_status' => 'overdue',
            ],
            'tab' => 'pending_my_approval',
        ];

        $decoded = $codec->decodeAndVerify(
            token: $token,
            actorId: 'user:42',
            tenantScope: 'tenant-a',
            tableName: 'expenses',
            routeScope: '',
            chainKey: 'expense_approval',
            actionKey: 'review_approval',
            targetQuery: $reorderedQuery,
        );

        $this->assertSame(1, $decoded['v']);
        $this->assertSame('review_approval', $decoded['action_key']);
        $this->assertSame('expense_approval', $decoded['chain_key']);
        $this->assertSame('bulk', $decoded['scope']);
    }

    public function test_rejects_cross_actor_cross_tenant_cross_table_cross_scope_and_tampered_tokens(): void
    {
        $codec = new AiTriageHandoffTokenCodec;
        $targetQuery = ['tab' => 'pending_my_approval'];

        $token = $codec->encode(
            actorId: 'user:1',
            tenantScope: 'tenant-a',
            tableName: 'expenses',
            routeScope: 'scope-1',
            chainKey: 'expense_approval',
            actionKey: 'review_approval',
            targetQuery: $targetQuery,
            ttlSeconds: 300,
        );

        $cases = [
            'wrong actor' => ['user:2', 'tenant-a', 'expenses', 'scope-1', 'expense_approval', 'review_approval', $targetQuery],
            'wrong tenant' => ['user:1', 'tenant-b', 'expenses', 'scope-1', 'expense_approval', 'review_approval', $targetQuery],
            'global vs tenant' => ['user:1', null, 'expenses', 'scope-1', 'expense_approval', 'review_approval', $targetQuery],
            'wrong table' => ['user:1', 'tenant-a', 'invoices', 'scope-1', 'expense_approval', 'review_approval', $targetQuery],
            'wrong route scope' => ['user:1', 'tenant-a', 'expenses', 'scope-2', 'expense_approval', 'review_approval', $targetQuery],
            'wrong chain' => ['user:1', 'tenant-a', 'expenses', 'scope-1', 'other_chain', 'review_approval', $targetQuery],
            'wrong action' => ['user:1', 'tenant-a', 'expenses', 'scope-1', 'expense_approval', 'other_action', $targetQuery],
            'mutated target_query' => ['user:1', 'tenant-a', 'expenses', 'scope-1', 'expense_approval', 'review_approval', ['tab' => 'all']],
        ];

        foreach ($cases as $label => $args) {
            try {
                $codec->decodeAndVerify($token, ...$args);
                $this->fail("Expected InvalidAiTriageHandoffTokenException for [{$label}].");
            } catch (InvalidAiTriageHandoffTokenException $e) {
                $this->assertSame(403, $e->httpStatus);
                $this->assertSame('invalid_ai_triage_handoff_token', $e->errorCode);
            }
        }

        // Tampered payload bytes.
        $tampered = substr($token, 0, -4).'AAAA';
        $this->expectException(InvalidAiTriageHandoffTokenException::class);
        $codec->decodeAndVerify($tampered, 'user:1', 'tenant-a', 'expenses', 'scope-1', 'expense_approval', 'review_approval', $targetQuery);
    }

    public function test_enforces_clamped_ttl_expiry_and_supports_previous_keys_rotation(): void
    {
        CarbonImmutable::setTestNow('2026-12-09T01:00:00Z');

        try {
            $oldKey = 'base64:'.base64_encode(random_bytes(32));
            $newKey = 'base64:'.base64_encode(random_bytes(32));

            $legacyCodec = new AiTriageHandoffTokenCodec(key: $oldKey);
            $rotatedCodec = new AiTriageHandoffTokenCodec(key: $newKey, previousKeys: [$oldKey]);

            // TTL below 30s is clamped up to 30s.
            $token = $legacyCodec->encode(
                actorId: 'user:7',
                tenantScope: null,
                tableName: 'expenses',
                routeScope: '',
                chainKey: 'expense_approval',
                actionKey: 'review_approval',
                targetQuery: ['tab' => 'pending_my_approval'],
                ttlSeconds: 5,
            );

            CarbonImmutable::setTestNow('2026-12-09T01:00:25Z');
            $decoded = $rotatedCodec->decodeAndVerify(
                token: $token,
                actorId: 'user:7',
                tenantScope: null,
                tableName: 'expenses',
                routeScope: '',
                chainKey: 'expense_approval',
                actionKey: 'review_approval',
                targetQuery: ['tab' => 'pending_my_approval'],
            );
            $this->assertSame('review_approval', $decoded['action_key']);

            // Advance past clamped 30s -> expired.
            CarbonImmutable::setTestNow('2026-12-09T01:00:35Z');
            $this->expectException(InvalidAiTriageHandoffTokenException::class);
            $rotatedCodec->decodeAndVerify(
                token: $token,
                actorId: 'user:7',
                tenantScope: null,
                tableName: 'expenses',
                routeScope: '',
                chainKey: 'expense_approval',
                actionKey: 'review_approval',
                targetQuery: ['tab' => 'pending_my_approval'],
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
