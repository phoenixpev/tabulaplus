<?php

declare(strict_types=1);

namespace Tabula;

use BackedEnum;
use Closure;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use ReflectionEnum;
use ReflectionNamedType;
use Tabula\Actions\SelectionConfig;
use Tabula\Ai\AiConfig;
use Tabula\Attachments\AttachmentConfig;
use Tabula\Columns\ColumnSet;
use Tabula\Comments\CommentsConfig;
use Tabula\Comparison\PeriodComparisonConfig;
use Tabula\Contracts\CustomFieldProvider;
use Tabula\Contracts\TablePlugin;
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\Enums\BroadcastMode;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\FilterLayout;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Enums\MobileLayout;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TabCountMode;
use Tabula\Enums\TableDensity;
use Tabula\Enums\TransportMode;
use Tabula\Feeds\FeedConfig;
use Tabula\Formatting\ConditionalFormattingConfig;
use Tabula\Formulas\FormulaColumnsConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\Fx\FxConfig;
use Tabula\History\ChangeHistoryConfig;
use Tabula\History\ChangeHistoryManager;
use Tabula\Plugins\CustomFieldsPlugin;
use Tabula\Plugins\FormulaColumnsPlugin;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Security\TableGuardrails;
use Tabula\Summaries\Summarizer;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\Views\Modes\TreeGridView;
use Throwable;

/**
 * Fluent per-table configuration populated from config('tabula.*') defaults.
 */
class TableConfig
{
    use Macroable;

    /** @var array<class-string<BackedEnum>, ?string> */
    private static array $enumBackingTypes = [];

    private string $rowKey = 'id';

    private string $rowKeyEncoder;

    private ?string $versionColumn = 'updated_at';

    private bool $explicitVersionColumn = false;

    private PaginationMode $paginationMode;

    private CountStrategy $countStrategy;

    private int $countCap;

    private int $countCacheTtl;

    private ?string $readConnection;

    private bool $forceWriteAfterMutation;

    /** @var list<int> */
    private array $perPageOptions;

    private int $defaultPerPage;

    private ?int $maxPerPage = null;

    private ?int $maxPage;

    private bool $clampOutOfRangePage;

    private bool $multiSort;

    private int $maxSortColumns;

    private bool $columnVisibility = true;

    private bool $columnOrdering = true;

    private bool $columnPinning = true;

    private bool $columnResizing;

    private TableDensity $defaultDensity;

    private bool $densityToggle = true;

    private bool $wrapToggle = true;

    private bool $keyboardNavigation;

    private TabCountMode $tabCountsMode;

    private bool $rowSelection = false;

    private bool $explicitRowSelection = false;

    private bool $selectAllMatching = true;

    private ?SelectionConfig $selectionConfig = null;

    /** @var array<string, list<Summarizer>> */
    private array $selectionSummaries = [];

    private bool $highlightSearch = true;

    private string $theme;

    private string|Closure $timezone;

    private string $fallbackTimezone;

    private bool $savedViews;

    private bool $sharedViews;

    private ?string $urlParamPrefix = null;

    private bool $explicitUrlParamPrefix = false;

    private TransportMode $transport;

    private string $preferenceDriver;

    private string $stateDriver;

    private ?string $routeNamePrefix = null;

    private ?string $inertiaPropName = null;

    private bool|string $encryptInertiaHistory;

    private bool $strictApiValidation;

    private bool $includeCursorTotal = false;

    private bool $debug;

    private FilterLayout $filterLayout = FilterLayout::Toolbar;

    private bool $shareableSnapshots = false;

    private int $shareableSnapshotTtlDays;

    /** @var (Closure(Request): bool)|null */
    private ?Closure $shareableSnapshotAuthorize = null;

    private ?FrozenSnapshotConfig $frozenSnapshotConfig = null;

    private ?Closure $manageLockedViews = null;

    /** @var list<TablePlugin> */
    private array $plugins = [];

    /** @var list<ColumnSet> */
    private array $columnSets = [];

    private MobileLayout $mobileLayoutMode = MobileLayout::Scroll;

    private string $mobileBreakpoint = 'md';

    private bool $printable = false;

    private ?string $printTitle = null;

    private bool $printLandscape = false;

    private ?int $pollSeconds = null;

    private bool $pausePollWhenHidden = true;

    /** @var list<string> */
    private array $pollInclude = [];

    private bool $autoLoadOnScroll = false;

    private bool $topScrollbar;

    private ?string $maxHeight;

    private bool $virtualized = false;

    private int $virtualChunkSize = 200;

    private ?int $virtualRowHeight = null;

    private bool $rowUrlExternal = false;

    private bool $allowGuestMutations = false;

    private ?TableGuardrails $guardrails = null;

    private bool $usePolicy = false;

    private ?string $policyClass = null;

    private bool $batchCellEditing = false;

    private bool $explicitBatchCellEditing = false;

    private bool $batchCellEditingTransactional = true;

    private int $maxChangesPerBatch = 200;

    private bool $rowPinning = false;

    private ?Closure $pinRowWhen = null;

    private string $pinRowPosition = 'top';

    private bool $commandPalette = false;

    private bool $contextMenu = false;

    private bool $lockOnEdit = false;

    private int $lockTtlSeconds = 60;

    private int $lockHeartbeatSeconds = 20;

    private bool $blockOtherEditors = false;

    private string|Closure|null $broadcastChannel = null;

    /** @var list<string> */
    private array $broadcastEvents = [];

    private BroadcastMode $broadcastMode = BroadcastMode::Banner;

    private ?string $reorderColumn = null;

    private ?Closure $reorderAuthorize = null;

    private ?Closure $reorderSaveUsing = null;

    protected ?PeriodComparisonConfig $periodComparison = null;

    private bool $reorderAllowWhileFiltered = false;

    private bool $clipboardCopy = false;

    private bool $publicEmbed = false;

    private int $embedDefaultTtlMinutes = 60;

    private bool $embedStripSensitiveColumns = true;

    private ?Closure $embedAuthorizeSnapshot = null;

    private bool $cacheEnabled = false;

    private int $cacheTtlSeconds = 60;

    /** @var list<string> */
    private array $cacheTags = [];

    private bool $cacheVaryByUser = true;

    private ?string $cacheStore = null;

    private bool $rowActionsMenu = false;

    private ?string $rowActionsMenuLabel = null;

    private string $rowActionsMenuTriggerStyle = 'ellipsis';

    private ?TreeGridView $treeView = null;

    private string $urlHistoryMode;

    private bool $conditionalFormatting = false;

    private int $formattingMaxRules = 20;

    private int $formattingMaxConditionDepth = 2;

    private int $formattingMaxPredicatesPerRule = 10;

    private int $formattingMaxInValues = 50;

    private FormattingPrecedence $formattingPrecedence = FormattingPrecedence::PhpWins;

    private FormattingMergeStrategy $formattingMergeStrategy = FormattingMergeStrategy::FirstMatch;

    private bool $formattingAllowRowScope = true;

    private bool $formattingAllowCellScope = true;

    private bool $formattingAllowColumnComparison = true;

    private bool $formattingAllowCuratedPalette = true;

    private bool $formattingAllowExportStyling = false;

    private bool|Closure $formattingAuthorize = true;

    private ?AiConfig $aiConfig = null;

    private ?ChangeHistoryConfig $changeHistory = null;

    private ?AttachmentConfig $attachmentConfig = null;

    private bool $rowComparison = false;

    private int $compareMinRows = 2;

    private int $compareMaxRows = 4;

    /** @var list<string>|null */
    private ?array $compareColumns = null;

    private bool $compareHighlightDifferencesOnly = false;

    private ?CommentsConfig $commentsConfig = null;

    private int $maxGroupLevels;

    private ?FxConfig $fxConfig = null;

