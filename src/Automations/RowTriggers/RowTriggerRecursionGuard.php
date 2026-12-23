<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use WeakMap;
use WeakReference;

/**
 * Octane-safe per-request and CLI/queue recursion and cycle guard for row-trigger automation chains.
 */
final class RowTriggerRecursionGuard
{
    /** @var WeakMap<Request, array{depth: int, visited: array<string, bool>}>|null */
    private static ?WeakMap $requestScopes = null;

    /** @var list<WeakReference<Request>> */
    private static array $activeRequestStack = [];

    /** @var list<array{depth: int, visited: array<string, bool>}> */
    private static array $fallbackStack = [];

    /**
     * @param  list<string>  $incomingChain
     */
    public static function canEnter(
        ?Request $request,
        string $tableClass,
        string $rowId,
        string $triggerKey,
        int $maxDepth,
        int $incomingDepth = 0,
        array $incomingChain = [],
    ): bool {
        $effectiveMax = max(1, min(5, $maxDepth));
        $scope = self::currentScope($request);
        $currentDepth = max($scope['depth'], max(0, $incomingDepth));

        if ($currentDepth >= $effectiveMax) {
            return false;
        }

        $chainKey = self::chainKey($tableClass, $rowId, $triggerKey);

        if (isset($scope['visited'][$chainKey]) || in_array($chainKey, $incomingChain, true)) {
            return false;
        }

        return true;
    }

    /**
     * Execute a trigger callback with tracked depth and visited-chain cycle detection.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  list<string>  $incomingChain
     * @return TReturn
     */
    public static function run(
        ?Request $request,
        string $tableClass,
        string $rowId,
        string $triggerKey,
        callable $callback,
        int $incomingDepth = 0,
        array $incomingChain = [],
    ): mixed {
        $chainKey = self::chainKey($tableClass, $rowId, $triggerKey);

        $request ??= self::resolveRequest(null);

        if ($request !== null) {
            self::$requestScopes ??= new WeakMap;
            $hadPrevious = isset(self::$requestScopes[$request]);
            $previous = $hadPrevious ? self::$requestScopes[$request] : null;
            $baseScope = $hadPrevious ? self::$requestScopes[$request] : self::currentScope($request);
            $visited = $baseScope['visited'];

            foreach ($incomingChain as $entry) {
                $visited[$entry] = true;
            }
            $visited[$chainKey] = true;

            $next = [
                'depth' => max($baseScope['depth'], max(0, $incomingDepth)) + 1,
                'visited' => $visited,
            ];

            self::$requestScopes[$request] = $next;
            self::$activeRequestStack[] = WeakReference::create($request);

            try {
                return $callback();
            } finally {
                array_pop(self::$activeRequestStack);

                if ($hadPrevious && $previous !== null) {
                    self::$requestScopes[$request] = $previous;
                } else {
                    unset(self::$requestScopes[$request]);
                }
            }
        }

        $previous = self::currentScope(null);

        $visited = $previous['visited'];
        foreach ($incomingChain as $entry) {
            $visited[$entry] = true;
        }
        $visited[$chainKey] = true;

        self::$fallbackStack[] = [
            'depth' => max($previous['depth'], max(0, $incomingDepth)) + 1,
            'visited' => $visited,
        ];

        try {
            return $callback();
        } finally {
            array_pop(self::$fallbackStack);
        }
    }

    public static function currentDepth(?Request $request = null): int
    {
        return self::currentScope($request)['depth'];
    }

    /**
     * @return list<string>
     */
    public static function visitedChain(?Request $request = null): array
    {
        return array_keys(self::currentScope($request)['visited']);
    }

    public static function chainKey(string $tableClass, string $rowId, string $triggerKey): string
    {
        return "{$tableClass}\0{$rowId}\0{$triggerKey}";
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

    /**
     * @return array{depth: int, visited: array<string, bool>}
     */
    private static function currentScope(?Request $request): array
    {
        $resolved = self::resolveRequest($request);

        if ($resolved !== null && self::$requestScopes !== null && isset(self::$requestScopes[$resolved])) {
            return self::$requestScopes[$resolved];
        }

        if (self::$requestScopes !== null) {
            for ($i = count(self::$activeRequestStack) - 1; $i >= 0; $i--) {
                $ref = self::$activeRequestStack[$i]->get();

                if ($ref instanceof Request && isset(self::$requestScopes[$ref])) {
                    return self::$requestScopes[$ref];
                }
            }
        }

        if (self::$fallbackStack !== []) {
            return self::$fallbackStack[count(self::$fallbackStack) - 1];
        }

        return self::emptyScope();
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
     * @return array{depth: int, visited: array<string, bool>}
     */
    private static function emptyScope(): array
    {
        return [
            'depth' => 0,
            'visited' => [],
        ];
    }
}
