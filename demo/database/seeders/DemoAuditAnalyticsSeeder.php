<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Tables\AuditAndCollaborationOrdersTable;
use App\Tables\CollaborationOrdersTable;
use App\Tables\ImportExportOrdersTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Comments\CommentStoreSupport;
use Tabula\Comments\DTO\CommentMentionData;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Enums\ImportMatchMode;
use Tabula\Enums\ImportProfileVisibility;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\FrozenSnapshotCaptureService;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\FrozenSnapshots\Storage\FilesystemFrozenSnapshotBlobStorage;
use Tabula\FrozenSnapshots\Stores\ArrayFrozenSnapshotStore;
use Tabula\History\ChangeHistoryRecorder;
use Tabula\History\DTO\FieldChange;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryState;
use Tabula\Security\HmacSivCipher;

/**
 * Deterministically and idempotently seeds demo showcase records for FEAT-36..48
 * without mutating existing core record counts.
 */
final class DemoAuditAnalyticsSeeder extends Seeder
{
    private const string AUDIT_TABLE_NAME = AuditAndCollaborationOrdersTable::TABLE_NAME;

    private const string COLLABORATION_TABLE_NAME = CollaborationOrdersTable::TABLE_NAME;

    private const string IMPORT_EXPORT_TABLE_NAME = ImportExportOrdersTable::TABLE_NAME;

    public function run(): void
    {
        $anchor = CarbonImmutable::parse('2026-12-04 18:00:00 UTC');

        $admin = User::query()->where('email', 'admin@tabula.test')->first();
        $manager = User::query()->where('email', 'manager@tabula.test')->first();
        $viewer = User::query()->where('email', 'viewer@tabula.test')->first();

        if (! $admin instanceof User || ! $manager instanceof User || ! $viewer instanceof User) {
            return;
        }

        $orders = Order::query()
            ->with(['customer'])
            ->orderBy('order_number')
            ->limit(6)
            ->get();

        if ($orders->count() < 6) {
            return;
        }

        $firstThreeOrders = $orders->take(3)->values()->all();

        $this->seedChangeHistory($firstThreeOrders, $admin, $manager, $anchor);
        $this->seedFrozenSnapshots($admin, $anchor);
        $this->seedPiiRevealAudits($firstThreeOrders, $admin, $manager, $viewer, $anchor);
        $this->seedCommentsAndMentions($firstThreeOrders, $admin, $manager, $viewer, $anchor);
        $this->seedImportMappingProfiles($admin, $manager, $anchor);
        $this->seedOrderDocumentAttachments($orders->all(), $admin, $anchor);
    }

