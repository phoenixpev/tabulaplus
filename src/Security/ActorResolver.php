<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Http\Request;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\PartnerPortalContext;

/**
 * Resolves a stable actor identifier for idempotency, undo tokens, and batch ownership.
 */
final class ActorResolver
{
    public function resolve(Request $request): string
    {
        $attributeActor = $request->attributes->get(PartnerPortalContext::ATTR_ACTOR_ID);

        if ($request->attributes->get(PartnerPortalContext::ATTR_GRANT) !== null) {
            if (is_string($attributeActor) && trim($attributeActor) !== '') {
                return trim($attributeActor);
            }

            $grant = $request->attributes->get(PartnerPortalContext::ATTR_GRANT);

            if ($grant instanceof PartnerPortalGrantRecord) {
                return PartnerPortalContext::actorIdForSession($grant->id, 'anonymous');
            }

            $portalScope = $request->attributes->get(PartnerPortalContext::ATTR_SCOPE);

            if (is_string($portalScope) && trim($portalScope) !== '') {
                return trim($portalScope).':anonymous';
            }

            return 'portal:anonymous';
        }

        $user = $request->user();

        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();

            return 'user:'.(is_scalar($identifier) ? (string) $identifier : '');
        }

        if (is_string($attributeActor) && trim($attributeActor) !== '') {
            return trim($attributeActor);
        }

        if ($request->hasSession()) {
            return 'session:'.$request->session()->getId();
        }

        return 'guest:'.sha1((string) $request->ip().'|'.(string) $request->userAgent());
    }
}
