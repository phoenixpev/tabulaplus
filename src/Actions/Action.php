<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Approvals\ApprovalChain;
use Tabula\Enums\ActionType;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RouteDispatch;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableContext;

/**
 * Base declarative action supporting all 5 core execution primitives (function, route, frontend, modal, download).
 *
 * @template TRow of mixed = Model
 */
abstract class Action
{
    use Macroable;

    protected string|Closure $label;

    protected ?string $icon = null;

    protected ActionVariant $variant = ActionVariant::Default;

    protected ActionType $type = ActionType::Function;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected ?string $policyAbility = null;

    protected ?Closure $authorizeMany = null;

    protected ?ActionConfirm $confirm = null;

    /** @var list<ActionField> */
    protected array $fields = [];

    protected bool $transactional = true;

    protected Closure|string|null $handler = null;

    // Route primitive config
    protected ?string $routeName = null;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $routeParams = [];

    protected string|Closure|null $routeUrl = null;

    protected string $routeMethod = 'GET';

    protected RouteDispatch $routeDispatch = RouteDispatch::Inertia;

    protected bool $openInNewTab = false;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $routePayload = [];

    protected bool $refreshAfter = false;

    // Frontend primitive config
    protected ?string $frontendEvent = null;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $frontendData = [];

    // Modal primitive config
    protected ?string $modalComponent = null;

    protected DetailPresentation $modalPresentation = DetailPresentation::Modal;

    protected string $modalDrawerWidth = 'lg';

    /** @var array<string, mixed>|Closure */
    protected array|Closure $modalProps = [];

    protected ?Closure $modalLazyProps = null;

    /** @var class-string<AbstractTable>|null */
    protected ?string $tableModalClass = null;

    protected ?Closure $tableModalConfigure = null;

    // Download primitive config
    protected ?Closure $downloadHandler = null;

    // Undo handlers
    /** @var array<string, Closure> */
    protected array $undoHandlers = [];

    // Bulk execution & selection constraints
    protected ?Closure $eligiblePredicate = null;

    protected string|Closure|null $ineligibleReason = null;

    /** @var list<string> */
    protected array $matchColumns = [];

    protected ?Closure $cohortResolver = null;

    protected ?string $matchReason = null;

    protected ExecutionMode $executionMode = ExecutionMode::Sync;

    protected int $queueThreshold = 250;

    protected int $chunkSize = 200;

    protected ?string $queue = null;

    protected ?string $queueConnection = null;

    protected int $maxRecords = 5000;

    protected bool $allowPartialFailures = false;

    protected bool $showWhenDisabled = false;

    protected string|Closure|null $disabledReasonResolver = null;

    /** @var array<string, mixed> */
    protected array $meta = [];

    protected bool $aiCallable = false;

    protected ?string $aiDescription = null;

    /** @var list<string> */
    protected array $aiExamples = [];

    /** @var list<string>|null */
    protected ?array $aiPreviewColumns = null;

    protected bool $aiRequiresDangerAck = false;

    protected ?string $aiDangerConfirmPhrase = null;

