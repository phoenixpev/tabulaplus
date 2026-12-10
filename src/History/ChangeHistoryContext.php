<?php

declare(strict_types=1);

namespace Tabula\History;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use WeakMap;
use WeakReference;

/**
 * Octane-safe per-request and CLI/queue stack context for observer deduplication and audit metadata propagation.
 */
final class ChangeHistoryContext
{
    /** @var WeakMap<Request, array{
     *     suppress_depth: int,
     *     reason: ?string,
     *     ticket_id: ?string,
     *     approval_request_id: ?string,
     *     approval_chain_key: ?string,
     *     batch_id: ?string,
     *     approval_recorded: array<string, array{fields: list<string>, revert_applied: bool, approval_request_id: ?string, approval_chain_key: ?string, entry_id: ?string}>,
     * }>|null */
    private static ?WeakMap $requestScopes = null;

    /** @var list<WeakReference<Request>> */
    private static array $activeRequestStack = [];

    /** @var list<array{
     *     suppress_depth: int,
     *     reason: ?string,
     *     ticket_id: ?string,
     *     approval_request_id: ?string,
     *     approval_chain_key: ?string,
     *     batch_id: ?string,
     *     approval_recorded: array<string, array{fields: list<string>, revert_applied: bool, approval_request_id: ?string, approval_chain_key: ?string, entry_id: ?string}>,
     * }> */
    private static array $fallbackStack = [];

