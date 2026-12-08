<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Http\Request;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Security\HmacSivCipher;
use Tabula\Security\PlainRowKeyEncoder;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class RowKeyEncoderTest extends TestCase
{
    public function test_encrypted_encoder_is_deterministic_type_preserving_and_under_128_chars(): void
    {
        $encoder = new DeterministicEncryptedRowKeyEncoder;

        $intTokenA = $encoder->encode(42, 'orders', 'team=acme');
        $intTokenB = $encoder->encode(42, 'orders', 'team=acme');

        $this->assertSame($intTokenA, $intTokenB);
        $this->assertStringStartsWith('tb1_', $intTokenA);
        $this->assertLessThanOrEqual(128, strlen($intTokenA));
        $this->assertSame(42, $encoder->decode($intTokenA, 'orders', 'team=acme'));

        $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
        $strToken = $encoder->encode($ulid, 'orders', 'team=acme');
        $this->assertStringStartsWith('tb1_', $strToken);
        $this->assertLessThanOrEqual(128, strlen($strToken));
        $this->assertSame($ulid, $encoder->decode($strToken, 'orders', 'team=acme'));

        // Numeric string '007' preserves string type rather than coercing to int 7.
        $leadingZeroToken = $encoder->encode('007', 'orders');
        $this->assertSame('007', $encoder->decode($leadingZeroToken, 'orders'));
    }

    public function test_encrypted_encoder_rejects_tampered_cross_table_cross_scope_and_cross_actor_tokens(): void
    {
        $encoder = new DeterministicEncryptedRowKeyEncoder;
        $token = $encoder->encode(99, 'orders', 'team=acme', 'user:1');

        // Tamper one character in the payload.
        $lastChar = $token[strlen($token) - 1];
        $tampered = substr($token, 0, -1).($lastChar === 'A' ? 'B' : 'A');

        try {
            $encoder->decode($tampered, 'orders', 'team=acme', 'user:1');
            $this->fail('Expected tampered token to throw InvalidRowKeyException.');
        } catch (InvalidRowKeyException) {
            $this->addToAssertionCount(1);
        }

        // Cross-table replay rejected.
        try {
            $encoder->decode($token, 'invoices', 'team=acme', 'user:1');
            $this->fail('Expected cross-table token to throw InvalidRowKeyException.');
        } catch (InvalidRowKeyException) {
            $this->addToAssertionCount(1);
        }

        // Cross-route-scope replay rejected.
        try {
            $encoder->decode($token, 'orders', 'team=beta', 'user:1');
            $this->fail('Expected cross-scope token to throw InvalidRowKeyException.');
        } catch (InvalidRowKeyException) {
            $this->addToAssertionCount(1);
        }

        // Cross-actor replay rejected.
        try {
            $encoder->decode($token, 'orders', 'team=acme', 'user:2');
            $this->fail('Expected cross-actor token to throw InvalidRowKeyException.');
        } catch (InvalidRowKeyException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_encrypted_encoder_supports_app_previous_keys_rotation(): void
    {
        $oldKey = 'base64:'.base64_encode(str_repeat('a', 32));
        $newKey = 'base64:'.base64_encode(str_repeat('b', 32));

        config()->set('app.key', $oldKey);
        config()->set('app.previous_keys', []);

        $encoder = new DeterministicEncryptedRowKeyEncoder;
        $oldToken = $encoder->encode(77, 'orders', 'team=1');

        // Rotate primary key while keeping old key in app.previous_keys.
        config()->set('app.key', $newKey);
        config()->set('app.previous_keys', [$oldKey]);

        $this->assertSame(77, $encoder->decode($oldToken, 'orders', 'team=1'));

        $newToken = $encoder->encode(77, 'orders', 'team=1');
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame(77, $encoder->decode($newToken, 'orders', 'team=1'));

        // Removing old key invalidates old tokens cleanly.
        config()->set('app.previous_keys', []);
        $this->expectException(InvalidRowKeyException::class);
        $encoder->decode($oldToken, 'orders', 'team=1');
    }

    public function test_plain_encoder_and_manager_resolve_drivers_and_custom_extensions(): void
    {
        $plain = new PlainRowKeyEncoder;
        $this->assertSame('123', $plain->encode(123, 'orders'));
        $this->assertSame(123, $plain->decode('123', 'orders'));
        $this->assertSame(0, $plain->decode('0', 'orders'));
        $this->assertSame('00123', $plain->decode('00123', 'orders'));
        $this->assertSame('uuid-abc', $plain->decode('uuid-abc', 'orders'));

        Tabula::extendRowKeyEncoder('reverse', static fn (): RowKeyEncoder => new class implements RowKeyEncoder
        {
            public function encode(string|int $rawKey, string $tableName, string $routeScope = '', ?string $actorScope = null): string
            {
                return strrev((string) $rawKey);
            }

            public function decode(string $token, string $tableName, string $routeScope = '', ?string $actorScope = null): string|int
            {
                return strrev($token);
            }
        });

        $manager = $this->app->make(RowKeyEncoderManager::class);
        $this->assertInstanceOf(DeterministicEncryptedRowKeyEncoder::class, $manager->encoder('encrypted'));
        $this->assertInstanceOf(PlainRowKeyEncoder::class, $manager->encoder('plain'));
        $this->assertSame('987', $manager->encoder('reverse')->encode('789', 'orders'));
        $this->assertNull($manager->actorScope(Request::create('/orders')));
    }

    public function test_encrypted_encoder_emits_byte_for_byte_baseline_vectors_and_evicts_subkey_cache_safely(): void
    {
        $key = 'base64:'.base64_encode(str_repeat('K', 32));
        $encoder = new DeterministicEncryptedRowKeyEncoder($key);

        $this->assertSame('tb1_3C9c2-gdl07rqoQ5TQf5Rf9kSg', $encoder->encode(42, 'orders', 'team=acme', null));
        $this->assertSame('tb1_4iXqCSth3x8aRZx-eXihkD7smg', $encoder->encode(42, 'orders', 'team=acme', 'user:7'));
        $this->assertSame('tb1_vMrUfqbwRijRRC0IgrR7xinkgtw', $encoder->encode('007', 'orders', '', null));
        $this->assertSame('tb1_VSUVKNXXLmo-RzqNOzLcwB4S', $encoder->encode(0, 'orders', '', 'guest'));
        $this->assertSame(
            'tb1_8eckR42HjxgDBQlcACMhulthBoZixvPHoCE10S4wYuH8NGQNyZxThKGYRA',
            $encoder->encode('01ARZ3NDEKTSV4RRFFQ69G5FAV', 'orders', 'team=acme', 'user:1'),
        );

        // Distinguish null actorScope vs empty string '' in 1-slot AAD cache.
        $this->assertNotSame(
            $encoder->encode(42, 'orders', 'team=acme', null),
            $encoder->encode(42, 'orders', 'team=acme', ''),
        );

        // Rotate >32 keys (including numeric-string raw keys) to verify bounded FIFO eviction.
        for ($i = 1; $i <= 40; $i++) {
            $rotKey = str_pad((string) (100000 + $i), 32, '0', STR_PAD_LEFT);
            config()->set('app.key', $rotKey);
            $tok = (new DeterministicEncryptedRowKeyEncoder)->encode(77, 'orders');
            $this->assertSame(77, (new DeterministicEncryptedRowKeyEncoder)->decode($tok, 'orders'));
            $this->assertSame($rotKey, HmacSivCipher::decodeKeyMaterial($rotKey));
        }

        // Enforce 128-char max token length on encode.
        config()->set('app.key', $key);
        $this->expectException(InvalidRowKeyException::class);
        (new DeterministicEncryptedRowKeyEncoder)->encode(str_repeat('x', 80), 'orders');
    }
}
