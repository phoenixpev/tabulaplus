<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Http\Request;

/**
 * Resolves a stable actor identifier for idempotency, undo tokens, and batch ownership.
 */
final class ActorResolver
{
    public function resolve(Request $request): string
    {
        $user = $request->user();

        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();

            return 'user:'.(is_scalar($identifier) ? (string) $identifier : '');
        }

        $attributeActor = $request->attributes->get('tabula.actor_id');

        if (is_string($attributeActor) && trim($attributeActor) !== '') {
            return trim($attributeActor);
        }

        if ($request->hasSession()) {
            return 'session:'.$request->session()->getId();
        }

        return 'guest:'.sha1((string) $request->ip().'|'.(string) $request->userAgent());
    }
}
