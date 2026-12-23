<?php

declare(strict_types=1);

namespace Tabula\Feeds;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Support\ContainerConfig;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;

/**
 * Opt-in configuration for live read-only table data feeds (.ics, .csv, .json).
 */
final class FeedConfig
{
    /** @var list<string> */
    public const FORMATS = ['ics', 'csv', 'json'];

    /** @var list<string> */
    private array $formats;

    private int $defaultTtlDays;

    private int $maxTtlDays;

    private int $maxRows;

    private int $maxFeedsPerUser;

    private int $cacheTtlSeconds;

    private ?string $store = null;

    private bool|Closure $authorizeCreate = true;

    private bool $calendarFromViews = true;

    private ?string $calendarName = null;

    /** @var array{start: string, end: string|null, title: string|null, description: string|null, location: string|null, tone: string|null, progress: string|null, all_day: bool, uid: string|null, updated_at: string|null}|null */
    private ?array $calendarMapping = null;

    /** @var list<string>|null */
    private ?array $allowedColumns = null;

    /**
     * @param  list<string>  $formats
     */
    private function __construct(array $formats)
    {
        $this->formats = self::normalizeFormats($formats);
        $hardMaxRows = ContainerConfig::int('tabula.feeds.hard_max_rows', 5000, min: 1);
        $this->maxRows = min(ContainerConfig::int('tabula.feeds.default_max_rows', 1000, min: 1), $hardMaxRows);
        $this->maxTtlDays = ContainerConfig::int('tabula.feeds.max_ttl_days', 365, min: 1);
        $this->defaultTtlDays = min(ContainerConfig::int('tabula.feeds.default_ttl_days', 90, min: 1), $this->maxTtlDays);
        $this->maxFeedsPerUser = ContainerConfig::int('tabula.feeds.max_feeds_per_user_per_table', 10, min: 1);
        $this->cacheTtlSeconds = ContainerConfig::int('tabula.feeds.default_cache_ttl_seconds', 300, min: 0);
    }

    /**
     * @param  list<string>  $formats
     */
    public static function make(array $formats = ['csv', 'json']): self
    {
        return new self($formats);
    }

    /**
     * @param  list<string>  $formats
     */
    public function formats(array $formats): self
    {
        $this->formats = self::normalizeFormats($formats);

        return $this;
    }

    public function defaultTtlDays(int $days): self
    {
        if ($days < 1) {
            throw new InvalidArgumentException('Feed defaultTtlDays() must be at least 1.');
        }

        $this->defaultTtlDays = min($days, $this->maxTtlDays);

        return $this;
    }

    public function maxTtlDays(int $days): self
    {
        if ($days < 1) {
            throw new InvalidArgumentException('Feed maxTtlDays() must be at least 1.');
        }

        $this->maxTtlDays = $days;
        $this->defaultTtlDays = min($this->defaultTtlDays, $days);

        return $this;
    }

    public function maxRows(int $rows): self
    {
        if ($rows < 1) {
            throw new InvalidArgumentException('Feed maxRows() must be at least 1.');
        }

        $hardMax = ContainerConfig::int('tabula.feeds.hard_max_rows', 5000, min: 1);
        $this->maxRows = min($rows, $hardMax);

        return $this;
    }

    public function maxFeedsPerUser(int $max): self
    {
        if ($max < 1) {
            throw new InvalidArgumentException('Feed maxFeedsPerUser() must be at least 1.');
        }

        $this->maxFeedsPerUser = $max;

        return $this;
    }

    public function cacheTtlSeconds(int $seconds): self
    {
        $this->cacheTtlSeconds = max(0, min($seconds, 86400));

        return $this;
    }

    public function store(?string $driver): self
    {
        $this->store = $driver !== null && trim($driver) !== '' ? trim($driver) : null;

        return $this;
    }

    public function authorizeCreate(bool|Closure $callback): self
    {
        $this->authorizeCreate = $callback;

        return $this;
    }

    public function calendar(
        string $startColumn,
        ?string $endColumn = null,
        ?string $titleColumn = null,
        ?string $descriptionColumn = null,
        ?string $locationColumn = null,
        bool $allDay = false,
        ?string $uidColumn = null,
        ?string $updatedAtColumn = null,
    ): self {
        if (trim($startColumn) === '') {
            throw new InvalidArgumentException('Feed calendar() startColumn cannot be empty.');
        }

        $this->calendarMapping = [
            'start' => $startColumn,
            'end' => $endColumn,
            'title' => $titleColumn,
            'description' => $descriptionColumn,
            'location' => $locationColumn,
            'tone' => null,
            'progress' => null,
            'all_day' => $allDay,
            'uid' => $uidColumn,
            'updated_at' => $updatedAtColumn,
        ];

        return $this;
    }

