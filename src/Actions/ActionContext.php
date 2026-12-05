<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\TableConfig;

/**
 * Execution helper passed to action and undo callbacks for row-key encoding and query-scoped resolution.
 */
final readonly class ActionContext
{
    public function __construct(
        public AbstractTable $table,
        public TableConfig $config,
        public Request $request,
        public RowKeyEncoderManager $rowKeyEncoders,
    ) {}

    public function encodeRowKey(mixed $rowOrId): string
    {
        $rawKey = is_object($rowOrId) || is_array($rowOrId)
            ? data_get($rowOrId, $this->config->getRowKey())
            : $rowOrId;

        if ((! is_int($rawKey) && ! is_string($rawKey)) || $rawKey === '') {
            throw InvalidRowKeyException::malformed();
        }

        return $this->rowKeyEncoders
            ->encoder($this->config->getRowKeyEncoder())
            ->encode(
                $rawKey,
                $this->rowKeyEncoders->tableScope($this->table),
                $this->rowKeyEncoders->routeScope($this->table),
                $this->rowKeyEncoders->actorScope($this->request),
            );
    }

    public function decodeRowKey(string $token): string|int
    {
        return $this->rowKeyEncoders
            ->encoder($this->config->getRowKeyEncoder())
            ->decode(
                $token,
                $this->rowKeyEncoders->tableScope($this->table),
                $this->rowKeyEncoders->routeScope($this->table),
                $this->rowKeyEncoders->actorScope($this->request),
            );
    }

    public function resolveRowOrFail(string $token, bool $withTrashed = false): Model
    {
        $decodedId = $this->decodeRowKey($token);
        $query = $this->table->query();

        if ($withTrashed && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($this->config->getRowKey());
        $model = $query->where($qualifiedKey, $decodedId)->first();

        if (! $model instanceof Model) {
            throw (new ModelNotFoundException)->setModel($query->getModel()::class, [$decodedId]);
        }

        return $model;
    }

    /**
     * @param  list<string>  $tokens
     * @return EloquentCollection<int, Model>
     */
    public function resolveRows(array $tokens, bool $withTrashed = false): EloquentCollection
    {
        if ($tokens === []) {
            return new EloquentCollection;
        }

        $decodedIds = [];

        foreach ($tokens as $token) {
            $decodedIds[] = $this->decodeRowKey($token);
        }

        $query = $this->table->query();

        if ($withTrashed && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }

        $qualifiedKey = $query->getModel()->qualifyColumn($this->config->getRowKey());

        /** @var EloquentCollection<int, Model> $models */
        $models = $query->whereIn($qualifiedKey, array_values(array_unique($decodedIds)))->get();

        return $models;
    }
}
