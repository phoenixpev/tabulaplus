<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Tabula\AbstractTable;
use Tabula\Ai\AiActionTokenCodec;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Ai\DTO\AiActionDescriptor;
use Tabula\Columns\TextColumn;
use Tabula\Exceptions\AiProposalException;
use Tabula\TableContext;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\TestCase;

final class AiActionTokenCodecTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function basePayload(int $now = 1_750_000_000): array
    {
        return [
            'table' => 'orders',
            'route_scope' => 'web',
            'actor' => 'user:42',
            'tenant' => 'team:7',
            'scope' => 'bulk',
            'action' => 'mark_paid',
            'target_mode' => 'query',
            'target_state' => ['filters' => ['status' => 'pending']],
            'query_hash' => hash('sha256', 'q'),
            'selection_mode' => 'matching',
            'base_ids' => [],
            'base_keys_hash' => hash('sha256', '[]'),
            'base_excluded_ids' => [],
            'base_excluded_hash' => hash('sha256', '[]'),
            'cohort' => null,
            'cohort_hash' => hash('sha256', 'null'),
            'context_id' => null,
            'eligible_count' => 12,
            'state_hash' => hash('sha256', 'state'),
            'input_hash' => hash('sha256', '{}'),
            'input_values' => [],
            'impact_token' => null,
            'has_input_dependent_rules' => false,
            'requires_danger_ack' => false,
            'danger_confirm_phrase' => null,
            'can_execute' => true,
            'is_bulk_edit' => false,
            'prompt_hash' => hash('sha256', 'mark pending orders paid'),
            'row_candidates' => [],
            'iat' => $now,
            'exp' => $now + 300,
        ];
    }

    public function test_roundtrip_encode_and_decode_preserves_claims_and_prefix(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1_750_000_100, 'UTC'));

        $codec = new AiActionTokenCodec('base64:'.base64_encode(random_bytes(32)));
        $token = $codec->encode($this->basePayload(1_750_000_000));

        $this->assertStringStartsWith('tb_ai_act_', $token);

        $decoded = $codec->decode(
            token: $token,
            actorId: 'user:42',
            tenantScope: 'team:7',
            tableName: 'orders',
            routeScope: 'web',
            scope: 'bulk',
            actionKey: 'mark_paid',
        );

        $this->assertSame(12, $decoded['eligible_count']);
        $this->assertSame(['filters' => ['status' => 'pending']], $decoded['target_state']);
        $this->assertTrue($decoded['can_execute']);

        $corrupted = substr($token, 0, -4).'XXXX';

        try {
            $codec->decode($corrupted, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid');
            $this->fail('Expected corrupted token to fail verification.');
        } catch (AiProposalException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('invalid_ai_action_token', $e->errorCode);
        }
    }

    public function test_aad_binding_rejects_mismatched_actor_tenant_table_route_scope_or_action(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1_750_000_050, 'UTC'));

        $codec = new AiActionTokenCodec('base64:'.base64_encode(random_bytes(32)));
        $token = $codec->encode($this->basePayload(1_750_000_000));

        $mismatches = [
            ['user:99', 'team:7', 'orders', 'web', 'bulk', 'mark_paid'],
            ['user:42', 'team:8', 'orders', 'web', 'bulk', 'mark_paid'],
            ['user:42', null, 'orders', 'web', 'bulk', 'mark_paid'],
            ['user:42', 'team:7', 'invoices', 'web', 'bulk', 'mark_paid'],
            ['user:42', 'team:7', 'orders', 'admin', 'bulk', 'mark_paid'],
            ['user:42', 'team:7', 'orders', 'web', 'row', 'mark_paid'],
            ['user:42', 'team:7', 'orders', 'web', 'bulk', 'delete'],
        ];

        foreach ($mismatches as [$actor, $tenant, $table, $routeScope, $scope, $action]) {
            try {
                $codec->decode($token, $actor, $tenant, $table, $routeScope, $scope, $action);
                $this->fail("Expected mismatch ({$actor}, {$tenant}, {$table}, {$routeScope}, {$scope}, {$action}) to throw.");
            } catch (AiProposalException $e) {
                $this->assertSame(403, $e->httpStatus);
                $this->assertSame('invalid_ai_action_token', $e->errorCode);
            }
        }
    }

    public function test_binary_packs_200_row_candidates_under_max_token_length_and_unpacks_cleanly(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1_750_000_010, 'UTC'));

        $candidates = [];
        for ($i = 1; $i <= 200; $i++) {
            $candidates[hash('sha256', (string) $i)] = substr(hash('sha256', "fp-{$i}"), 0, 32);
        }

        $payload = $this->basePayload(1_750_000_000);
        $payload['scope'] = 'row';
        $payload['action'] = 'approve';
        $payload['selection_mode'] = 'single_row';
        $payload['eligible_count'] = 200;
        $payload['row_candidates'] = $candidates;

        $codec = new AiActionTokenCodec('base64:'.base64_encode(random_bytes(32)));
        $token = $codec->encode($payload);

        $this->assertLessThanOrEqual(16384, strlen($token));

        $decoded = $codec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'row', 'approve');
        $this->assertSame($candidates, $decoded['row_candidates']);
    }

    public function test_previous_keys_rotation_supports_decrypting_legacy_tokens(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1_750_000_010, 'UTC'));

        $oldKey = 'base64:'.base64_encode(random_bytes(32));
        $newKey = 'base64:'.base64_encode(random_bytes(32));

        $oldCodec = new AiActionTokenCodec($oldKey);
        $token = $oldCodec->encode($this->basePayload(1_750_000_000));

        $rotatedCodec = new AiActionTokenCodec($newKey, [$oldKey]);
        $decoded = $rotatedCodec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid');
        $this->assertSame(12, $decoded['eligible_count']);

        $newOnlyCodec = new AiActionTokenCodec($newKey, []);
        $this->expectException(AiProposalException::class);
        $newOnlyCodec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid');
    }

    public function test_ttl_expiry_and_bounded_refresh_grace(): void
    {
        $issued = 1_750_000_000;
        $ttl = 300;
        $exp = $issued + $ttl;

        $codec = new AiActionTokenCodec('base64:'.base64_encode(random_bytes(32)));
        $token = $codec->encode($this->basePayload($issued));

        // Exactly at exp: still valid.
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($exp, 'UTC'));
        $decoded = $codec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid', allowRefreshGrace: false);
        $this->assertSame(12, $decoded['eligible_count']);

        // 1s past exp without refresh grace -> 409 ai_action_expired.
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($exp + 1, 'UTC'));

        try {
            $codec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid', allowRefreshGrace: false);
            $this->fail('Expected expired token to fail on commit.');
        } catch (AiProposalException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('ai_action_expired', $e->errorCode);
            $this->assertTrue((bool) ($e->extraPayload['refresh_required'] ?? false));
        }

        // Within bounded refresh grace (exp + 2 * ttl = exp + 600): allowed when allowRefreshGrace = true.
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($exp + 599, 'UTC'));
        $refreshed = $codec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid', allowRefreshGrace: true);
        $this->assertSame(12, $refreshed['eligible_count']);

        // Past bounded refresh grace deadline -> 409 ai_action_expired even with allowRefreshGrace = true.
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($exp + 601, 'UTC'));

        try {
            $codec->decode($token, 'user:42', 'team:7', 'orders', 'web', 'bulk', 'mark_paid', allowRefreshGrace: true);
            $this->fail('Expected token past refresh deadline to throw.');
        } catch (AiProposalException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('ai_action_expired', $e->errorCode);
        }
    }

    public function test_decode_for_catalog_resolves_authorized_descriptor_and_handles_expiry_or_revocation(): void
    {
        $issued = 1_750_000_000;
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($issued + 50, 'UTC'));

        $codec = new AiActionTokenCodec('base64:'.base64_encode(random_bytes(32)));
        $token = $codec->encode($this->basePayload($issued));

        $catalog = new AiActionCatalog([
            new AiActionDescriptor('refund', 'row', 'Refund', null, [], 'warning', false, [], 1000, false, false, null),
            new AiActionDescriptor('mark_paid', 'bulk', 'Mark Paid', null, [], 'primary', false, [], 1000, false, false, null),
        ], hash('sha256', 'cat'));

        $decoded = $codec->decodeForCatalog($token, 'user:42', 'team:7', 'orders', 'web', $catalog, allowRefreshGrace: false);
        $this->assertSame('mark_paid', $decoded['action']);

        // Expired token throws 409 ai_action_expired directly instead of falling through to 403.
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($issued + 400, 'UTC'));

        try {
            $codec->decodeForCatalog($token, 'user:42', 'team:7', 'orders', 'web', $catalog, allowRefreshGrace: false);
            $this->fail('Expected ai_action_expired.');
        } catch (AiProposalException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('ai_action_expired', $e->errorCode);
        }

        // If action was removed from catalog (revoked), decoding fails with 403 invalid_ai_action_token.
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($issued + 50, 'UTC'));
        $revokedCatalog = new AiActionCatalog([
            new AiActionDescriptor('refund', 'row', 'Refund', null, [], 'warning', false, [], 1000, false, false, null),
        ], hash('sha256', 'cat2'));

        try {
            $codec->decodeForCatalog($token, 'user:42', 'team:7', 'orders', 'web', $revokedCatalog, allowRefreshGrace: false);
            $this->fail('Expected invalid_ai_action_token when descriptor revoked.');
        } catch (AiProposalException $e) {
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('invalid_ai_action_token', $e->errorCode);
        }
    }

    public function test_resolve_table_route_scope_binds_route_params_and_scope_chain_independently(): void
    {
        config()->set('tabula.security.bind_row_keys_to_route_scope', false);

        $baseTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };

        $this->assertSame('', AiActionTokenCodec::resolveTableRouteScope($baseTable));

        $routeTableA = $baseTable->withRouteParams(['team' => 1]);
        $routeTableB = $baseTable->withRouteParams(['team' => 2]);
        $this->assertNotSame('', AiActionTokenCodec::resolveTableRouteScope($routeTableA));
        $this->assertNotSame(
            AiActionTokenCodec::resolveTableRouteScope($routeTableA),
            AiActionTokenCodec::resolveTableRouteScope($routeTableB),
        );

        $subContext1 = (new TableContext)->withScope(
            'tb_sc_order1',
            Order::class,
            'orders',
            [['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_parent_1']],
        );
        $subContext2 = (new TableContext)->withScope(
            'tb_sc_order2',
            Order::class,
            'orders',
            [['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_parent_2']],
        );

        $subScope1 = AiActionTokenCodec::resolveTableRouteScope($baseTable->withContext($subContext1));
        $subScope2 = AiActionTokenCodec::resolveTableRouteScope($baseTable->withContext($subContext2));

        $this->assertNotSame('', $subScope1);
        $this->assertNotSame($subScope1, $subScope2);
    }
}
