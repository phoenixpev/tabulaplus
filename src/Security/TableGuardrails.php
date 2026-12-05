<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Throwable;

/**
 * Production query guardrails enforcing statement timeouts, filter/search caps, and per-table GET throttling.
 */
final class TableGuardrails
{
    private ?int $maxExecutionMs = null;

    private ?int $maxFilterCount = null;

    private ?int $maxSearchTerms = null;

    private ?string $throttle = null;

    private function __construct()
    {
        $config = $this->resolveConfig();

        if ($config !== null) {
            $maxMs = $config->get('tabula.guardrails.max_execution_ms');
            $this->maxExecutionMs = is_numeric($maxMs) && (int) $maxMs > 0 ? (int) $maxMs : null;

            $maxFilters = $config->get('tabula.guardrails.max_filter_count', 20);
            $this->maxFilterCount = is_numeric($maxFilters) && (int) $maxFilters > 0 ? (int) $maxFilters : null;

            $maxSearch = $config->get('tabula.guardrails.max_search_terms', 10);
            $this->maxSearchTerms = is_numeric($maxSearch) && (int) $maxSearch > 0 ? (int) $maxSearch : null;

            $throttle = $config->get('tabula.guardrails.throttle');
            $this->throttle = is_string($throttle) && trim($throttle) !== '' ? trim($throttle) : null;
        } else {
            $this->maxFilterCount = 20;
            $this->maxSearchTerms = 10;
        }
    }

    public static function make(): self
    {
        return new self;
    }

    public function maxExecutionMs(?int $ms): self
    {
        $this->maxExecutionMs = $ms !== null && $ms > 0 ? $ms : null;

        return $this;
    }

    public function maxFilterCount(?int $count): self
    {
        $this->maxFilterCount = $count !== null && $count > 0 ? $count : null;

        return $this;
    }

    public function maxSearchTerms(?int $terms): self
    {
        $this->maxSearchTerms = $terms !== null && $terms > 0 ? $terms : null;

        return $this;
    }

    public function throttle(?string $throttle): self
    {
        $this->throttle = $throttle !== null && trim($throttle) !== '' ? trim($throttle) : null;

        return $this;
    }

    public function getMaxExecutionMs(): ?int
    {
        return $this->maxExecutionMs;
    }

    public function getMaxFilterCount(): ?int
    {
        return $this->maxFilterCount;
    }

    public function getMaxSearchTerms(): ?int
    {
        return $this->maxSearchTerms;
    }

    public function getThrottle(): ?string
    {
        return $this->throttle;
    }

    /**
     * Execute a read callback with driver-appropriate statement timeout enforcement.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runWithTimeout(
        ConnectionInterface $connection,
        callable $callback,
        ?string $tableClass = null,
    ): mixed {
        $ms = $this->maxExecutionMs;

        if ($ms === null || $ms <= 0) {
            return $callback();
        }

        $driver = method_exists($connection, 'getDriverName')
            ? (string) $connection->getDriverName()
            : 'sqlite';

        try {
            if ($driver === 'pgsql' && method_exists($connection, 'transaction') && method_exists($connection, 'statement')) {
                return $connection->transaction(static function () use ($connection, $ms, $callback): mixed {
                    if (method_exists($connection, 'transactionLevel') && (int) $connection->transactionLevel() === 1) {
                        $connection->statement('SET TRANSACTION READ ONLY');
                    }

                    $connection->statement(sprintf('SET LOCAL statement_timeout = %d', $ms));

                    return $callback();
                });
            }

            if (in_array($driver, ['mysql', 'mariadb'], true) && method_exists($connection, 'statement')) {
                if ($driver === 'mariadb') {
                    $seconds = max(0.001, round($ms / 1000, 3));
                    $connection->statement(sprintf('SET SESSION max_statement_time = %s', $seconds));

                    try {
                        return $callback();
                    } finally {
                        $connection->statement('SET SESSION max_statement_time = 0');
                    }
                }

                $connection->statement(sprintf('SET SESSION max_execution_time = %d', $ms));

                try {
                    return $callback();
                } finally {
                    $connection->statement('SET SESSION max_execution_time = 0');
                }
            }

            // SQLite has no native per-statement SQL timeout; execute normally as a documented no-op.
            return $callback();
        } catch (QueryException $e) {
            if ($this->isTimeoutException($e)) {
                throw new TableQueryTimeoutException(
                    tableClass: $tableClass,
                    timeoutMs: $ms,
                    previous: $e,
                );
            }

            throw $e;
        }
    }

    /**
     * Inject a MySQL optimizer hint into a compiled SELECT statement when needed.
     */
    public static function mysqlSelectHintSql(string $sql, int $ms): string
    {
        if ($ms <= 0) {
            return $sql;
        }

        return preg_replace('/^select\b/i', "select /*+ MAX_EXECUTION_TIME({$ms}) */", $sql, 1) ?? $sql;
    }

    public function isTimeoutException(Throwable $e): bool
    {
        $sqlState = $e->getCode();
        $message = strtolower($e->getMessage());

        if ((string) $sqlState === '57014') {
            return true;
        }

        if ($e instanceof QueryException && is_array($e->errorInfo ?? null)) {
            $driverState = (string) ($e->errorInfo[0] ?? '');
            $driverCode = (int) ($e->errorInfo[1] ?? 0);

            if ($driverState === '57014' || in_array($driverCode, [1969, 3024], true)) {
                return true;
            }
        }

        return str_contains($message, 'statement timeout')
            || str_contains($message, 'max_statement_time')
            || str_contains($message, 'maximum statement execution time');
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $repo = $container->make('config');

        return $repo instanceof ConfigRepository ? $repo : null;
    }
}
