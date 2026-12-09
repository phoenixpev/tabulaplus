<?php

declare(strict_types=1);

namespace Tabula\Tests\Fixtures\Approvals;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Actions\TransitionAction;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Components\CellComponent;
use Tabula\Contracts\TablePlugin;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\TableBuilder;
use Tabula\Tabs\TableTab;

/**
 * Isolated zero-collision FEAT-03 & FEAT-14 test doubles under Tabula\Tests\Fixtures\Approvals\*.
 * NEVER declares classes in Tabula\Approvals\* so future branch merges remain conflict-free.
 */
final class FakeApprovalSupport
{
    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    public static function classMap(array $overrides = []): array
    {
        return array_merge([
            'approval_chain' => FakeApprovalChain::class,
            'approval_engine' => FakeApprovalEngine::class,
            'approval_manager' => FakeApprovalManager::class,
            'null_approval_store' => FakeNullApprovalStore::class,
            'database_approval_store' => FakeDatabaseApprovalStore::class,
            'json_column_approval_store' => FakeJsonColumnApprovalStore::class,
            'approval_plugin' => FakeApprovalPlugin::class,
            'approval_filter' => FakeApprovalFilter::class,
            'approval_status_cell' => FakeApprovalStatusCell::class,
            'approval_action' => FakeApprovalAction::class,
            'ai_action_driver' => FakeAiActionDriver::class,
        ], $overrides);
    }

    /**
     * @param  array<string, string>  $classMapOverrides
     */
    public static function activate(
        FakeApprovalManager $manager,
        ?Closure $feat14Resolver = null,
        array $classMapOverrides = [],
    ): void {
        AiApprovalBridge::useClassMapForTesting(self::classMap($classMapOverrides));
        AiApprovalBridge::fakeApprovalManagerForTesting($manager);

        if ($feat14Resolver !== null) {
            AiApprovalBridge::fakeFeat14CapabilitiesForTesting($feat14Resolver);
        }
    }

