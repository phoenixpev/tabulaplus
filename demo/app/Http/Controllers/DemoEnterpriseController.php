<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\User;
use App\Tables\Enterprise\AutoColumnsOrdersTable;
use App\Tables\Enterprise\PolicyOrdersTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Tabula\Security\IdempotencyStore;

/**
 * Controller powering security, realtime/hooks observability, IdempotencyStore replay testing, and Artisan CLI reference.
 */
final class DemoEnterpriseController extends Controller
{
    public const string OBSERVABILITY_CACHE_KEY = 'tabula:demo:observability_events';

    public const int OBSERVABILITY_LIMIT = 15;

    /**
     * Sensitive metadata keys redacted from observability details before caching.
     *
     * @var list<string>
     */
    private const array SENSITIVE_OBSERVABILITY_KEYS = [
        'revealed_value',
        'password',
        'token',
        'secret',
        'tax_id',
        'authorization',
    ];

    /**
     * Recursively redact sensitive keys from observability detail payloads.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function redactSensitiveDetails(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveObservabilityKey($key)) {
                $sanitized[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $sanitized[$key] = self::redactSensitiveDetails($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * Prepend an observability event entry to the bounded demo cache feed.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function recordObservabilityEvent(array $entry): void
    {
        $existing = Cache::get(self::OBSERVABILITY_CACHE_KEY, []);
        $events = is_array($existing) ? array_values($existing) : [];

        $rawDetails = is_array($entry['details'] ?? null) ? $entry['details'] : [];
        /** @var array<string, mixed> $details */
        $details = self::redactSensitiveDetails($rawDetails);

        $normalized = [
            'id' => is_string($entry['id'] ?? null) && $entry['id'] !== '' ? $entry['id'] : Str::uuid()->toString(),
            'event_type' => (string) ($entry['event_type'] ?? 'TableQueryExecuted'),
            'table_name' => (string) ($entry['table_name'] ?? ''),
            'table_class' => (string) ($entry['table_class'] ?? ''),
            'actor' => (string) ($entry['actor'] ?? 'Guest Visitor (guest)'),
            'summary' => (string) ($entry['summary'] ?? ''),
            'details' => $details,
            'occurred_at' => is_string($entry['occurred_at'] ?? null) && $entry['occurred_at'] !== ''
                ? $entry['occurred_at']
                : now()->toIso8601String(),
        ];

        array_unshift($events, $normalized);
        $events = array_slice($events, 0, self::OBSERVABILITY_LIMIT);

