<?php

declare(strict_types=1);

namespace Tabula\Details;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Support\ScalarNormalizer;

/**
 * Fluent builder assembling sections, KPI stats, panel actions, custom Vue blocks, tabs, and nested sub-tables for an expanded row.
 */
final class RowDetail
{
    private ?string $heading = null;

    /** @var list<DetailSection> */
    private array $sections = [];

    /** @var list<Action<mixed>|ActionGroup> */
    private array $actionItems = [];

    /** @var array<string, SubTableDefinition> */
    private array $subTables = [];

    /** @var array<string, bool> */
    private array $usedSectionKeys = [];

    private int $sectionCounter = 0;

    public function __construct(
        private readonly mixed $row = null,
        private readonly ?Request $request = null,
    ) {}

    public static function make(mixed $row = null, ?Request $request = null): self
    {
        return new self($row, $request);
    }

    public function heading(?string $heading): self
    {
        $this->heading = $heading;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $pairs
     */
    public function keyValue(array $pairs, ?string $heading = null, ?string $key = null): self
    {
        $items = [];

        foreach ($pairs as $label => $value) {
            $items[] = [
                'label' => (string) $label,
                'value' => $this->normalizeValue($value),
            ];
        }

        $sectionKey = $key ?? ($heading !== null && $heading !== '' ? Str::snake($heading) : 'fields');

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey($sectionKey),
            title: $heading,
            type: 'fields',
            data: ['items' => $items],
        ));