    public function calendarFromViews(bool $enabled = true): self
    {
        $this->calendarFromViews = $enabled;

        return $this;
    }

    public function calendarName(?string $name): self
    {
        $trimmed = $name !== null ? trim($name) : '';
        $this->calendarName = $trimmed === '' ? null : $trimmed;

        return $this;
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function allowedColumns(?array $columns): self
    {
        if ($columns === null) {
            $this->allowedColumns = null;

            return $this;
        }

        $normalized = [];
        foreach ($columns as $column) {
            $trimmed = trim($column);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        $this->allowedColumns = array_values(array_unique($normalized));

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getFormats(): array
    {
        return $this->formats;
    }

    public function supportsFormat(string $format): bool
    {
        return in_array(strtolower($format), $this->formats, true);
    }

    public function getDefaultTtlDays(): int
    {
        return $this->defaultTtlDays;
    }

    public function getMaxTtlDays(): int
    {
        return $this->maxTtlDays;
    }

    public function getMaxRows(): int
    {
        return $this->maxRows;
    }

    public function getMaxFeedsPerUser(): int
    {
        return $this->maxFeedsPerUser;
    }

    public function getCacheTtlSeconds(): int
    {
        return $this->cacheTtlSeconds;
    }

    public function getStore(): ?string
    {
        return $this->store;
    }

    public function getCalendarName(): ?string
    {
        return $this->calendarName;
    }

    /**
     * @return list<string>|null
     */
    public function getAllowedColumns(): ?array
    {
        return $this->allowedColumns;
    }

    public function isAuthorizedToCreate(Request $request): bool
    {
        if (is_bool($this->authorizeCreate)) {
            return $this->authorizeCreate;
        }

        return (bool) ($this->authorizeCreate)($request);
    }

    public function hasExplicitCalendarConfig(): bool
    {
        return $this->calendarMapping !== null;
    }

    public function usesCalendarFromViews(): bool
    {
        return $this->calendarFromViews;
    }

    /**
     * Resolve effective ICS column mapping from explicit calendar() config or CalendarView/GanttView getters.
     *
     * @return array{start: string, end: string|null, title: string|null, description: string|null, location: string|null, tone: string|null, progress: string|null, all_day: bool, uid: string|null, updated_at: string|null}|null
     */
    public function resolveCalendarMapping(?CalendarView $calendarView = null, ?GanttView $ganttView = null): ?array
    {
        if ($this->calendarMapping !== null) {
            return $this->calendarMapping;
        }

        if (! $this->calendarFromViews) {
            return null;
        }

        if ($calendarView !== null) {
            return [
                'start' => $calendarView->getDateColumn(),
                'end' => $calendarView->getEndDateColumn(),
                'title' => $calendarView->getTitleColumn(),
                'description' => null,
                'location' => null,
                'tone' => $calendarView->getToneColumn(),
                'progress' => null,
                'all_day' => false,
                'uid' => null,
                'updated_at' => null,
            ];
        }

        if ($ganttView !== null) {
            return [
                'start' => $ganttView->getStartDateColumn(),
                'end' => $ganttView->getEndDateColumn(),
                'title' => $ganttView->getTitleColumn(),
                'description' => $ganttView->getSubtitleColumn(),
                'location' => null,
                'tone' => $ganttView->getToneColumn(),
                'progress' => $ganttView->getProgressColumn(),
                'all_day' => false,
                'uid' => null,
                'updated_at' => null,
            ];
        }

        return null;
    }

    /**
     * @return array{
     *     enabled: true,
     *     formats: list<string>,
     *     can_create: bool,
     *     default_ttl_days: int,
     *     max_ttl_days: int,
     *     max_rows: int,
     *     has_calendar_source: bool,
     * }
     */
    public function toSchema(bool $canCreate, bool $hasCalendarSource): array
    {
        return [
            'enabled' => true,
            'formats' => $this->formats,
            'can_create' => $canCreate,
            'default_ttl_days' => $this->defaultTtlDays,
            'max_ttl_days' => $this->maxTtlDays,
            'max_rows' => $this->maxRows,
            'has_calendar_source' => $hasCalendarSource,
        ];
    }

    /**
     * @param  list<string>  $formats
     * @return list<string>
     */
    private static function normalizeFormats(array $formats): array
    {
        if ($formats === []) {
            throw new InvalidArgumentException('FeedConfig requires at least one format (ics, csv, or json).');
        }

        $normalized = [];
        foreach ($formats as $format) {
            $value = strtolower(trim($format));

            if (! in_array($value, self::FORMATS, true)) {
                throw new InvalidArgumentException("Invalid feed format [{$format}]. Expected ics, csv, or json.");
            }

            $normalized[] = $value;
        }

        return array_values(array_unique($normalized));
    }
}
