<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\DataSources;

use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\AbstractTable;
use Tabula\Contracts\DnsResolver;
use Tabula\DataSources\WarehouseHttpDataSource;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class WarehouseHttpDataSourceTest extends TestCase
{
    #[DataProvider('unsafeSqlTemplateProvider')]
    public function test_rejects_unsafe_sql_templates_at_construction(string $sql): void
    {
        $this->expectException(InvalidArgumentException::class);

        WarehouseHttpDataSource::clickHouse('https://ch.example.com', $sql);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unsafeSqlTemplateProvider(): iterable
    {
        yield 'empty' => ['   '];
        yield 'null byte' => ["SELECT 1\0"];
        yield 'drop table' => ['DROP TABLE orders'];
        yield 'delete' => ['DELETE FROM orders WHERE id = 1'];
        yield 'insert' => ['INSERT INTO orders (id) VALUES (1)'];
        yield 'update' => ["UPDATE orders SET status = 'paid'"];
        yield 'truncate' => ['TRUNCATE TABLE orders'];
        yield 'alter' => ['ALTER TABLE orders ADD COLUMN x INT'];
        yield 'create' => ['CREATE TABLE evil (id INT)'];
        yield 'grant' => ['GRANT ALL ON orders TO public'];
        yield 'revoke' => ['REVOKE ALL ON orders FROM public'];
        yield 'merge' => ['MERGE INTO orders USING src ON orders.id = src.id'];
        yield 'call' => ['CALL sp_admin()'];
        yield 'exec' => ['EXEC sp_admin'];
        yield 'copy' => ["COPY orders TO '/tmp/out'"];
        yield 'attach' => ["ATTACH '/etc/passwd' AS p"];
        yield 'pragma' => ['PRAGMA database_list'];
        yield 'select into' => ['SELECT * INTO new_orders FROM orders'];
        yield 'writable cte' => ['WITH deleted AS (DELETE FROM orders RETURNING *) SELECT * FROM deleted'];
        yield 'multi statement' => ['SELECT id FROM orders; DROP TABLE orders'];
        yield 'trailing semicolon' => ['SELECT id FROM orders;'];
        yield 'line comment dash' => ['SELECT id FROM orders -- comment'];
        yield 'line comment hash' => ['SELECT id FROM orders # comment'];
        yield 'block comment' => ['SELECT /* bypass */ id FROM orders'];
        yield 'unterminated single quote' => ["SELECT id FROM orders WHERE note = 'open"];
        yield 'unterminated double quote' => ['SELECT "id FROM orders'];
    }

    public function test_allows_safe_read_only_templates_with_quoted_punctuation_and_substring_column_names(): void
    {
        $ds1 = WarehouseHttpDataSource::duckDbHttp(
            'https://duck.example.com',
            "SELECT id, created_at, updated_at, is_deleted, REPLACE(note, 'a;b', 'c--d') AS clean FROM orders WHERE tag != 'drop'",
        );
        $this->assertSame('duckdb_http', $ds1->dialect()->name());

        $ds2 = WarehouseHttpDataSource::clickHouse(
            'https://ch.example.com',
            'WITH recent AS (SELECT id, status FROM orders WHERE tenant_id = {tenant_id:Int64}) SELECT * FROM recent',
        );
        $this->assertSame('clickhouse', $ds2->dialect()->name());
    }

    public function test_clickhouse_dialect_parameterizes_filters_sorts_search_and_parses_rows(): void
    {
        Http::fake([
            'https://ch.example.com/*' => Http::response([
                'data' => [
                    ['id' => 1, 'status' => 'open', 'customer' => 'Acme'],
                    ['id' => 2, 'status' => 'paid', 'customer' => 'Beta'],
                ],
                'rows_before_limit_at_least' => 42,
            ], 200),
        ]);

        $ds = WarehouseHttpDataSource::clickHouse(
            'https://ch.example.com',
            'SELECT id, status, customer FROM orders WHERE tenant_id = {tenant_id:Int64}',
            database: 'analytics',
        )
            ->dnsResolver($this->fakeDns(['ch.example.com' => ['93.184.216.34']]))
            ->allowFilters([
                'status' => ['column' => 'status', 'type' => 'string', 'operators' => ['=', 'in']],
            ])
            ->allowSorts(['created_at', 'id'])
            ->searchableColumns(['customer'])
            ->staticBindings(['tenant_id' => 7]);

        $injection = "open' OR 1=1 --";
        $result = $ds->execute($this->makeContext(new TableQueryState(
            page: 2,
            perPage: 10,
            sort: [
                new SortClause('id', 'desc'),
                new SortClause('evil; DROP TABLE orders', 'asc'),
            ],
            search: "ac%_'",
            filters: [
                'status' => $injection,
                'unlisted' => 'ignored',
            ],
        )));

        $this->assertSame(42, $result->total);
        $this->assertCount(2, $result->rows);

        Http::assertSent(function (HttpClientRequest $req) use ($injection): bool {
            $parsed = parse_url($req->url());
            parse_str($parsed['query'] ?? '', $query);
            $sql = (string) ($query['query'] ?? '');

            return ($query['database'] ?? null) === 'analytics'
                && ($query['default_format'] ?? null) === 'JSON'
                && ($query['param_tenant_id'] ?? null) === '7'
                && str_ends_with($sql, 'FORMAT JSON')
                && ! str_contains($sql, $injection)
                && ! str_contains($sql, 'DROP TABLE')
                && ! str_contains($sql, 'unlisted')
                && str_contains($sql, '`status` = {tabula_p0:String}')
                && str_contains($sql, 'LOWER(`customer`) LIKE {tabula_p1:String}')
                && str_contains($sql, 'ORDER BY `id` DESC LIMIT 10 OFFSET 10')
                && ($query['param_tabula_p0'] ?? null) === $injection
                && ($query['param_tabula_p1'] ?? null) === "%ac\\%\\_'%";
        });
    }

    public function test_bigquery_dialect_builds_named_parameters_and_coerces_response(): void
    {
        Http::fake([
            'https://bigquery.googleapis.com/bigquery/v2/projects/my-analytics-proj/queries' => Http::response([
                'schema' => [
                    'fields' => [
                        ['name' => 'id', 'type' => 'INT64'],
                        ['name' => 'amount', 'type' => 'FLOAT64'],
                        ['name' => 'active', 'type' => 'BOOL'],
                        ['name' => 'name', 'type' => 'STRING'],
                    ],
                ],
                'rows' => [
                    ['f' => [['v' => '101'], ['v' => '49.95'], ['v' => 'true'], ['v' => 'Acme']]],
                ],
                'totalRows' => '15',
            ], 200),
        ]);

        $ds = WarehouseHttpDataSource::bigQuery(
            'my-analytics-proj',
            'SELECT id, amount, active, name FROM dataset.orders WHERE tenant_id = @tenant_id',
            location: 'US',
        )
            ->dnsResolver($this->fakeDns(['bigquery.googleapis.com' => ['93.184.216.34']]))
            ->bearerToken('bq-secret-token')
            ->allowFilters([
                'amount' => ['column' => 'amount', 'type' => 'float', 'operators' => ['between']],
                'status' => ['column' => 'status', 'type' => 'string', 'operators' => ['in']],
            ])
            ->staticBindings(['tenant_id' => 9]);

        $result = $ds->execute($this->makeContext(new TableQueryState(
            page: 1,
            perPage: 5,
            filters: [
                'amount' => ['min' => 10, 'max' => 100],
                'status' => ['open', 'paid'],
            ],
        )));

        $this->assertNull($result->total);
        $this->assertSame([
            ['id' => 101, 'amount' => 49.95, 'active' => true, 'name' => 'Acme'],
        ], $result->rows->all());

        // countOnly _tabula_total response still yields the exact integer total.
        $countParsed = $ds->dialect()->parseResponse([
            'schema' => [
                'fields' => [['name' => '_tabula_total', 'type' => 'INT64']],
            ],
            'rows' => [
                ['f' => [['v' => '15']]],
            ],
            'totalRows' => '1',
        ]);
        $this->assertSame(15, $countParsed['total']);

        Http::assertSent(function (HttpClientRequest $req): bool {
            $body = $req->data();

            return $req->hasHeader('Authorization', 'Bearer bq-secret-token')
                && ($body['useLegacySql'] ?? null) === false
                && ($body['parameterMode'] ?? null) === 'NAMED'
                && ($body['location'] ?? null) === 'US'
                && str_contains($body['query'], '`amount` >= @tabula_p0')
                && str_contains($body['query'], '`amount` <= @tabula_p1')
                && str_contains($body['query'], '`status` IN (@tabula_p2, @tabula_p3)')
                && count($body['queryParameters']) === 5;
        });
    }

    public function test_snowflake_dialect_rewrites_named_bindings_to_positional_and_parses_response(): void
    {
        Http::fake([
            'https://acct.snowflakecomputing.com/api/v2/statements' => Http::response([
                'resultSetMetaData' => [
                    'rowType' => [
                        ['name' => 'ID', 'type' => 'fixed'],
                        ['name' => 'AMOUNT', 'type' => 'real'],
                        ['name' => 'PAID', 'type' => 'boolean'],
                    ],
                ],
                'data' => [
                    ['55', '12.5', 'true'],
                ],
            ], 200),
        ]);

        $ds = WarehouseHttpDataSource::snowflake(
            'https://acct.snowflakecomputing.com',
            "SELECT ID, AMOUNT, PAID FROM ORDERS WHERE TENANT_ID = :tenant_id AND NOTE != ':tenant_id'",
            warehouse: 'COMPUTE_WH',
            database: 'APP_DB',
            schema: 'PUBLIC',
        )
            ->dnsResolver($this->fakeDns(['acct.snowflakecomputing.com' => ['93.184.216.34']]))
            ->allowFilters(['status' => 'STATUS'])
            ->staticBindings(['tenant_id' => 42]);

        $result = $ds->execute($this->makeContext(new TableQueryState(
            page: 1,
            perPage: 10,
            filters: ['status' => "paid' OR '1'='1"],
        )));

        $this->assertSame([['ID' => 55, 'AMOUNT' => 12.5, 'PAID' => true]], $result->rows->all());

        Http::assertSent(function (HttpClientRequest $req): bool {
            $body = $req->data();
            $statement = (string) ($body['statement'] ?? '');
            $bindings = $body['bindings'] ?? [];

            return ($body['warehouse'] ?? null) === 'COMPUTE_WH'
                && ($body['database'] ?? null) === 'APP_DB'
                && ($body['schema'] ?? null) === 'PUBLIC'
                // Literal ':tenant_id' inside single quotes must remain untouched while placeholder is rewritten to :1.
                && str_contains($statement, "NOTE != ':tenant_id'")
                && str_contains($statement, 'TENANT_ID = :1')
                && str_contains($statement, '"STATUS" = :2')
                && ($bindings['1'] ?? null) === ['type' => 'FIXED', 'value' => '42']
                && ($bindings['2'] ?? null) === ['type' => 'TEXT', 'value' => "paid' OR '1'='1"];
        });
    }

    public function test_duckdb_dialect_uses_dollar_params_and_supports_find_row_and_ssrf_guard(): void
    {
        Http::fake([
            'https://duck.example.com/query' => Http::sequence()
                ->push([
                    'columns' => ['id', 'title'],
                    'rows' => [
                        [1, 'Alpha'],
                        [2, 'Beta'],
                    ],
                    'total' => 2,
                ], 200)
                ->push([
                    'rows' => [['id' => 2, 'title' => 'Beta']],
                ], 200),
        ]);

        $ds = WarehouseHttpDataSource::duckDbHttp(
            'https://duck.example.com',
            'SELECT id, title FROM events',
        )
            ->dnsResolver($this->fakeDns(['duck.example.com' => ['93.184.216.34']]))
            ->allowFilters(['title' => ['column' => 'title', 'type' => 'string', 'operators' => ['ilike']]]);

        $res = $ds->execute($this->makeContext(new TableQueryState(
            filters: ['title' => 'alpha'],
        )));
        $this->assertSame([['id' => 1, 'title' => 'Alpha'], ['id' => 2, 'title' => 'Beta']], $res->rows->all());

        $row = $ds->findRow('2', $this->makeContext());
        $this->assertSame(['id' => 2, 'title' => 'Beta'], $row);

        // SSRF guard still protects WarehouseHttpDataSource.
        $blocked = WarehouseHttpDataSource::duckDbHttp(
            'https://internal.example.com',
            'SELECT id FROM events',
        )->dnsResolver($this->fakeDns(['internal.example.com' => ['10.0.0.5']]));

        $this->expectException(UnsafeOutboundUrlException::class);
        $blocked->execute($this->makeContext());
    }

    public function test_typed_key_column_and_like_escape_clauses_for_snowflake_and_duckdb(): void
    {
        Http::fake([
            'https://bigquery.googleapis.com/bigquery/v2/projects/typed-proj/queries' => Http::response([
                'schema' => ['fields' => [['name' => 'id', 'type' => 'INT64']]],
                'rows' => [['f' => [['v' => '101']]]],
            ], 200),
            'https://acct.snowflakecomputing.com/api/v2/statements' => Http::response([
                'resultSetMetaData' => ['rowType' => [['name' => 'TITLE', 'type' => 'text']]],
                'data' => [['Alpha']],
            ], 200),
            'https://duck.example.com/query' => Http::response([
                'columns' => ['title'],
                'rows' => [['Alpha']],
            ], 200),
        ]);

        $bq = WarehouseHttpDataSource::bigQuery('typed-proj', 'SELECT id FROM dataset.orders')
            ->dnsResolver($this->fakeDns(['bigquery.googleapis.com' => ['93.184.216.34']]))
            ->keyColumn('id', 'int64');
        $this->assertSame(['id' => 101], $bq->findRow('101', $this->makeContext()));

        $sf = WarehouseHttpDataSource::snowflake(
            'https://acct.snowflakecomputing.com',
            'SELECT TITLE FROM ORDERS',
            warehouse: 'COMPUTE_WH',
            database: 'APP_DB',
            schema: 'PUBLIC',
        )
            ->dnsResolver($this->fakeDns(['acct.snowflakecomputing.com' => ['93.184.216.34']]))
            ->allowFilters(['title' => ['column' => 'TITLE', 'type' => 'string', 'operators' => ['ilike']]]);
        $sf->execute($this->makeContext(new TableQueryState(filters: ['title' => ['operator' => 'ilike', 'value' => 'a%_']])));

        $duck = WarehouseHttpDataSource::duckDbHttp('https://duck.example.com', 'SELECT title FROM events')
            ->dnsResolver($this->fakeDns(['duck.example.com' => ['93.184.216.34']]))
            ->allowFilters(['title' => ['column' => 'title', 'type' => 'string', 'operators' => ['ilike']]]);
        $duck->execute($this->makeContext(new TableQueryState(filters: ['title' => ['operator' => 'ilike', 'value' => 'a%_']])));

        Http::assertSent(function (HttpClientRequest $req): bool {
            if (! str_contains($req->url(), 'typed-proj')) {
                return false;
            }
            $param = $req->data()['queryParameters'][0] ?? null;

            return is_array($param)
                && ($param['parameterType']['type'] ?? null) === 'INT64'
                && ($param['parameterValue']['value'] ?? null) === '101';
        });

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'snowflakecomputing.com')
            && str_contains((string) ($req->data()['statement'] ?? ''), "LOWER(\"TITLE\") LIKE :1 ESCAPE '\\\\'"));

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), 'duck.example.com')
            && str_contains((string) ($req->data()['sql'] ?? ''), "LOWER(\"title\") LIKE \$tabula_p0 ESCAPE '\\'"));
    }

    public function test_rejects_invalid_identifiers_and_operators(): void
    {
        try {
            WarehouseHttpDataSource::duckDbHttp('https://duck.example.com', 'SELECT id FROM t')
                ->allowFilters(['x' => 'id; DROP TABLE t']);
            $this->fail('Expected invalid SQL identifier to be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        WarehouseHttpDataSource::duckDbHttp('https://duck.example.com', 'SELECT id FROM t')
            ->allowFilters(['x' => ['column' => 'id', 'operators' => ['REGEXP_UNSAFE']]]);
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private function fakeDns(array $map): DnsResolver
    {
        return new class($map) implements DnsResolver
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            public function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        };
    }

    private function makeContext(?TableQueryState $state = null): TableQueryContext
    {
        $table = new class extends AbstractTable
        {
            public function name(): string
            {
                return 'wh_orders';
            }

            public function columns(): array
            {
                return [];
            }
        };

        return new TableQueryContext(
            table: $table,
            config: TableConfig::make(),
            state: $state ?? new TableQueryState,
            request: Request::create('/wh-orders', 'GET'),
        );
    }
}
