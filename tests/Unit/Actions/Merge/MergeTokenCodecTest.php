<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Actions\Merge;

use Carbon\CarbonImmutable;
use Tabula\Actions\Merge\MergeTokenCodec;
use Tabula\Exceptions\InvalidMergeTokenException;
use Tabula\Tests\TestCase;

final class MergeTokenCodecTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_token_roundtrip_aad_binding_tampering_rotation_and_expiry(): void
    {
        $keyOne = 'base64:'.base64_encode(random_bytes(32));
        $keyTwo = 'base64:'.base64_encode(random_bytes(32));

        CarbonImmutable::setTestNow('2026-12-09 12:00:00');

        $codec = new MergeTokenCodec($keyOne);
        $token = $codec->encode(
            actorId: 'user:42',
            tenantScope: 'tenant:9',
            tableName: 'customers',
            routeScope: '{"team":"acme"}',
            actionKey: 'merge_records',
            keysHash: 'keys_hash_123',
            masterId: '101',
            fieldChoicesHash: 'choices_hash_456',
            stateHash: 'state_hash_789',
            canCommit: true,
            requiresApproval: true,
            ttlSeconds: 300,
        );

        $this->assertStringStartsWith('tb_mrg_', $token);

        $decoded = $codec->decode(
            token: $token,
            actorId: 'user:42',
            tenantScope: 'tenant:9',
            tableName: 'customers',
            routeScope: '{"team":"acme"}',
            actionKey: 'merge_records',
        );

        $this->assertSame(1, $decoded['v']);
        $this->assertSame('keys_hash_123', $decoded['keys_hash']);
        $this->assertSame('101', $decoded['master_id']);
        $this->assertSame('choices_hash_456', $decoded['field_choices_hash']);
        $this->assertSame('state_hash_789', $decoded['state_hash']);
        $this->assertTrue($decoded['can_commit']);
        $this->assertTrue($decoded['requires_approval']);
        $this->assertSame($decoded['iat'] + 300, $decoded['exp']);

        // Key rotation fallback via previousKeys.
        $rotatedCodec = new MergeTokenCodec($keyTwo, [$keyOne]);
        $rotated = $rotatedCodec->decode($token, 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records');
        $this->assertSame('101', $rotated['master_id']);

        // Config-backed app.previous_keys rotation fallback.
        config()->set('app.key', $keyTwo);
        config()->set('app.previous_keys', [$keyOne]);
        $configCodec = new MergeTokenCodec;
        $this->assertSame('101', $configCodec->decode($token, 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records')['master_id']);

        // Cross-actor, cross-tenant, cross-table, cross-route-scope, cross-action replays fail.
        $mismatches = [
            ['user:99', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records'],
            ['user:42', 'tenant:10', 'customers', '{"team":"acme"}', 'merge_records'],
            ['user:42', 'tenant:9', 'orders', '{"team":"acme"}', 'merge_records'],
            ['user:42', 'tenant:9', 'customers', '{"team":"beta"}', 'merge_records'],
            ['user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'other_merge'],
        ];

        foreach ($mismatches as [$actor, $tenant, $table, $routeScope, $action]) {
            try {
                $codec->decode($token, $actor, $tenant, $table, $routeScope, $action);
                $this->fail('Expected AAD mismatch to fail.');
            } catch (InvalidMergeTokenException $e) {
                $this->assertSame(409, $e->httpStatus);
                $this->assertSame('merge_token_invalid', $e->errorCode);
            }
        }

        // Tampered token fails with merge_token_invalid.
        $tampered = substr($token, 0, -2).(str_ends_with($token, 'AA') ? 'BB' : 'AA');

        try {
            $codec->decode($tampered, 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records');
            $this->fail('Expected tampered token to fail.');
        } catch (InvalidMergeTokenException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('merge_token_invalid', $e->errorCode);
        }

        // Malformed prefix fails with merge_token_malformed.
        try {
            $codec->decode('tb_dr_wrong', 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records');
            $this->fail('Expected malformed prefix to fail.');
        } catch (InvalidMergeTokenException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('merge_token_malformed', $e->errorCode);
        }

        // Expiry boundary checks.
        CarbonImmutable::setTestNow('2026-12-09 12:04:59');
        $this->assertSame('101', $codec->decode($token, 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records')['master_id']);

        CarbonImmutable::setTestNow('2026-12-09 12:05:00');

        try {
            $codec->decode($token, 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records');
            $this->fail('Expected expired token to throw.');
        } catch (InvalidMergeTokenException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('merge_token_expired', $e->errorCode);
            $this->assertSame('101', $e->tokenPayload['master_id'] ?? null);
        }

        // Tampered expired token still fails signature check rather than expiry.
        try {
            $codec->decode($tampered, 'user:42', 'tenant:9', 'customers', '{"team":"acme"}', 'merge_records');
            $this->fail('Expected tampered expired token to fail verification.');
        } catch (InvalidMergeTokenException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('merge_token_invalid', $e->errorCode);
        }
    }

    public function test_missing_app_key_throws_merge_token_missing_key(): void
    {
        config()->set('app.key', '');

        $codec = new MergeTokenCodec;

        try {
            $codec->encode('user:1', '', 'customers', '', 'merge_records', 'k', '1', 'f', 's');
            $this->fail('Expected missing app key exception.');
        } catch (InvalidMergeTokenException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('merge_token_missing_key', $e->errorCode);
        }
    }
}