        return $this;
    }

    /**
     * @param  list<DetailStat|array<string, mixed>>  $stats
     */
    public function stats(array $stats, ?string $heading = null, ?string $key = null): self
    {
        $items = [];

        foreach ($stats as $stat) {
            if ($stat instanceof DetailStat) {
                $items[] = $stat->toArray();
            } elseif (is_array($stat)) {
                $items[] = $stat;
            }
        }

        $sectionKey = $key ?? ($heading !== null && $heading !== '' ? Str::snake($heading) : 'stats');

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey($sectionKey),
            title: $heading,
            type: 'stats',
            data: ['items' => $items],
        ));

        return $this;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $actions
     */
    public function actions(array $actions): self
    {
        foreach ($actions as $action) {
            if ($action instanceof Action || $action instanceof ActionGroup) {
                $this->actionItems[] = $action;
            }
        }

        return $this;
    }

    /**
     * @param  class-string<AbstractTable>  $table
     */
    public function subTable(
        string $key,
        string $table,
        ?Closure $configure = null,
        ?string $heading = null,
    ): self {
        $this->subTables[$key] = new SubTableDefinition(
            key: $key,
            tableClass: $table,
            configure: $configure,
            heading: $heading,
        );

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey("sub_table:{$key}"),
            title: $heading,
            type: 'sub_table',
            data: ['sub_table_key' => $key],
        ));

        return $this;
    }

    /**
     * @param  array<string, mixed>  $props
     */
    public function component(
        string $registryKey,
        array $props = [],
        ?string $heading = null,
        ?string $key = null,
    ): self {
        $sectionKey = $key ?? 'component';

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey($sectionKey),
            title: $heading,
            type: 'component',
            data: [
                'component' => $registryKey,
                'props' => $props,
            ],
        ));

        return $this;
    }

    /**
     * @param  array<int|string, mixed>  $tabs
     */
    public function tabs(array $tabs, ?string $key = null): self
    {
        $serializedTabs = [];

        foreach ($tabs as $tabKeyOrIndex => $entry) {
            $tabKey = null;
            $tabLabel = null;
            $tabSections = [];

            if (is_array($entry) && isset($entry['key'])) {
                $tabKey = (string) $entry['key'];
                $tabLabel = (string) ($entry['label'] ?? Str::headline($tabKey));
                $content = $entry['detail'] ?? $entry['sections'] ?? [];
            } else {
                $rawKey = (string) $tabKeyOrIndex;
                $tabKey = Str::snake($rawKey);
                $tabLabel = preg_match('/^[a-z0-9_]+$/', $rawKey) === 1
                    ? Str::headline($rawKey)
                    : $rawKey;
                $content = $entry;
            }

            if ($content instanceof Closure) {
                $nested = new self($this->row, $this->request);
                $this->invokeTabCallback($content, $nested);
                $tabSections = $this->serializeSections($nested->getSections());
                $this->mergeNestedDetailRegistrations($nested);
            } elseif ($content instanceof self) {
                $tabSections = $this->serializeSections($content->getSections());
                $this->mergeNestedDetailRegistrations($content);
            } elseif (is_array($content)) {
                foreach ($content as $section) {
                    if ($section instanceof DetailSection) {
                        $tabSections[] = $section->toArray();
                    } elseif (is_array($section)) {
                        $tabSections[] = $section;
                    }
                }
            }

            $serializedTabs[] = [
                'key' => $tabKey,
                'label' => $tabLabel,
                'sections' => $tabSections,
            ];
        }

        $sectionKey = $key ?? 'tabs';

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey($sectionKey),
            title: null,
            type: 'tabs',
            data: ['tabs' => $serializedTabs],
        ));

        return $this;
    }

    public function approvalTrail(
        ApprovalChain $chain,
        ?string $heading = 'Approval History',
        ?string $key = null,
        bool $showPendingStages = true,
        bool $showSla = true,
    ): self {
        $sectionKey = $key ?? 'approval_trail_'.$chain->getKey();
        $data = $this->row instanceof Model
            ? ApprovalEngine::resolveInstance()->buildTrailSectionData(
                chain: $chain,
                row: $this->row,
                request: $this->request ?? Request::create('/'),
                showPendingStages: $showPendingStages,
                showSla: $showSla,
            )
            : [
                'chain_key' => $chain->getKey(),
                'status' => 'pending',
                'submission_attempt' => 0,
                'current_stage_key' => null,
                'show_pending_stages' => $showPendingStages,
                'show_sla' => $showSla,
                'stages' => [],
                'steps' => [],
            ];

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey($sectionKey),
            title: $heading,
            type: 'approval_trail',
            data: $data,
        ));

        return $this;
    }

    public function changeHistory(
        ?string $heading = 'Change History',
        ?string $key = null,
        int $perPage = 20,
        bool $showPointInTimeDiff = true,
    ): self {
        $sectionKey = $key ?? 'change_history';

        $this->addSection(new DetailSection(
            key: $this->uniqueSectionKey($sectionKey),
            title: $heading,
            type: 'change_history',
            data: [
                'per_page' => max(1, min(100, $perPage)),
                'show_point_in_time_diff' => $showPointInTimeDiff,
                'lazy' => true,
            ],
        ));

        return $this;
    }

    public function getHeading(): ?string
    {
        return $this->heading;
    }

    /**
     * @return list<DetailSection>
     */
    public function getSections(): array
    {
        return $this->sections;
    }

    /**
     * @return list<Action<mixed>|ActionGroup>
     */
    public function getActionItems(): array
    {
        return $this->actionItems;
    }

    /**
     * @return list<Action<mixed>>
     */
    public function getActions(): array
    {
        return ActionGroup::flatten($this->actionItems);
    }

    public function findAction(string $actionKey): ?Action
    {
        foreach ($this->getActions() as $action) {
            if ($action->getKey() === $actionKey) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @return array<string, SubTableDefinition>
     */
    public function getSubTables(): array
    {
        return $this->subTables;
    }

    public function getSubTable(string $key): ?SubTableDefinition
    {
        return $this->subTables[$key] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toSectionsArray(): array
    {
        return $this->serializeSections($this->sections);
    }

    private function addSection(DetailSection $section): void
    {
        $this->sections[] = $section;
    }

    private function uniqueSectionKey(string $base): string
    {
        $candidate = $base !== '' ? $base : 'section_'.$this->sectionCounter++;

        if (! isset($this->usedSectionKeys[$candidate])) {
            $this->usedSectionKeys[$candidate] = true;

            return $candidate;
        }

        $resolved = $candidate.'_'.$this->sectionCounter++;

        while (isset($this->usedSectionKeys[$resolved])) {
            $resolved = $candidate.'_'.$this->sectionCounter++;
        }

        $this->usedSectionKeys[$resolved] = true;

        return $resolved;
    }

    private function invokeTabCallback(Closure $callback, self $nested): void
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            $callback();

            return;
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === self::class) {
            $callback($nested, $this->row, $this->request);

            return;
        }

        $callback($nested, $this->row, $this->request);
    }

    private function mergeNestedDetailRegistrations(self $nested): void
    {
        foreach ($nested->getSubTables() as $subKey => $definition) {
            $this->subTables[$subKey] = $definition;
        }

        foreach ($nested->getActionItems() as $actionItem) {
            $this->actionItems[] = $actionItem;
        }
    }

    /**
     * @param  list<DetailSection>  $sections
     * @return list<array<string, mixed>>
     */
    private function serializeSections(array $sections): array
    {
        return array_map(
            static fn (DetailSection $section): array => $section->toArray(),
            $sections,
        );
    }

    private function normalizeValue(mixed $value): mixed
    {
        $value = ScalarNormalizer::enumValue($value);

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return $value;
    }
}
