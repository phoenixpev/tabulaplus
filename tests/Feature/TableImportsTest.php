<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Enums\ExecutionMode;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportExecutor;
use Tabula\Imports\ImportPreviewService;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableImportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
    }

    public function test_template_preview_encoding_delimiter_detection_error_csv_and_tenant_isolated_upsert(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        // Pre-existing order in Team A with natural key 'ORD-100'.
        $teamAOrder = Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'ORD-100',
            'status' => 'completed',
            'amount_cents' => 1000,
            'notes' => 'Team A untouched',
        ]);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/orders', TenantImportOrdersTable::class)
            ->name('teams.orders')
            ->scopeBindings();

        $userB = $this->makeUser(20);

        // 1. Template download streams CSV header + example row.
        $tplRes = $this->actingAs($userB)->get('/teams/beta/orders/import/template');
        $tplRes->assertOk();
        $tplCsv = $tplRes->streamedContent();
        $this->assertStringContainsString('order_number,status,amount_cents,notes', $tplCsv);
        $this->assertStringContainsString('ORD-EXAMPLE', $tplCsv);

        // 2. Precognition preview validates file cleanly -> 204.
        $validFile = UploadedFile::fake()->createWithContent(
            'orders.csv',
            "Order #;Status;Amount;Notes\nORD-100;pending;45.50;Beta note\n",
        );

        $this->actingAs($userB)->postJson('/teams/beta/orders/import/preview', [
            'file' => $validFile,
        ], ['Precognition' => 'true'])
            ->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');

        // 3. Preview with Windows-1252 encoding + semicolon delimiter + 1 valid row + 1 invalid row.
        $win1252Bytes = mb_convert_encoding(
            "Order #;Status;Amount;Notes\nORD-100;pending;99.99;Café €100\nBAD-ROW;invalid_status;10.00;Oops\n",
            'Windows-1252',
            'UTF-8',
        );
        $winFile = UploadedFile::fake()->createWithContent('import_win1252.csv', $win1252Bytes);

        $previewRes = $this->actingAs($userB)->postJson('/teams/beta/orders/import/preview', [
            'file' => $winFile,
        ]);

        $previewRes->assertOk()
            ->assertJsonPath('detected_encoding', 'Windows-1252')
            ->assertJsonPath('detected_delimiter', ';')
            ->assertJsonPath('total_rows', 2)
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('invalid_rows', 1)
            ->assertJsonPath('detected_mapping.order_number', 'Order #')
            ->assertJsonPath('detected_mapping.amount_cents', 'Amount')
            ->assertJsonPath('sample_rows.0.amount_cents', 9999)
            ->assertJsonPath('sample_rows.0.notes', 'Café €100');

        $importToken = (string) $previewRes->json('import_token');
        $mapping = $previewRes->json('detected_mapping');
        $errorReportUrl = (string) $previewRes->json('error_report_url');
        $this->assertNotEmpty($errorReportUrl);

        // 4. Signed error report CSV download checks actor ownership & contains _import_errors.
        $otherUser = $this->makeUser(99);
        $this->actingAs($otherUser)->getJson($errorReportUrl)->assertStatus(403);
        $this->actingAs($userB)->getJson($errorReportUrl.'tamper')->assertStatus(403);

        $errorCsv = $this->actingAs($userB)->get($errorReportUrl)->assertOk()->streamedContent();
        $this->assertStringContainsString('_import_errors', $errorCsv);
        $this->assertStringContainsString('BAD-ROW', $errorCsv);
        $this->assertStringNotContainsString('ORD-100', $errorCsv);

        // 5. Commit with skip_invalid_rows = false rejects 422.
        $this->actingAs($userB)->postJson('/teams/beta/orders/import', [
            'import_token' => $importToken,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertStatus(422);

        // 6. Commit with skip_invalid_rows = true & Idempotency-Key creates Team B's ORD-100 WITHOUT overwriting Team A's!
        $commitRes = $this->actingAs($userB)->postJson('/teams/beta/orders/import', [
            'import_token' => $importToken,
            'mapping' => $mapping,
            'skip_invalid_rows' => true,
        ], ['Idempotency-Key' => 'imp-commit-1']);

        $commitRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('mode', 'sync')
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('updated', 0)
            ->assertJsonPath('skipped', 1);

        // Idempotent replay returns exact same response without re-importing.
        $this->actingAs($userB)->postJson('/teams/beta/orders/import', [
            'import_token' => $importToken,
            'mapping' => $mapping,
            'skip_invalid_rows' => true,
        ], ['Idempotency-Key' => 'imp-commit-1'])
            ->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('imported', 1);

        // Team A's row MUST be completely untouched!
        $teamAOrder->refresh();
        $this->assertSame(1000, $teamAOrder->amount_cents);
        $this->assertSame('Team A untouched', $teamAOrder->notes);

        // Team B's new row has fillScope(['team_id' => $teamB->id]) enforced.
        $teamBOrder = Order::query()->where('team_id', $teamB->id)->where('order_number', 'ORD-100')->first();
        $this->assertNotNull($teamBOrder);
        $this->assertSame(9999, $teamBOrder->amount_cents);
        $this->assertSame('Café €100', $teamBOrder->notes);

        // 7. Re-importing ORD-100 in Team B updates ONLY Team B's row (updated: 1), leaving Team A untouched!
        $updateFile = UploadedFile::fake()->createWithContent(
            'update_beta.csv',
            "order_number,status,amount_cents,notes\nORD-100,completed,123.45,Updated Beta\n",
        );

        $preview2 = $this->actingAs($userB)->postJson('/teams/beta/orders/import/preview', [
            'file' => $updateFile,
        ])->assertOk();

        $this->actingAs($userB)->postJson('/teams/beta/orders/import', [
            'import_token' => $preview2->json('import_token'),
            'mapping' => $preview2->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk()
            ->assertJsonPath('imported', 0)
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('skipped', 0);

        $this->assertSame(1000, $teamAOrder->fresh()->amount_cents);
        $this->assertSame(12345, $teamBOrder->fresh()->amount_cents);
    }

    public function test_queued_import_with_resumable_chunk_checkpoints_and_actor_status(): void
    {
        $team = Team::create(['name' => 'QueuedTeam', 'slug' => 'queued-team']);
        Route::model('team', Team::class);
        Route::table('/teams/{team}/queued-imports', QueuedImportOrdersTable::class)
            ->name('teams.queued_imports')
            ->scopeBindings();

        $alice = $this->makeUser(50);
        $bob = $this->makeUser(51);

        $csvFile = UploadedFile::fake()->createWithContent(
            'queued.csv',
            "order_number,status,amount_cents\nQ-1,pending,100\nQ-2,pending,200\nQ-3,pending,300\n",
        );

        $preview = $this->actingAs($alice)->postJson('/teams/queued-team/queued-imports/import/preview', [
            'file' => $csvFile,
        ])->assertOk();

        $token = (string) $preview->json('import_token');
        $mapping = $preview->json('detected_mapping');

        // Run queued commit with Queue::fake() first to inspect checkpointed job dispatch and resumable execution.
        Queue::fake();

        $commitRes = $this->actingAs($alice)->postJson('/teams/queued-team/queued-imports/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ]);

        $commitRes->assertStatus(202)
            ->assertJsonPath('mode', 'queued')
            ->assertJsonPath('import_id', $token)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('poll_interval_ms', 1500);

        $statusUrl = (string) $commitRes->json('status_url');

        // Bob gets 403 polling Alice's import status.
        $this->actingAs($bob)->getJson($statusUrl)->assertStatus(403);

        Queue::assertPushed(ImportTableRowsJob::class, static fn (ImportTableRowsJob $job): bool => $job->importId === $token);

        // Simulate a partial checkpoint from a previous interrupted worker attempt (chunk 1 already processed: next_offset = 1).
        Order::create(['team_id' => $team->id, 'order_number' => 'Q-1', 'status' => 'pending', 'amount_cents' => 100]);

        $previewService = $this->app->make(ImportPreviewService::class);
        $meta = $previewService->readMetadata($token);
        $this->assertIsArray($meta);
        $meta['next_offset'] = 1;
        $meta['processed_rows'] = 1;
        $meta['imported'] = 1;
        $previewService->writeMetadata($previewService->disk(), $token, $meta);

        // Execute resumed job — should ONLY insert Q-2 and Q-3 (skipping already-checkpointed Q-1)!
        $tableInstance = (new QueuedImportOrdersTable)->withRouteParams(['team' => $team]);
        $req = Request::create('/teams/queued-team/queued-imports', 'POST');
        $req->setUserResolver(static fn () => $alice);

        $job = new ImportTableRowsJob(
            importId: $token,
            executionContext: TableExecutionContext::capture(
                $tableInstance,
                $tableInstance->resolveConfig(),
                new TableQueryState,
                $req,
                'user:50',
            ),
            mapping: $mapping,
            skipInvalidRows: false,
            chunkSize: 1,
        );

        $this->app->call([$job, 'handle']);

        $this->actingAs($alice)->getJson($statusUrl)
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('processed_rows', 3)
            ->assertJsonPath('total_rows', 3)
            ->assertJsonPath('imported', 3)
            ->assertJsonPath('updated', 0);

        $this->assertSame(3, Order::query()->where('team_id', $team->id)->count());
    }

    public function test_upsert_by_skips_lookup_when_any_key_is_missing_null_empty_or_non_scalar_and_preserves_zero(): void
    {
        $team = Team::create(['name' => 'UpsertTeam', 'slug' => 'upsert-team']);
        $existing = Order::create([
            'team_id' => $team->id,
            'order_number' => 'EXISTING-1',
            'status' => 'completed',
            'notes' => 'keep-me',
        ]);
        $zeroOrder = Order::create([
            'team_id' => $team->id,
            'order_number' => '0',
            'status' => 'pending',
            'notes' => 'zero-before',
        ]);

        $executor = $this->app->make(ImportExecutor::class);
        $table = (new TenantImportOrdersTable)->withRouteParams(['team' => $team]);
        $req = Request::create('/teams/upsert-team/orders', 'POST');

        // Composite upsertBy(['order_number', 'notes']): partial missing/null/empty keys MUST insert instead of matching EXISTING-1.
        $compositeConfig = ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $team->id])
            ->upsertBy(['order_number', 'notes']);

        $this->assertSame('imported', $executor->persistRow($table, $compositeConfig, ['order_number' => 'EXISTING-1', 'status' => 'pending'], $req));
        $this->assertSame('imported', $executor->persistRow($table, $compositeConfig, ['order_number' => 'EXISTING-1', 'notes' => null, 'status' => 'pending'], $req));
        $this->assertSame('imported', $executor->persistRow($table, $compositeConfig, ['order_number' => 'EXISTING-1', 'notes' => '', 'status' => 'pending'], $req));

        $existing->refresh();
        $this->assertSame('completed', $existing->status);
        $this->assertSame('keep-me', $existing->notes);

        // Non-scalar upsertBy key MUST skip lookup and insert without matching existing row.
        $seenExisting = 'unset';
        $nonScalarConfig = ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $team->id])
            ->upsertBy(['order_number', 'metadata'])
            ->handleRow(static function (array $attrs, Request $request, mixed $found) use (&$seenExisting): void {
                $seenExisting = $found;
                Order::create($attrs);
            });

        $existing->update(['metadata' => ['tag' => 'keep']]);
        $this->assertSame('imported', $executor->persistRow($table, $nonScalarConfig, ['order_number' => 'EXISTING-1', 'metadata' => ['tag' => 'keep'], 'status' => 'pending'], $req));
        $this->assertNull($seenExisting);
        $this->assertSame('completed', $existing->fresh()->status);

        // Single upsertBy(['notes']): missing/null/''/non-scalar MUST NOT run empty WHERE and overwrite EXISTING-1!
        $singleNotesConfig = ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $team->id])
            ->upsertBy(['notes']);

        $this->assertSame('imported', $executor->persistRow($table, $singleNotesConfig, ['order_number' => 'NEW-1', 'status' => 'pending'], $req));
        $this->assertSame('imported', $executor->persistRow($table, $singleNotesConfig, ['order_number' => 'NEW-2', 'notes' => null, 'status' => 'pending'], $req));
        $this->assertSame('imported', $executor->persistRow($table, $singleNotesConfig, ['order_number' => 'NEW-3', 'notes' => '', 'status' => 'pending'], $req));
        $this->assertSame('completed', $existing->fresh()->status);

        // Scalar '0' and 0 are valid upsert keys and update existing matching rows.
        $orderNumConfig = ImportConfig::make()
            ->fillScope(static fn (): array => ['team_id' => $team->id])
            ->upsertBy(['order_number']);

        $this->assertSame('updated', $executor->persistRow($table, $orderNumConfig, ['order_number' => '0', 'notes' => 'zero-str'], $req));
        $this->assertSame('zero-str', $zeroOrder->fresh()->notes);
        $this->assertSame('updated', $executor->persistRow($table, $orderNumConfig, ['order_number' => 0, 'notes' => 'zero-int'], $req));
        $this->assertSame('zero-int', $zeroOrder->fresh()->notes);
    }

    public function test_import_token_replay_returns_409_without_overwriting_counts_and_422_preserves_preview(): void
    {
        $team = Team::create(['name' => 'ReplayTeam', 'slug' => 'replay-team']);
        Route::model('team', Team::class);
        Route::table('/teams/{team}/replay-orders', TenantImportOrdersTable::class)
            ->name('teams.replay_orders')
            ->scopeBindings();

        $user = $this->makeUser(77);

        $csvFile = UploadedFile::fake()->createWithContent(
            'replay.csv',
            "Order #;Status;Amount;Notes\nORD-R1;pending;10.00;Good\nORD-R2;bad_status;10.00;Bad\n",
        );

        $preview = $this->actingAs($user)->postJson('/teams/replay-team/replay-orders/import/preview', [
            'file' => $csvFile,
        ])->assertOk();

        $token = (string) $preview->json('import_token');
        $mapping = $preview->json('detected_mapping');

        // 422 validation failure preserves status = 'preview' so user can retry with skip_invalid_rows = true.
        $this->actingAs($user)->postJson('/teams/replay-team/replay-orders/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => false,
        ])->assertStatus(422);

        $previewService = $this->app->make(ImportPreviewService::class);
        $this->assertSame('preview', $previewService->readMetadata($token)['status'] ?? null);

        // First commit succeeds and sets status = 'completed'.
        $this->actingAs($user)->postJson('/teams/replay-team/replay-orders/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => true,
        ])->assertOk()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('skipped', 1);

        // Replay WITHOUT Idempotency-Key returns 409 import_already_committed and preserves counts.
        $this->actingAs($user)->postJson('/teams/replay-team/replay-orders/import', [
            'import_token' => $token,
            'mapping' => $mapping,
            'skip_invalid_rows' => true,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'import_already_committed')
            ->assertJsonPath('status', 'completed');

        $this->actingAs($user)->getJson("/teams/replay-team/replay-orders/import/{$token}")
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('processed_rows', 1)
            ->assertJsonPath('total_rows', 1)
            ->assertJsonPath('skipped', 1);

        // Tokens in pending, processing, or failed status also return 409.
        foreach (['pending', 'processing', 'failed'] as $nonPreviewStatus) {
            $meta = $previewService->readMetadata($token);
            $meta['status'] = $nonPreviewStatus;
            $previewService->writeMetadata($previewService->disk(), $token, $meta);

            $this->actingAs($user)->postJson('/teams/replay-team/replay-orders/import', [
                'import_token' => $token,
                'mapping' => $mapping,
                'skip_invalid_rows' => true,
            ])->assertStatus(409)
                ->assertJsonPath('code', 'import_already_committed')
                ->assertJsonPath('status', $nonPreviewStatus);
        }
    }

    public function test_import_error_report_neutralizes_formulas_and_endpoints_validate_tokens_mapping_and_auth(): void
    {
        $team = Team::create(['name' => 'HardTeam', 'slug' => 'hard-team']);
        Route::model('team', Team::class);
        Route::table('/teams/{team}/hard-orders', RevocableImportOrdersTable::class)
            ->name('teams.hard_orders')
            ->scopeBindings();
        Route::table('/teams/{team}/no-import-orders', NoImportOrdersTable::class)
            ->name('teams.no_import_orders')
            ->scopeBindings();

        RevocableImportOrdersTable::$authorized = true;
        $user = $this->makeUser(88);

        // 1. Formula neutralization on headers, raw cells, and error messages via writeErrorReport() & HTTP endpoint.
        $previewService = $this->app->make(ImportPreviewService::class);
        $directErrorPath = $previewService->writeErrorReport(
            'local',
            'formula-unit',
            ['=HEADER', '+PLUS_H', 'normal'],
            [
                [
                    'raw' => ['=HEADER' => '=cmd|calc', '+PLUS_H' => '+1+1', 'normal' => "\t@tab"],
                    'errors' => '-formula_err',
                ],
                [
                    'raw' => ['=HEADER' => '-2+3', '+PLUS_H' => '@SUM(1,2)', 'normal' => "\rcr"],
                    'errors' => "\r=err2",
                ],
            ],
        );

        $directCsv = (string) Storage::disk('local')->get($directErrorPath);
        $this->assertStringContainsString("'=HEADER,'+PLUS_H,normal,_import_errors", $directCsv);
        $this->assertStringContainsString("'=cmd|calc", $directCsv);
        $this->assertStringContainsString("'+1+1", $directCsv);
        $this->assertStringContainsString("'\t@tab", $directCsv);
        $this->assertStringContainsString("'-formula_err", $directCsv);
        $this->assertStringContainsString("'-2+3", $directCsv);
        $this->assertStringContainsString("'@SUM(1,2)", $directCsv);
        $this->assertStringContainsString("'\rcr", $directCsv);
        $this->assertStringContainsString("'\r=err2", $directCsv);

        // Invalid token characters are rejected by readMetadata() without touching disk and rejected with 422 in store().
        $this->assertNull($previewService->readMetadata('../secret'));
        $this->assertNull($previewService->readMetadata('bad/path'));

        $this->actingAs($user)->postJson('/teams/hard-team/hard-orders/import', [
            'import_token' => '../etc/passwd',
            'mapping' => ['order_number' => 'Order #'],
            'skip_invalid_rows' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['import_token']);

        $this->actingAs($user)->postJson('/teams/hard-team/hard-orders/import', [
            'import_token' => 'abc/def',
            'mapping' => ['order_number' => 'Order #'],
            'skip_invalid_rows' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['import_token']);

        // mapping.* validation in both preview() and store().
        $csvFile = UploadedFile::fake()->createWithContent(
            'evil.csv',
            "=OrderCol,Status\n=cmd|calc,bad_status\n",
        );

        $this->actingAs($user)->postJson('/teams/hard-team/hard-orders/import/preview', [
            'file' => $csvFile,
            'mapping' => ['order_number' => ['nested-array']],
        ])->assertStatus(422)->assertJsonValidationErrors(['mapping.order_number']);

        $this->actingAs($user)->postJson('/teams/hard-team/hard-orders/import', [
            'import_token' => 'VALID_TOKEN_1',
            'mapping' => ['order_number' => str_repeat('a', 129)],
            'skip_invalid_rows' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['mapping.order_number']);

        // Preview with formula header & cell, then verify downloaded error CSV neutralizes them.
        $previewRes = $this->actingAs($user)->postJson('/teams/hard-team/hard-orders/import/preview', [
            'file' => $csvFile,
            'mapping' => ['order_number' => '=OrderCol', 'status' => 'Status'],
        ])->assertOk();

        $token = (string) $previewRes->json('import_token');
        $errorUrl = (string) $previewRes->json('error_report_url');
        $errorCsv = $this->actingAs($user)->get($errorUrl)->assertOk()->streamedContent();
        $this->assertStringContainsString("'=OrderCol", $errorCsv);
        $this->assertStringContainsString("'=cmd|calc", $errorCsv);

        // Revoking import authorization returns 403 on status() and signed errors() even for the owner!
        RevocableImportOrdersTable::$authorized = false;
        $this->actingAs($user)->getJson("/teams/hard-team/hard-orders/import/{$token}")->assertStatus(403);
        $this->actingAs($user)->getJson($errorUrl)->assertStatus(403);

        // Unconfigured import() returns 404 on status() and signed errors().
        $noImportSignedErrors = URL::temporarySignedRoute('teams.no_import_orders.import.errors', now()->addMinutes(10), [
            'team' => $team,
            'importId' => $token,
        ]);
        $this->actingAs($user)->getJson("/teams/hard-team/no-import-orders/import/{$token}")->assertStatus(404);
        $this->actingAs($user)->getJson($noImportSignedErrors)->assertStatus(404);
    }

    private function makeUser(int $id): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }
}

final class TenantImportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->detectEncodingAndDelimiter(true)
            ->fillScope(function (): array {
                $team = $this->context()->route('team');

                return ['team_id' => $team instanceof Team ? $team->id : null];
            })
            ->upsertBy('order_number')
            ->columns([
                ImportColumn::make('order_number', 'Order #')
                    ->required()
                    ->unique('orders', 'order_number')
                    ->example('ORD-EXAMPLE'),
                ImportColumn::make('status', 'Status')
                    ->rules([Rule::in(['pending', 'completed'])])
                    ->default('pending')
                    ->example('pending'),
                ImportColumn::make('amount_cents', 'Amount')
                    ->aliases(['Amount'])
                    ->transform(static fn (mixed $v): int => (int) round((float) $v * 100))
                    ->rules(['integer', 'min:0'])
                    ->example('25.00'),
                ImportColumn::make('notes', 'Notes')
                    ->nullable()
                    ->rules(['nullable', 'string', 'max:255'])
                    ->example('Sample note'),
            ]);
    }
}

final class QueuedImportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->chunkSize(1)
            ->fillScope(function (): array {
                $team = $this->context()->route('team');

                return ['team_id' => $team instanceof Team ? $team->id : null];
            })
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->default('pending'),
                ImportColumn::make('amount_cents')->rules(['integer']),
            ]);
    }
}

final class RevocableImportOrdersTable extends AbstractTable
{
    public static bool $authorized = true;

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->authorize(static fn (): bool => self::$authorized)
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->fillScope(function (): array {
                $team = $this->context()->route('team');

                return ['team_id' => $team instanceof Team ? $team->id : null];
            })
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->rules([Rule::in(['pending', 'completed'])]),
            ]);
    }
}

final class NoImportOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return null;
    }
}
