<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\DuplicateBlockingStrategy;
use Tabula\Enums\DuplicateNormalizer;
use Tabula\Enums\FuzzyAlgorithm;
use Tabula\Enums\HygieneSeverity;
use Tabula\Events\DuplicateClusterDismissed;
use Tabula\Events\TableHygieneScanned;
use Tabula\Hygiene\DuplicateClusterData;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Hygiene\DuplicateDetector;
use Tabula\Hygiene\DuplicateMatchRule;
use Tabula\Hygiene\HygieneIssueData;
use Tabula\Hygiene\Stores\ArrayHygieneStore;
use Tabula\Hygiene\Stores\CacheHygieneStore;
use Tabula\Hygiene\Stores\DatabaseHygieneStore;
use Tabula\Hygiene\Stores\NullHygieneStore;
use Tabula\Hygiene\StringSimilarity;
use Tabula\Tests\TestCase;

final class StringSimilarityAndDuplicateDetectorTest extends TestCase
{
    public function test_normalizers_handle_expected_vectors(): void
    {
        $this->assertSame('  Alice  ', StringSimilarity::normalize('  Alice  ', DuplicateNormalizer::Raw));
        $this->assertSame('alice smith', StringSimilarity::normalize('  Alice   SMITH  ', DuplicateNormalizer::LowerTrim));
        $this->assertSame('acmecorp2026', StringSimilarity::normalize('Acme, Corp. (2026)!', DuplicateNormalizer::Alphanumeric));
        $this->assertSame('johndoe@gmail.com', StringSimilarity::normalize('J.ohn.Doe+billing@googlemail.com', DuplicateNormalizer::EmailCanonical));
        $this->assertSame('ops@acme.test', StringSimilarity::normalize('Ops+alerts@Acme.Test', DuplicateNormalizer::EmailCanonical));
        $this->assertSame('15551234567', StringSimilarity::normalize('+1 (555) 123-4567', DuplicateNormalizer::PhoneDigits));
        $this->assertSame('442079460958', StringSimilarity::normalize('0044 20 7946 0958', DuplicateNormalizer::PhoneDigits));
        $this->assertSame('acme.test', StringSimilarity::normalize('https://www.acme.test/about?x=1', DuplicateNormalizer::Domain));
        $this->assertSame('acme.test', StringSimilarity::normalize('ops@acme.test', DuplicateNormalizer::Domain));
        $this->assertSame('acme.test', StringSimilarity::normalize('www.Acme.Test.', DuplicateNormalizer::Domain));
    }

    public function test_blocking_keys_handle_all_strategies(): void
    {
        $this->assertSame('acm', StringSimilarity::blockingKey('a.c.m.e corp', DuplicateBlockingStrategy::Prefix3));
        $this->assertSame('acm', StringSimilarity::blockingKey('acme corp', DuplicateBlockingStrategy::TrigramIndex));
        $this->assertSame('acme', StringSimilarity::blockingKey('acme, corp', DuplicateBlockingStrategy::FirstToken));
        $this->assertSame(soundex('Smith'), StringSimilarity::blockingKey('Smith Jones', DuplicateBlockingStrategy::Soundex));
        $this->assertSame('', StringSimilarity::blockingKey('   ', DuplicateBlockingStrategy::Soundex));
        $this->assertSame('acme.test', StringSimilarity::blockingKey('ops@acme.test', DuplicateBlockingStrategy::EmailDomain));
        $this->assertSame('4567', StringSimilarity::blockingKey('+1 555 123 4567', DuplicateBlockingStrategy::PhoneLast4));
        $this->assertSame('', StringSimilarity::blockingKey('123', DuplicateBlockingStrategy::PhoneLast4));
    }