        Cache::put(self::OBSERVABILITY_CACHE_KEY, $events, now()->addHours(6));
    }

    /**
     * Determine whether an observability payload key should be redacted.
     */
    private static function isSensitiveObservabilityKey(string $key): bool
    {
        $snakeKey = (string) preg_replace(
            ['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'],
            '$1_$2',
            trim($key),
        );
        $normalized = strtolower(str_replace(['-', ' '], '_', $snakeKey));

        foreach (self::SENSITIVE_OBSERVABILITY_KEYS as $sensitiveKey) {
            if (str_contains($normalized, $sensitiveKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Format a human-readable actor label for observability events.
     */
    public static function formatActorLabel(mixed $user): string
    {
        if ($user instanceof User) {
            $role = $user->role instanceof UserRole
                ? $user->role->value
                : (string) ($user->role ?? 'user');

            return sprintf('%s (%s)', $user->name, $role);
        }

        if (is_object($user) && isset($user->name) && is_string($user->name)) {
            return $user->name;
        }

        return 'Guest Visitor (guest)';
    }

    /**
     * Return the most recent observability events captured in cache.
     *
     * @return list<array{
     *     id: string,
     *     event_type: string,
     *     table_name: string,
     *     table_class: string,
     *     actor: string,
     *     summary: string,
     *     details: array<string, mixed>,
     *     occurred_at: string,
     * }>
     */
    public function recentObservabilityEvents(): array
    {
        $cached = Cache::get(self::OBSERVABILITY_CACHE_KEY, []);

        if (! is_array($cached)) {
            return [];
        }

        return array_values(array_filter($cached, static fn (mixed $item): bool => is_array($item)));
    }

    /**
     * Exercise IdempotencyStore replay and payload-mismatch detection with an Idempotency-Key header.
     */
    public function idempotencyTest(Request $request, IdempotencyStore $idempotency): Response
    {
        return $idempotency->execute($request, 'enterprise_demo', 'idempotency_test', function () use ($request): JsonResponse {
            $validated = $request->validate([
                'reference' => ['nullable', 'string', 'max:64'],
                'note' => ['nullable', 'string', 'max:255'],
            ]);

            $rawReference = $validated['reference'] ?? null;
            $reference = is_string($rawReference) && trim($rawReference) !== ''
                ? trim($rawReference)
                : 'ENT-PING';

            $user = $request->user();
            $actorRole = $user instanceof User
                ? ($user->role instanceof UserRole ? $user->role->value : (string) ($user->role ?? 'user'))
                : 'guest';

            $payload = $request->all();
            ksort($payload);

            return response()->json([
                'ok' => true,
                'execution_id' => Str::uuid()->toString(),
                'reference' => $reference,
                'actor_role' => $actorRole,
                'processed_at' => now()->toIso8601String(),
                'payload_digest' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);
        });
    }

    /**
     * Return JSON observability events feed for live UI refresh.
     */
    public function observability(): JsonResponse
    {
        return response()->json([
            'events' => $this->recentObservabilityEvents(),
        ]);
    }

    /**
     * Return the full reference catalog of all 17 Tabula Artisan CLI commands.
     *
     * @return list<array{
     *     command: string,
     *     signature: string,
     *     category: string,
     *     description: string,
     * }>
     */
    public function cliCommandsReference(): array
    {
        return [
            [
                'command' => 'tabula:install',
                'signature' => 'php artisan tabula:install {--transport=} {--preferences=} {--patch} {--migrate} {--force}',
                'category' => 'Setup',
                'description' => 'Install and configure Tabula for Laravel, Inertia, Vue 3, and Tailwind CSS v4',
            ],
            [
                'command' => 'make:table',
                'signature' => 'php artisan make:table {name} {--model=} {--table=} {--from-table=} {--with-relations} {--with-filters} {--route} {--force}',
                'category' => 'Scaffolding',
                'description' => 'Create a new Tabula table class from a model, schema introspection (--table/--from-table), or blank stub',
            ],
            [
                'command' => 'make:table-component',
                'signature' => 'php artisan make:table-component {name} {--extends=CellComponent} {--row} {--vue} {--interactive} {--force}',
                'category' => 'Scaffolding',
                'description' => 'Create a new Tabula cell or row component',
            ],
            [
                'command' => 'make:table-view',
                'signature' => 'php artisan make:table-view {name} {--vue} {--force}',
                'category' => 'Scaffolding',
                'description' => 'Create a new custom Tabula view mode class and optional Vue layout component',
            ],
            [
                'command' => 'tabula:types',
                'signature' => 'php artisan tabula:types {--output=} {--path=*} {--check}',
                'category' => 'Contracts',
                'description' => 'Generate strict TypeScript definitions for Tabula tables',
            ],
            [
                'command' => 'tabula:doctor',
                'signature' => 'php artisan tabula:doctor {--strict} {--path=*}',
                'category' => 'Diagnostics',
                'description' => 'Inspect Tabula tables for index, eager-load, safety, policy, routing, and peer-dependency issues',
            ],
            [
                'command' => 'tabula:inspect',
                'signature' => 'php artisan tabula:inspect {table}',
                'category' => 'Diagnostics',
                'description' => 'Inspect an AbstractTable definition, drivers, routes, and compiled sample SQL',
            ],
            [
                'command' => 'tabula:diff-components',
                'signature' => 'php artisan tabula:diff-components {--stat} {--component=}',
                'category' => 'Diagnostics',
                'description' => 'Diff locally ejected Tabula Vue components against upstream package versions',
            ],
            [
                'command' => 'tabula:schema',
                'signature' => 'php artisan tabula:schema {table?} {--format=json-schema} {--all} {--output=} {--path=*}',
                'category' => 'Contracts',
                'description' => 'Export JSON Schema (Draft 2020-12) or OpenAPI 3.1 fragments for Tabula tables',
            ],
            [
                'command' => 'tabula:fixtures',
                'signature' => 'php artisan tabula:fixtures {table} {--output=} {--pretty}',
                'category' => 'Testing',
                'description' => 'Export a serialized TableInitialPayload JSON fixture from an AbstractTable',
            ],
            [
                'command' => 'tabula:prune',
                'signature' => 'php artisan tabula:prune',
                'category' => 'Maintenance',
                'description' => 'Prune expired Tabula exports, temporary import files, shareable snapshots, and completed/expired bulk batches.',
            ],
            [
                'command' => 'tabula:run-scheduled-exports',
                'signature' => 'php artisan tabula:run-scheduled-exports {--schedule=} {--force} {--sync} {--now=}',
                'category' => 'Maintenance',
                'description' => 'Evaluate and dispatch due scheduled recurring Tabula table exports',
            ],
            [
                'command' => 'tabula:generate',
                'signature' => 'php artisan tabula:generate {table} {--name=} {--model=} {--with-relations} {--with-filters} {--with-actions} {--route} {--page=} {--dry-run}',
                'category' => 'Scaffolding',
                'description' => 'Generate a Pint-clean, index-aware AbstractTable directly from a database table schema',
            ],
            [
                'command' => 'tabula:run-alerts',
                'signature' => 'php artisan tabula:run-alerts {--alert=} {--table=} {--tenant=} {--dry-run} {--force} {--sync} {--now=}',
                'category' => 'Automations',
                'description' => 'Evaluate and dispatch due threshold and delta table alerts',
            ],
            [
                'command' => 'tabula:approvals:check-sla',
                'signature' => 'php artisan tabula:approvals:check-sla {--chain=} {--table=*} {--path=*}',
                'category' => 'Governance',
                'description' => 'Detect overdue multi-stage approval stages and trigger SLA escalation hooks',
            ],
            [
                'command' => 'tabula:run-import-ingestion',
                'signature' => 'php artisan tabula:run-import-ingestion {--table=} {--pipeline=} {--tenant=} {--max-files=50} {--dry-run} {--sync} {--recover-stale}',
                'category' => 'Imports',
                'description' => 'Scan configured automated import ingestion sources and dispatch drop-in file ingestion jobs',
            ],
            [
                'command' => 'tabula:ai-eval',
                'signature' => 'php artisan tabula:ai-eval {--dataset=} {--table=*} {--capability=*} {--driver=} {--live} {--format=table} {--baseline=} {--update-baseline} {--fail-on-regression} {--dry-run}',
                'category' => 'AI',
                'description' => 'Run golden prompt datasets against the Tabula AI pipeline and report accuracy, fallback rate, latency, and token cost',
            ],
        ];
    }

    /**
     * Props helper for /demo/security.
     *
     * @return array{
     *     encoderMode: string,
     *     guardrailsConfig: array{max_execution_ms: int, max_filter_count: int, max_search_terms: int, throttle: string},
     *     hookTelemetry: array<string, mixed>,
     * }
     */
    public function securityProps(Request $request): array
    {
        return [
            'encoderMode' => app(PolicyOrdersTable::class)->resolveEncoderMode($request),
            'guardrailsConfig' => [
                'max_execution_ms' => 5000,
                'max_filter_count' => 12,
                'max_search_terms' => 6,
                'throttle' => '120,1',
            ],
            'hookTelemetry' => PolicyOrdersTable::hookTelemetry($request),
        ];
    }

    public function realtimeAndHooks(Request $request): InertiaResponse
    {
        return Inertia::render('Demo/RealtimeAndHooks', [
            'autoColumnsTable' => app(AutoColumnsOrdersTable::class)->toInertiaProp($request),
            'hookTelemetry' => PolicyOrdersTable::hookTelemetry($request),
            'recentEvents' => $this->recentObservabilityEvents(),
        ]);
    }

    public function cliReference(): InertiaResponse
    {
        return Inertia::render('Demo/CliReference', [
            'cliCommands' => $this->cliCommandsReference(),
            'generatorExamples' => $this->generatorExamples(),
        ]);
    }

    /**
     * Curated Artisan schema generator preview examples for FEAT-10 on /demo/cli-reference.
     *
     * @return list<array{
     *     title: string,
     *     command: string,
     *     summary: string,
     *     generated_snippet: string,
     * }>
     */
    public function generatorExamples(): array
    {
        return [
            [
                'title' => 'Generate OrdersTable from live SQLite schema',
                'command' => 'php artisan tabula:generate orders --with-relations --with-filters --with-actions --dry-run',
                'summary' => 'Introspects columns, foreign keys (BelongsTo Team/Customer), enum casts, searchable indexes, and starter filters.',
                'generated_snippet' => <<<'PHP'
                TextColumn::make('order_number', 'Order Number')->sortable()->searchable(),
                TextColumn::make('team.name', 'Team')->sortable(),
                TextColumn::make('customer.name', 'Customer')->sortable(),
                EnumColumn::make('status', 'Status')->sortable()->component(EnumCell::make()),
                MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD')->sortable(),
                PHP,
            ],
            [
                'title' => 'Scaffold PlanningTasks table with make:table --table=',
                'command' => 'php artisan make:table PlanningTasksTable --table=demo_planning_tasks --with-relations --route --page=Planning/Index --dry-run',
                'summary' => 'Produces the Table class, Route::table() registration, and Vue 3 <DataTable> Inertia component stub.',
                'generated_snippet' => <<<'PHP'
                Route::table('/planning-tasks', PlanningTasksTable::class)
                    ->name('planning-tasks')
                    ->withPage('Planning/Index');
                PHP,
            ],
        ];
    }
}
