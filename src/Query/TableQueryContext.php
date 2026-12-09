<?php

declare(strict_types=1);

namespace Tabula\Query;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Filters\Filter;
use Tabula\TableConfig;

/**
 * Immutable execution context passed to filters, search, query hooks, and DataSources.
 */
final readonly class TableQueryContext
{
    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @param  list<Filter<mixed>>  $visibleFilters
     * @param  array<string, mixed>  $pageData
     */
    public function __construct(
        public AbstractTable $table,
        public TableConfig $config,
        public TableQueryState $state,
        public Request $request,
        public array $visibleColumns = [],
        public array $visibleFilters = [],
        public array $pageData = [],
        public string $endpoint = 'get',
        public ?object $query = null,
    ) {}

    /**
     * @param  array<string, mixed>  $pageData
     */
    public function withPageData(array $pageData): self
    {
        return new self(
            table: $this->table,
            config: $this->config,
            state: $this->state,
            request: $this->request,
            visibleColumns: $this->visibleColumns,
            visibleFilters: $this->visibleFilters,
            pageData: $pageData,
            endpoint: $this->endpoint,
            query: $this->query,
        );
    }

    public function withQuery(?object $query): self
    {
        return new self(
            table: $this->table,
            config: $this->config,
            state: $this->state,
            request: $this->request,
            visibleColumns: $this->visibleColumns,
            visibleFilters: $this->visibleFilters,
            pageData: $this->pageData,
            endpoint: $this->endpoint,
            query: $query,
        );
    }

    public function withState(TableQueryState $state): self
    {
        return new self(
            table: $this->table,
            config: $this->config,
            state: $state,
            request: $this->request,
            visibleColumns: $this->visibleColumns,
            visibleFilters: $this->visibleFilters,
            pageData: $this->pageData,
            endpoint: $this->endpoint,
            query: $this->query,
        );
    }

    public function query(): ?object
    {
        return $this->query;
    }

    public function pageData(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->pageData;
        }

        return data_get($this->pageData, $key, $default);
    }
}