    private ?FeedConfig $feedConfig = null;

    private ?PartnerPortalConfig $partnerPortalConfig = null;

    private bool $rangeSelection = false;

    private bool $fillHandle = false;

    private bool $multiCellPaste = false;

    private bool $findAndReplace = false;

    private bool $findReplaceEdit = false;

    public function __construct()
    {
        $config = ContainerConfig::config();

        $this->rowKeyEncoder = $this->configString($config, 'tabula.security.row_key_encoder', 'encrypted');
        $this->paginationMode = $this->configEnum($config, 'tabula.defaults.pagination_mode', PaginationMode::class, PaginationMode::Offset);
        $this->countStrategy = $this->configEnum($config, 'tabula.defaults.count_strategy', CountStrategy::class, CountStrategy::Exact);
        $this->countCap = $this->configInt($config, 'tabula.defaults.count_cap', 10000);
        $this->countCacheTtl = $this->configInt($config, 'tabula.defaults.count_cache_ttl', 60);
        $this->readConnection = $this->configNullableString($config, 'tabula.defaults.read_connection');
        $this->forceWriteAfterMutation = $this->configBool($config, 'tabula.defaults.force_write_after_mutation', true);
        $this->perPageOptions = $this->configIntList($config, 'tabula.defaults.per_page_options', [10, 25, 50]);
        $this->defaultPerPage = $this->configInt($config, 'tabula.defaults.per_page', 10);
        $this->maxPage = $this->configNullablePositiveInt($config, 'tabula.defaults.max_page');
        $this->clampOutOfRangePage = $this->configBool($config, 'tabula.defaults.clamp_out_of_range_page', false);
        $this->multiSort = $this->configBool($config, 'tabula.defaults.multi_sort', false);
        $this->maxSortColumns = $this->configInt($config, 'tabula.defaults.max_sort_columns', 3);
        $this->columnResizing = $this->configBool($config, 'tabula.defaults.column_resizing', true);
        $this->defaultDensity = $this->configEnum($config, 'tabula.defaults.density', TableDensity::class, TableDensity::Comfortable);
        $this->keyboardNavigation = $this->configBool($config, 'tabula.defaults.keyboard_navigation', false);
        $this->tabCountsMode = $this->configEnum($config, 'tabula.defaults.tab_counts', TabCountMode::class, TabCountMode::Auto);
        $this->theme = $this->configString($config, 'tabula.theme', 'default');
        $this->fallbackTimezone = $this->configString($config, 'app.timezone', 'UTC');
        $this->timezone = $this->resolveInitialTimezone($config);
        $this->savedViews = $this->configBool($config, 'tabula.preferences.allow_saved_views', true);
        $this->sharedViews = $this->configBool($config, 'tabula.preferences.allow_shared_views', false);
        $this->transport = $this->configEnum($config, 'tabula.transport', TransportMode::class, TransportMode::TanStackQuery);
        $this->preferenceDriver = $this->configString($config, 'tabula.preferences.driver', 'client');
        $this->stateDriver = $this->configString($config, 'tabula.state.driver', 'url');
        $this->encryptInertiaHistory = $this->configBoolOrString($config, 'tabula.security.encrypt_inertia_history', 'auto');
        $this->strictApiValidation = $this->configBool($config, 'tabula.defaults.strict_api_validation', true);
        $this->debug = $this->configBool($config, 'tabula.debug', false);
        $this->shareableSnapshotTtlDays = max(1, $this->configInt($config, 'tabula.snapshots.default_ttl_days', 30));
        $historyMode = strtolower(trim($this->configString($config, 'tabula.defaults.url_history_mode', 'replace')));
        $this->urlHistoryMode = in_array($historyMode, ['replace', 'push'], true) ? $historyMode : 'replace';
        $this->topScrollbar = $this->configBool($config, 'tabula.defaults.top_scrollbar', false);
        $this->maxHeight = $this->configNullableCssLength($config, 'tabula.defaults.max_height');
        $this->virtualized = $this->configBool($config, 'tabula.defaults.virtualize', false);
        $this->virtualChunkSize = max(50, min(1000, $this->configInt($config, 'tabula.defaults.virtual_chunk_size', 200)));
        $this->virtualRowHeight = $this->configNullablePositiveInt($config, 'tabula.defaults.virtual_row_height');
        $this->conditionalFormatting = $this->configBool($config, 'tabula.formatting.enabled', false);
        $this->formattingMaxRules = max(1, min(ConditionalFormattingConfig::MAX_RULES_CEILING, $this->configInt($config, 'tabula.formatting.max_rules_per_view', 20)));
        $this->formattingMaxConditionDepth = max(1, min(ConditionalFormattingConfig::MAX_DEPTH_CEILING, $this->configInt($config, 'tabula.formatting.max_condition_depth', 2)));
        $this->formattingMaxPredicatesPerRule = max(1, min(ConditionalFormattingConfig::MAX_PREDICATES_CEILING, $this->configInt($config, 'tabula.formatting.max_predicates_per_rule', 10)));
        $this->formattingMaxInValues = max(1, min(ConditionalFormattingConfig::MAX_IN_VALUES_CEILING, $this->configInt($config, 'tabula.formatting.max_in_values', 50)));

        if ($this->virtualized) {
            $this->paginationMode = PaginationMode::None;
        }

        $configuredMaxCompare = $this->configInt($config, 'tabula.ai.max_compare_rows', 4);
        $this->compareMaxRows = max($this->compareMinRows, min(AiConfig::HARD_MAX_COMPARE_ROWS, $configuredMaxCompare));

        $hardMaxGroupLevels = max(1, $this->configInt($config, 'tabula.grouping.hard_max_levels', 5));
        $this->maxGroupLevels = max(1, min($hardMaxGroupLevels, $this->configInt($config, 'tabula.grouping.max_levels', 3)));
    }

    public static function make(): self
    {
        return new self;
    }

    public function rowKey(string $column): self
    {
        $this->rowKey = $column;

        return $this;
    }

    public function getRowKey(): string
    {
        return $this->rowKey;
    }

    public function rowKeyEncoder(string $driver): self
    {
        $this->rowKeyEncoder = $driver;

        return $this;
    }

    public function getRowKeyEncoder(): string
    {
        return $this->rowKeyEncoder;
    }

    public function versionColumn(?string $column): self
    {
        $this->versionColumn = $column;
        $this->explicitVersionColumn = true;

        return $this;
    }

    public function getVersionColumn(): ?string
    {
        return $this->versionColumn;
    }

    public function hasExplicitVersionColumn(): bool
    {
        return $this->explicitVersionColumn;
    }

    public function paginationMode(PaginationMode $mode): self
    {
        $this->paginationMode = $mode;

        if ($mode !== PaginationMode::None) {
            $this->virtualized = false;
        }

        return $this;
    }

    public function withoutPagination(): self
    {
        return $this->paginationMode(PaginationMode::None);
    }

    public function getPaginationMode(): PaginationMode
    {
        return $this->paginationMode;
    }

    public function virtualize(bool $enabled = true, int $chunkSize = 200, ?int $rowHeight = null): self
    {
        if ($rowHeight !== null && $rowHeight <= 0) {
            throw new InvalidArgumentException('Table virtualize rowHeight must be greater than zero.');
        }

        $this->virtualized = $enabled;
        $this->virtualChunkSize = max(50, min(1000, $chunkSize));
        $this->virtualRowHeight = $rowHeight;

        if ($enabled) {
            $this->paginationMode = PaginationMode::None;
        }

        return $this;
    }

    public function isVirtualized(): bool
    {
        return $this->virtualized && $this->paginationMode === PaginationMode::None;
    }

    public function getVirtualChunkSize(): int
    {
        return $this->virtualChunkSize;
    }

