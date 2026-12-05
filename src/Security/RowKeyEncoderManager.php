<?php

declare(strict_types=1);

namespace Tabula\Security;

use BackedEnum;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\TabulaManager;
use UnitEnum;

/**
 * Resolves configured or custom RowKeyEncoder drivers and canonical row-key scope identifiers.
 */
final class RowKeyEncoderManager
{
    public function __construct(
        private readonly TabulaManager $tabula,
    ) {}

    public function encoder(string $driver): RowKeyEncoder
    {
        $extensions = $this->tabula->rowKeyEncoderExtensions();

        if (isset($extensions[$driver])) {
            $resolved = ($extensions[$driver])(Container::getInstance());

            if (! $resolved instanceof RowKeyEncoder) {
                throw new InvalidArgumentException(sprintf(
                    'Custom row key encoder [%s] must implement %s.',
                    $driver,
                    RowKeyEncoder::class,
                ));
            }

            return $resolved;
        }

        $container = Container::getInstance();

        return match ($driver) {
            'encrypted' => $container->make(DeterministicEncryptedRowKeyEncoder::class),
            'plain' => $container->make(PlainRowKeyEncoder::class),
            default => throw new InvalidArgumentException("Unsupported row key encoder driver [{$driver}]."),
        };
    }

    public function tableScope(AbstractTable $table): string
    {
        if ($this->tabula->config('security.bind_row_keys_to_table', true) !== true) {
            return '';
        }

        return $table->name();
    }

    public function routeScope(AbstractTable $table): string
    {
        if ($this->tabula->config('security.bind_row_keys_to_route_scope', true) !== true) {
            return '';
        }

        $params = $table->context()->routeParameters();

        if ($params === []) {
            return '';
        }

        $normalized = [];

        foreach ($params as $key => $value) {
            $normalized[(string) $key] = $this->normalizeScopeValue($value);
        }

        ksort($normalized);

        return json_encode($normalized, JSON_THROW_ON_ERROR);
    }

    public function actorScope(?Request $request): ?string
    {
        if ($this->tabula->config('security.bind_row_keys_to_user', false) !== true) {
            return null;
        }

        $user = $request?->user();

        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();

            return 'user:'.(is_scalar($identifier) ? (string) $identifier : '');
        }

        if ($request !== null && $request->hasSession()) {
            return 'session:'.$request->session()->getId();
        }

        return 'guest';
    }

    private function normalizeScopeValue(mixed $value): mixed
    {
        if ($value instanceof Model) {
            return $value->getRouteKey();
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = $this->normalizeScopeValue($v);
            }

            return $out;
        }

        return $value;
    }
}