    /**
     * Execute a write callback while suppressing TabulaChangeHistoryObserver to prevent duplicate entries.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function suppressingObserver(?Request $request, callable $callback): mixed
    {
        if ($request !== null) {
            self::$requestScopes ??= new WeakMap;
            $previous = self::$requestScopes[$request] ?? self::emptyScope();
            $next = $previous;
            $next['suppress_depth']++;
            self::$requestScopes[$request] = $next;
            self::$activeRequestStack[] = WeakReference::create($request);

            try {
                return $callback();
            } finally {
                array_pop(self::$activeRequestStack);
                $current = self::$requestScopes[$request] ?? $next;
                $current['suppress_depth'] = max(0, $current['suppress_depth'] - 1);
                self::$requestScopes[$request] = $current;
            }
        }

        $top = self::$fallbackStack !== [] ? self::$fallbackStack[count(self::$fallbackStack) - 1] : self::emptyScope();
        $top['suppress_depth']++;
        self::$fallbackStack[] = $top;

        try {
            return $callback();
        } finally {
            array_pop(self::$fallbackStack);
        }
    }

    /**
     * Attach audit metadata (reason, ticket ID, approval or batch identifiers) across callbacks cleanly.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withMeta(
        ?Request $request,
        callable $callback,
        ?string $reason = null,
        ?string $ticketId = null,
        ?string $approvalRequestId = null,
        ?string $approvalChainKey = null,
        ?string $batchId = null,
    ): mixed {
        if ($request !== null) {
            self::$requestScopes ??= new WeakMap;
            $previous = self::$requestScopes[$request] ?? self::emptyScope();
            $next = $previous;

            if ($reason !== null) {
                $next['reason'] = $reason;
            }

            if ($ticketId !== null) {
                $next['ticket_id'] = $ticketId;
            }

            if ($approvalRequestId !== null) {
                $next['approval_request_id'] = $approvalRequestId;
            }

            if ($approvalChainKey !== null) {
                $next['approval_chain_key'] = $approvalChainKey;
            }

            if ($batchId !== null) {
                $next['batch_id'] = $batchId;
            }

            self::$requestScopes[$request] = $next;
            self::$activeRequestStack[] = WeakReference::create($request);

            try {
                return $callback();
            } finally {
                array_pop(self::$activeRequestStack);
                self::$requestScopes[$request] = $previous;
            }
        }

        $scope = self::$fallbackStack !== [] ? self::$fallbackStack[count(self::$fallbackStack) - 1] : self::emptyScope();

        if ($reason !== null) {
            $scope['reason'] = $reason;
        }

        if ($ticketId !== null) {
            $scope['ticket_id'] = $ticketId;
        }

        if ($approvalRequestId !== null) {
            $scope['approval_request_id'] = $approvalRequestId;
        }

        if ($approvalChainKey !== null) {
            $scope['approval_chain_key'] = $approvalChainKey;
        }

        if ($batchId !== null) {
            $scope['batch_id'] = $batchId;
        }

        self::$fallbackStack[] = $scope;

        try {
            return $callback();
        } finally {
            array_pop(self::$fallbackStack);
        }
    }

    public static function isObserverSuppressed(?Request $request = null): bool
    {
        $resolved = self::resolveRequest($request);

        if ($resolved !== null && self::$requestScopes !== null && isset(self::$requestScopes[$resolved])) {
            return (self::$requestScopes[$resolved]['suppress_depth'] ?? 0) > 0;
        }

        if (self::$fallbackStack !== []) {
            return (self::$fallbackStack[count(self::$fallbackStack) - 1]['suppress_depth'] ?? 0) > 0;
        }

        return false;
    }

    /**
     * @param  list<string>  $fields
     */
    public static function markApprovalRecorded(
        ?Request $request,
        string $subjectType,
        string $subjectId,
        ?string $approvalRequestId = null,
        ?string $approvalChainKey = null,
        array $fields = [],
        bool $revertApplied = false,
        ?string $entryId = null,
    ): void {
        $resolved = self::resolveRequest($request);
        $subjectKey = "{$subjectType}\0{$subjectId}";

        if ($resolved !== null) {
            self::$requestScopes ??= new WeakMap;
            $scope = self::$requestScopes[$resolved] ?? self::emptyScope();
            $existing = $scope['approval_recorded'][$subjectKey] ?? [
                'fields' => [],
                'revert_applied' => false,
                'approval_request_id' => null,
                'approval_chain_key' => null,
                'entry_id' => null,
            ];

            $scope['approval_recorded'][$subjectKey] = [
                'fields' => array_values(array_unique(array_merge($existing['fields'], $fields))),
                'revert_applied' => $existing['revert_applied'] || $revertApplied,
                'approval_request_id' => $approvalRequestId ?? $existing['approval_request_id'],
                'approval_chain_key' => $approvalChainKey ?? $existing['approval_chain_key'],
                'entry_id' => $entryId ?? $existing['entry_id'],
            ];

            self::$requestScopes[$resolved] = $scope;

            return;
        }

        if (self::$fallbackStack !== []) {
            $idx = count(self::$fallbackStack) - 1;
            $existing = self::$fallbackStack[$idx]['approval_recorded'][$subjectKey] ?? [
                'fields' => [],
                'revert_applied' => false,
                'approval_request_id' => null,
                'approval_chain_key' => null,
                'entry_id' => null,
            ];
            self::$fallbackStack[$idx]['approval_recorded'][$subjectKey] = [
                'fields' => array_values(array_unique(array_merge($existing['fields'], $fields))),
                'revert_applied' => $existing['revert_applied'] || $revertApplied,
                'approval_request_id' => $approvalRequestId ?? $existing['approval_request_id'],
                'approval_chain_key' => $approvalChainKey ?? $existing['approval_chain_key'],
                'entry_id' => $entryId ?? $existing['entry_id'],
            ];
        }
    }