    public function getVirtualRowHeight(): ?int
    {
        return $this->virtualRowHeight;
    }

    public function countStrategy(CountStrategy $strategy, ?int $cap = null, ?int $cacheTtl = null): self
    {
        $this->countStrategy = $strategy;

        if ($cap !== null) {
            $this->countCap = $cap;
        }

        if ($cacheTtl !== null) {
            $this->countCacheTtl = $cacheTtl;
        }

        return $this;
    }

    public function getCountStrategy(): CountStrategy
    {
        return $this->countStrategy;
    }

    public function countCap(int $cap): self
    {
        $this->countCap = $cap;

        return $this;
    }

    public function getCountCap(): int
    {
        return $this->countCap;
    }

    public function countCacheTtl(int $seconds): self
    {
        $this->countCacheTtl = $seconds;

        return $this;
    }

    public function getCountCacheTtl(): int
    {
        return $this->countCacheTtl;
    }

    public function connection(?string $readConnection, bool $forceWriteAfterMutation = true): self
    {
        $this->readConnection = $readConnection;
        $this->forceWriteAfterMutation = $forceWriteAfterMutation;

        return $this;
    }

    public function getReadConnection(): ?string
    {
        return $this->readConnection;
    }

    public function shouldForceWriteAfterMutation(): bool
    {
        return $this->forceWriteAfterMutation;
    }

    /**
     * @param  list<int>  $options
     */
    public function perPageOptions(array $options): self
    {
        $this->perPageOptions = array_values(array_map('intval', $options));

        return $this;
    }

    /**
     * @return list<int>
     */
    public function getPerPageOptions(): array
    {
        return $this->perPageOptions;
    }

    public function defaultPerPage(int $perPage): self
    {
        $this->defaultPerPage = $perPage;

        return $this;
    }

    public function getDefaultPerPage(): int
    {
        return $this->defaultPerPage;
    }

    public function maxPerPage(?int $maxPerPage): self
    {
        $this->maxPerPage = $maxPerPage !== null ? max(1, $maxPerPage) : null;

        return $this;
    }

    public function getMaxPerPage(): int
    {
        if ($this->maxPerPage !== null) {
            return $this->maxPerPage;
        }

        if ($this->perPageOptions !== []) {
            return max(1, max($this->perPageOptions), $this->defaultPerPage);
        }

        return max(1, $this->defaultPerPage);
    }

    public function maxPage(?int $maxPage): self
    {
        $this->maxPage = $maxPage !== null ? max(1, $maxPage) : null;

        return $this;
    }

    public function getMaxPage(): ?int
    {
        return $this->maxPage;
    }

    public function clampOutOfRangePage(bool $enabled = true): self
    {
        $this->clampOutOfRangePage = $enabled;

        return $this;
    }

    public function shouldClampOutOfRangePage(): bool
    {
        return $this->clampOutOfRangePage;
    }

    public function allowMultiSort(bool $enabled = true, int $maxColumns = 3): self
    {
        $this->multiSort = $enabled;
        $this->maxSortColumns = $maxColumns;

        return $this;
    }

    public function allowsMultiSort(): bool
    {
        return $this->multiSort;
    }

    public function getMaxSortColumns(): int
    {
        return $this->maxSortColumns;
    }

    public function allowColumnVisibility(bool $enabled = true): self
    {
        $this->columnVisibility = $enabled;

        return $this;
    }

    public function allowsColumnVisibility(): bool
    {
        return $this->columnVisibility;
    }

    public function allowColumnOrdering(bool $enabled = true): self
    {
        $this->columnOrdering = $enabled;

        return $this;
    }

    public function allowsColumnOrdering(): bool
    {
        return $this->columnOrdering;
    }

    public function allowColumnPinning(bool $enabled = true): self
    {
        $this->columnPinning = $enabled;

        return $this;
    }

    public function allowsColumnPinning(): bool
    {
        return $this->columnPinning;
    }

    public function allowColumnResizing(bool $enabled = true): self
    {
        $this->columnResizing = $enabled;

        return $this;
    }

    public function allowsColumnResizing(): bool
    {
        return $this->columnResizing;
    }

    public function defaultDensity(TableDensity $density): self
    {
        $this->defaultDensity = $density;

        return $this;
    }

    public function getDefaultDensity(): TableDensity
    {
        return $this->defaultDensity;
    }

    public function allowDensityToggle(bool $enabled = true): self
    {
        $this->densityToggle = $enabled;

        return $this;
    }

    public function allowsDensityToggle(): bool
    {
        return $this->densityToggle;
    }

    public function allowWrapToggle(bool $enabled = true): self
    {
        $this->wrapToggle = $enabled;

        return $this;
    }

    public function allowsWrapToggle(): bool
    {
        return $this->wrapToggle;
    }

    public function keyboardNavigation(bool $enabled = true): self
    {
        $this->keyboardNavigation = $enabled;

        return $this;
    }

    public function allowsKeyboardNavigation(): bool
    {
        return $this->keyboardNavigation;
    }

    public function tabCounts(TabCountMode $mode): self
    {
        $this->tabCountsMode = $mode;

        return $this;
    }

    public function getTabCountsMode(): TabCountMode
    {
        return $this->tabCountsMode;
    }

    public function allowRowSelection(bool $enabled = true, bool $allowSelectAllMatching = true): self
    {
        $this->rowSelection = $enabled;
        $this->explicitRowSelection = true;
        $this->selectAllMatching = $allowSelectAllMatching;

        return $this;
    }

    public function allowsRowSelection(): bool
    {
        return $this->rowSelection;
    }

    public function hasExplicitRowSelection(): bool
    {
        return $this->explicitRowSelection;
    }

    public function allowsSelectAllMatching(): bool
    {
        return $this->selectAllMatching;
    }

    public function selection(Closure $configure): self
    {
        $selection = $this->selectionConfig ?? SelectionConfig::make();
        $configure($selection);
        $this->selectionConfig = $selection;

        if (! $this->explicitRowSelection) {
            $this->rowSelection = true;
        }

        if ($selection->getAllowSelectAllMatching() !== null) {
            $this->selectAllMatching = $selection->getAllowSelectAllMatching();
        }

        return $this;
    }

    public function getSelectionConfig(): ?SelectionConfig
    {
        return $this->selectionConfig;
    }

