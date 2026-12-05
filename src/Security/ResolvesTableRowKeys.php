<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\TableContext;

/**
 * Helper trait for host controllers receiving encrypted tb1_... row keys from RouteAction requests.
 */
trait ResolvesTableRowKeys
{
    /**
     * Decode an encrypted row key and resolve the model strictly through the table's authorized query().
     *
     * @param  class-string<AbstractTable<Model>>  $tableClass
     */
    protected function resolveTableRowKey(
        Request $request,
        string $tableClass,
        string $encodedKey,
    ): Model {
        $models = $this->resolveTableRowKeys($request, $tableClass, [$encodedKey]);

        return $models->firstOrFail();
    }

    /**
     * Decode encrypted row keys and load matching models strictly through the table's authorized query().
     *
     * @param  class-string<AbstractTable<Model>>  $tableClass
     * @param  list<string>|string  $keysOrInputField
     * @return EloquentCollection<int, Model>
     */
    protected function resolveTableRowKeys(
        Request $request,
        string $tableClass,
        array|string $keysOrInputField = 'keys',
    ): EloquentCollection {
        $container = Container::getInstance();

        /** @var AbstractTable<Model> $table */
        $table = $container->make($tableClass)->withContext(TableContext::fromRequest($request));
        $config = $table->resolveConfig();

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
        }

        $tokens = is_string($keysOrInputField)
            ? array_values(array_map('strval', (array) $request->input($keysOrInputField, [])))
            : array_values(array_map('strval', $keysOrInputField));

        if ($tokens === []) {
            return new EloquentCollection;
        }

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $container->make(RowKeyEncoderManager::class);
        $encoder = $encoders->encoder($config->getRowKeyEncoder());
        $tableScope = $encoders->tableScope($table);
        $routeScope = $encoders->routeScope($table);
        $actorScope = $encoders->actorScope($request);

        $decodedIds = [];

        foreach ($tokens as $token) {
            if ($token === '') {
                throw InvalidRowKeyException::malformed();
            }

            $decodedIds[] = $encoder->decode($token, $tableScope, $routeScope, $actorScope);
        }

        $query = $table->query();
        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());

        /** @var EloquentCollection<int, Model> $models */
        $models = $query->whereIn($qualifiedKey, array_values(array_unique($decodedIds)))->get();

        return $models;
    }
}