    /**
     * @param  list<Order>  $orders
     */
    private function seedChangeHistory(array $orders, User $admin, User $manager, CarbonImmutable $anchor): void
    {
        if (! Schema::hasTable('tabula_change_history')) {
            return;
        }

        $entries = [
            [
                'id' => '01J0000000CHGHST0000000001',
                'order' => $orders[0],
                'event' => 'created',
                'actor' => $admin,
                'reason' => 'Initial order intake recorded',
                'changes' => [
                    (new FieldChange('status', null, $orders[0]->status->value, columnLabel: 'Status'))->toStorageArray(),
                    (new FieldChange('items_count', null, $orders[0]->items_count, columnLabel: 'Items'))->toStorageArray(),
                ],
                'occurred_at' => $anchor->subDays(6),
            ],
            [
                'id' => '01J0000000CHGHST0000000002',
                'order' => $orders[0],
                'event' => 'updated',
                'actor' => $manager,
                'reason' => 'Confirmed warehouse allocation notes',
                'changes' => [
                    (new FieldChange('notes', 'Initial intake', $orders[0]->notes ?? 'Priority fulfillment verified', columnLabel: 'Ops Notes'))->toStorageArray(),
                ],
                'occurred_at' => $anchor->subDays(4),
            ],
            [
                'id' => '01J0000000CHGHST0000000003',
                'order' => $orders[0],
                'event' => 'updated',
                'actor' => $admin,
                'reason' => 'Customer tax identifier updated (redacted)',
                'changes' => [
                    (new FieldChange(
                        field: 'tax_id',
                        oldValue: null,
                        newValue: null,
                        redacted: true,
                        redactedLabel: '[REDACTED]',
                        oldHash: ChangeHistoryRecorder::hmacDigest('OLD-REDACTED-SEED'),
                        newHash: ChangeHistoryRecorder::hmacDigest((string) ($orders[0]->customer?->tax_id ?? 'NEW-REDACTED-SEED')),
                        columnLabel: 'Customer Tax ID',
                    ))->toStorageArray(),
                ],
                'occurred_at' => $anchor->subDays(2),
            ],
            [
                'id' => '01J0000000CHGHST0000000004',
                'order' => $orders[1],
                'event' => 'updated',
                'actor' => $manager,
                'reason' => 'Adjusted line item count after stock check',
                'changes' => [
                    (new FieldChange('items_count', max(1, $orders[1]->items_count - 1), $orders[1]->items_count, columnLabel: 'Items'))->toStorageArray(),
                ],
                'occurred_at' => $anchor->subDays(3),
            ],
            [
                'id' => '01J0000000CHGHST0000000005',
                'order' => $orders[1],
                'event' => 'updated',
                'actor' => $admin,
                'reason' => 'Updated lifecycle status during batch review',
                'changes' => [
                    (new FieldChange('status', OrderStatus::Pending->value, $orders[1]->status->value, columnLabel: 'Status'))->toStorageArray(),
                ],
                'occurred_at' => $anchor->subDay(),
            ],
            [
                'id' => '01J0000000CHGHST0000000006',
                'order' => $orders[2],
                'event' => 'updated',
                'actor' => $manager,
                'reason' => 'Synced order amount after currency rounding',
                'changes' => [
                    (new FieldChange('amount_cents', max(100, $orders[2]->amount_cents - 500), $orders[2]->amount_cents, columnLabel: 'Amount'))->toStorageArray(),
                ],
                'occurred_at' => $anchor->subHours(12),
            ],
        ];

        foreach ($entries as $entry) {
            /** @var Order $order */
            $order = $entry['order'];
            /** @var User $actor */
            $actor = $entry['actor'];
            $changedFields = array_values(array_map(
                static fn (array $change): string => (string) $change['field'],
                $entry['changes'],
            ));

            DB::table('tabula_change_history')->updateOrInsert(
                ['id' => $entry['id']],
                [
                    'table_name' => self::AUDIT_TABLE_NAME,
                    'subject_type' => $order->getMorphClass(),
                    'subject_id' => (string) $order->id,
                    'tenant_scope' => null,
                    'event' => $entry['event'],
                    'changes' => json_encode($entry['changes'], JSON_THROW_ON_ERROR),
                    'changed_fields' => json_encode($changedFields, JSON_THROW_ON_ERROR),
                    'actor_type' => $actor->getMorphClass(),
                    'actor_id' => (string) $actor->id,
                    'actor_label' => $actor->name,
                    'ip_address' => null,
                    'user_agent' => null,
                    'reason' => $entry['reason'],
                    'ticket_id' => null,
                    'approval_request_id' => null,
                    'approval_chain_key' => null,
                    'batch_id' => null,
                    'reverted_from_entry_id' => null,
                    'meta' => json_encode(['seeded' => true], JSON_THROW_ON_ERROR),
                    'occurred_at' => $entry['occurred_at']->utc()->format('Y-m-d H:i:s.u'),
                    'created_at' => $entry['occurred_at']->utc()->format('Y-m-d H:i:s.u'),
                ],
            );
        }
    }

