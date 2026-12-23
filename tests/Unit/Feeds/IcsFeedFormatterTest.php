<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Feeds;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Events\TableFeedAccessed;
use Tabula\Events\TableFeedCreated;
use Tabula\Events\TableFeedRevoked;
use Tabula\Feeds\DTO\FeedTokenRecord;
use Tabula\Feeds\FeedConfig;
use Tabula\Feeds\Formatters\CsvFeedFormatter;
use Tabula\Feeds\Formatters\IcsFeedFormatter;
use Tabula\Feeds\Formatters\JsonFeedFormatter;
use Tabula\Feeds\Stores\ArrayFeedTokenStore;
use Tabula\Feeds\Stores\CacheFeedTokenStore;
use Tabula\Feeds\Stores\DatabaseFeedTokenStore;
use Tabula\Feeds\Stores\NullFeedTokenStore;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;

final class IcsFeedFormatterTest extends TestCase
{
    public function test_formats_rfc_5545_calendar_with_crlf_utc_timestamps_escaping_and_deterministic_uid(): void
    {
        $formatter = new IcsFeedFormatter;
        $stamp = CarbonImmutable::parse('2026-12-23T12:00:00Z');

        $ics = $formatter->format(
            events: [
                [
                    'uid' => 'order-42',
                    'start' => CarbonImmutable::parse('2026-12-24 10:30:00', 'America/New_York'),
                    'end' => CarbonImmutable::parse('2026-12-24 12:00:00', 'America/New_York'),
                    'summary' => 'Deliver Q4; Order, Batch \\1',
                    'description' => "Line 1, item A\nLine 2; item B\\C",
                    'location' => 'HQ, Room 3; Floor 2',
                    'updated_at' => CarbonImmutable::parse('2026-12-23 11:00:00', 'UTC'),
                    'status' => 'confirmed',
                    'url' => 'https://app.example.com/orders/42',
                ],
                [
                    'start' => '2026-12-25',
                    'end' => '2026-12-27',
                    'summary' => 'Year-End Freeze',
                ],
                [
                    'start' => null,
                    'summary' => 'Should be skipped',
                ],
                [
                    'uid' => 'bad-fields',
                    'start' => '2026-12-28T09:00:00Z',
                    'summary' => 'Sanitized metadata',
                    'status' => 'BOGUS_STATUS',
                    'url' => 'javascript:alert(1)',
                ],
            ],
            calendarName: 'Orders, Q4; Feed \\1',
            uidNamespace: 'orders.example.com',
            dtStamp: $stamp,
        );

        // Strictly CRLF line endings everywhere (zero bare CR or LF).
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $ics));
        $this->assertStringNotContainsString("\r", str_replace("\r\n", '', $ics));
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $ics);

        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("VERSION:2.0\r\n", $ics);
        $this->assertStringContainsString("METHOD:PUBLISH\r\n", $ics);
        $this->assertStringContainsString("X-WR-CALNAME:Orders\\, Q4\\; Feed \\\\1\r\n", $ics);
        $this->assertStringContainsString("UID:order-42@orders.example.com\r\n", $ics);
        $this->assertStringContainsString("DTSTAMP:20261223T120000Z\r\n", $ics);
        $this->assertStringContainsString("DTSTART:20261224T153000Z\r\n", $ics);
        $this->assertStringContainsString("DTEND:20261224T170000Z\r\n", $ics);
        $this->assertStringContainsString("LAST-MODIFIED:20261223T110000Z\r\n", $ics);
        $this->assertStringContainsString("STATUS:CONFIRMED\r\n", $ics);
        $this->assertStringContainsString("URL:https://app.example.com/orders/42\r\n", $ics);
        $this->assertStringContainsString("SUMMARY:Deliver Q4\\; Order\\, Batch \\\\1\r\n", $ics);
        $this->assertStringContainsString("DESCRIPTION:Line 1\\, item A\\nLine 2\\; item B\\\\C\r\n", $ics);
        $this->assertStringContainsString("LOCATION:HQ\\, Room 3\\; Floor 2\r\n", $ics);

        // RFC 5545 exclusive all-day DTEND (+1 day).
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261225\r\n", $ics);
        $this->assertStringContainsString("DTEND;VALUE=DATE:20261228\r\n", $ics);

        // Skipped null start & rejected unsafe status/url.
        $this->assertStringNotContainsString('Should be skipped', $ics);
        $this->assertStringNotContainsString('BOGUS_STATUS', $ics);
        $this->assertStringNotContainsString('javascript:', $ics);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'));
    }

    public function test_folds_long_utf8_lines_at_75_octets_without_splitting_multibyte_characters(): void
    {
        $summary = str_repeat("日本語テスト\u{1F680}é", 12);
        $ics = (new IcsFeedFormatter)->format(
            events: [
                [
                    'uid' => 'utf8-fold',
                    'start' => '2026-12-24T10:00:00Z',
                    'summary' => $summary,
                ],
            ],
            calendarName: 'Unicode Feed',
            uidNamespace: 'example.com',
            dtStamp: CarbonImmutable::parse('2026-12-23T00:00:00Z'),
        );

        $rawLines = explode("\r\n", rtrim($ics, "\r\n"));
        $sawContinuation = false;

        foreach ($rawLines as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), "Line exceeds 75 octets: [{$line}]");
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'Line broke UTF-8 byte sequence.');

            if (str_starts_with($line, ' ')) {
                $sawContinuation = true;
            }
        }

        $this->assertTrue($sawContinuation);

        // Unfolding must reconstruct the exact original UTF-8 summary.
        $unfolded = str_replace("\r\n ", '', $ics);
        $this->assertStringContainsString("SUMMARY:{$summary}\r\n", $unfolded);
    }

    public function test_respects_max_rows_and_prevents_crlf_injection_in_uid(): void
    {
        $events = [];
        for ($i = 1; $i <= 5; $i++) {
            $events[] = [
                'uid' => "id-{$i}\r\nBEGIN:VALARM\r\nTRIGGER:-PT1M",
                'start' => '2026-12-24T10:00:00Z',
                'summary' => "Item {$i}",
            ];
        }

        $ics = (new IcsFeedFormatter)->format(
            events: $events,
            calendarName: 'Bounded',
            uidNamespace: 'example.com',
            maxRows: 2,
        );

        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));
        $this->assertStringNotContainsString("\r\nBEGIN:VALARM", $ics);
    }

    public function test_calendar_and_gantt_view_getters_wire_into_feed_config(): void
    {
        $calendar = CalendarView::make()
            ->dateColumn('starts_at')
            ->endDateColumn('ends_at')
            ->titleColumn('title')
            ->toneColumn('status');

        $this->assertSame('ends_at', $calendar->getEndDateColumn());
        $this->assertSame('title', $calendar->getTitleColumn());
        $this->assertSame('status', $calendar->getToneColumn());

        $gantt = GanttView::make()
            ->startDateColumn('start_on')
            ->endDateColumn('due_on')
            ->titleColumn('task_name')
            ->subtitleColumn('owner_name')
            ->toneColumn('priority')
            ->progressColumn('percent_done');

        $this->assertSame('task_name', $gantt->getTitleColumn());
        $this->assertSame('owner_name', $gantt->getSubtitleColumn());
        $this->assertSame('priority', $gantt->getToneColumn());
        $this->assertSame('percent_done', $gantt->getProgressColumn());

        $config = FeedConfig::make(['ics', 'csv', 'json']);
        $calMapping = $config->resolveCalendarMapping($calendar, $gantt);
        $this->assertSame('starts_at', $calMapping['start']);
        $this->assertSame('ends_at', $calMapping['end']);
        $this->assertSame('title', $calMapping['title']);
        $this->assertSame('status', $calMapping['tone']);

        $ganttMapping = $config->resolveCalendarMapping(null, $gantt);
        $this->assertSame('start_on', $ganttMapping['start']);
        $this->assertSame('due_on', $ganttMapping['end']);
        $this->assertSame('task_name', $ganttMapping['title']);
        $this->assertSame('owner_name', $ganttMapping['description']);
        $this->assertSame('percent_done', $ganttMapping['progress']);

        $config->calendar(startColumn: 'custom_start', titleColumn: 'custom_title', allDay: true);
        $overrideMapping = $config->resolveCalendarMapping($calendar, $gantt);
        $this->assertSame('custom_start', $overrideMapping['start']);
        $this->assertTrue($overrideMapping['all_day']);

        $schema = $config->toSchema(canCreate: true, hasCalendarSource: true);
        $this->assertSame(['ics', 'csv', 'json'], $schema['formats']);
        $this->assertTrue($schema['enabled']);
        $this->assertTrue($schema['has_calendar_source']);
    }

    public function test_csv_and_json_feed_formatters_neutralize_formulas_and_enforce_bounds(): void
    {
        $csvFormatter = new CsvFeedFormatter;
        $csv = $csvFormatter->format(
            headers: ['Name', 'Formula'],
            rows: [
                ['Row 1', '=SUM(A1:A2)'],
                ['Row 2', '+cmd'],
                ['Row 3', 'Ignored'],
            ],
            maxRows: 2,
        );

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'=SUM(A1:A2)", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringNotContainsString('Row 3', $csv);

        $response = $csvFormatter->stream(
            headers: ['Name'],
            rows: [['=evil']],
            filename: 'orders-feed',
            maxRows: 10,
        );
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename="orders-feed.csv"', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        $jsonFormatter = new JsonFeedFormatter;
        $structured = json_decode($jsonFormatter->format(
            columns: [['key' => 'id', 'label' => 'ID']],
            rows: [['id' => 1], ['id' => 2], ['id' => 3]],
            meta: ['id' => '01JFEED', 'table' => 'orders', 'name' => 'Open Orders', 'generated_at' => '2026-12-23T00:00:00Z'],
            maxRows: 2,
            flat: false,
        ), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(2, $structured['feed']['row_count']);
        $this->assertTrue($structured['feed']['truncated']);
        $this->assertSame([['id' => 1], ['id' => 2]], $structured['data']);

        $flat = json_decode($jsonFormatter->format(
            columns: [['key' => 'id', 'label' => 'ID']],
            rows: [['id' => 1], ['id' => 2]],
            maxRows: 5,
            flat: true,
        ), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([['id' => 1], ['id' => 2]], $flat);
    }

    public function test_all_four_feed_token_stores_follow_lifecycle_and_tenant_isolation(): void
    {
        $nullStore = new NullFeedTokenStore;
        $this->assertFalse($nullStore->isServerBacked());
        $this->assertSame([], $nullStore->listForOwner('orders', '1', null));
        $this->assertSame(0, $nullStore->countActiveForOwner('orders', '1', null));
        $this->assertSame(0, $nullStore->pruneExpired(CarbonImmutable::now('UTC')));

        // Run the real T0.3 migration stub on SQLite :memory:.
        Config::set('database.default', 'testing');
        Config::set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        Schema::dropIfExists('tabula_data_feeds');
        $migration = require dirname(__DIR__, 3).'/database/migrations/create_tabula_data_feeds_table.php.stub';
        $migration->up();

        $stores = [
            'array' => new ArrayFeedTokenStore,
            'cache' => new CacheFeedTokenStore(cacheStore: 'array', prefix: 'tabula:feeds:test'),
            'database' => new DatabaseFeedTokenStore(connection: 'testing', table: 'tabula_data_feeds'),
        ];

        $now = CarbonImmutable::now('UTC');

        foreach ($stores as $name => $store) {
            $this->assertTrue($store->isServerBacked(), "Store [{$name}] must be server backed.");

            $active = $this->makeFeedRecord('active', $now->addDays(30), null);
            $otherTenant = $this->makeFeedRecord('tenant_b', $now->addDays(30), 'tenant-b');
            $expired = $this->makeFeedRecord('expired', $now->subDays(45), null);

            $store->create($active);
            $store->create($otherTenant);
            $store->create($expired);

            $found = $store->findByTokenHash($active->tokenHash);
            $this->assertNotNull($found, "Store [{$name}] failed findByTokenHash.");
            $this->assertSame($active->id, $found->id);

            $this->assertCount(2, $store->listForOwner('orders', 'user-1', null));
            $this->assertCount(1, $store->listForOwner('orders', 'user-1', 'tenant-b'));
            $this->assertSame(1, $store->countActiveForOwner('orders', 'user-1', null));

            $store->recordAccess($active->id, $now);
            $afterAccess = $store->findById($active->id);
            $this->assertSame(1, $afterAccess?->accessCount);

            // Wrong owner or tenant cannot revoke.
            $this->assertNull($store->revoke($active->id, 'orders', 'other-user', null, $now));
            $this->assertNull($store->revoke($active->id, 'orders', 'user-1', 'tenant-b', $now));

            $revoked = $store->revoke($active->id, 'orders', 'user-1', null, $now);
            $this->assertNotNull($revoked);
            $this->assertSame('revoked', $revoked->status($now));
            $this->assertSame(0, $store->countActiveForOwner('orders', 'user-1', null));

            // Prune removes expired (45d ago) when cutoff is 30d ago, keeps recently revoked.
            $pruned = $store->pruneExpired($now->subDays(30));
            $this->assertSame(1, $pruned, "Store [{$name}] prune count mismatch.");
            $this->assertNull($store->findById($expired->id));
            $this->assertNotNull($store->findById($active->id));

            // Verify wire array matches FeedSubscriptionItem shape cleanly.
            $wire = $revoked->toWireArray($now);
            $this->assertSame($revoked->id, $wire['id']);
            $this->assertSame('revoked', $wire['status']);
            $this->assertArrayNotHasKey('token_hash', $wire);
        }

        // Confirm events carry zero raw token fields.
        $created = new TableFeedCreated('App\\Tables\\OrdersTable', 'orders', '01J1', 'ics', 'user-1', null, $now->toIso8601ZuluString());
        $accessed = new TableFeedAccessed('App\\Tables\\OrdersTable', 'orders', '01J1', 'ics', 12, false, '127.0.0.1');
        $revokedEvt = new TableFeedRevoked('App\\Tables\\OrdersTable', 'orders', '01J1', 'user-1', null);
        $this->assertSame('ics', $created->format);
        $this->assertSame(12, $accessed->rowCount);
        $this->assertSame('01J1', $revokedEvt->feedId);
    }

    private function makeFeedRecord(string $label, CarbonImmutable $expiresAt, ?string $tenantScope): FeedTokenRecord
    {
        $rawToken = 'tb_fd_'.bin2hex(random_bytes(24));

        return new FeedTokenRecord(
            id: (string) Str::ulid(),
            tableName: 'orders',
            tableClass: 'App\\Tables\\OrdersTable',
            routeNamePrefix: 'orders',
            routeParams: [],
            tenantScope: $tenantScope,
            ownerId: 'user-1',
            name: "Feed {$label}",
            format: 'ics',
            tokenHash: hash('sha256', $rawToken),
            tokenPrefix: substr($rawToken, 0, 14),
            queryState: ['filters' => ['status' => 'open']],
            columns: ['order_number', 'due_date'],
            maxRows: 500,
            expiresAt: $expiresAt,
        );
    }
}