    protected function __construct(
        protected readonly string $key,
        ?string $label = null,
    ) {
        $this->label = $label ?? Str::headline($key);
        $this->setUp();
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void {}

    public function getKey(): string
    {
        return $this->key;
    }

    public function getType(): ActionType
    {
        return $this->type;
    }

    public function label(string|Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(mixed $row = null, ?Request $request = null): string
    {
        if ($this->label instanceof Closure) {
            $resolved = ($this->label)($row, $request);

            return is_string($resolved) ? $resolved : Str::headline($this->key);
        }

        return $this->label;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function variant(ActionVariant $variant): static
    {
        $this->variant = $variant;

        return $this;
    }

    public function getVariant(): ActionVariant
    {
        return $this->variant;
    }

    public function getConfirm(): ?ActionConfirm
    {
        return $this->confirm;
    }

    public function aiCallable(bool $allow = true): static
    {
        $this->aiCallable = $allow;

        return $this;
    }

    public function isAiCallable(): bool
    {
        return $this->aiCallable && $this->type === ActionType::Function;
    }

    public function aiDescription(?string $description): static
    {
        if ($description === null) {
            $this->aiDescription = null;

            return $this;
        }

        $clean = trim((string) (preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $description) ?? $description));
        $this->aiDescription = $clean !== '' ? mb_substr($clean, 0, 240) : null;

        return $this;
    }

    public function getAiDescription(): ?string
    {
        return $this->aiDescription;
    }

    /**
     * @param  list<string>  $examples
     */
    public function aiExamples(array $examples): static
    {
        $cleaned = [];

        foreach ($examples as $example) {
            if (! is_scalar($example)) {
                continue;
            }

            $text = trim((string) (preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $example) ?? (string) $example));

            if ($text === '') {
                continue;
            }

            $cleaned[] = mb_substr($text, 0, 120);

            if (count($cleaned) >= 3) {
                break;
            }
        }

        $this->aiExamples = $cleaned;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAiExamples(): array
    {
        return $this->aiExamples;
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function aiPreviewColumns(?array $columns): static
    {
        if ($columns === null) {
            $this->aiPreviewColumns = null;

            return $this;
        }

        $this->aiPreviewColumns = array_values(array_unique(array_filter(
            array_map('strval', $columns),
            static fn (string $k): bool => $k !== '',
        )));

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getAiPreviewColumns(): ?array
    {
        return $this->aiPreviewColumns;
    }

    public function aiRequireDangerConfirm(bool $required = true, ?string $phrase = null): static
    {
        $this->aiRequiresDangerAck = $required;

        if (! $required) {
            $this->aiDangerConfirmPhrase = null;

            return $this;
        }

        $trimmed = $phrase !== null ? trim((string) (preg_replace('/[\x00-\x1F\x7F]+/u', '', $phrase) ?? $phrase)) : null;
        $this->aiDangerConfirmPhrase = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;

        return $this;
    }

    public function requiresAiDangerConfirm(AiConfig $aiConfig): bool
    {
        return $this->aiRequiresDangerAck || ($this->variant === ActionVariant::Danger && $aiConfig->requiresTypedConfirmForDanger());
    }

    public function getAiDangerConfirmPhrase(): ?string
    {
        return $this->aiDangerConfirmPhrase;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function policyAbility(?string $ability): static
    {
        $this->policyAbility = $ability;

        return $this;
    }

    public function getPolicyAbility(): ?string
    {
        if ($this->policyAbility !== null) {
            return $this->policyAbility;
        }

        return match (true) {
            $this instanceof CreateAction => 'create',
            $this instanceof EditAction, $this instanceof BulkEditAction => 'update',
            $this instanceof ForceDeleteAction => 'forceDelete',
            $this instanceof RestoreAction => 'restore',
            $this instanceof DeleteAction => 'delete',
            $this instanceof OpenDetailAction => 'view',
            $this instanceof SubmitForApprovalAction => 'submitForApproval',
            $this instanceof WithdrawApprovalAction => 'withdrawApproval',
            default => null,
        };
    }

    public function authorizeMany(Closure $callback): static
    {
        $this->authorizeMany = $callback;

        return $this;
    }

    public function confirm(
        string $title,
        string $message,
        ?string $confirmLabel = null,
        ?string $cancelLabel = null,
    ): static {
        $this->confirm = ActionConfirm::make($title, $message, $confirmLabel, $cancelLabel);

        return $this;
    }

    /**
     * @param  list<ActionField>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = array_values($fields);

        return $this;
    }

    /**
     * @return list<ActionField>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * Resolve serialized field schemas for the table/request context.
     *
     * @param  AbstractTable<mixed>|null  $table
     * @return list<array<string, mixed>>
     */
    public function resolveFieldsForTable(?AbstractTable $table, Request $request, mixed $row = null): array
    {
        return array_map(
            static fn (ActionField $field): array => $field->toSchema($request),
            $this->fields,
        );
    }

    public function transactional(bool $enabled = true): static
    {
        $this->transactional = $enabled;

        return $this;
    }

    public function isTransactional(): bool
    {
        return $this->transactional;
    }

    public function includesTrashed(): bool
    {
        return false;
    }

    public function handle(Closure|string $handler): static
    {
        $this->type = ActionType::Function;
        $this->handler = $handler;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $params
     * @param  array<string, mixed>|Closure  $payload
     */
    public function route(
        string $name,
        array|Closure $params = [],
        string $method = 'GET',
        array|Closure $payload = [],
    ): static {
        $this->type = ActionType::Route;
        $this->routeName = $name;
        $this->routeParams = $params;
        $this->routeUrl = null;
        $this->routeMethod = strtoupper($method);
        $this->routePayload = $payload;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $payload
     */
    public function url(
        string|Closure $url,
        string $method = 'GET',
        array|Closure $payload = [],
    ): static {
        $this->type = ActionType::Route;
        $this->routeUrl = $url;
        $this->routeName = null;
        $this->routeMethod = strtoupper($method);
        $this->routePayload = $payload;

        return $this;
    }

    public function dispatch(RouteDispatch $dispatch): static
    {
        $this->routeDispatch = $dispatch;

        return $this;
    }

    public function openInNewTab(bool $enabled = true): static
    {
        $this->openInNewTab = $enabled;

        return $this;
    }

    public function refreshAfter(bool $enabled = true): static
    {
        $this->refreshAfter = $enabled;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $data
     */
    public function frontend(string $event, array|Closure $data = []): static
    {
        $this->type = ActionType::Frontend;
        $this->frontendEvent = $event;
        $this->frontendData = $data;

        return $this;
    }

    public function copy(string|Closure $value, ?string $message = null): static
    {
        $msg = $message ?? 'Copied to clipboard.';

        if ($value instanceof Closure) {
            return $this->frontend('tabula:copy-to-clipboard', static function (mixed $row, Request $request) use ($value, $msg): array {
                $resolved = $value($row, $request);

                return [
                    'value' => is_scalar($resolved) ? (string) $resolved : json_encode($resolved, JSON_THROW_ON_ERROR),
                    'message' => $msg,
                ];
            });
        }

        return $this->frontend('tabula:copy-to-clipboard', [
            'value' => $value,
            'message' => $msg,
        ]);
    }

    /**
     * @param  class-string  $jobClass
     * @param  (Closure(mixed, array<string, mixed>, Request, ActionContext): array<int|string, mixed>)|null  $argumentsResolver
     */
    public function job(
        string $jobClass,
        ?Closure $argumentsResolver = null,
        ?string $queue = null,
        ?string $connection = null,
        bool $perRow = true,
    ): static {
        if ($queue !== null) {
            $this->queue($queue);
        }

        if ($connection !== null) {
            $this->queueConnection($connection);
        }

        return $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context) use ($jobClass, $argumentsResolver, $perRow): ActionResult {
            $items = ($target instanceof Collection && $perRow)
                ? $target->all()
                : [$target];

            $dispatched = 0;

            foreach ($items as $item) {
                if ($target instanceof Collection && $perRow && $item === null) {
                    continue;
                }

                $args = $argumentsResolver !== null
                    ? $this->invokeJobArgumentsResolver($argumentsResolver, $item, $input, $request, $context)
                    : ($item !== null ? [$item] : []);

                $job = new $jobClass(...$args);

                if ($this->queue !== null && method_exists($job, 'onQueue')) {
                    $job->onQueue($this->queue);
                }

                if ($this->queueConnection !== null && method_exists($job, 'onConnection')) {
                    $job->onConnection($this->queueConnection);
                }

                Container::getInstance()->make('Illuminate\Contracts\Bus\Dispatcher')->dispatch($job);
                $dispatched++;
            }

            return ActionResult::success("Dispatched {$dispatched} job(s).")
                ->clearSelection()
                ->noRefresh()
                ->meta(['dispatched' => $dispatched, 'job' => $jobClass]);
        });
    }

    /**
     * @param  array<string, mixed>|Closure  $props
     */
    public function modal(
        string $component,
        DetailPresentation $presentation = DetailPresentation::Modal,
        array|Closure $props = [],
        ?Closure $lazyProps = null,
        string $drawerWidth = 'lg',
    ): static {
        $this->type = ActionType::Modal;
        $this->modalComponent = $component;
        $this->modalPresentation = $presentation;
        $this->modalProps = $props;
        $this->modalLazyProps = $lazyProps;
        $this->modalDrawerWidth = $drawerWidth;

        return $this;
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function tableModal(
        string $tableClass,
        ?Closure $configure = null,
        DetailPresentation $presentation = DetailPresentation::Modal,
        string $drawerWidth = 'xl',
    ): static {
        $this->tableModalClass = $tableClass;
        $this->tableModalConfigure = $configure;

        return $this->modal(
            component: 'tabula:table-modal',
            presentation: $presentation,
            props: ['table_class' => $tableClass],
            lazyProps: function (mixed $row, Request $request) use ($tableClass, $configure): array {
                return $this->hydrateTableModalPayload($tableClass, $configure, $row, $request, null);
            },
            drawerWidth: $drawerWidth,
        );
    }

    public function isTableModal(): bool
    {
        return $this->tableModalClass !== null;
    }

    /**
     * @return class-string<AbstractTable>|null
     */
    public function getTableModalClass(): ?string
    {
        return $this->tableModalClass;
    }

    public function getTableModalConfigure(): ?Closure
    {
        return $this->tableModalConfigure;
    }

    public function download(Closure $handler): static
    {
        $this->type = ActionType::Download;
        $this->downloadHandler = $handler;

        return $this;
    }

    public function undo(string $name, Closure $handler): static
    {
        $this->undoHandlers[$name] = $handler;

        return $this;
    }

    public function getUndoHandler(string $name): ?Closure
    {
        return $this->undoHandlers[$name] ?? null;
    }

    public function eligibleWhen(Closure $predicate, string|Closure|null $reason = null): static
    {
        $this->eligiblePredicate = $predicate;
        $this->ineligibleReason = $reason;

        return $this;
    }

    /**
     * @param  list<string>|Closure  $columns
     */
    public function matchSelectedBy(array|Closure $columns, ?string $reason = null): static
    {
        if ($columns instanceof Closure) {
            $this->cohortResolver = $columns;
            $this->matchColumns = [];
        } else {
            $this->cohortResolver = null;
            $this->matchColumns = array_values($columns);
        }

        $this->matchReason = $reason;

        return $this;
    }

    public function mode(ExecutionMode $mode): static
    {
        $this->executionMode = $mode;

        return $this;
    }

    public function getExecutionMode(): ExecutionMode
    {
        return $this->executionMode;
    }

    public function queueThreshold(int $threshold): static
    {
        $this->queueThreshold = max(0, $threshold);

        return $this;
    }

    public function getQueueThreshold(): int
    {
        return $this->queueThreshold;
    }

    public function chunkSize(int $size): static
    {
        $this->chunkSize = max(1, $size);

        return $this;
    }

    public function getChunkSize(): int
    {
        return $this->chunkSize;
    }

    public function queue(?string $queue): static
    {
        $this->queue = $queue;

        return $this;
    }

    public function getQueue(): ?string
    {
        return $this->queue;
    }

    public function queueConnection(?string $connection): static
    {
        $this->queueConnection = $connection;

        return $this;
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection;
    }

    public function maxRecords(int $max): static
    {
        $this->maxRecords = max(1, $max);

        return $this;
    }

    public function getMaxRecords(): int
    {
        return $this->maxRecords;
    }

    public function allowPartialFailures(bool $enabled = true): static
    {
        $this->allowPartialFailures = $enabled;

        return $this;
    }

    public function allowsPartialFailures(): bool
    {
        return $this->allowPartialFailures;
    }

    public function showDisabled(bool $enabled = true): static
    {
        $this->showWhenDisabled = $enabled;

        return $this;
    }

    public function showsWhenDisabled(): bool
    {
        return $this->showWhenDisabled;
    }

    public function disabledReason(string|Closure $reason): static
    {
        $this->disabledReasonResolver = $reason;

        return $this;
    }

    public function resolveDisabledReason(mixed $row, Request $request): ?string
    {
        if ($this->disabledReasonResolver instanceof Closure) {
            $resolved = ($this->disabledReasonResolver)($row, $request);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        if (is_string($this->disabledReasonResolver) && $this->disabledReasonResolver !== '') {
            return $this->disabledReasonResolver;
        }

        if ($row !== null && ! $this->isRowEligible($row, $request)) {
            return $this->getIneligibleReason($row, $request);
        }

        return null;
    }

    /**
     * @return array{code: string, message: string}
     */
    public function resolveRowFailureReason(mixed $row, Request $request): array
    {
        if ($row !== null && ! $this->isRowEligible($row, $request)) {
            return [
                'code' => 'ineligible',
                'message' => $this->getIneligibleReason($row, $request),
            ];
        }

        return [
            'code' => 'unauthorized',
            'message' => UnauthorizedMessageResolver::resolve($request, 'execute this action'),
        ];
    }

    public function getChain(): ?ApprovalChain
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): static
    {
        $this->meta = array_merge($this->meta, $meta);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getMatchColumns(): array
    {
        return $this->matchColumns;
    }

    public function getMatchReason(): ?string
    {
        return $this->matchReason;
    }

    public function hasCohortConstraint(): bool
    {
        return $this->cohortResolver !== null || $this->matchColumns !== [];
    }

    public function hasClosureCohort(): bool
    {
        return $this->cohortResolver !== null;
    }

    public function hasEligiblePredicate(): bool
    {
        return $this->eligiblePredicate !== null;
    }

    /**
     * @param  TRow  $row
     * @return array<string, bool|float|int|string|null>
     */
    public function resolveCohort(mixed $row): array
    {
        if ($this->cohortResolver !== null) {
            $raw = ($this->cohortResolver)($row);

            if (! is_array($raw)) {
                return [];
            }

            $normalized = [];

            foreach ($raw as $k => $v) {
                $normalized[(string) $k] = SelectionConfig::normalizeCohortValue($v);
            }

            return $normalized;
        }

        if ($this->matchColumns === []) {
            return [];
        }

        $cohort = [];

        foreach ($this->matchColumns as $col) {
            $cohort[$col] = SelectionConfig::normalizeCohortValue(data_get($row, $col));
        }

        return $cohort;
    }

    /**
     * @param  TRow  $row
     */
    public function isRowEligible(mixed $row, Request $request): bool
    {
        if ($this->eligiblePredicate === null) {
            return true;
        }

        $fn = $this->eligiblePredicate;
        $reflection = new ReflectionFunction($fn);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $fn();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $fn($request, $row);
        }

        return (bool) $fn($row, $request);
    }

    /**
     * @param  TRow  $row
     */
    public function resolveIneligibleReason(mixed $row, Request $request): ?string
    {
        if ($this->ineligibleReason instanceof Closure) {
            $resolved = ($this->ineligibleReason)($row, $request);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        if (is_string($this->ineligibleReason) && $this->ineligibleReason !== '') {
            return $this->ineligibleReason;
        }

        return null;
    }

    /**
     * @param  TRow  $row
     */
    public function getIneligibleReason(mixed $row, Request $request): string
    {
        return $this->resolveIneligibleReason($row, $request)
            ?? trans('tabula::tabula.errors.validation_failed');
    }

    public function hasAuthorizeMany(): bool
    {
        return $this->authorizeMany !== null;
    }

    public function hasRowScopedAuthorization(): bool
    {
        if (is_bool($this->authorize)) {
            return false;
        }

        $reflection = new ReflectionFunction($this->authorize);
        $params = $reflection->getParameters();

        if ($params === []) {
            return false;
        }

        $firstType = $params[0]->getType();

        if (count($params) === 1 && (! $firstType instanceof ReflectionNamedType || $firstType->getName() === Request::class || is_a(Request::class, $firstType->getName(), true))) {
            return false;
        }

        return true;
    }

    /**
     * @param  Collection<int, TRow>  $rows
     * @return array<string|int, bool>
     */
    public function evaluateAuthorizeMany(Request $request, Collection $rows): array
    {
        if ($this->authorizeMany === null) {
            return [];
        }

        $result = ($this->authorizeMany)($request, $rows);

        return is_array($result) ? $result : [];
    }

    /**
     * Determine whether this action is authorized at schema level (without a specific row).
     */
    public function isAuthorizedForSchema(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $reflection = new ReflectionFunction($this->authorize);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->authorize)();
        }

        $firstType = $params[0]->getType();
        $firstAcceptsRequest = $firstType instanceof ReflectionNamedType
            && ($firstType->getName() === Request::class || is_a($request, $firstType->getName()));

        if (count($params) === 1 && (! $firstType instanceof ReflectionNamedType || $firstAcceptsRequest)) {
            return (bool) ($this->authorize)($request);
        }

        if (count($params) === 2
            && $firstAcceptsRequest
            && $params[1]->isOptional()
            && $params[1]->allowsNull()
        ) {
            return (bool) ($this->authorize)($request, null);
        }

        // Row-scoped authorization (e.g. fn (Request $req, Order $row)): keep visible in schema, evaluate per row.
        return true;
    }

    /**
     * Evaluate authorization for table-level or specific row execution.
     *
     * @param  TRow|null  $row
     */
    public function isAuthorized(Request $request, mixed $row = null): bool
    {
        return $this->isExplicitlyAuthorized($request, $row);
    }

    /**
     * Evaluate only the base Action authorize callback / authorizeMany map without subclass state/chain guards.
     *
     * @param  TRow|null  $row
     */
    public function isExplicitlyAuthorized(Request $request, mixed $row = null): bool
    {
        if (is_bool($this->authorize)) {
            if (! $this->authorize) {
                return false;
            }

            if ($row !== null && $this->authorizeMany !== null) {
                $map = $this->evaluateAuthorizeMany($request, new Collection([$row]));

                if ($row instanceof Model) {
                    $key = $row->getKey();

                    if ($key !== null && array_key_exists($key, $map)) {
                        return (bool) $map[$key];
                    }
                }

                return (bool) reset($map);
            }

            return true;
        }

        $callback = $this->authorize;
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if ($row === null) {
            if (count($params) === 1 && (! $firstType instanceof ReflectionNamedType || $firstType->getName() === Request::class || is_a($request, $firstType->getName()))) {
                return (bool) $callback($request);
            }

            return true;
        }

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($row, $request);
        }

        if (count($params) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $callback($request);
        }

        return (bool) $callback($request, $row);
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>|null  $validateOnly
     * @return array<string, mixed>
     */
    public function validateInput(array $rawInput, Request $request, ?array $validateOnly = null): array
    {
        return ActionField::validateFields(
            fields: $this->getFields(),
            rawInput: $rawInput,
            request: $request,
            errorPrefix: 'input',
            validateOnly: $validateOnly,
        );
    }

    /**
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>|null  $validateOnly
     * @return array<string, mixed>
     */
    public function validateInputForRow(array $rawInput, Request $request, mixed $row = null, ?array $validateOnly = null): array
    {
        return $this->validateInput($rawInput, $request, $validateOnly);
    }

    /**
     * Execute a table-level or row-level function/download action.
     *
     * @param  array<string, mixed>  $input
     */
    public function execute(mixed $target, array $input, Request $request, ActionContext $context): mixed
    {
        if ($this->type === ActionType::Download) {
            if ($this->downloadHandler === null) {
                return ActionResult::error('Download handler is not configured.');
            }

            return $target !== null
                ? ($this->downloadHandler)($target, $input, $request, $context)
                : ($this->downloadHandler)($input, $request, $context);
        }

        if ($this->handler === null) {
            return ActionResult::success();
        }

        $callable = is_string($this->handler) ? Container::getInstance()->make($this->handler) : $this->handler;

        $result = $target !== null
            ? $callable($target, $input, $request, $context)
            : $this->invokeNullTargetHandler($callable, $input, $request, $context);

        if ($result instanceof ActionResult) {
            return $result;
        }

        return ActionResult::success();
    }

    /**
     * @param  TRow|null  $row
     * @return array<string, mixed>
     */
    public function resolveModalProps(Request $request, mixed $row = null): array
    {
        return $this->resolveModalPropsWithParent($request, $row, null);
    }

    /**
     * @param  TRow|null  $row
     * @param  AbstractTable<mixed>|null  $parentTable
     * @return array<string, mixed>
     */
    public function resolveModalPropsForTable(?AbstractTable $parentTable, Request $request, mixed $row = null): array
    {
        if ($this->tableModalClass !== null && $parentTable !== null) {
            return $this->resolveModalPropsWithParent($request, $row, $parentTable);
        }

        return $this->resolveModalProps($request, $row);
    }

    /**
     * @param  TRow|null  $row
     * @param  AbstractTable<mixed>|null  $parentTable
     * @return array<string, mixed>
     */
    private function resolveModalPropsWithParent(Request $request, mixed $row = null, ?AbstractTable $parentTable = null): array
    {
        $props = [];

        if (is_array($this->modalProps)) {
            $props = $this->modalProps;
        } elseif ($this->modalProps instanceof Closure) {
            $resolved = ($this->modalProps)($row, $request);
            $props = is_array($resolved) ? $resolved : [];
        }

        if ($this->tableModalClass !== null && $parentTable !== null) {
            $lazy = $this->hydrateTableModalPayload(
                $this->tableModalClass,
                $this->tableModalConfigure,
                $row,
                $request,
                $parentTable,
            );

            return array_merge($props, $lazy);
        }

        if ($this->modalLazyProps !== null) {
            $lazy = ($this->modalLazyProps)($row, $request);

            if (is_array($lazy)) {
                $props = array_merge($props, $lazy);
            }
        }

        return $props;
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     * @param  AbstractTable<mixed>|null  $parentTable
     * @return array<string, mixed>
     */
    private function hydrateTableModalPayload(
        string $tableClass,
        ?Closure $configure,
        mixed $row,
        Request $request,
        ?AbstractTable $parentTable,
    ): array {
        $container = Container::getInstance();

        if ($parentTable === null) {
            /** @var AbstractTable<mixed> $subTable */
            $subTable = $container->make($tableClass)->withContext(TableContext::fromRequest($request));

            if ($configure !== null) {
                $configured = $configure($subTable, $row, $request);

                if ($configured instanceof AbstractTable) {
                    $subTable = $configured;
                }
            }

            return $subTable->toInertiaProp($this->duplicateCleanSubRequest($request));
        }

        $parentContext = $parentTable->context();
        $parentConfig = $parentTable->resolveConfig();
        $encoders = $container->make(RowKeyEncoderManager::class);
        $scopeTokenHelper = $container->make(SubTableScopeToken::class);

        $rootTableClass = $parentContext->rootTableClass() ?? $parentTable::class;
        $rootRoutePrefix = $parentContext->rootRoutePrefix() ?? $parentConfig->getRouteNamePrefix();
        $rootTable = $rootTableClass === $parentTable::class
            ? $parentTable
            : $container->make($rootTableClass)->withContext($parentContext)->forRoutePrefix($rootRoutePrefix);

        $encodedRowKey = '';

        if ($row !== null) {
            $rawId = data_get($row, $parentConfig->getRowKey());

            if (is_int($rawId) || (is_string($rawId) && $rawId !== '')) {
                $encodedRowKey = $encoders
                    ->encoder($parentConfig->getRowKeyEncoder())
                    ->encode(
                        $rawId,
                        $encoders->tableScope($parentTable),
                        $encoders->routeScope($parentTable),
                        $encoders->actorScope($request),
                    );
            }
        }

        $chain = $parentContext->scopeChain();
        $chain[] = [
            'type' => 'table_modal',
            'key' => $this->key,
            'row_key' => $encodedRowKey,
        ];

        $scopeToken = $scopeTokenHelper->encode(
            $chain,
            $encoders->tableScope($rootTable),
            $encoders->routeScope($rootTable),
        );

        $childContext = $parentContext->withScope(
            $scopeToken,
            $rootTableClass,
            $rootRoutePrefix,
            $chain,
        );

        if ($row !== null) {
            $childContext = $childContext->withBoundParent($parentTable, $row);
        }

        /** @var AbstractTable<mixed> $subTable */
        $subTable = $container->make($tableClass)->withContext($childContext);

        if ($configure !== null) {
            $configured = $configure($subTable, $row, $request);

            if ($configured instanceof AbstractTable) {
                $subTable = $configured;
            }
        }

        $preserved = $subTable->context()->withScope($scopeToken, $rootTableClass, $rootRoutePrefix, $chain);

        if ($row !== null) {
            $preserved = $preserved->withBoundParent($parentTable, $row);
        }

        $subTable = $subTable->withContext($preserved);

        $subConfig = $subTable->resolveConfig();

        if (! PolicyResolver::authorizeTable($subTable, $subConfig, $request)) {
            throw UnauthorizedMessageResolver::exception($request, 'view nested table data');
        }

        return $subTable->toInertiaProp($this->duplicateCleanSubRequest($request));
    }

    private function duplicateCleanSubRequest(Request $request): Request
    {
        $subRequest = $request->duplicate(query: []);
        $subRequest->setUserResolver($request->getUserResolver());
        $subRequest->setRouteResolver($request->getRouteResolver());

        if ($request->hasSession()) {
            $subRequest->setLaravelSession($request->session());
        }

        return $subRequest;
    }

    /**
     * Sparse per-row metadata emitted in row._action_meta[actionKey].
     *
     * @param  TRow  $row
     * @return array<string, mixed>
     */
    public function resolveRowMeta(mixed $row, Request $request): array
    {
        $meta = [];

        if ($this->label instanceof Closure) {
            $meta['label'] = $this->getLabel($row, $request);
        }

        if ($this->type === ActionType::Route) {
            $url = $this->resolveRouteUrl($row, $request);

            if ($url !== null) {
                $meta['url'] = $url;
            }

            if ($this->routePayload instanceof Closure) {
                $payload = ($this->routePayload)($row, $request);

                if (is_array($payload) && $payload !== []) {
                    $meta['payload'] = $payload;
                }
            }
        } elseif ($this->type === ActionType::Frontend && $this->frontendData instanceof Closure) {
            $data = ($this->frontendData)($row, $request);

            if (is_array($data) && $data !== []) {
                $meta['data'] = $data;
            }
        } elseif ($this->type === ActionType::Modal && $this->modalProps instanceof Closure) {
            $props = ($this->modalProps)($row, $request);

            if (is_array($props) && $props !== []) {
                $meta['props'] = $props;
            }
        }

        return $meta;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchema(Request $request, bool $forBulk = false): array
    {
        $schema = [
            'key' => $this->key,
            'label' => is_string($this->label) ? $this->label : Str::headline($this->key),
            'type' => $this->type->value,
            'icon' => $this->icon,
            'variant' => $this->variant->value,
            'route' => null,
            'frontend' => null,
            'modal' => null,
            'confirm' => $this->confirm?->toArray(),
            'fields' => array_map(
                static fn (ActionField $field): array => $field->toSchema($request),
                $this->getFields(),
            ),
        ];

        if ($this->type === ActionType::Route) {
            $routeSchema = [
                'method' => $this->routeMethod,
                'dispatch' => $this->routeDispatch->value,
                'open_in_new_tab' => $this->openInNewTab,
                'refresh_after' => $this->refreshAfter,
            ];

            if (! ($this->routeUrl instanceof Closure) && ! ($this->routeParams instanceof Closure)) {
                $staticUrl = $this->resolveRouteUrl(null, $request);

                if ($staticUrl !== null) {
                    $routeSchema['url'] = $staticUrl;
                }
            }

            if (is_array($this->routePayload) && $this->routePayload !== []) {
                $routeSchema['payload'] = $this->routePayload;
            }

            $schema['route'] = $routeSchema;
        } elseif ($this->type === ActionType::Frontend) {
            $schema['frontend'] = [
                'event' => $this->frontendEvent ?? $this->key,
                'data' => is_array($this->frontendData) ? $this->frontendData : [],
            ];
        } elseif ($this->type === ActionType::Modal) {
            $schema['modal'] = [
                'component' => $this->modalComponent ?? '',
                'presentation' => $this->modalPresentation->value,
                'drawer_width' => $this->modalDrawerWidth,
                'props' => is_array($this->modalProps) ? $this->modalProps : [],
                'lazy' => $this->modalLazyProps !== null,
            ];
        }

        if ($forBulk) {
            $schema['match_columns'] = $this->matchColumns;
            $schema['match_reason'] = $this->matchReason;
            $schema['max_records'] = $this->maxRecords;

            if ($this->allowPartialFailures) {
                $schema['allow_partial_failures'] = true;
            }
        }

        if ($this->isAiCallable()) {
            $schema['ai_callable'] = true;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchemaForRow(mixed $row, Request $request, bool $forBulk = false): array
    {
        return $this->toSchema($request, $forBulk);
    }

    private function resolveRouteUrl(mixed $row, Request $request): ?string
    {
        if ($this->routeUrl !== null) {
            if ($this->routeUrl instanceof Closure) {
                $resolved = ($this->routeUrl)($row, $request);

                return is_string($resolved) ? $resolved : null;
            }

            return $this->routeUrl;
        }

        if ($this->routeName !== null) {
            $params = $this->routeParams instanceof Closure
                ? ($this->routeParams)($row, $request)
                : $this->routeParams;

            return route($this->routeName, is_array($params) ? $params : [], false);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function invokeNullTargetHandler(
        callable $callable,
        array $input,
        Request $request,
        ActionContext $context,
    ): mixed {
        $fn = $callable instanceof Closure ? $callable : Closure::fromCallable($callable);
        $params = (new ReflectionFunction($fn))->getParameters();

        if (count($params) >= 4) {
            return $fn(null, $input, $request, $context);
        }

        if (count($params) >= 2) {
            $secondType = $params[1]->getType();

            if ($secondType instanceof ReflectionNamedType && $secondType->getName() === 'array') {
                return $fn(null, $input, $request, $context);
            }
        }

        return $fn($input, $request, $context);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int|string, mixed>
     */
    private function invokeJobArgumentsResolver(
        Closure $resolver,
        mixed $item,
        array $input,
        Request $request,
        ActionContext $context,
    ): array {
        $params = (new ReflectionFunction($resolver))->getParameters();

        if ($item === null && $params !== []) {
            $firstType = $params[0]->getType();

            if ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'array') {
                return (array) $resolver($input, $request, $context);
            }
        }

        return (array) $resolver($item, $input, $request, $context);
    }
}