    private function seedFrozenSnapshots(User $admin, CarbonImmutable $anchor): void
    {
        if (! Schema::hasTable('tabula_frozen_snapshots')) {
            return;
        }

        /** @var AuditAndCollaborationOrdersTable $table */
        $table = app(AuditAndCollaborationOrdersTable::class);
        $config = $table->resolveConfig();
        $frozenConfig = $config->getFrozenSnapshotConfig();

        if ($frozenConfig === null) {
            return;
        }

        $request = Request::create('/');
        $request->setUserResolver(static fn (): User => $admin);

        $state = new TableQueryState(
            now: $anchor->toIso8601ZuluString(),
            timezone: 'UTC',
        );

        /** @var TablePayloadSerializer $serializer */
        $serializer = app(TablePayloadSerializer::class);
        /** @var FrozenSnapshotCaptureService $captureService */
        $captureService = app(FrozenSnapshotCaptureService::class);
        /** @var FrozenSnapshotSigner $signer */
        $signer = app(FrozenSnapshotSigner::class);

        $schemaHash = $serializer->computeSchemaHash($table, $config, $state, $request);
        $blobStorage = new FilesystemFrozenSnapshotBlobStorage(disk: 'local');
        $memoryStore = new ArrayFrozenSnapshotStore;

        $definitions = [
            [
                'id' => '01J0000000FRZSNP0000000001',
                'period_label' => 'Q3-2026 Close (Signed Off)',
                'description' => 'Signed-off Q3 period-close dataset archive with redacted tax identifiers and retention lock.',
                'frozen_at' => $anchor->subDays(30),
                'locked_until' => $anchor->addDays(365),
                'sign_off' => true,
            ],
            [
                'id' => '01J0000000FRZSNP0000000002',
                'period_label' => 'Q4-2026 Ops Preview (Awaiting Sign-Off)',
                'description' => 'Operational pre-close snapshot ready for manager or finance sign-off.',
                'frozen_at' => $anchor,
                'locked_until' => null,
                'sign_off' => false,
            ],
        ];

        foreach ($definitions as $def) {
            $snapshotId = $def['id'];
            $storagePath = sprintf('%s/%s/%s.ndjson.gz', $frozenConfig->getPath(), self::AUDIT_TABLE_NAME, $snapshotId);

            $baseRecord = new FrozenSnapshotRecord(
                id: $snapshotId,
                tableName: self::AUDIT_TABLE_NAME,
                tenantScope: null,
                scopeFingerprint: null,
                periodLabel: $def['period_label'],
                description: $def['description'],
                status: FrozenSnapshotStatus::Pending,
                frozenAt: $def['frozen_at'],
                queryState: $state->toArray(),
                schemaHash: $schemaHash,
                columnsFingerprint: hash('sha256', '[]'),
                columnsManifest: [],
                summaryTotals: [],
                rowCount: 0,
                maskedMode: 'redacted',
                storageDisk: 'local',
                storagePath: $storagePath,
                compression: 'gzip',
                blobSizeBytes: 0,
                blobSha256: null,
                formatVersion: 1,
                createdByActorId: 'user:'.$admin->id,
                createdByType: $admin->getMorphClass(),
                createdById: (string) $admin->id,
                createdByName: $admin->name,
                requiredSignOffs: 1,
                lockedUntil: $def['locked_until'],
            );

            $sealed = $captureService->executeCaptureForRecord(
                table: $table,
                config: $config,
                frozenConfig: $frozenConfig,
                state: $state,
                request: $request,
                record: $baseRecord,
                store: $memoryStore,
                blobs: $blobStorage,
                persistAsNew: true,
            );

            if ($def['sign_off']) {
                $signedAt = $def['frozen_at']->addHours(2);
                $attestation = $signer->signAttestation(
                    record: $sealed,
                    signOffId: '01J0000000SGNATF0000000001',
                    signerId: 'user:'.$admin->id,
                    signerType: $admin->getMorphClass(),
                    signerName: $admin->name,
                    signOffRole: 'admin',
                    attestationNote: 'Q3 close balances reconciled against general ledger.',
                    signedAt: $signedAt,
                    previousSignature: null,
                );

                $sealed = $sealed->withAppendedSignOff(
                    signOff: $attestation,
                    distinctRoles: false,
                    allowAdditionalSignOffs: true,
                    now: $signedAt,
                );
            }

            $ts = $def['frozen_at']->utc()->toDateTimeString();

            DB::table('tabula_frozen_snapshots')->updateOrInsert(
                ['id' => $sealed->id],
                [
                    'table_name' => $sealed->tableName,
                    'tenant_scope' => $sealed->tenantScope,
                    'scope_fingerprint' => $sealed->scopeFingerprint,
                    'period_label' => $sealed->periodLabel,
                    'description' => $sealed->description,
                    'status' => $sealed->status->value,
                    'frozen_at' => $sealed->frozenAt->utc()->toDateTimeString(),
                    'query_state' => FrozenSnapshotSigner::canonicalJson($sealed->queryState),
                    'schema_hash' => $sealed->schemaHash,
                    'columns_fingerprint' => $sealed->columnsFingerprint,
                    'columns_manifest' => FrozenSnapshotSigner::canonicalJson($sealed->columnsManifest),
                    'summary_totals' => FrozenSnapshotSigner::canonicalJson($sealed->summaryTotals),
                    'row_count' => $sealed->rowCount,
                    'masked_mode' => $sealed->maskedMode,
                    'storage_disk' => $sealed->storageDisk,
                    'storage_path' => $sealed->storagePath,
                    'compression' => $sealed->compression,
                    'blob_size_bytes' => $sealed->blobSizeBytes,
                    'blob_sha256' => $sealed->blobSha256,
                    'format_version' => $sealed->formatVersion,
                    'row_stream_hash' => $sealed->rowStreamHash,
                    'content_hash' => $sealed->contentHash,
                    'signing_key_id' => $sealed->signingKeyId,
                    'signature' => $sealed->signature,
                    'created_by_actor_id' => $sealed->createdByActorId,
                    'created_by_type' => $sealed->createdByType,
                    'created_by_id' => $sealed->createdById,
                    'created_by_name' => $sealed->createdByName,
                    'required_sign_offs' => $sealed->requiredSignOffs,
                    'sign_offs' => json_encode(array_map(
                        static fn (FrozenSnapshotSignOff $item): array => $item->toArray(),
                        $sealed->signOffs,
                    ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                    'signed_off_at' => $sealed->signedOffAt?->utc()->toDateTimeString(),
                    'is_permanently_locked' => $sealed->isPermanentlyLocked,
                    'locked_until' => $sealed->lockedUntil?->utc()->toDateTimeString(),
                    'expires_at' => $sealed->expiresAt?->utc()->toDateTimeString(),
                    'error_message' => null,
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ],
            );
        }
    }

    /**
     * @param  list<Order>  $orders
     */
    private function seedPiiRevealAudits(
        array $orders,
        User $admin,
        User $manager,
        User $viewer,
        CarbonImmutable $anchor,
    ): void {
        if (! Schema::hasTable('tabula_pii_reveal_audits')) {
            return;
        }

        $rawKey = (string) config('app.key', '');
        $masterKey = ($rawKey !== '' ? HmacSivCipher::decodeKeyMaterial($rawKey) : null)
            ?? 'tabula-pii-row-hash-fallback';

        $hashRow = static fn (Order $order): string => hash_hmac(
            'sha256',
            'tabula-pii-row-hash-v1|'.self::AUDIT_TABLE_NAME.'|'.(string) $order->id,
            $masterKey,
        );

        $rows = [
            [
                'id' => '01J0000000P11REV0000000001',
                'event_type' => 'reveal',
                'outcome' => 'granted',
                'order' => $orders[0],
                'actor' => $admin,
                'reason_code' => 'fraud_review',
                'reason_note' => 'Quarterly compliance spot-check on customer tax registration.',
                'ttl_seconds' => 30,
                'granted_at' => $anchor->subDays(2),
                'expires_at' => $anchor->subDays(2)->addSeconds(30),
                'created_at' => $anchor->subDays(2),
            ],
            [
                'id' => '01J0000000P11REV0000000002',
                'event_type' => 'reveal',
                'outcome' => 'granted',
                'order' => $orders[1],
                'actor' => $manager,
                'reason_code' => 'billing_dispute',
                'reason_note' => 'Verifying VAT exemption certificate against invoice.',
                'ttl_seconds' => 30,
                'granted_at' => $anchor->subDay(),
                'expires_at' => $anchor->subDay()->addSeconds(30),
                'created_at' => $anchor->subDay(),
            ],
            [
                'id' => '01J0000000P11REV0000000003',
                'event_type' => 'reveal_denied',
                'outcome' => 'denied',
                'order' => $orders[2],
                'actor' => $viewer,
                'reason_code' => 'support_ticket',
                'reason_note' => 'Read-only viewer role denied break-glass reveal.',
                'ttl_seconds' => 0,
                'granted_at' => null,
                'expires_at' => null,
                'created_at' => $anchor->subHours(6),
            ],
        ];

        foreach ($rows as $row) {
            /** @var Order $order */
            $order = $row['order'];
            /** @var User $actor */
            $actor = $row['actor'];

            DB::table('tabula_pii_reveal_audits')->updateOrInsert(
                ['id' => $row['id']],
                [
                    'event_type' => $row['event_type'],
                    'outcome' => $row['outcome'],
                    'table_class' => AuditAndCollaborationOrdersTable::class,
                    'table_name' => self::AUDIT_TABLE_NAME,
                    'column_key' => 'tax_id',
                    'column_label' => 'Customer Tax ID',
                    'row_key_hash' => $hashRow($order),
                    'tenant_id' => null,
                    'actor_id' => 'user:'.$actor->id,
                    'actor_type' => $actor->getMorphClass(),
                    'actor_identifier' => (string) $actor->id,
                    'reason_code' => $row['reason_code'],
                    'reason_note' => $row['reason_note'],
                    'ttl_seconds' => $row['ttl_seconds'],
                    'ip_address' => '127.0.0.1',
                    'user_agent_hash' => hash('sha256', 'demo-seeder'),
                    'request_id' => null,
                    'parent_audit_id' => null,
                    'granted_at' => $row['granted_at']?->utc()->toDateTimeString(),
                    'expires_at' => $row['expires_at']?->utc()->toDateTimeString(),
                    'created_at' => $row['created_at']->utc()->toDateTimeString(),
                ],
            );
        }
    }

    /**
     * @param  list<Order>  $orders
     */
    private function seedCommentsAndMentions(
        array $orders,
        User $admin,
        User $manager,
        User $viewer,
        CarbonImmutable $anchor,
    ): void {
        if (! Schema::hasTable('tabula_comments')
            || ! Schema::hasTable('tabula_comment_mentions')
            || ! Schema::hasTable('tabula_comment_reads')
        ) {
            return;
        }

        $tenantScope = CommentStoreSupport::GLOBAL_TENANT_SCOPE;
        $managerHandle = Str::before($manager->email, '@');
        $viewerHandle = Str::before($viewer->email, '@');
        $adminHandle = Str::before($admin->email, '@');

        $managerMention = new CommentMentionData(
            actorId: (string) $manager->id,
            handle: $managerHandle,
            label: $manager->name,
        );
        $viewerMention = new CommentMentionData(
            actorId: (string) $viewer->id,
            handle: $viewerHandle,
            label: $viewer->name,
        );

        $comments = [
            [
                'id' => '01J0000000CMMENT0000000001',
                'order' => $orders[0],
                'column_key' => null,
                'parent_id' => null,
                'author' => $admin,
                'author_handle' => $adminHandle,
                'body' => "@{$managerHandle} please verify shipping insurance before Q4 close.",
                'mentions' => [$managerMention],
                'is_resolved' => false,
                'resolved_at' => null,
                'resolved_by_id' => null,
                'resolved_by_label' => null,
                'created_at' => $anchor->subDays(3),
            ],
            [
                'id' => '01J0000000CMMENT0000000002',
                'order' => $orders[0],
                'column_key' => null,
                'parent_id' => '01J0000000CMMENT0000000001',
                'author' => $manager,
                'author_handle' => $managerHandle,
                'body' => 'Carrier confirmed supplemental policy is attached in archive.',
                'mentions' => [],
                'is_resolved' => false,
                'resolved_at' => null,
                'resolved_by_id' => null,
                'resolved_by_label' => null,
                'created_at' => $anchor->subDays(2),
            ],
            [
                'id' => '01J0000000CMMENT0000000003',
                'order' => $orders[0],
                'column_key' => 'amount_cents',
                'parent_id' => null,
                'author' => $viewer,
                'author_handle' => $viewerHandle,
                'body' => 'Line-item discount reconciled against enterprise rate card.',
                'mentions' => [],
                'is_resolved' => true,
                'resolved_at' => $anchor->subDay(),
                'resolved_by_id' => (string) $admin->id,
                'resolved_by_label' => $admin->name,
                'created_at' => $anchor->subDays(2),
            ],
            [
                'id' => '01J0000000CMMENT0000000004',
                'order' => $orders[1],
                'column_key' => 'notes',
                'parent_id' => null,
                'author' => $manager,
                'author_handle' => $managerHandle,
                'body' => "@{$viewerHandle} please double-check customer PO reference on this order.",
                'mentions' => [$viewerMention],
                'is_resolved' => false,
                'resolved_at' => null,
                'resolved_by_id' => null,
                'resolved_by_label' => null,
                'created_at' => $anchor->subHours(18),
            ],
            [
                'id' => '01J0000000CMMENT0000000005',
                'order' => $orders[2],
                'column_key' => null,
                'parent_id' => null,
                'author' => $admin,
                'author_handle' => $adminHandle,
                'body' => 'Flagged as potential duplicate candidate for record merge review.',
                'mentions' => [],
                'is_resolved' => false,
                'resolved_at' => null,
                'resolved_by_id' => null,
                'resolved_by_label' => null,
                'created_at' => $anchor->subHours(8),
            ],
        ];

        foreach ($comments as $comment) {
            /** @var Order $order */
            $order = $comment['order'];
            /** @var User $author */
            $author = $comment['author'];
            /** @var list<CommentMentionData> $mentions */
            $mentions = $comment['mentions'];
            $ts = $comment['created_at']->utc()->format('Y-m-d H:i:s');

            DB::table('tabula_comments')->updateOrInsert(
                ['id' => $comment['id']],
                [
                    'table_name' => self::COLLABORATION_TABLE_NAME,
                    'subject_type' => $order->getMorphClass(),
                    'subject_id' => (string) $order->id,
                    'tenant_scope' => $tenantScope,
                    'column_key' => $comment['column_key'],
                    'parent_id' => $comment['parent_id'],
                    'author_type' => $author->getMorphClass(),
                    'author_id' => (string) $author->id,
                    'author_label' => $author->name,
                    'author_handle' => $comment['author_handle'],
                    'author_avatar_url' => null,
                    'body' => $comment['body'],
                    'mentions' => $mentions !== []
                        ? json_encode(array_map(static fn (CommentMentionData $m): array => $m->toStorageArray(), $mentions), JSON_THROW_ON_ERROR)
                        : null,
                    'is_resolved' => $comment['is_resolved'],
                    'resolved_at' => $comment['resolved_at']?->utc()->format('Y-m-d H:i:s'),
                    'resolved_by_id' => $comment['resolved_by_id'],
                    'resolved_by_label' => $comment['resolved_by_label'],
                    'edited_at' => null,
                    'deleted_at' => null,
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ],
            );
        }

        $mentionRows = [
            [
                'id' => '01J0000000CMMNTN0000000001',
                'comment_id' => '01J0000000CMMENT0000000001',
                'order' => $orders[0],
                'column_key' => null,
                'mention' => $managerMention,
                'created_at' => $anchor->subDays(3),
            ],
            [
                'id' => '01J0000000CMMNTN0000000002',
                'comment_id' => '01J0000000CMMENT0000000004',
                'order' => $orders[1],
                'column_key' => 'notes',
                'mention' => $viewerMention,
                'created_at' => $anchor->subHours(18),
            ],
        ];

        foreach ($mentionRows as $mentionRow) {
            /** @var Order $order */
            $order = $mentionRow['order'];
            /** @var CommentMentionData $mention */
            $mention = $mentionRow['mention'];

            DB::table('tabula_comment_mentions')->updateOrInsert(
                ['id' => $mentionRow['id']],
                [
                    'comment_id' => $mentionRow['comment_id'],
                    'tenant_scope' => $tenantScope,
                    'table_name' => self::COLLABORATION_TABLE_NAME,
                    'subject_type' => $order->getMorphClass(),
                    'subject_id' => (string) $order->id,
                    'column_key' => $mentionRow['column_key'],
                    'mentioned_actor_id' => $mention->actorId,
                    'mentioned_handle' => $mention->handle,
                    'mentioned_label' => $mention->label,
                    'created_at' => $mentionRow['created_at']->utc()->format('Y-m-d H:i:s'),
                ],
            );
        }

        $readRows = [
            [
                'id' => '01J0000000CMREAD0000000001',
                'order' => $orders[0],
                'actor_id' => (string) $admin->id,
                'last_read_at' => $anchor->subDay(),
            ],
            [
                'id' => '01J0000000CMREAD0000000002',
                'order' => $orders[1],
                'actor_id' => (string) $manager->id,
                'last_read_at' => $anchor->subHours(12),
            ],
        ];

        foreach ($readRows as $readRow) {
            /** @var Order $order */
            $order = $readRow['order'];

            DB::table('tabula_comment_reads')->updateOrInsert(
                ['id' => $readRow['id']],
                [
                    'tenant_scope' => $tenantScope,
                    'table_name' => self::COLLABORATION_TABLE_NAME,
                    'subject_type' => $order->getMorphClass(),
                    'subject_id' => (string) $order->id,
                    'actor_id' => $readRow['actor_id'],
                    'last_read_at' => $readRow['last_read_at']->utc()->format('Y-m-d H:i:s'),
                ],
            );
        }
    }

    private function seedImportMappingProfiles(User $admin, User $manager, CarbonImmutable $anchor): void
    {
        if (! Schema::hasTable('tabula_import_mapping_profiles')) {
            return;
        }

        $teamMapping = [
            'order_number' => 'Warehouse Ref',
            'customer_name' => 'Consignee Name',
            'customer_email' => 'Contact Email',
            'category' => 'SKU Group',
            'status' => 'Dispatch Status',
            'items_count' => 'Cartons',
            'amount_cents' => 'Total Cents',
            'currency' => 'Currency',
            'notes' => 'Dispatch Notes',
        ];
        $teamAliases = [
            'Warehouse Ref' => 'order_number',
            'Consignee Name' => 'customer_name',
        ];
        $teamTransforms = [
            'order_number' => [['type' => 'trim'], ['type' => 'uppercase']],
            'currency' => [['type' => 'trim'], ['type' => 'uppercase']],
        ];

        $personalMapping = [
            'order_number' => 'Order ID',
            'customer_name' => 'Customer',
            'customer_email' => 'Email',
            'category' => 'Category',
            'status' => 'Status',
            'items_count' => 'Qty',
            'amount_cents' => 'Amount Cents',
            'currency' => 'Currency',
        ];
        $personalAliases = [
            'Order ID' => 'order_number',
        ];

        $profiles = [
            [
                'id' => '01J0000000PRFMAP0000000001',
                'owner_id' => 'user:'.$admin->id,
                'visibility' => ImportProfileVisibility::Team->value,
                'name' => 'Warehouse CSV Mapping',
                'description' => 'Team-shared warehouse manifest mapping with trim and uppercase normalization.',
                'header_signature' => ImportMappingProfileData::computeHeaderSignature($teamMapping, $teamAliases, []),
                'mapping' => $teamMapping,
                'header_aliases' => $teamAliases,
                'transforms' => $teamTransforms,
                'column_defaults' => ['currency' => 'USD', 'status' => OrderStatus::Pending->value],
                'match_mode' => ImportMatchMode::Upsert->value,
                'is_default' => false,
                'created_at' => $anchor->subDays(5),
            ],
            [
                'id' => '01J0000000PRFMAP0000000002',
                'owner_id' => 'user:'.$manager->id,
                'visibility' => ImportProfileVisibility::Personal->value,
                'name' => 'Finance Reconciliation CSV',
                'description' => 'Personal finance reconciliation mapping for monthly close uploads.',
                'header_signature' => ImportMappingProfileData::computeHeaderSignature($personalMapping, $personalAliases, []),
                'mapping' => $personalMapping,
                'header_aliases' => $personalAliases,
                'transforms' => ['currency' => [['type' => 'uppercase']]],
                'column_defaults' => ['currency' => 'USD'],
                'match_mode' => ImportMatchMode::Upsert->value,
                'is_default' => false,
                'created_at' => $anchor->subDays(2),
            ],
        ];

        foreach ($profiles as $profile) {
            $ts = $profile['created_at']->utc()->format('Y-m-d H:i:s');

            DB::table('tabula_import_mapping_profiles')->updateOrInsert(
                ['id' => $profile['id']],
                [
                    'table_name' => self::IMPORT_EXPORT_TABLE_NAME,
                    'tenant_scope' => null,
                    'owner_id' => $profile['owner_id'],
                    'visibility' => $profile['visibility'],
                    'name' => $profile['name'],
                    'description' => $profile['description'],
                    'header_signature' => $profile['header_signature'],
                    'mapping' => json_encode($profile['mapping'], JSON_THROW_ON_ERROR),
                    'header_aliases' => json_encode($profile['header_aliases'], JSON_THROW_ON_ERROR),
                    'slot_mappings' => json_encode([], JSON_THROW_ON_ERROR),
                    'sheet_mappings' => json_encode([], JSON_THROW_ON_ERROR),
                    'transforms' => json_encode($profile['transforms'], JSON_THROW_ON_ERROR),
                    'column_defaults' => json_encode($profile['column_defaults'], JSON_THROW_ON_ERROR),
                    'match_mode' => $profile['match_mode'],
                    'is_default' => $profile['is_default'],
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ],
            );
        }
    }

    /**
     * @param  list<Order>  $orders
     */
    private function seedOrderDocumentAttachments(array $orders, User $admin, CarbonImmutable $anchor): void
    {
        $specPath = 'tabula/demo-attachments/demo-order-spec.txt';
        $csvPath = 'tabula/demo-attachments/demo-line-items.csv';

        $specContent = "Tabula Order Fulfillment Specification\nVerified for Demo Showcase Attachment Preview & Download.\n";
        $csvContent = "sku,name,qty,unit_price_usd\nSKU-0001,Enterprise License,3,290.00\nSKU-0002,Support Add-On,1,95.00\n";

        $disk = Storage::disk('local');
        $disk->put($specPath, $specContent, ['visibility' => 'private']);
        $disk->put($csvPath, $csvContent, ['visibility' => 'private']);

        $specSize = strlen($specContent);
        $csvSize = strlen($csvContent);
        $uploadedAt = $anchor->subDay()->toIso8601ZuluString();

        $attachmentTemplates = [
            0 => [
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000001',
                    name: 'demo-order-spec.txt',
                    extension: 'txt',
                    mimeType: 'text/plain',
                    sizeBytes: $specSize,
                    disk: 'local',
                    path: $specPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000002',
                    name: 'demo-line-items.csv',
                    extension: 'csv',
                    mimeType: 'text/csv',
                    sizeBytes: $csvSize,
                    disk: 'local',
                    path: $csvPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
            ],
            1 => [
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000003',
                    name: 'demo-order-spec.txt',
                    extension: 'txt',
                    mimeType: 'text/plain',
                    sizeBytes: $specSize,
                    disk: 'local',
                    path: $specPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000004',
                    name: 'demo-line-items.csv',
                    extension: 'csv',
                    mimeType: 'text/csv',
                    sizeBytes: $csvSize,
                    disk: 'local',
                    path: $csvPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
            ],
            2 => [
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000005',
                    name: 'demo-order-spec.txt',
                    extension: 'txt',
                    mimeType: 'text/plain',
                    sizeBytes: $specSize,
                    disk: 'local',
                    path: $specPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
            ],
            3 => [
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000006',
                    name: 'demo-line-items.csv',
                    extension: 'csv',
                    mimeType: 'text/csv',
                    sizeBytes: $csvSize,
                    disk: 'local',
                    path: $csvPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
            ],
            4 => [
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000007',
                    name: 'demo-order-spec.txt',
                    extension: 'txt',
                    mimeType: 'text/plain',
                    sizeBytes: $specSize,
                    disk: 'local',
                    path: $specPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
            ],
            5 => [
                new AttachmentRecord(
                    id: '01J0000000ATTCHM0000000008',
                    name: 'demo-line-items.csv',
                    extension: 'csv',
                    mimeType: 'text/csv',
                    sizeBytes: $csvSize,
                    disk: 'local',
                    path: $csvPath,
                    scanStatus: AttachmentScanStatus::Clean,
                    uploadedBy: 'user:'.$admin->id,
                    uploadedAt: $uploadedAt,
                ),
            ],
        ];

        foreach ($attachmentTemplates as $index => $records) {
            if (! isset($orders[$index])) {
                continue;
            }

            $payload = array_map(
                static fn (AttachmentRecord $record): array => $record->toStorageArray(),
                $records,
            );

            $orders[$index]->forceFill(['documents' => $payload])->save();
        }
    }
}