    public function test_fuzzy_algorithms_match_expected_vectors(): void
    {
        // Edge cases
        foreach (FuzzyAlgorithm::cases() as $algo) {
            $this->assertSame(1.0, StringSimilarity::score('', '', $algo));
            $this->assertSame(0.0, StringSimilarity::score('', 'abc', $algo));
            $this->assertSame(1.0, StringSimilarity::score('acme corp', 'acme corp', $algo));
        }

        // Classic Jaro / Jaro-Winkler reference vector: martha vs marhta
        $this->assertEqualsWithDelta(0.9444, StringSimilarity::jaro('martha', 'marhta'), 0.001);
        $this->assertEqualsWithDelta(0.9611, StringSimilarity::jaroWinkler('martha', 'marhta'), 0.001);

        // UTF-8 safety
        $utfScore = StringSimilarity::jaroWinkler('müller', 'muller');
        $this->assertGreaterThan(0.8, $utfScore);
        $this->assertLessThanOrEqual(1.0, $utfScore);

        // Prefix scale clamped so score never exceeds 1.0
        $this->assertLessThanOrEqual(1.0, StringSimilarity::jaroWinkler('abcdef', 'abcdeg', 0.9));

        // Dice bigram: night vs nacht -> {ni,ig,gh,ht} ∩ {na,ac,ch,ht} = {ht} -> 2*1 / 8 = 0.25
        $this->assertEqualsWithDelta(0.25, StringSimilarity::diceBigram('night', 'nacht'), 0.0001);
        $this->assertSame(0.0, StringSimilarity::diceBigram('a', 'ab'));

        // Trigram Jaccard (pg_trgm-style word padding)
        $trigramClose = StringSimilarity::trigram('acme corporation', 'acme corporaton');
        $trigramFar = StringSimilarity::trigram('acme corporation', 'zebra logistics');
        $this->assertGreaterThan(0.65, $trigramClose);
        $this->assertLessThan(0.15, $trigramFar);
    }

    public function test_sorted_neighborhood_bounds_comparisons_on_skewed_block(): void
    {
        $rows = [];

        for ($i = 1; $i <= 500; $i++) {
            $token = substr(hash('sha256', "skewed-{$i}"), 0, 14);
            $rows[] = [
                'id' => $i,
                'name' => "The {$token}",
            ];
        }

        // Insert a true near-duplicate inside the 500-row "The " block.
        $rows[250] = ['id' => 251, 'name' => 'The Acme Corporation'];
        $rows[490] = ['id' => 491, 'name' => 'The Acme Corporaton'];

        $config = DuplicateDetectionConfig::make()
            ->rules([
                DuplicateMatchRule::fuzzy(
                    key: 'name_fuzzy',
                    column: 'name',
                    algorithm: FuzzyAlgorithm::JaroWinkler,
                    threshold: 0.92,
                    blocking: DuplicateBlockingStrategy::FirstToken,
                ),
            ])
            ->windowSize(20)
            ->maxBlockSize(50)
            ->minScore(0.90);

        $detector = new DuplicateDetector;
        $result = $detector->detect($config, $rows, 'accounts');

        // Worst-case quadratic would be 500 * 499 / 2 = 124,750; Sorted Neighborhood stays strictly < N * W.
        $this->assertLessThan(500 * 20, $result['comparisons']);
        $this->assertGreaterThan(0, $result['comparisons']);
        $this->assertCount(1, $result['clusters']);
        $this->assertSame(['251', '491'], $result['clusters'][0]->rowIds);
    }

    public function test_clusters_are_strictly_capped_and_split_without_orphan_singletons(): void
    {
        $detector = new DuplicateDetector;
        $config = DuplicateDetectionConfig::make()
            ->rules([
                DuplicateMatchRule::exact('email_exact', 'email', DuplicateNormalizer::EmailCanonical),
            ])
            ->maxClusterSize(MergeRecordsAction::MAX_ALLOWED_ROWS);

        foreach ([7 => [5, 2], 8 => [6, 2], 13 => [6, 5, 2]] as $count => $expectedSizes) {
            $rows = [];

            for ($i = 1; $i <= $count; $i++) {
                $rows[] = ['id' => sprintf('r%02d', $i), 'email' => 'dup@acme.test'];
            }

            $result = $detector->detect($config, $rows, 'leads');
            $actualSizes = array_map(static fn (DuplicateClusterData $c): int => count($c->rowIds), $result['clusters']);
            rsort($actualSizes);

            $this->assertSame($expectedSizes, $actualSizes, "Failed split for {$count} rows");

            foreach ($actualSizes as $size) {
                $this->assertGreaterThanOrEqual(MergeRecordsAction::MIN_ALLOWED_ROWS, $size);
                $this->assertLessThanOrEqual(MergeRecordsAction::MAX_ALLOWED_ROWS, $size);
            }
        }
    }