    /**
     * @return array{fields: list<string>, revert_applied: bool, approval_request_id: ?string, approval_chain_key: ?string, entry_id: ?string}
     */
    public static function consumeApprovalRecorded(?Request $request, string $subjectType, string $subjectId): array
    {
        $resolved = self::resolveRequest($request);
        $subjectKey = "{$subjectType}\0{$subjectId}";
        $empty = [
            'fields' => [],
            'revert_applied' => false,
            'approval_request_id' => null,
            'approval_chain_key' => null,
            'entry_id' => null,
        ];

        if ($resolved !== null && self::$requestScopes !== null && isset(self::$requestScopes[$resolved])) {
            $scope = self::$requestScopes[$resolved];
            $recorded = $scope['approval_recorded'][$subjectKey] ?? $empty;
            unset($scope['approval_recorded'][$subjectKey]);
            self::$requestScopes[$resolved] = $scope;

            return $recorded;
        }

        if (self::$fallbackStack !== []) {
            $idx = count(self::$fallbackStack) - 1;
            $recorded = self::$fallbackStack[$idx]['approval_recorded'][$subjectKey] ?? $empty;
            unset(self::$fallbackStack[$idx]['approval_recorded'][$subjectKey]);

            return $recorded;
        }

        return $empty;
    }

    /**
     * @return array{suppress_observer: bool, reason: ?string, ticket_id: ?string, approval_request_id: ?string, approval_chain_key: ?string, batch_id: ?string}
     */
    public static function current(?Request $request = null): array
    {
        $resolved = self::resolveRequest($request);

        if ($resolved !== null && self::$requestScopes !== null && isset(self::$requestScopes[$resolved])) {
            $scope = self::$requestScopes[$resolved];

            return [
                'suppress_observer' => ($scope['suppress_depth'] ?? 0) > 0,
                'reason' => $scope['reason'] ?? null,
                'ticket_id' => $scope['ticket_id'] ?? null,
                'approval_request_id' => $scope['approval_request_id'] ?? null,
                'approval_chain_key' => $scope['approval_chain_key'] ?? null,
                'batch_id' => $scope['batch_id'] ?? null,
            ];
        }

        if (self::$fallbackStack !== []) {
            $scope = self::$fallbackStack[count(self::$fallbackStack) - 1];

            return [
                'suppress_observer' => ($scope['suppress_depth'] ?? 0) > 0,
                'reason' => $scope['reason'] ?? null,
                'ticket_id' => $scope['ticket_id'] ?? null,
                'approval_request_id' => $scope['approval_request_id'] ?? null,
                'approval_chain_key' => $scope['approval_chain_key'] ?? null,
                'batch_id' => $scope['batch_id'] ?? null,
            ];
        }

        return [
            'suppress_observer' => false,
            'reason' => null,
            'ticket_id' => null,
            'approval_request_id' => null,
            'approval_chain_key' => null,
            'batch_id' => null,
        ];
    }

    public static function activeRequest(): ?Request
    {
        return self::resolveRequest(null);
    }

    public static function flush(?Request $request = null): void
    {
        if ($request !== null) {
            if (self::$requestScopes !== null) {
                unset(self::$requestScopes[$request]);
            }

            return;
        }

        self::$requestScopes = new WeakMap;
        self::$activeRequestStack = [];
        self::$fallbackStack = [];
    }

    private static function resolveRequest(?Request $request): ?Request
    {
        if ($request !== null) {
            return $request;
        }

        for ($i = count(self::$activeRequestStack) - 1; $i >= 0; $i--) {
            $ref = self::$activeRequestStack[$i]->get();

            if ($ref instanceof Request) {
                return $ref;
            }
        }

        $container = Container::getInstance();

        if ($container->bound('request')) {
            $req = $container->make('request');

            if ($req instanceof Request && self::$requestScopes !== null && isset(self::$requestScopes[$req])) {
                return $req;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     suppress_depth: int,
     *     reason: ?string,
     *     ticket_id: ?string,
     *     approval_request_id: ?string,
     *     approval_chain_key: ?string,
     *     batch_id: ?string,
     *     approval_recorded: array<string, array{fields: list<string>, revert_applied: bool, approval_request_id: ?string, approval_chain_key: ?string, entry_id: ?string}>,
     * }
     */
    private static function emptyScope(): array
    {
        return [
            'suppress_depth' => 0,
            'reason' => null,
            'ticket_id' => null,
            'approval_request_id' => null,
            'approval_chain_key' => null,
            'batch_id' => null,
            'approval_recorded' => [],
        ];
    }
}
