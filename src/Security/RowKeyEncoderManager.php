<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ScalarNormalizer;
use Tabula\TabulaManager;

/**
 * Resolves configured or custom RowKeyEncoder drivers and canonical row-key scope identifiers.
 */
final class RowKeyEncoderManager extends AbstractDriverManager
{
    public function __construct(?TabulaManager $tabula = null)
    {
        parent::__construct($tabula);
    }

    public function encoder(string $driver): RowKeyEncoder
    {
        $custom = $this->resolveCustomExtension(
            $this->resolveTabulaManager()->rowKeyEncoderExtensions(),
            $driver,
            RowKeyEncoder::class,
            'row key encoder',
        );

        if ($custom !== null) {
            return $custom;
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
        if ($this->resolveTabulaManager()->config('security.bind_row_keys_to_table', true) !== true) {
            return '';
        }

        return $table->name();
    }

    public function routeScope(AbstractTable $table): string
    {
        if ($this->resolveTabulaManager()->config('security.bind_row_keys_to_route_scope', true) !== true) {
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
        $portalScope = $request?->attributes->get(PartnerPortalContext::ATTR_SCOPE);

        if (is_string($portalScope) && trim($portalScope) !== '') {
            return trim($portalScope);
        }

        $portalGrant = $request?->attributes->get(PartnerPortalContext::ATTR_GRANT);

        if ($portalGrant instanceof PartnerPortalGrantRecord) {
            return PartnerPortalContext::portalScopeForGrant($portalGrant->id);
        }

        if ($this->resolveTabulaManager()->config('security.bind_row_keys_to_user', false) !== true) {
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

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = $this->normalizeScopeValue($v);
            }

            return $out;
        }

        return ScalarNormalizer::enumValue($value);
    }
}