    /**
     * @param  array<string, Summarizer|list<Summarizer>>  $summaries
     */
    public function selectionSummaries(array $summaries): self
    {
        $normalized = [];

        foreach ($summaries as $column => $entry) {
            $items = is_array($entry) ? $entry : [$entry];
            $normalized[(string) $column] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => $item instanceof Summarizer,
            ));
        }

        $this->selectionSummaries = $normalized;

        return $this;
    }

    /**
     * @return array<string, list<Summarizer>>
     */
    public function getSelectionSummaries(): array
    {
        return $this->selectionSummaries;
    }

    public function highlightSearch(bool $enabled = true): self
    {
        $this->highlightSearch = $enabled;

        return $this;
    }

    public function highlightsSearch(): bool
    {
        return $this->highlightSearch;
    }

    public function theme(string|BackedEnum $theme): self
    {
        $this->theme = ScalarNormalizer::toString($theme);

        return $this;
    }

    public function getTheme(): string
    {
        return $this->theme;
    }

    public function timezone(string|Closure $timezone): self
    {
        $this->timezone = $timezone;

        return $this;
    }

    public function getTimezone(): string|Closure
    {
        return $this->timezone;
    }

    public function resolveTimezone(?Request $request = null): string
    {
        if ($this->timezone instanceof Closure) {
            $resolved = ($this->timezone)($request);

            return is_string($resolved) && $resolved !== '' ? $resolved : $this->fallbackTimezone;
        }

        if ($this->isInvokableOrBound($this->timezone)) {
            return $this->invokeTimezoneResolver($this->timezone, $request) ?? $this->fallbackTimezone;
        }

        return $this->timezone !== '' ? $this->timezone : $this->fallbackTimezone;
    }

    public function allowSavedViews(bool $enabled = true, bool $allowShared = false): self
    {
        $this->savedViews = $enabled;
        $this->sharedViews = $allowShared;

        return $this;
    }

    public function allowsSavedViews(): bool
    {
        return $this->savedViews;
    }

    public function allowsSharedViews(): bool
    {
        return $this->sharedViews;
    }

    public function urlParamPrefix(?string $prefix): self
    {
        $this->urlParamPrefix = $prefix;
        $this->explicitUrlParamPrefix = true;

        return $this;
    }

    public function getUrlParamPrefix(): ?string
    {
        return $this->urlParamPrefix;
    }

    public function hasExplicitUrlParamPrefix(): bool
    {
        return $this->explicitUrlParamPrefix;
    }

    public function urlHistoryMode(string $mode): self
    {
        $normalized = strtolower(trim($mode));

        if (! in_array($normalized, ['replace', 'push'], true)) {
            throw new InvalidArgumentException("Invalid urlHistoryMode [{$mode}]. Expected 'replace' or 'push'.");
        }

        $this->urlHistoryMode = $normalized;

        return $this;
    }

    public function paginateAsPages(bool $enabled = true): self
    {
        $this->urlHistoryMode = $enabled ? 'push' : 'replace';

        return $this;
    }

    public function getUrlHistoryMode(): string
    {
        return $this->urlHistoryMode;
    }

    public function paginatesAsPages(): bool
    {
        return $this->urlHistoryMode === 'push';
    }

    public function rowActionsMenu(
        bool $asDropdown = true,
        ?string $label = null,
        string $triggerStyle = 'ellipsis',
    ): self {
        $normalized = strtolower(trim($triggerStyle));

        if (! in_array($normalized, ['ellipsis', 'button'], true)) {
            throw new InvalidArgumentException("Invalid rowActionsMenu triggerStyle [{$triggerStyle}]. Expected 'ellipsis' or 'button'.");
        }

        $this->rowActionsMenu = $asDropdown;
        $this->rowActionsMenuLabel = $label;
        $this->rowActionsMenuTriggerStyle = $normalized;

        return $this;
    }

    public function usesRowActionsMenu(): bool
    {
        return $this->rowActionsMenu;
    }

    public function getRowActionsMenuLabel(): ?string
    {
        return $this->rowActionsMenuLabel;
    }

    public function getRowActionsMenuTriggerStyle(): string
    {
        return $this->rowActionsMenuTriggerStyle;
    }

    public function transport(TransportMode $mode): self
    {
        $this->transport = $mode;

        return $this;
    }

    public function getTransport(): TransportMode
    {
        return $this->transport;
    }

    public function preferenceDriver(string $driver): self
    {
        $this->preferenceDriver = $driver;

        return $this;
    }

    public function getPreferenceDriver(): string
    {
        return $this->preferenceDriver;
    }

    public function stateDriver(string $driver): self
    {
        $this->stateDriver = $driver;

        return $this;
    }

    public function getStateDriver(): string
    {
        return $this->stateDriver;
    }

    public function routeNamePrefix(?string $prefix): self
    {
        $this->routeNamePrefix = $prefix;

        return $this;
    }

    public function getRouteNamePrefix(): ?string
    {
        return $this->routeNamePrefix;
    }

    public function inertiaPropName(?string $prop): self
    {
        $this->inertiaPropName = $prop;

        return $this;
    }

    public function getInertiaPropName(): ?string
    {
        return $this->inertiaPropName;
    }

    public function encryptInertiaHistory(bool|string $enabled = true): self
    {
        $this->encryptInertiaHistory = $enabled;

        return $this;
    }

    public function getEncryptInertiaHistory(): bool|string
    {
        return $this->encryptInertiaHistory;
    }

    public function strictApiValidation(bool $enabled = true): self
    {
        $this->strictApiValidation = $enabled;

        return $this;
    }

    public function usesStrictApiValidation(): bool
    {
        return $this->strictApiValidation;
    }

    public function includeCursorTotal(bool $enabled = true): self
    {
        $this->includeCursorTotal = $enabled;

        return $this;
    }

    public function shouldIncludeCursorTotal(): bool
    {
        return $this->includeCursorTotal;
    }

    public function debug(bool $enabled = true): self
    {
        $this->debug = $enabled;

        return $this;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    public function filterLayout(FilterLayout $layout): self
    {
        $this->filterLayout = $layout;

        return $this;
    }

    public function getFilterLayout(): FilterLayout
    {
        return $this->filterLayout;
    }

    /**
     * @param  (Closure(Request): bool)|null  $authorize
     */
    public function shareableSnapshots(
        bool $enabled = true,
        int $ttlDays = 30,
        ?Closure $authorize = null,
    ): self {
        $this->shareableSnapshots = $enabled;
        $this->shareableSnapshotTtlDays = max(1, $ttlDays);
        $this->shareableSnapshotAuthorize = $authorize;

        return $this;
    }

    public function allowsShareableSnapshots(): bool
    {
        return $this->shareableSnapshots;
    }

    public function getShareableSnapshotTtlDays(): int
    {
        return $this->shareableSnapshotTtlDays;
    }

    /**
     * @return (Closure(Request): bool)|null
     */
    public function getShareableSnapshotAuthorize(): ?Closure
    {
        return $this->shareableSnapshotAuthorize;
    }

    public function frozenSnapshots(FrozenSnapshotConfig|bool $config = true): self
    {
        if ($config === false) {
            $this->frozenSnapshotConfig = null;

            return $this;
        }

        $this->frozenSnapshotConfig = $config === true
            ? FrozenSnapshotConfig::make()
            : $config;

        return $this;
    }

    public function getFrozenSnapshotConfig(): ?FrozenSnapshotConfig
    {
        return $this->frozenSnapshotConfig;
    }

    public function allowsFrozenSnapshots(): bool
    {
        return $this->frozenSnapshotConfig !== null && $this->frozenSnapshotConfig->isEnabled();
    }

    public function manageLockedViews(Closure $authorize): self
    {
        $this->manageLockedViews = $authorize;

        return $this;
    }

    public function canManageLockedViews(Request $request): bool
    {
        if ($this->manageLockedViews === null) {
            return false;
        }

        return (bool) ($this->manageLockedViews)($request);
    }

    public function use(TablePlugin ...$plugins): self
    {
        foreach ($plugins as $plugin) {
            $this->plugins[] = $plugin;
        }

        return $this;
    }

    public function plugin(TablePlugin ...$plugins): self
    {
        return $this->use(...$plugins);
    }

    /**
     * @param  class-string<CustomFieldProvider>|CustomFieldProvider  $provider
     */
    public function customFields(string|CustomFieldProvider $provider, ?Closure $configure = null): self
    {
        $config = CustomFieldsConfig::make()->provider($provider);

        if ($configure !== null) {
            $configure($config);
        }

        return $this->use(new CustomFieldsPlugin(null, $config));
    }

    public function formulaColumns(?Closure $configure = null): self
    {
        $config = FormulaColumnsConfig::make();

        if ($configure !== null) {
            $configure($config);
        }

        return $this->use(new FormulaColumnsPlugin($config));
    }

    /**
     * @return list<TablePlugin>
     */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /**
     * @param  list<ColumnSet>  $sets
     */
    public function columnSets(array $sets): self
    {
        $this->columnSets = array_values(array_filter(
            $sets,
            static fn (mixed $set): bool => $set instanceof ColumnSet,
        ));

        return $this;
    }

    /**
     * @return list<ColumnSet>
     */
    public function getColumnSets(): array
    {
        return $this->columnSets;
    }

    public function mobileLayout(MobileLayout $mode, string $breakpoint = 'md'): self
    {
        $this->mobileLayoutMode = $mode;
        $this->mobileBreakpoint = $breakpoint !== '' ? $breakpoint : 'md';

        return $this;
    }

    public function getMobileLayoutMode(): MobileLayout
    {
        return $this->mobileLayoutMode;
    }

    public function getMobileBreakpoint(): string
    {
        return $this->mobileBreakpoint;
    }

    public function printable(bool $enabled = true, ?string $title = null, bool $landscape = false): self
    {
        $this->printable = $enabled;
        $this->printTitle = $title;
        $this->printLandscape = $landscape;

        return $this;
    }

    public function isPrintable(): bool
    {
        return $this->printable;
    }

    public function getPrintTitle(): ?string
    {
        return $this->printTitle;
    }

    public function isPrintLandscape(): bool
    {
        return $this->printLandscape;
    }

    /**
     * @param  list<string>  $include
     */
    public function poll(int $seconds, bool $pauseWhenHidden = true, array $include = []): self
    {
        $this->pollSeconds = $seconds > 0 ? $seconds : null;
        $this->pausePollWhenHidden = $pauseWhenHidden;
        $this->pollInclude = array_values(array_map('strval', $include));

        return $this;
    }

    public function getPollIntervalMs(): ?int
    {
        return $this->pollSeconds !== null ? $this->pollSeconds * 1000 : null;
    }

    public function shouldPausePollWhenHidden(): bool
    {
        return $this->pausePollWhenHidden;
    }

    /**
     * @return list<string>
     */
    public function getPollInclude(): array
    {
        return $this->pollInclude;
    }

    public function autoLoadOnScroll(bool $enabled = true): self
    {
        $this->autoLoadOnScroll = $enabled;

        return $this;
    }

    public function shouldAutoLoadOnScroll(): bool
    {
        return $this->autoLoadOnScroll;
    }

    public function topScrollbar(bool $enabled = true): self
    {
        $this->topScrollbar = $enabled;

        return $this;
    }

    public function hasTopScrollbar(): bool
    {
        return $this->topScrollbar;
    }

    public function maxHeight(string|int|null $height): self
    {
        $this->maxHeight = $this->normalizeMaxHeight($height);

        return $this;
    }

    public function getMaxHeight(): ?string
    {
        return $this->maxHeight;
    }

    public function rowUrlExternal(bool $external = true): self
    {
        $this->rowUrlExternal = $external;

        return $this;
    }

    public function isRowUrlExternal(): bool
    {
        return $this->rowUrlExternal;
    }

    public function allowGuestMutations(bool $allow = true): self
    {
        $this->allowGuestMutations = $allow;

        return $this;
    }

    public function allowsGuestMutations(): bool
    {
        return $this->allowGuestMutations;
    }

    public function guardrails(Closure $configure): self
    {
        $guardrails = $this->guardrails ?? TableGuardrails::make();
        $configure($guardrails);
        $this->guardrails = $guardrails;

        return $this;
    }

    public function getGuardrails(): ?TableGuardrails
    {
        return $this->guardrails;
    }

    public function resolveGuardrails(): TableGuardrails
    {
        return $this->guardrails ?? TableGuardrails::make();
    }

    public function usePolicy(?string $policyClass = null): self
    {
        $this->usePolicy = true;
        $this->policyClass = $policyClass;

        return $this;
    }

    public function usesPolicy(): bool
    {
        return $this->usePolicy;
    }

    public function getPolicyClass(): ?string
    {
        return $this->policyClass;
    }

    public function allowBatchCellEditing(
        bool $enabled = true,
        bool $transactional = true,
        int $maxChangesPerBatch = 200,
    ): self {
        $this->batchCellEditing = $enabled;
        $this->explicitBatchCellEditing = true;
        $this->batchCellEditingTransactional = $transactional;
        $this->maxChangesPerBatch = max(1, $maxChangesPerBatch);

        return $this;
    }

    public function allowsBatchCellEditing(): bool
    {
        return $this->batchCellEditing;
    }

    public function hasExplicitBatchCellEditing(): bool
    {
        return $this->explicitBatchCellEditing;
    }

    public function isBatchCellEditingTransactional(): bool
    {
        return $this->batchCellEditingTransactional;
    }

    public function getMaxChangesPerBatch(): int
    {
        return $this->maxChangesPerBatch;
    }

    public function allowRowPinning(bool $enabled = true): self
    {
        $this->rowPinning = $enabled;

        return $this;
    }

    public function pinRowWhen(Closure $predicate, string $position = 'top'): self
    {
        $this->rowPinning = true;
        $this->pinRowWhen = $predicate;
        $this->pinRowPosition = strtolower($position) === 'bottom' ? 'bottom' : 'top';

        return $this;
    }

    public function allowsRowPinning(): bool
    {
        return $this->rowPinning || $this->pinRowWhen !== null;
    }

    public function resolveRowPin(mixed $row, Request $request): ?string
    {
        if (! $this->allowsRowPinning() || $this->pinRowWhen === null) {
            return null;
        }

        $result = ($this->pinRowWhen)($row, $request);

        if ($result === 'top' || $result === 'bottom') {
            return $result;
        }

        return $result === true ? $this->pinRowPosition : null;
    }

    public function commandPalette(bool $enabled = true): self
    {
        $this->commandPalette = $enabled;

        return $this;
    }

    public function allowsCommandPalette(): bool
    {
        return $this->commandPalette;
    }

    public function contextMenu(bool $enabled = true): self
    {
        $this->contextMenu = $enabled;

        return $this;
    }

    public function allowsContextMenu(): bool
    {
        return $this->contextMenu;
    }

    public function lockOnEdit(
        int $ttlSeconds = 60,
        int $heartbeatSeconds = 20,
        bool $blockOtherEditors = false,
        bool $enabled = true,
    ): self {
        $this->lockOnEdit = $enabled;
        $this->lockTtlSeconds = max(5, $ttlSeconds);
        $this->lockHeartbeatSeconds = max(2, $heartbeatSeconds);
        $this->blockOtherEditors = $blockOtherEditors;

        return $this;
    }

    public function usesLockOnEdit(): bool
    {
        return $this->lockOnEdit;
    }

    public function getLockTtlSeconds(): int
    {
        return $this->lockTtlSeconds;
    }

    public function getLockHeartbeatSeconds(): int
    {
        return $this->lockHeartbeatSeconds;
    }

    public function shouldBlockOtherEditors(): bool
    {
        return $this->blockOtherEditors;
    }

    /**
     * @param  string|Closure(Request): (?string)  $channel
     * @param  list<string>  $events
     */
    public function listen(
        string|Closure $channel,
        array $events = [],
        BroadcastMode $mode = BroadcastMode::Banner,
    ): self {
        $this->broadcastChannel = $channel;
        $this->broadcastEvents = array_values(array_map('strval', $events));
        $this->broadcastMode = $mode;

        return $this;
    }

    /**
     * @return array{channel: string, events: list<string>, mode: string}|null
     */
    public function getBroadcastConfig(Request $request): ?array
    {
        if ($this->broadcastChannel === null) {
            return null;
        }

        $resolvedChannel = $this->broadcastChannel instanceof Closure
            ? ($this->broadcastChannel)($request)
            : $this->broadcastChannel;

        if (! is_string($resolvedChannel) || trim($resolvedChannel) === '') {
            return null;
        }

        return [
            'channel' => trim($resolvedChannel),
            'events' => $this->broadcastEvents,
            'mode' => $this->broadcastMode->value,
        ];
    }

    public function reorderable(
        string $column = 'sort_order',
        ?Closure $authorize = null,
        ?Closure $saveUsing = null,
        bool $allowWhileFiltered = false,
    ): self {
        $this->reorderColumn = $column !== '' ? $column : 'sort_order';
        $this->reorderAuthorize = $authorize;
        $this->reorderSaveUsing = $saveUsing;
        $this->reorderAllowWhileFiltered = $allowWhileFiltered;

        return $this;
    }

    public function isReorderable(): bool
    {
        return $this->reorderColumn !== null;
    }

    public function getReorderColumn(): ?string
    {
        return $this->reorderColumn;
    }

    public function getReorderAuthorize(): ?Closure
    {
        return $this->reorderAuthorize;
    }

    public function hasExplicitReorderAuthorize(): bool
    {
        return $this->reorderAuthorize !== null;
    }

    public function getReorderSaveUsing(): ?Closure
    {
        return $this->reorderSaveUsing;
    }

    public function allowsReorderWhileFiltered(): bool
    {
        return $this->reorderAllowWhileFiltered;
    }

    public function allowClipboardCopy(bool $enabled = true): self
    {
        $this->clipboardCopy = $enabled;

        return $this;
    }

    public function allowsClipboardCopy(): bool
    {
        return $this->clipboardCopy;
    }

    public function publicEmbed(
        bool $enabled = true,
        int $defaultTtlMinutes = 60,
        bool $stripSensitiveColumns = true,
        ?Closure $authorizeSnapshot = null,
    ): self {
        $this->publicEmbed = $enabled;
        $this->embedDefaultTtlMinutes = max(1, $defaultTtlMinutes);
        $this->embedStripSensitiveColumns = $stripSensitiveColumns;
        $this->embedAuthorizeSnapshot = $authorizeSnapshot;

        return $this;
    }

    public function allowsPublicEmbed(): bool
    {
        return $this->publicEmbed;
    }

    public function getEmbedDefaultTtlMinutes(): int
    {
        return $this->embedDefaultTtlMinutes;
    }

    public function shouldEmbedStripSensitiveColumns(): bool
    {
        return $this->embedStripSensitiveColumns;
    }

    public function getEmbedAuthorizeSnapshot(): ?Closure
    {
        return $this->embedAuthorizeSnapshot;
    }

    /**
     * @param  list<string>  $tags
     */
    public function cache(
        int $ttlSeconds = 60,
        array $tags = [],
        bool $varyByUser = true,
        ?string $store = null,
        bool $enabled = true,
    ): self {
        $this->cacheEnabled = $enabled;
        $this->cacheTtlSeconds = max(1, $ttlSeconds);
        $this->cacheTags = array_values(array_unique(array_filter(
            array_map('strval', $tags),
            static fn (string $tag): bool => $tag !== '',
        )));
        $this->cacheVaryByUser = $varyByUser;
        $this->cacheStore = $store;

        return $this;
    }

    public function usesResponseCache(): bool
    {
        return $this->cacheEnabled;
    }

    public function getCacheTtlSeconds(): int
    {
        return $this->cacheTtlSeconds;
    }

    /**
     * @return list<string>
     */
    public function getCacheTags(): array
    {
        return $this->cacheTags;
    }

    public function cacheVariesByUser(): bool
    {
        return $this->cacheVaryByUser;
    }

    public function getCacheStore(): ?string
    {
        return $this->cacheStore;
    }

    public function tree(TreeGridView|Closure $tree): self
    {
        if ($tree instanceof Closure) {
            $instance = $this->treeView !== null ? clone $this->treeView : TreeGridView::make();
            $result = $tree($instance);
            $this->treeView = $result instanceof TreeGridView ? $result : $instance;

            return $this;
        }

        $this->treeView = $tree;

        return $this;
    }

    public function ai(AiConfig|Closure|bool $config = true): self
    {
        if ($config === false) {
            $this->aiConfig = null;

            return $this;
        }

        if ($config === true) {
            $this->aiConfig = AiConfig::make();

            return $this;
        }

        if ($config instanceof Closure) {
            $ai = $this->aiConfig ?? AiConfig::make();
            $config($ai);
            $this->aiConfig = $ai;

            return $this;
        }

        $this->aiConfig = $config;

        return $this;
    }

    public function allowConditionalFormatting(
        bool $enabled = true,
        ?int $maxRules = null,
        ?int $maxConditionDepth = null,
        ?int $maxPredicatesPerRule = null,
        FormattingPrecedence $precedence = FormattingPrecedence::PhpWins,
        FormattingMergeStrategy $mergeStrategy = FormattingMergeStrategy::FirstMatch,
        bool $allowRowScope = true,
        bool $allowCellScope = true,
        bool $allowColumnComparison = true,
        bool $allowCuratedPalette = true,
        bool $allowExportStyling = false,
        bool|Closure $authorize = true,
        ?int $maxInValues = null,
    ): self {
        $this->conditionalFormatting = $enabled;

        if ($maxRules !== null) {
            $this->formattingMaxRules = max(1, min(ConditionalFormattingConfig::MAX_RULES_CEILING, $maxRules));
        }

        if ($maxConditionDepth !== null) {
            $this->formattingMaxConditionDepth = max(1, min(ConditionalFormattingConfig::MAX_DEPTH_CEILING, $maxConditionDepth));
        }

        if ($maxPredicatesPerRule !== null) {
            $this->formattingMaxPredicatesPerRule = max(1, min(ConditionalFormattingConfig::MAX_PREDICATES_CEILING, $maxPredicatesPerRule));
        }

        if ($maxInValues !== null) {
            $this->formattingMaxInValues = max(1, min(ConditionalFormattingConfig::MAX_IN_VALUES_CEILING, $maxInValues));
        }

        $this->formattingPrecedence = $precedence;
        $this->formattingMergeStrategy = $mergeStrategy;
        $this->formattingAllowRowScope = $allowRowScope;
        $this->formattingAllowCellScope = $allowCellScope;
        $this->formattingAllowColumnComparison = $allowColumnComparison;
        $this->formattingAllowCuratedPalette = $allowCuratedPalette;
        $this->formattingAllowExportStyling = $allowExportStyling;
        $this->formattingAuthorize = $authorize;

        return $this;
    }

    public function getAiConfig(): ?AiConfig
    {
        return $this->aiConfig;
    }

    public function changeHistory(ChangeHistoryConfig|Closure|bool $config = true): self
    {
        if ($config === false) {
            $this->changeHistory = ChangeHistoryConfig::make()->enabled(false);

            return $this;
        }

        if ($config === true) {
            $this->changeHistory = ($this->changeHistory ?? ChangeHistoryConfig::make())->enabled(true);

            return $this;
        }

        if ($config instanceof Closure) {
            $instance = $this->changeHistory ?? ChangeHistoryConfig::make();
            $config($instance);
            $this->changeHistory = $instance->enabled(true);

            return $this;
        }

        $this->changeHistory = $config;

        return $this;
    }

    public function getChangeHistoryConfig(): ?ChangeHistoryConfig
    {
        if ($this->changeHistory !== null) {
            return $this->changeHistory->isEnabled() ? $this->changeHistory : null;
        }

        if (ContainerConfig::bool('tabula.change_history.enabled', false)) {
            $driver = strtolower(trim(ContainerConfig::string('tabula.change_history.driver', 'null')));
            $container = Container::getInstance();
            $hasFake = $container->bound(ChangeHistoryManager::class)
                && $container->make(ChangeHistoryManager::class)->hasFake();

            if ($driver !== 'null' || $hasFake) {
                return ChangeHistoryConfig::fromContainerConfig();
            }
        }

        return null;
    }

    public function hasChangeHistory(): bool
    {
        return $this->getChangeHistoryConfig() !== null;
    }

    public function isChangeHistoryExplicitlyDisabled(): bool
    {
        return $this->changeHistory !== null && ! $this->changeHistory->isEnabled();
    }

    public function attachments(AttachmentConfig|Closure|bool $config = true): self
    {
        if ($config === false) {
            $this->attachmentConfig = null;

            return $this;
        }

        if ($config === true) {
            $this->attachmentConfig = $this->attachmentConfig ?? AttachmentConfig::make();

            return $this;
        }

        if ($config instanceof Closure) {
            $attachmentConfig = $this->attachmentConfig ?? AttachmentConfig::make();
            $config($attachmentConfig);
            $this->attachmentConfig = $attachmentConfig;

            return $this;
        }

        $this->attachmentConfig = $config;

        return $this;
    }

    public function getAttachmentConfig(): ?AttachmentConfig
    {
        return $this->attachmentConfig;
    }

    public function hasAttachments(): bool
    {
        return $this->attachmentConfig !== null && $this->attachmentConfig->isEnabled();
    }

    /**
     * Configure opt-in Period-over-Period Comparison Overlay (MoM / QoQ / YoY / custom bounds).
     *
     * @param  PeriodComparisonConfig|(Closure(PeriodComparisonConfig): mixed)|null  $config
     */
    public function periodComparison(PeriodComparisonConfig|Closure|null $config): self
    {
        if ($config instanceof Closure) {
            $instance = $this->periodComparison ?? PeriodComparisonConfig::make();
            $returned = $config($instance);
            $this->periodComparison = $returned instanceof PeriodComparisonConfig ? $returned : $instance;
        } else {
            $this->periodComparison = $config;
        }

        return $this;
    }

    public function getPeriodComparisonConfig(): ?PeriodComparisonConfig
    {
        return $this->periodComparison;
    }

    public function allowsPeriodComparison(): bool
    {
        return $this->periodComparison !== null;
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function allowRowComparison(
        bool $enabled = true,
        int $minRows = 2,
        ?int $maxRows = null,
        ?array $columns = null,
        bool $highlightDifferencesOnly = false,
    ): self {
        $this->rowComparison = $enabled;
        $this->compareMinRows = max(2, $minRows);

        $defaultMax = ContainerConfig::int('tabula.ai.max_compare_rows', 4);
        $resolvedMax = $maxRows ?? $defaultMax;
        $this->compareMaxRows = max(
            $this->compareMinRows,
            min(AiConfig::HARD_MAX_COMPARE_ROWS, $resolvedMax),
        );

        if ($columns !== null) {
            $this->compareColumns = array_values(array_unique(array_filter(
                array_map(static fn (mixed $col): string => trim((string) $col), $columns),
                static fn (string $col): bool => $col !== '',
            )));
        } else {
            $this->compareColumns = null;
        }

        $this->compareHighlightDifferencesOnly = $highlightDifferencesOnly;

        return $this;
    }

    public function getTreeView(): ?TreeGridView
    {
        return $this->treeView;
    }

    public function allowsConditionalFormatting(): bool
    {
        return $this->conditionalFormatting;
    }

    public function canManageConditionalFormatting(Request $request): bool
    {
        if (! $this->conditionalFormatting) {
            return false;
        }

        if ($this->formattingAuthorize instanceof Closure) {
            return (bool) ($this->formattingAuthorize)($request);
        }

        return $this->formattingAuthorize;
    }

    public function getConditionalFormattingConfig(): ConditionalFormattingConfig
    {
        return new ConditionalFormattingConfig(
            enabled: $this->conditionalFormatting,
            maxRules: $this->formattingMaxRules,
            maxConditionDepth: $this->formattingMaxConditionDepth,
            maxPredicatesPerRule: $this->formattingMaxPredicatesPerRule,
            maxInValues: $this->formattingMaxInValues,
            precedence: $this->formattingPrecedence,
            mergeStrategy: $this->formattingMergeStrategy,
            allowRowScope: $this->formattingAllowRowScope,
            allowCellScope: $this->formattingAllowCellScope,
            allowColumnComparison: $this->formattingAllowColumnComparison,
            allowCuratedPalette: $this->formattingAllowCuratedPalette,
            allowExportStyling: $this->formattingAllowExportStyling,
        );
    }

    public function getFormattingMaxRules(): int
    {
        return $this->formattingMaxRules;
    }

    public function getFormattingMaxConditionDepth(): int
    {
        return $this->formattingMaxConditionDepth;
    }

    public function getFormattingMaxPredicatesPerRule(): int
    {
        return $this->formattingMaxPredicatesPerRule;
    }

    public function getFormattingMaxInValues(): int
    {
        return $this->formattingMaxInValues;
    }

    public function getFormattingPrecedence(): FormattingPrecedence
    {
        return $this->formattingPrecedence;
    }

    public function getFormattingMergeStrategy(): FormattingMergeStrategy
    {
        return $this->formattingMergeStrategy;
    }

    public function allowsFormattingRowScope(): bool
    {
        return $this->formattingAllowRowScope;
    }

    public function allowsFormattingCellScope(): bool
    {
        return $this->formattingAllowCellScope;
    }

    public function allowsFormattingColumnComparison(): bool
    {
        return $this->formattingAllowColumnComparison;
    }

    public function allowsFormattingCuratedPalette(): bool
    {
        return $this->formattingAllowCuratedPalette;
    }

    public function allowsFormattingExportStyling(): bool
    {
        return $this->formattingAllowExportStyling;
    }

    public function allowsRowComparison(): bool
    {
        return $this->rowComparison;
    }

    public function getCompareMinRows(): int
    {
        return $this->compareMinRows;
    }

    public function getCompareMaxRows(): int
    {
        return $this->compareMaxRows;
    }

    /**
     * @return list<string>|null
     */
    public function getCompareColumns(): ?array
    {
        return $this->compareColumns;
    }

    public function compareHighlightsDifferencesOnly(): bool
    {
        return $this->compareHighlightDifferencesOnly;
    }

    public function comments(CommentsConfig|bool $config = true): static
    {
        if ($config === false) {
            $this->commentsConfig = null;

            return $this;
        }

        $this->commentsConfig = $config instanceof CommentsConfig ? $config : CommentsConfig::make();

        return $this;
    }

    public function hasComments(): bool
    {
        return $this->commentsConfig !== null;
    }

    public function getCommentsConfig(): ?CommentsConfig
    {
        return $this->commentsConfig;
    }

    public function maxGroupLevels(int $levels = 3): self
    {
        $hardMax = ContainerConfig::int('tabula.grouping.hard_max_levels', 5, min: 1);
        $this->maxGroupLevels = max(1, min($hardMax, $levels));

        return $this;
    }

    public function getMaxGroupLevels(): int
    {
        return $this->maxGroupLevels;
    }

    public function fx(bool|Closure|FxConfig $config = true): self
    {
        if ($config === false) {
            $this->fxConfig = null;

            return $this;
        }

        if ($config === true) {
            $this->fxConfig = $this->fxConfig ?? FxConfig::make();

            return $this;
        }

        if ($config instanceof Closure) {
            $instance = $this->fxConfig ?? FxConfig::make();
            $returned = $config($instance);
            $this->fxConfig = $returned instanceof FxConfig ? $returned : $instance;

            return $this;
        }

        $this->fxConfig = $config;

        return $this;
    }

    public function getFxConfig(): ?FxConfig
    {
        return $this->fxConfig;
    }

    public function allowsFx(): bool
    {
        return $this->fxConfig !== null;
    }

    public function feeds(bool|Closure|FeedConfig $config = true): self
    {
        if ($config === false) {
            $this->feedConfig = null;

            return $this;
        }

        if ($config === true) {
            $this->feedConfig = $this->feedConfig ?? FeedConfig::make();

            return $this;
        }

        if ($config instanceof Closure) {
            $instance = $this->feedConfig ?? FeedConfig::make();
            $returned = $config($instance);
            $this->feedConfig = $returned instanceof FeedConfig ? $returned : $instance;

            return $this;
        }

        $this->feedConfig = $config;

        return $this;
    }

    public function getFeedConfig(): ?FeedConfig
    {
        return $this->feedConfig;
    }

    public function allowsFeeds(): bool
    {
        return $this->feedConfig !== null;
    }

    public function partnerPortal(bool|Closure|PartnerPortalConfig $config = true): self
    {
        if ($config === false) {
            $this->partnerPortalConfig = null;

            return $this;
        }

        if ($config === true) {
            $this->partnerPortalConfig = $this->partnerPortalConfig ?? PartnerPortalConfig::make();

            return $this;
        }

        if ($config instanceof Closure) {
            $instance = $this->partnerPortalConfig ?? PartnerPortalConfig::make();
            $returned = $config($instance);
            $this->partnerPortalConfig = $returned instanceof PartnerPortalConfig ? $returned : $instance;

            return $this;
        }

        $this->partnerPortalConfig = $config;

        return $this;
    }

    public function getPartnerPortalConfig(): ?PartnerPortalConfig
    {
        return $this->partnerPortalConfig;
    }

    public function allowsPartnerPortal(): bool
    {
        return $this->partnerPortalConfig !== null;
    }

    public function allowRangeSelection(bool $allow = true): self
    {
        $this->rangeSelection = $allow;

        return $this;
    }

    public function allowsRangeSelection(): bool
    {
        return $this->rangeSelection;
    }

    public function allowsFillHandle(): bool
    {
        return $this->rangeSelection && $this->batchCellEditing && $this->fillHandle;
    }

    public function allowsMultiCellPaste(): bool
    {
        return $this->rangeSelection && $this->batchCellEditing && $this->multiCellPaste;
    }

    public function allowFindAndReplace(bool $allow = true, bool $allowReplace = true): self
    {
        $this->findAndReplace = $allow;
        $this->findReplaceEdit = $allow && $allowReplace;

        return $this;
    }

    public function allowsFindAndReplace(): bool
    {
        return $this->findAndReplace;
    }

    public function allowsFindReplaceEdit(): bool
    {
        return $this->findAndReplace && $this->findReplaceEdit && $this->batchCellEditing;
    }

    public function allowSpreadsheetEditing(
        bool $allow = true,
        bool $fillHandle = true,
        bool $multiCellPaste = true,
        bool $findReplace = true,
        bool $transactional = true,
        int $maxChangesPerBatch = 200,
    ): self {
        $this->allowBatchCellEditing($allow, $transactional, $maxChangesPerBatch);
        $this->allowRangeSelection($allow);
        $this->fillHandle = $allow && $fillHandle;
        $this->multiCellPaste = $allow && $multiCellPaste;
        $this->allowFindAndReplace($allow && $findReplace, $allow && $findReplace);

        return $this;
    }

    private function configString(?ConfigRepository $config, string $key, string $default): string
    {
        $value = $config?->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function configNullableString(?ConfigRepository $config, string $key): ?string
    {
        $value = $config?->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function configNullableCssLength(?ConfigRepository $config, string $key): ?string
    {
        $value = $config?->get($key);

        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        try {
            return $this->normalizeMaxHeight($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function normalizeMaxHeight(string|int|null $height): ?string
    {
        if ($height === null) {
            return null;
        }

        if (is_int($height)) {
            if ($height <= 0) {
                throw new InvalidArgumentException('Table maxHeight integer value must be greater than zero.');
            }

            return "{$height}px";
        }

        $trimmed = trim($height);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d+(?:\.\d+)?(px|rem|em|vh|dvh|svh|lvh|%|ch)$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid maxHeight CSS length [{$height}].");
        }

        return $trimmed;
    }

    private function configInt(?ConfigRepository $config, string $key, int $default): int
    {
        $value = $config?->get($key, $default);

        return is_int($value) || is_numeric($value) ? (int) $value : $default;
    }

    private function configNullablePositiveInt(?ConfigRepository $config, string $key): ?int
    {
        $value = $config?->get($key);

        if ($value === null || is_bool($value)) {
            return null;
        }

        if (! is_int($value) && ! is_numeric($value)) {
            return null;
        }

        $intValue = (int) $value;

        return $intValue >= 1 ? $intValue : null;
    }

    private function configBool(?ConfigRepository $config, string $key, bool $default): bool
    {
        $value = $config?->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    private function configBoolOrString(?ConfigRepository $config, string $key, bool|string $default): bool|string
    {
        $value = $config?->get($key, $default);

        return is_bool($value) || is_string($value) ? $value : $default;
    }

    /**
     * @param  list<int>  $default
     * @return list<int>
     */
    private function configIntList(?ConfigRepository $config, string $key, array $default): array
    {
        $value = $config?->get($key, $default);

        if (! is_array($value) || $value === []) {
            return $default;
        }

        $items = [];

        foreach ($value as $item) {
            if (is_int($item) || is_numeric($item)) {
                $items[] = (int) $item;
            }
        }

        return $items !== [] ? $items : $default;
    }

    /**
     * @template TEnum of BackedEnum
     *
     * @param  class-string<TEnum>  $enumClass
     * @param  TEnum  $fallback
     * @return TEnum
     */
    private function configEnum(?ConfigRepository $config, string $key, string $enumClass, BackedEnum $fallback): BackedEnum
    {
        $value = $config?->get($key);

        if ($value instanceof $enumClass) {
            return $value;
        }

        if (! array_key_exists($enumClass, self::$enumBackingTypes)) {
            $backingType = (new ReflectionEnum($enumClass))->getBackingType();
            self::$enumBackingTypes[$enumClass] = $backingType instanceof ReflectionNamedType
                ? $backingType->getName()
                : null;
        }

        $expectedType = self::$enumBackingTypes[$enumClass];

        if ($expectedType === null) {
            return $fallback;
        }

        if (($expectedType === 'string' && is_string($value)) || ($expectedType === 'int' && is_int($value))) {
            $resolved = $enumClass::tryFrom($value);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        return $fallback;
    }

    private function resolveInitialTimezone(?ConfigRepository $config): string|Closure
    {
        $fallback = $this->fallbackTimezone;
        $resolver = $config?->get('tabula.localization.timezone_resolver');

        if ($resolver instanceof Closure) {
            return $resolver;
        }

        if (is_string($resolver) && $resolver !== '') {
            if ($this->isInvokableOrBound($resolver)) {
                return fn (?Request $request = null): string => $this->invokeTimezoneResolver($resolver, $request) ?? $fallback;
            }

            if ($this->isValidTimezone($resolver)) {
                return $resolver;
            }

            if (is_callable($resolver)) {
                return fn (?Request $request = null): string => $this->invokeTimezoneResolver($resolver, $request) ?? $fallback;
            }

            return $fallback;
        }

        if (is_callable($resolver)) {
            return fn (?Request $request = null): string => $this->invokeTimezoneResolver($resolver, $request) ?? $fallback;
        }

        return $fallback;
    }

    private function isInvokableOrBound(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $container = Container::getInstance();

        return $container->bound($value)
            || (class_exists($value) && method_exists($value, '__invoke'));
    }

    private function invokeTimezoneResolver(mixed $resolver, ?Request $request): ?string
    {
        $target = is_string($resolver) && $this->isInvokableOrBound($resolver)
            ? Container::getInstance()->make($resolver)
            : $resolver;

        $resolved = is_callable($target) ? $target($request) : $target;

        return is_string($resolved) && $resolved !== '' ? $resolved : null;
    }

    private function isValidTimezone(string $timezone): bool
    {
        try {
            new DateTimeZone($timezone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
