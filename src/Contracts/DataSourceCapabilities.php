<?php

declare(strict_types=1);

namespace Tabula\Contracts;

/**
 * Declares which query and mutation features a DataSource adapter supports.
 */
final readonly class DataSourceCapabilities
{
    public function __construct(
        public bool $offsetPagination = true,
        public bool $simplePagination = true,
        public bool $cursorPagination = false,
        public bool $grouping = false,
        public bool $summaries = false,
        public bool $tabCounts = false,
        public bool $charts = false,
        public bool $distinctOptions = false,
        public bool $jsonPaths = false,
        public bool $fullTextSearch = false,
        public bool $mutations = false,
        public bool $relations = false,
    ) {}

    public static function all(): self
    {
        return new self(
            offsetPagination: true,
            simplePagination: true,
            cursorPagination: true,
            grouping: true,
            summaries: true,
            tabCounts: true,
            charts: true,
            distinctOptions: true,
            jsonPaths: true,
            fullTextSearch: true,
            mutations: true,
            relations: true,
        );
    }

    public static function minimal(): self
    {
        return new self(
            offsetPagination: true,
            simplePagination: true,
            cursorPagination: false,
            grouping: false,
            summaries: false,
            tabCounts: false,
            charts: false,
            distinctOptions: false,
            jsonPaths: false,
            fullTextSearch: false,
            mutations: false,
            relations: false,
        );
    }

    /**
     * @return array{
     *     offset_pagination: bool,
     *     simple_pagination: bool,
     *     cursor_pagination: bool,
     *     grouping: bool,
     *     summaries: bool,
     *     tab_counts: bool,
     *     charts: bool,
     *     distinct_options: bool,
     *     json_paths: bool,
     *     full_text_search: bool,
     *     mutations: bool,
     *     relations: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'offset_pagination' => $this->offsetPagination,
            'simple_pagination' => $this->simplePagination,
            'cursor_pagination' => $this->cursorPagination,
            'grouping' => $this->grouping,
            'summaries' => $this->summaries,
            'tab_counts' => $this->tabCounts,
            'charts' => $this->charts,
            'distinct_options' => $this->distinctOptions,
            'json_paths' => $this->jsonPaths,
            'full_text_search' => $this->fullTextSearch,
            'mutations' => $this->mutations,
            'relations' => $this->relations,
        ];
    }
}