    public function test_cluster_key_is_deterministic_and_tenant_scoped(): void
    {
        $keyA = DuplicateClusterData::computeClusterKey('contacts', 'tenant_a', ['2', '1']);
        $keyB = DuplicateClusterData::computeClusterKey('contacts', 'tenant_a', [1, 2]);
        $keyOtherTenant = DuplicateClusterData::computeClusterKey('contacts', 'tenant_b', [1, 2]);
        $keyNullTenant = DuplicateClusterData::computeClusterKey('contacts', null, [1, 2]);

        $this->assertSame(64, strlen($keyA));
        $this->assertSame($keyA, $keyB);
        $this->assertNotSame($keyA, $keyOtherTenant);
        $this->assertNotSame($keyA, $keyNullTenant);
    }

    public function test_masked_text_cell_is_rejected_from_fuzzy_unhashed_exact_and_previews(): void
    {
        $columns = [
            Column::make('name'),
            Column::make('ssn')->component(MaskedTextCell::make()),
        ];

        $rows = [
            ['id' => 1, 'name' => 'Alice', 'ssn' => '123-45-6789'],
            ['id' => 2, 'name' => 'Alice', 'ssn' => '123-45-6789'],
        ];

        $detector = new DuplicateDetector;

        $this->assertSame(['name'], $detector->sanitizePreviewColumns(['name', 'ssn'], $columns));

        // Fuzzy rule on MaskedTextCell must throw.
        $fuzzyConfig = DuplicateDetectionConfig::make()
            ->rules([DuplicateMatchRule::fuzzy('ssn_fuzzy', 'ssn')]);

        try {
            $detector->detect($fuzzyConfig, $rows, 'employees', null, $columns);
            $this->fail('Expected InvalidArgumentException for fuzzy rule on MaskedTextCell.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('MaskedTextCell', $e->getMessage());
        }

        // Exact rule without allowHashedMasked must throw.
        $exactConfig = DuplicateDetectionConfig::make()
            ->rules([DuplicateMatchRule::exact('ssn_exact', 'ssn')]);

        try {
            $detector->detect($exactConfig, $rows, 'employees', null, $columns);
            $this->fail('Expected InvalidArgumentException for exact rule on MaskedTextCell without opt-in.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('allowHashedMasked', $e->getMessage());
        }

        // Exact rule with explicit allowHashedMasked matches without leaking raw plaintext.
        $hashedConfig = DuplicateDetectionConfig::make()
            ->rules([DuplicateMatchRule::exact('ssn_exact', 'ssn', DuplicateNormalizer::Alphanumeric, allowHashedMasked: true)]);
        $result = $detector->detect($hashedConfig, $rows, 'employees', null, $columns);

        $this->assertCount(1, $result['clusters']);
        $this->assertStringNotContainsString('123-45-6789', json_encode($result['clusters'][0]->toArray(), JSON_THROW_ON_ERROR));
    }

    public function test_weighted_rules_require_corroboration_when_below_min_score(): void
    {
        $rows = [
            ['id' => 1, 'email' => 'ops@acme.test', 'city' => 'Austin'],
            ['id' => 2, 'email' => 'ops@acme.test', 'city' => 'Boston'],
            ['id' => 3, 'email' => 'billing@acme.test', 'city' => 'Denver'],
            ['id' => 4, 'email' => 'billing@acme.test', 'city' => 'Denver'],
        ];

        $config = DuplicateDetectionConfig::make()
            ->rules([
                DuplicateMatchRule::exact('email_exact', 'email', DuplicateNormalizer::EmailCanonical, weight: 0.6),
                DuplicateMatchRule::exact('city_exact', 'city', DuplicateNormalizer::LowerTrim, weight: 0.5),
            ])
            ->minScore(0.85);

        $result = (new DuplicateDetector)->detect($config, $rows, 'accounts');

        $this->assertCount(1, $result['clusters']);
        $this->assertSame(['3', '4'], $result['clusters'][0]->rowIds);
        $this->assertSame(1.0, $result['clusters'][0]->score);
    }

    public function test_detect_from_query_respects_max_scan_rows_and_sets_truncated(): void
    {
        Schema::create('dup_test_contacts', static function (Blueprint $table): void {
            $table->id();
            $table->string('email');
        });

        for ($i = 1; $i <= 15; $i++) {
            DupTestContact::query()->create(['email' => $i <= 2 ? 'same@example.test' : "u{$i}@example.test"]);
        }

        $config = DuplicateDetectionConfig::make()
            ->rules([DuplicateMatchRule::exact('email', 'email', DuplicateNormalizer::EmailCanonical)])
            ->maxScanRows(10);

        $result = (new DuplicateDetector)->detectFromQuery($config, DupTestContact::query()->orderBy('id'), 'contacts');

        $this->assertSame(10, $result['scanned_rows']);
        $this->assertTrue($result['truncated']);
        $this->assertCount(1, $result['clusters']);
        $this->assertSame(['1', '2'], $result['clusters'][0]->rowIds);
    }

    public function test_null_array_cache_and_database_hygiene_stores_work_and_handle_null_tenant_scope(): void
    {
        $now = CarbonImmutable::parse('2026-12-23T19:00:00Z');
        $issue1 = new HygieneIssueData('orders', null, '1', 'missing_email', HygieneSeverity::Error, 'email', 'Email is required.', $now);
        $issue2 = new HygieneIssueData('orders', 'tenant_a', '1', 'missing_email', HygieneSeverity::Warning, 'email', 'Email is required.', $now);

        $clusterKeyNull = DuplicateClusterData::computeClusterKey('orders', null, ['1', '2']);
        $clusterNull = new DuplicateClusterData('orders', null, $clusterKeyNull, 0.95, ['1', '2'], [['key' => 'email', 'label' => 'Email', 'score' => 0.95]], scannedAt: $now);

        $clusterKeyTenant = DuplicateClusterData::computeClusterKey('orders', 'tenant_a', ['1', '2']);
        $clusterTenant = new DuplicateClusterData('orders', 'tenant_a', $clusterKeyTenant, 0.90, ['1', '2'], [['key' => 'email', 'label' => 'Email', 'score' => 0.90]], scannedAt: $now);

        // Null store
        $nullStore = new NullHygieneStore;
        $this->assertFalse($nullStore->isServerBacked());
        $this->assertNull($nullStore->getSummary('orders', null));
        $this->assertSame([], $nullStore->listClusters('orders', null));
        $this->assertSame(0, $nullStore->prune($now));

        // Array & Cache stores
        foreach ([new ArrayHygieneStore, new CacheHygieneStore('array', 300, 'tabula:hygiene:test')] as $store) {
            $this->assertTrue($store->isServerBacked());
            $store->replaceIssues('orders', null, [$issue1], 10, false, $now);
            $store->replaceIssues('orders', 'tenant_a', [$issue2], 5, false, $now);
            $store->replaceClusters('orders', null, [$clusterNull], 10, false, $now);
            $store->replaceClusters('orders', 'tenant_a', [$clusterTenant], 5, false, $now);

            $this->assertSame(1, $store->getSummary('orders', null)?->errorsCount);
            $this->assertSame(1, $store->getSummary('orders', 'tenant_a')?->warningsCount);
            $this->assertSame(['1'], $store->listIssueRowIds('orders', null));
            $this->assertSame(['1', '2'], $store->listDuplicateRowIds('orders', null));

            // Dismiss persists across rescans
            $dismissed = $store->dismissCluster('orders', null, $clusterKeyNull, 'user-1', 'Distinct entities', $now);
            $this->assertTrue($dismissed?->isDismissed());
            $this->assertCount(0, $store->listClusters('orders', null));
            $this->assertCount(1, $store->listClusters('orders', null, includeDismissed: true));

            $store->replaceClusters('orders', null, [$clusterNull], 10, false, $now->addMinute());
            $this->assertTrue($store->findCluster('orders', null, $clusterKeyNull)?->isDismissed());
            $this->assertSame(0, $store->getSummary('orders', null)?->duplicateClustersCount);

            // Restore re-opens cluster
            $restored = $store->restoreCluster('orders', null, $clusterKeyNull);
            $this->assertFalse($restored?->isDismissed());
            $this->assertSame(1, $store->getSummary('orders', null)?->duplicateClustersCount);

            // Scan status round-trip
            $store->putScanStatus('scan-1', ['status' => 'running', 'processed_rows' => 5], 10);
            $this->assertSame('running', $store->getScanStatus('scan-1')['status'] ?? null);
        }

        // Database store reading config('tabula.hygiene.drivers.database.{connection,issues_table,clusters_table}')
        Config::set('tabula.hygiene.drivers.database.connection', null);
        Config::set('tabula.hygiene.drivers.database.issues_table', 'custom_hygiene_issues');
        Config::set('tabula.hygiene.drivers.database.clusters_table', 'custom_dup_clusters');

        $issuesMigration = require dirname(__DIR__, 2).'/database/migrations/create_tabula_hygiene_issues_table.php.stub';
        $clustersMigration = require dirname(__DIR__, 2).'/database/migrations/create_tabula_duplicate_clusters_table.php.stub';
        $issuesMigration->up();
        $clustersMigration->up();

        $dbStore = new DatabaseHygieneStore;
        $this->assertSame('custom_hygiene_issues', $dbStore->getIssuesTable());
        $this->assertSame('custom_dup_clusters', $dbStore->getClustersTable());

        // Repeated replace with NULL tenant_scope updates in place instead of creating duplicates.
        $dbStore->replaceIssues('orders', null, [$issue1], 10, false, $now);
        $dbStore->replaceIssues('orders', null, [$issue1], 10, false, $now->addMinute());
        $dbStore->replaceIssues('orders', 'tenant_a', [$issue2], 5, false, $now);
        $this->assertSame(1, DB::table('custom_hygiene_issues')->whereNull('tenant_scope')->count());
        $this->assertSame(1, DB::table('custom_hygiene_issues')->where('tenant_scope', 'tenant_a')->count());

        $dbStore->replaceClusters('orders', null, [$clusterNull], 10, false, $now);
        $dbStore->replaceClusters('orders', null, [$clusterNull], 10, false, $now->addMinute());
        $dbStore->replaceClusters('orders', 'tenant_a', [$clusterTenant], 5, false, $now);
        $this->assertSame(1, DB::table('custom_dup_clusters')->whereNull('tenant_scope')->count());

        $dbStore->dismissCluster('orders', null, $clusterKeyNull, 'actor-9', 'OK', $now);
        $dbStore->replaceClusters('orders', null, [$clusterNull], 10, false, $now->addMinutes(2));
        $this->assertTrue($dbStore->findCluster('orders', null, $clusterKeyNull)?->isDismissed());
        $this->assertSame(0, $dbStore->listIssues('orders', null, HygieneSeverity::Info)['total']);
        $this->assertSame(1, $dbStore->listIssues('orders', null, HygieneSeverity::Error, 'missing_email')['total']);
        $this->assertSame(['1'], $dbStore->listIssueRowIds('orders', null));
        $this->assertSame(['1', '2'], $dbStore->listDuplicateRowIds('orders', 'tenant_a'));

        $pruned = $dbStore->prune($now->addDays(1));
        $this->assertSame(4, $pruned);

        $issuesMigration->down();
        $clustersMigration->down();
    }

    public function test_hygiene_events_carry_expected_readonly_payloads(): void
    {
        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = AbstractTable::class;

        $scanned = new TableHygieneScanned($tableClass, 'orders', 'tenant_1', 4, 2, 100, true);
        $this->assertSame('orders', $scanned->tableName);
        $this->assertSame('tenant_1', $scanned->tenantScope);
        $this->assertSame(4, $scanned->issuesCount);
        $this->assertSame(2, $scanned->clustersCount);
        $this->assertSame(100, $scanned->scannedRows);
        $this->assertTrue($scanned->truncated);

        $dismissed = new DuplicateClusterDismissed($tableClass, 'orders', str_repeat('a', 64), null, 'user-7', 'Subsidiary');
        $this->assertSame(str_repeat('a', 64), $dismissed->clusterKey);
        $this->assertNull($dismissed->tenantScope);
        $this->assertSame('user-7', $dismissed->actorId);
        $this->assertSame('Subsidiary', $dismissed->reason);
    }

    public function test_rule_and_config_validation_guards(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DuplicateMatchRule::fuzzy('bad', 'name', threshold: 1.5);
    }
}

final class DupTestContact extends Model
{
    protected $table = 'dup_test_contacts';

    public $timestamps = false;

    protected $guarded = [];
}