    public static function migrateApprovalTables(?string $connection = null): void
    {
        $schema = $connection !== null ? Schema::connection($connection) : Schema::getFacadeRoot();
        $schema->dropIfExists('tabula_approval_steps');
        $schema->dropIfExists('tabula_approval_requests');

        $schema->create('tabula_approval_requests', static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('tenant_scope', 191)->default('__global__');
            $table->string('chain_key', 120);
            $table->string('subject_type', 191);
            $table->string('subject_id', 64);
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('submission_attempt')->default(1);
            $table->string('current_stage_key', 120)->nullable();
            $table->unsignedInteger('stage_attempt')->default(1);
            $table->unsignedInteger('quorum_current')->default(0);
            $table->unsignedInteger('quorum_required')->default(1);
            $table->timestamp('stage_started_at')->nullable();
            $table->timestamp('stage_due_at')->nullable();
            $table->string('submitted_by_type', 191)->nullable();
            $table->string('submitted_by_id', 64)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('last_actor_type', 191)->nullable();
            $table->string('last_actor_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_scope', 'chain_key', 'status', 'current_stage_key', 'stage_due_at'], 'tabula_approval_req_queue_idx');
            $table->unique(['tenant_scope', 'chain_key', 'subject_type', 'subject_id'], 'tabula_approval_req_subject_uidx');
        });

        $schema->create('tabula_approval_steps', static function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('approval_request_id', 64);
            $table->unsignedInteger('submission_attempt')->default(1);
            $table->string('stage_key', 120);
            $table->unsignedInteger('stage_attempt')->default(1);
            $table->string('actor_type', 191);
            $table->string('actor_id', 64);
            $table->string('decision', 32);
            $table->text('comment')->nullable();
            $table->boolean('break_glass')->default(false);
            $table->text('break_glass_reason')->nullable();
            $table->string('delegated_from_type', 191)->nullable();
            $table->string('delegated_from_id', 64)->nullable();
            $table->timestamp('acted_at')->nullable();
        });
    }

    public static function addJsonApprovalColumnToOrders(): void
    {
        if (! Schema::hasColumn('orders', 'approval_state')) {
            Schema::table('orders', static function (Blueprint $table): void {
                $table->json('approval_state')->nullable();
            });
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function seedPendingDbRequest(
        Model $subject,
        string $chainKey,
        string $stageKey,
        array $attributes = [],
        ?string $connection = null,
    ): string {
        $id = (string) ($attributes['id'] ?? Str::ulid());
        $db = $connection !== null ? DB::connection($connection) : DB::getFacadeRoot();

        $db->table('tabula_approval_requests')->insert(array_merge([
            'id' => $id,
            'tenant_scope' => '__global__',
            'chain_key' => $chainKey,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'status' => 'pending',
            'submission_attempt' => 1,
            'current_stage_key' => $stageKey,
            'stage_attempt' => 1,
            'quorum_current' => 0,
            'quorum_required' => 1,
            'stage_started_at' => CarbonImmutable::now('UTC')->subHours(12)->toDateTimeString(),
            'stage_due_at' => CarbonImmutable::now('UTC')->addHours(48)->toDateTimeString(),
            'submitted_at' => CarbonImmutable::now('UTC')->subHours(12)->toDateTimeString(),
            'version' => 1,
            'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ], $attributes));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function seedApprovalStep(
        string $approvalRequestId,
        string $stageKey,
        string $actorType,
        string|int $actorId,
        string $decision = 'approve',
        array $attributes = [],
        ?string $connection = null,
    ): string {
        $id = (string) ($attributes['id'] ?? Str::ulid());
        $db = $connection !== null ? DB::connection($connection) : DB::getFacadeRoot();

        $db->table('tabula_approval_steps')->insert(array_merge([
            'id' => $id,
            'approval_request_id' => $approvalRequestId,
            'submission_attempt' => 1,
            'stage_key' => $stageKey,
            'stage_attempt' => 1,
            'actor_type' => $actorType,
            'actor_id' => (string) $actorId,
            'decision' => $decision,
            'comment' => null,
            'break_glass' => false,
            'break_glass_reason' => null,
            'acted_at' => CarbonImmutable::now('UTC')->subHours(1)->toDateTimeString(),
        ], $attributes));

        return $id;
    }
}

final class FakeApprovalEngine {}

final class FakeNullApprovalStore {}

interface FakeAiActionDriver {}

final class FakeMakerCheckerResult
{
    public function __construct(
        public readonly bool $allowed,
        public readonly bool $canBreakGlass = false,
        public readonly ?string $reason = null,
    ) {}
}

final class FakeMakerCheckerGuard
{
    public function __construct(
        private readonly Closure $evaluator,
    ) {}

    public static function blockCreator(string $creatorColumn = 'customer_id', bool $canBreakGlass = false): self
    {
        return new self(static function (Request $request, Model $model) use ($creatorColumn, $canBreakGlass): FakeMakerCheckerResult {
            $user = $request->user();
            $userId = $user !== null && method_exists($user, 'getAuthIdentifier') ? (string) $user->getAuthIdentifier() : '';
            $creatorId = $model->getAttribute($creatorColumn);
            $blocked = $userId !== '' && $creatorId !== null && (string) $creatorId === $userId;

            return new FakeMakerCheckerResult(
                allowed: ! $blocked,
                canBreakGlass: $blocked && $canBreakGlass,
                reason: $blocked ? 'Cannot self-approve your own submission.' : null,
            );
        });
    }

    public function evaluate(Request $request, Model $model): FakeMakerCheckerResult
    {
        return ($this->evaluator)($request, $model);
    }
}

final class FakeDelegationResolution
{
    public function __construct(
        public readonly mixed $delegatedUser = null,
        public readonly ?string $delegatedFromId = null,
    ) {}
}

final class FakeApprovalStage
{
    /** @var list<string> */
    private array $roles = [];

    private ?string $ability = null;

    private ?Closure $authorize = null;

    private int $minApprovals = 1;

    private int|float|null $slaHours = null;

    private bool $allowBreakGlass = false;

    public function __construct(
        private readonly string $key,
        private readonly string $label,
    ) {}

    public static function make(string $key, ?string $label = null): self
    {
        return new self($key, $label ?? Str::headline($key));
    }

    public function authorize(Closure $callback): self
    {
        $this->authorize = $callback;

        return $this;
    }

    public function authorizeAbility(string $ability): self
    {
        $this->ability = $ability;

        return $this;
    }

    /**
     * @param  list<string>|string  $roles
     */
    public function authorizeRole(array|string $roles): self
    {
        $this->roles = is_array($roles) ? array_values($roles) : [$roles];

        return $this;
    }

    public function minApprovals(int $count): self
    {
        $this->minApprovals = max(1, $count);

        return $this;
    }

    public function slaHours(int|float|null $hours): self
    {
        $this->slaHours = $hours;

        return $this;
    }

    public function allowBreakGlass(bool $enabled = true): self
    {
        $this->allowBreakGlass = $enabled;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getMinApprovals(): int
    {
        return $this->minApprovals;
    }

    public function getSlaHours(): int|float|null
    {
        return $this->slaHours;
    }

    public function getAuthorize(): ?Closure
    {
        return $this->authorize;
    }

    public function getAbility(): ?string
    {
        return $this->ability;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getAllowBreakGlass(): bool
    {
        return $this->allowBreakGlass;
    }
}

final class FakeApprovalChain
{
    /** @var list<FakeApprovalStage> */
    private array $stages = [];

    private ?FakeMakerCheckerGuard $makerChecker = null;

    private ?Closure $delegateResolver = null;

    private ?string $storeDriver = null;

    public function __construct(
        private readonly string $key,
    ) {}

    public static function make(string $key): self
    {
        return new self($key);
    }

    /**
     * @param  list<FakeApprovalStage>  $stages
     */
    public function stages(array $stages): self
    {
        $this->stages = $stages;

        return $this;
    }

    public function makerChecker(?FakeMakerCheckerGuard $guard): self
    {
        $this->makerChecker = $guard;

        return $this;
    }

    public function delegateResolver(?Closure $resolver): self
    {
        $this->delegateResolver = $resolver;

        return $this;
    }

    public function storeDriver(?string $driver): self
    {
        $this->storeDriver = $driver;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * @return list<FakeApprovalStage>
     */
    public function getStages(): array
    {
        return $this->stages;
    }

    public function getMakerChecker(): ?FakeMakerCheckerGuard
    {
        return $this->makerChecker;
    }

    public function getDelegateResolver(): ?Closure
    {
        return $this->delegateResolver;
    }

    public function getStoreDriver(): ?string
    {
        return $this->storeDriver;
    }
}

final class FakeApprovalManager
{
    /** @var array<string, object> */
    private array $drivers;

    private string $defaultDriver;

    /**
     * @param  array<string, object>  $drivers
     */
    public function __construct(
        array $drivers = [],
        string $defaultDriver = 'database',
    ) {
        $this->drivers = $drivers !== [] ? $drivers : [
            'database' => new FakeDatabaseApprovalStore,
            'json_column' => new FakeJsonColumnApprovalStore,
            'null' => new FakeNullApprovalStore,
        ];
        $this->defaultDriver = $defaultDriver;
    }

    public function driver(?string $name = null): object
    {
        $resolved = $name ?? $this->defaultDriver;

        if (! isset($this->drivers[$resolved])) {
            throw new InvalidArgumentException("Unknown fake approval store [{$resolved}].");
        }

        return $this->drivers[$resolved];
    }
}

final class FakeApprovalRequestData
{
    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public function __construct(
        public readonly ?string $id,
        public readonly string $status,
        public readonly ?string $currentStageKey,
        public readonly int $submissionAttempt = 1,
        public readonly int $stageAttempt = 1,
        public readonly ?string $stageDueAt = null,
        public readonly ?string $stageStartedAt = null,
        public readonly ?string $submittedAt = null,
        public readonly int $quorumCurrent = 0,
        public readonly int $quorumRequired = 1,
        public readonly array $steps = [],
    ) {}
}

final class FakeDatabaseApprovalStore
{
    public function __construct(
        private readonly string $requestsTable = 'tabula_approval_requests',
        private readonly string $stepsTable = 'tabula_approval_steps',
        private readonly ?string $connection = null,
    ) {}

    public function requestsTable(): string
    {
        return $this->requestsTable;
    }

    public function getRequestsTable(): string
    {
        return $this->requestsTable;
    }

    public function stepsTable(): string
    {
        return $this->stepsTable;
    }

    public function getStepsTable(): string
    {
        return $this->stepsTable;
    }

    public function connection(): ?string
    {
        return $this->connection;
    }

    public function getConnectionName(): ?string
    {
        return $this->connection;
    }

    /**
     * @param  Collection<int, Model>  $models
     * @return array<string, FakeApprovalRequestData>
     */
    public function findManyForModels(FakeApprovalChain $chain, Collection $models, ?string $tenantScope): array
    {
        if ($models->isEmpty()) {
            return [];
        }

        $first = $models->first();

        if (! $first instanceof Model) {
            return [];
        }

        $subjectType = $first->getMorphClass();
        $ids = array_values(array_map(
            static fn (Model $m): string => (string) $m->getKey(),
            $models->all(),
        ));

        $normalizedScope = ($tenantScope !== null && $tenantScope !== '') ? $tenantScope : '__global__';
        $conn = $this->connection !== null ? DB::connection($this->connection) : DB::connection();
        $query = $conn->table($this->requestsTable)
            ->where('tenant_scope', '=', $normalizedScope)
            ->where('chain_key', '=', $chain->getKey())
            ->where('subject_type', '=', $subjectType)
            ->whereIn('subject_id', $ids);

        $map = [];

        foreach ($query->get() as $row) {
            $map[(string) $row->subject_id] = new FakeApprovalRequestData(
                id: (string) $row->id,
                status: (string) $row->status,
                currentStageKey: is_string($row->current_stage_key) ? $row->current_stage_key : null,
                submissionAttempt: (int) $row->submission_attempt,
                stageAttempt: (int) $row->stage_attempt,
                stageDueAt: is_string($row->stage_due_at) ? $row->stage_due_at : null,
                stageStartedAt: is_string($row->stage_started_at) ? $row->stage_started_at : null,
                submittedAt: is_string($row->submitted_at) ? $row->submitted_at : null,
                quorumCurrent: (int) $row->quorum_current,
                quorumRequired: (int) $row->quorum_required,
            );
        }

        return $map;
    }
}

final class FakeJsonColumnApprovalStore
{
    public function __construct(
        private readonly string $column = 'approval_state',
    ) {}

    public function columnForChain(FakeApprovalChain $chain): string
    {
        return $this->column;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    /**
     * @param  Collection<int, Model>  $models
     * @return array<string, FakeApprovalRequestData>
     */
    public function findManyForModels(FakeApprovalChain $chain, Collection $models, ?string $tenantScope): array
    {
        $map = [];

        foreach ($models as $model) {
            $raw = $model->getAttribute($this->column);

            if (is_string($raw) && $raw !== '') {
                $raw = json_decode($raw, true);
            }

            if (! is_array($raw) || ($raw['chain_key'] ?? null) !== $chain->getKey()) {
                continue;
            }

            $steps = is_array($raw['steps'] ?? null) ? array_values(array_filter($raw['steps'], 'is_array')) : [];

            $map[(string) $model->getKey()] = new FakeApprovalRequestData(
                id: is_string($raw['id'] ?? null) ? $raw['id'] : (string) $model->getKey(),
                status: (string) ($raw['status'] ?? 'pending'),
                currentStageKey: is_string($raw['current_stage_key'] ?? null) ? $raw['current_stage_key'] : null,
                submissionAttempt: (int) ($raw['submission_attempt'] ?? 1),
                stageAttempt: (int) ($raw['stage_attempt'] ?? 1),
                stageDueAt: is_string($raw['stage_due_at'] ?? null) ? $raw['stage_due_at'] : null,
                stageStartedAt: is_string($raw['stage_started_at'] ?? null) ? $raw['stage_started_at'] : null,
                submittedAt: is_string($raw['submitted_at'] ?? null) ? $raw['submitted_at'] : null,
                quorumCurrent: (int) ($raw['quorum_current'] ?? 0),
                quorumRequired: (int) ($raw['quorum_required'] ?? 1),
                steps: $steps,
            );
        }

        return $map;
    }
}

final class FakeCustomApprovalStore
{
    /**
     * @param  array<string, FakeApprovalRequestData>  $recordsByKey
     */
    public function __construct(
        private readonly array $recordsByKey,
        private readonly string $statusColumn = 'status',
        private readonly string $pendingStatus = 'pending',
    ) {}

    /**
     * @param  Builder<Model>  $query
     * @param  list<string>  $allStageKeys
     */
    public function applyPendingFilter(Builder $query, FakeApprovalChain $chain, array $allStageKeys, ?string $tenantScope): bool
    {
        $query->where($this->statusColumn, '=', $this->pendingStatus);

        return true;
    }

    /**
     * @param  Collection<int, Model>  $models
     * @return array<string, FakeApprovalRequestData>
     */
    public function findManyForModels(FakeApprovalChain $chain, Collection $models, ?string $tenantScope): array
    {
        $map = [];

        foreach ($models as $model) {
            $key = (string) $model->getKey();

            if (isset($this->recordsByKey[$key])) {
                $map[$key] = $this->recordsByKey[$key];
            }
        }

        return $map;
    }
}

final class FakeApprovalPlugin implements TablePlugin
{
    public function __construct(
        public readonly FakeApprovalChain $chain,
        private readonly bool $registerFilter = false,
        private readonly bool $registerBulkAction = false,
    ) {}

    public function getApprovalChain(): FakeApprovalChain
    {
        return $this->chain;
    }

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
    {
        if ($this->registerFilter) {
            $builder->addFilter(FakeApprovalFilter::make('approval_status')->chain($this->chain));
        }

        if ($this->registerBulkAction) {
            $builder->addBulkAction(FakeApprovalAction::make('review_approval')->chain($this->chain));
        }
    }
}

final class FakeApprovalFilter extends SelectFilter
{
    protected ?FakeApprovalChain $approvalChain = null;

    public function chain(FakeApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        $options = [
            'pending_my_approval' => 'Pending My Approval',
            'pending_any' => 'Any Pending',
            'overdue' => 'SLA Overdue',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
        ];

        foreach ($chain->getStages() as $stage) {
            $options['stage:'.$stage->getKey()] = 'Stage: '.$stage->getLabel();
        }

        return $this->options($options);
    }

    public function getApprovalChain(): ?FakeApprovalChain
    {
        return $this->approvalChain;
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if (! is_string($value) || $value === '' || $this->approvalChain === null) {
            return;
        }

        $chainKey = $this->approvalChain->getKey();
        $model = $query->getModel();
        $subjectType = $model->getMorphClass();
        $pkCol = $model->getQualifiedKeyName();
        $grammar = $query->getQuery()->getGrammar();
        $driver = method_exists($query->getConnection(), 'getDriverName') ? (string) $query->getConnection()->getDriverName() : 'sqlite';
        $wrappedPk = $grammar->wrap($pkCol);
        $pkExpr = in_array($driver, ['mysql', 'mariadb'], true) ? "CAST({$wrappedPk} AS CHAR)" : "CAST({$wrappedPk} AS TEXT)";

        if ($value === 'overdue') {
            $nowStr = CarbonImmutable::now('UTC')->toDateTimeString();
            $query->whereExists(static function ($sub) use ($chainKey, $subjectType, $pkExpr, $nowStr): void {
                $sub->selectRaw('1')
                    ->from('tabula_approval_requests as r')
                    ->where('r.chain_key', '=', $chainKey)
                    ->where('r.subject_type', '=', $subjectType)
                    ->where('r.status', '=', 'pending')
                    ->where('r.stage_due_at', '<=', $nowStr)
                    ->whereRaw("r.subject_id = {$pkExpr}");
            });

            return;
        }

        if ($value === 'pending_my_approval' || $value === 'pending_any') {
            $query->whereExists(static function ($sub) use ($chainKey, $subjectType, $pkExpr): void {
                $sub->selectRaw('1')
                    ->from('tabula_approval_requests as r')
                    ->where('r.chain_key', '=', $chainKey)
                    ->where('r.subject_type', '=', $subjectType)
                    ->where('r.status', '=', 'pending')
                    ->whereRaw("r.subject_id = {$pkExpr}");
            });

            return;
        }

        if (str_starts_with($value, 'stage:')) {
            $stageKey = substr($value, 6);
            $query->whereExists(static function ($sub) use ($chainKey, $subjectType, $pkExpr, $stageKey): void {
                $sub->selectRaw('1')
                    ->from('tabula_approval_requests as r')
                    ->where('r.chain_key', '=', $chainKey)
                    ->where('r.subject_type', '=', $subjectType)
                    ->where('r.status', '=', 'pending')
                    ->where('r.current_stage_key', '=', $stageKey)
                    ->whereRaw("r.subject_id = {$pkExpr}");
            });

            return;
        }

        $query->whereExists(static function ($sub) use ($chainKey, $subjectType, $pkExpr, $value): void {
            $sub->selectRaw('1')
                ->from('tabula_approval_requests as r')
                ->where('r.chain_key', '=', $chainKey)
                ->where('r.subject_type', '=', $subjectType)
                ->where('r.status', '=', $value)
                ->whereRaw("r.subject_id = {$pkExpr}");
        });
    }
}

final class FakeApprovalStatusCell extends CellComponent
{
    private ?FakeApprovalChain $chain = null;

    public function component(): string
    {
        return 'tabula:badge';
    }

    public function chain(FakeApprovalChain $chain): static
    {
        $this->chain = $chain;

        return $this;
    }

    public function getApprovalChain(): ?FakeApprovalChain
    {
        return $this->chain;
    }
}

final class FakeApprovalAction extends TransitionAction
{
    protected ?FakeApprovalChain $approvalChain = null;

    protected bool $allowsPartial = false;

    protected bool $aiCallableFlag = false;

    public function chain(FakeApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        return $this;
    }

    public function getApprovalChain(): ?FakeApprovalChain
    {
        return $this->approvalChain;
    }

    public function allowPartialFailures(bool $enabled = true): static
    {
        $this->allowsPartial = $enabled;

        return parent::allowPartialFailures($enabled);
    }

    public function allowsPartialFailures(): bool
    {
        return $this->allowsPartial;
    }

    public function aiCallable(bool $enabled = true): static
    {
        $this->aiCallableFlag = $enabled;

        return parent::aiCallable($enabled);
    }

    public function isAiCallable(): bool
    {
        return $this->aiCallableFlag;
    }
}

final class FakePendingApprovalTab extends TableTab
{
    private ?FakeApprovalChain $approvalChain = null;

    private bool $pendingMyApproval = true;

    public function chain(FakeApprovalChain $chain): static
    {
        $this->approvalChain = $chain;

        return $this;
    }

    public function getApprovalChain(): ?FakeApprovalChain
    {
        return $this->approvalChain;
    }

    public function forPendingMyApproval(bool $enabled = true): static
    {
        $this->pendingMyApproval = $enabled;

        return $this;
    }

    public function isPendingMyApproval(): bool
    {
        return $this->pendingMyApproval;
    }
}
