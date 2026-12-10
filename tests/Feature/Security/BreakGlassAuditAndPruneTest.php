<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Security;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Events\TableSensitiveValueCopied;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BreakGlassAuditAndPruneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        config()->set('tabula.security.break_glass.rate_limit.driver', 'array');
    }

    public function test_database_audit_store_fails_closed_when_table_missing_and_persists_zero_plaintext_when_migrated_and_pruned(): void
    {
        $plaintext = 'RAW-ULTRA-SECRET-987654';
        $order = Order::create([
            'id' => 987654321,
            'order_number' => 'ORD-AUD-1',
            'internal_secret' => $plaintext,
        ]);

        config()->set('tabula.security.break_glass.audit_store', 'database');
        config()->set('tabula.security.break_glass.retention_days', 30);
        Tabula::resolveTenantUsing(static fn (): string => 'tenant-acme');

        Route::table('/audit-orders', AuditOrdersTable::class)->name('audit.orders');
        $user = new GenericUser(['id' => 77]);
        $rowKey = $this->actingAs($user)->getJson('/audit-orders')->json('data.0._key');

        // 1. Before migration exists -> fails closed with 503 and ZERO plaintext / events.
        Event::fake([TableSensitiveValueRevealed::class, TableSensitiveValueCopied::class]);
        $missingRes = $this->actingAs($user)->postJson('/audit-orders/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Investigating suspicious transaction alert.',
        ]);
        $missingRes->assertStatus(503)->assertJsonPath('code', 'audit_store_unavailable');
        $this->assertStringNotContainsString($plaintext, $missingRes->getContent() ?: '');
        Event::assertNotDispatched(TableSensitiveValueRevealed::class);

        // 2. Run migration stub -> reveal & audited copy succeed and persist zero-plaintext DB rows!
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_pii_reveal_audits_table.php.stub';
        $migration->up();
        $this->assertTrue(Schema::hasTable('tabula_pii_reveal_audits'));

        $okRes = $this->actingAs($user)->postJson('/audit-orders/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Investigating suspicious transaction alert.',
        ], [
            'User-Agent' => 'AuditTestBrowser/1.0',
            'X-Request-Id' => 'corr-9988',
        ]);
        $okRes->assertOk()->assertJsonPath('value', $plaintext);
        $auditId = $okRes->json('audit_id');

        $this->actingAs($user)->postJson('/audit-orders/reveal/copy', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'audit_id' => $auditId,
        ])->assertStatus(204);

        $rows = DB::table('tabula_pii_reveal_audits')->orderBy('created_at')->get();
        $this->assertCount(2, $rows);

        $revealRow = $rows[0];
        $copyRow = $rows[1];

        $this->assertSame('reveal', $revealRow->event_type);
        $this->assertSame('granted', $revealRow->outcome);
        $this->assertSame('tenant-acme', $revealRow->tenant_id);
        $this->assertSame('user:77', $revealRow->actor_id);
        $this->assertSame('77', $revealRow->actor_identifier);
        $this->assertSame('fraud_review', $revealRow->reason_code);
        $this->assertSame('corr-9988', $revealRow->request_id);
        $this->assertSame(64, strlen((string) $revealRow->row_key_hash));
        $this->assertSame(hash('sha256', 'AuditTestBrowser/1.0'), $revealRow->user_agent_hash);

        $this->assertSame('reveal_copy', $copyRow->event_type);
        $this->assertSame('copied', $copyRow->outcome);
        $this->assertSame($auditId, $copyRow->parent_audit_id);

        // Zero plaintext anywhere in DB rows or dispatched events!
        $serializedDb = json_encode($rows->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($plaintext, $serializedDb);
        $this->assertStringNotContainsString((string) $order->id, (string) $revealRow->row_key_hash);

        Event::assertDispatched(TableSensitiveValueRevealed::class, static function (TableSensitiveValueRevealed $event) use ($plaintext): bool {
            return ! str_contains(json_encode($event, JSON_THROW_ON_ERROR), $plaintext);
        });
        Event::assertDispatched(TableSensitiveValueCopied::class, static function (TableSensitiveValueCopied $event) use ($plaintext): bool {
            return ! str_contains(json_encode($event, JSON_THROW_ON_ERROR), $plaintext);
        });

        // 3. Insert an aged audit row and verify tabula:prune removes only rows older than retention_days.
        $agedId = (string) Str::ulid();
        DB::table('tabula_pii_reveal_audits')->insert([
            'id' => $agedId,
            'event_type' => 'reveal',
            'outcome' => 'granted',
            'table_class' => AuditOrdersTable::class,
            'table_name' => 'audit_orders',
            'column_key' => 'ssn',
            'column_label' => 'SSN',
            'row_key_hash' => $revealRow->row_key_hash,
            'tenant_id' => 'tenant-acme',
            'actor_id' => 'user:77',
            'actor_type' => null,
            'actor_identifier' => '77',
            'reason_code' => 'fraud_review',
            'reason_note' => 'Old record',
            'ttl_seconds' => 30,
            'ip_address' => null,
            'user_agent_hash' => null,
            'request_id' => null,
            'parent_audit_id' => null,
            'granted_at' => CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString(),
            'expires_at' => CarbonImmutable::now('UTC')->subDays(45)->addSeconds(30)->toDateTimeString(),
            'created_at' => CarbonImmutable::now('UTC')->subDays(45)->toDateTimeString(),
        ]);

        $this->assertSame(3, DB::table('tabula_pii_reveal_audits')->count());
        $this->artisan('tabula:prune')
            ->expectsOutputToContain('Break-glass: 1 audit record(s).')
            ->assertSuccessful();
        $this->assertSame(2, DB::table('tabula_pii_reveal_audits')->count());
        $this->assertNull(DB::table('tabula_pii_reveal_audits')->where('id', $agedId)->first());

        Tabula::clearTenantResolver();
    }

    public function test_log_audit_store_logs_zero_plaintext(): void
    {
        $plaintext = 'LOG-SECRET-VALUE-555';
        Order::create(['order_number' => 'ORD-LOG', 'internal_secret' => $plaintext]);

        config()->set('tabula.security.break_glass.audit_store', 'log');
        Route::table('/log-audit-orders', AuditOrdersTable::class)->name('log.audit.orders');

        $user = new GenericUser(['id' => 12]);
        $rowKey = $this->actingAs($user)->getJson('/log-audit-orders')->json('data.0._key');

        Log::shouldReceive('info')
            ->once()
            ->withArgs(static function (string $message, array $context) use ($plaintext): bool {
                $encoded = json_encode($context, JSON_THROW_ON_ERROR);

                return $message === 'Tabula break-glass PII reveal audit'
                    && ! str_contains($encoded, $plaintext)
                    && ($context['outcome'] ?? null) === 'granted';
            });

        $this->actingAs($user)->postJson('/log-audit-orders/reveal', [
            'row_key' => $rowKey,
            'column' => 'ssn',
            'reason_code' => 'support_ticket',
            'reason_note' => 'Verifying customer identity over ticket.',
        ])->assertOk()->assertJsonPath('value', $plaintext);
    }

    public function test_doctor_warns_on_break_glass_without_auth_and_missing_database_table(): void
    {
        config()->set('tabula.security.break_glass.audit_store', 'database');

        Route::table('/doctor-ok', AuditOrdersTable::class)->name('doctor.ok');

        // 1. Before migration: strict doctor fails due to missing tabula_pii_reveal_audits table.
        $this->artisan('tabula:doctor', ['--strict' => true])
            ->expectsOutputToContain('tabula_pii_reveal_audits')
            ->assertExitCode(1);

        // 2. Migrate audit table: properly configured table passes strict doctor cleanly.
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_pii_reveal_audits_table.php.stub';
        $migration->up();

        $this->artisan('tabula:doctor', ['--strict' => true])
            ->assertExitCode(0);

        // 3. Mount break-glass table without authorize()/authorizeMany() or usePolicy(): strict doctor warns!
        Route::table('/doctor-no-auth', DoctorNoAuthBreakGlassTable::class)->name('doctor.no_auth');

        $this->artisan('tabula:doctor', ['--strict' => true])
            ->expectsOutputToContain('without authorize()/authorizeMany() or TableConfig::usePolicy()')
            ->assertExitCode(1);
    }
}

final class AuditOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(
                    MaskedTextCell::make()->breakGlassReveal(
                        static fn (BreakGlassRevealConfig $config): BreakGlassRevealConfig => $config
                            ->authorize(static fn (Request $req): bool => $req->user() !== null)
                            ->allowCopy(true, true),
                    ),
                ),
        ];
    }
}

final class DoctorNoAuthBreakGlassTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('ssn')
                ->attribute('internal_secret')
                ->component(MaskedTextCell::make()->breakGlassReveal()),
        ];
    }
}
