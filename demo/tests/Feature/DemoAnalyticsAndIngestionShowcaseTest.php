<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\DemoShowcaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class DemoAnalyticsAndIngestionShowcaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_analytics_and_ingestion_page_renders_schema_nav_and_summary(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $shouldExist = is_file(resource_path('js/Pages/Demo/Analytics.vue'));
        $importExportShouldExist = is_file(resource_path('js/Pages/Demo/ImportExport.vue'));

        $this->get('/demo/analytics')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/Analytics', shouldExist: $shouldExist)
                ->has('demoNav', 43)
                ->where('demoNav.36', [
                    'key' => 'analytics',
                    'group' => 'automation-ai',
                    'label' => 'Attachments & Period Analytics',
                    'href' => '/demo/analytics',
                    'description' => 'Inline JSON file attachments & period-over-period sparklines',
                    'active' => true,
                ])
                ->where('analyticsTable.schema.name', 'analytics_orders')
                ->where('analyticsTable.schema.inertia_prop', 'analyticsTable')
                ->where('analyticsTable.schema.url_param_prefix', 'analytics')
                ->where('analyticsTable.schema.period_comparison.enabled', true)
                ->where('analyticsTable.schema.period_comparison.sparkline_buckets', 7)
                ->where('analyticsSummary.seeded_documents_orders_count', 6)
                ->where('analyticsSummary.seeded_documents_files_count', 8),
            );

        $this->get('/demo/import-export')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Demo/ImportExport', shouldExist: $importExportShouldExist)
                ->where('demoNav.19.key', 'import-export')
                ->where('demoNav.19.active', true)
                ->where('importExportTable.schema.name', 'import_export_orders')
                ->where('importExportTable.schema.inertia_prop', 'importExportTable')
                ->has('importSummary.mapping_profiles', 2)
                ->where('importSummary.ingestion_pipeline.pipeline_key', 'analytics_orders_erp_dropin')
                ->where('importSummary.ingestion_pipeline.driver', 'filesystem'),
            );
    }

    public function test_feat40_inline_attachments_preview_download_upload_and_delete_permissions(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        $firstOrder = Order::query()->orderBy('order_number')->firstOrFail();
        $guestKey = $this->encodeKeyFor($firstOrder, null);
        $viewerKey = $this->encodeKeyFor($firstOrder, $viewer);
        $managerKey = $this->encodeKeyFor($firstOrder, $manager);

        // Guest & Viewer can list, preview, and download seeded documents via signed action URLs
        auth()->logout();
        $this->startSession();
        $sessionCookieName = (string) config('session.cookie');
        $sessionId = (string) session()->getId();

        $listRes = $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->getJson('/demo/analytics/attachments/'.urlencode($guestKey).'/documents')
            ->assertOk()
            ->assertJsonCount(2, 'items');

        $attachmentId = (string) $listRes->json('items.0.id');
        $previewUrl = (string) $listRes->json('items.0.preview_url');
        $downloadUrl = (string) $listRes->json('items.0.download_url');
        $this->assertNotSame('', $previewUrl);
        $this->assertNotSame('', $downloadUrl);

        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->get($previewUrl)
            ->assertOk();
        $this->withCredentials()
            ->withCookie($sessionCookieName, $sessionId)
            ->get($downloadUrl)
            ->assertOk();

        // Guest & Viewer are forbidden from uploading or deleting attachments
        $file = UploadedFile::fake()->createWithContent('manifest.txt', 'Sample upload content');

        $this->post('/demo/analytics/attachments/'.urlencode($guestKey).'/documents', [
            'files' => [$file],
        ])->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to upload attachments.');

        $this->actingAs($viewer)
            ->post('/demo/analytics/attachments/'.urlencode($viewerKey).'/documents', [
                'files' => [$file],
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to upload attachments.');

        $this->actingAs($viewer)
            ->deleteJson('/demo/analytics/attachments/'.urlencode($viewerKey).'/documents/'.urlencode($attachmentId))
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to delete attachments.');

        // Manager can upload & delete attachments persisted in orders.documents JSON column
        $uploadRes = $this->actingAs($manager)
            ->post('/demo/analytics/attachments/'.urlencode($managerKey).'/documents', [
                'files' => [$file],
            ])
            ->assertStatus(201);

        $uploadedId = (string) $uploadRes->json('uploaded.0.id');
        $this->assertNotSame('', $uploadedId);
        $this->assertCount(3, $firstOrder->fresh()?->documents ?? []);

        $this->actingAs($manager)
            ->deleteJson('/demo/analytics/attachments/'.urlencode($managerKey).'/documents/'.urlencode($uploadedId))
            ->assertOk();

        $this->assertCount(2, $firstOrder->fresh()?->documents ?? []);
    }

    public function test_feat41_period_comparison_overlay_computes_summaries_groups_and_sparklines(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);

        $query = http_build_query([
            'analytics' => [
                'compare' => 'mom',
                'group_by' => 'status',
                'filters' => [
                    'ordered_at' => [
                        'from' => '2026-11-15',
                        'to' => '2026-12-15',
                    ],
                ],
            ],
            'include' => ['summaries', 'groups'],
        ]);

        $res = $this->getJson('/demo/analytics/data?'.$query)
            ->assertOk()
            ->assertJsonPath('meta.comparison.active', true)
            ->assertJsonPath('meta.comparison.mode', 'mom')
            ->assertJsonStructure([
                'summaries' => [
                    'amount_cents' => [
                        0 => ['comparison'],
                    ],
                ],
                'groups' => [
                    0 => ['comparison'],
                ],
            ]);

        $this->assertNotEmpty($res->json('summaries.items_count.0.comparison.sparkline.values'));
    }

    public function test_feat42_import_mapping_profiles_and_automated_filesystem_ingestion(): void
    {
        $this->seed(DemoShowcaseSeeder::class);
        Model::preventLazyLoading(true);
        Storage::fake('local');

        $viewer = User::query()->where('email', 'viewer@tabula.test')->firstOrFail();
        $manager = User::query()->where('email', 'manager@tabula.test')->firstOrFail();

        // Guest & Viewer cannot list or mutate import profiles (requires ImportConfig::authorize); Manager can list preset + team + personal profiles and CRUD personal profiles
        $this->getJson('/demo/import-export/import/profiles')
            ->assertForbidden()
            ->assertJsonPath('message', 'Sign in required: guests do not have permission to view import mapping profiles.');

        $this->actingAs($viewer)
            ->getJson('/demo/import-export/import/profiles')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to view import mapping profiles.');

        $managerProfiles = $this->actingAs($manager)
            ->getJson('/demo/import-export/import/profiles')
            ->assertOk();

        $profileIds = array_column($managerProfiles->json('profiles') ?? [], 'id');
        $this->assertContains('preset:erp_orders_csv', $profileIds);
        $this->assertContains('01J0000000PRFMAP0000000001', $profileIds);
        $this->assertContains('01J0000000PRFMAP0000000002', $profileIds);

        $this->actingAs($viewer)
            ->postJson('/demo/import-export/import/profiles', [
                'name' => 'Viewer Profile',
                'mapping' => ['order_number' => 'Order #'],
            ])->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to manage import mapping profiles.');

        // Manager creates, updates, and deletes a personal mapping profile
        $created = $this->actingAs($manager)
            ->postJson('/demo/import-export/import/profiles', [
                'name' => 'Manager Custom ERP Profile',
                'description' => 'Saved for custom ERP CSV exports',
                'visibility' => 'personal',
                'mapping' => [
                    'order_number' => 'ERP Order #',
                    'customer_name' => 'Account Name',
                    'customer_email' => 'Billing Email',
                    'category' => 'Product Line',
                    'status' => 'Fulfillment State',
                    'items_count' => 'Unit Qty',
                    'amount_cents' => 'Gross Cents',
                    'currency' => 'ISO Currency',
                ],
                'header_aliases' => [],
                'transforms' => [],
                'column_defaults' => ['currency' => 'USD'],
                'match_mode' => 'upsert',
            ])
            ->assertStatus(201);

        $profileId = (string) $created->json('profile.id');
        $this->assertNotSame('', $profileId);

        $this->actingAs($manager)
            ->patchJson('/demo/import-export/import/profiles/'.urlencode($profileId), [
                'name' => 'Manager Custom ERP Profile v2',
            ])
            ->assertOk()
            ->assertJsonPath('profile.name', 'Manager Custom ERP Profile v2');

        $this->actingAs($manager)
            ->deleteJson('/demo/import-export/import/profiles/'.urlencode($profileId))
            ->assertOk();

        // Automated drop-in ingestion pipeline imports CSV from inbox and moves it to processed
        $dropCsv = implode("\n", [
            'ERP Order #,Account Name,Billing Email,Product Line,Fulfillment State,Unit Qty,Gross Cents,ISO Currency,Memo',
            '  ord-ingest-9901  ,Ada Lovelace,ada@analytical-engine.test,software,pending,4,88000,usd,Drop-in ERP batch',
        ]);
        Storage::disk('local')->put('tabula/demo-ingestion/inbox/erp-batch.csv', $dropCsv);

        $this->artisan('tabula:run-import-ingestion', [
            '--table' => 'import_export_orders',
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->artisan('tabula:run-import-ingestion', [
            '--table' => 'import_export_orders',
            '--sync' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('orders', [
            'order_number' => 'ORD-INGEST-9901',
            'customer_name' => 'Ada Lovelace',
            'currency' => 'USD',
            'status' => OrderStatus::Pending->value,
            'amount_cents' => 88000,
        ]);

        $this->assertFalse(Storage::disk('local')->exists('tabula/demo-ingestion/inbox/erp-batch.csv'));
        $this->assertNotEmpty(Storage::disk('local')->allFiles('tabula/demo-ingestion/processed'));
    }

    private function encodeKeyFor(Order $order, ?User $actingUser): string
    {
        if ($actingUser === null) {
            auth()->logout();
        }

        $request = $actingUser !== null ? $this->actingAs($actingUser) : $this;

        $res = $request->getJson('/demo/analytics/data?'.http_build_query([
            'analytics' => ['search' => $order->order_number],
        ]))->assertOk();

        foreach ($res->json('data') ?? [] as $row) {
            if (($row['cells']['order_number'] ?? null) === $order->order_number) {
                return (string) $row['_key'];
            }
        }

        $this->fail("Could not resolve encoded row key for {$order->order_number}.");
    }
}
