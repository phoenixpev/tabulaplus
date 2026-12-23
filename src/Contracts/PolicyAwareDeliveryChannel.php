<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tabula\Automations\RecipientPolicy;

/**
 * Companion interface for delivery channels that apply RecipientPolicy when exposing UI target schemas
 * and counting resolved delivery targets at runtime.
 */
interface PolicyAwareDeliveryChannel
{
    /**
     * @return array{mode: string, targets?: list<array{key: string, label: string}>, placeholder?: string}
     */
    public function targetSchemaForPolicy(Request $request, RecipientPolicy $policy): array;

    /**
     * @param  list<string>  $recipients
     */
    public function countResolvedTargets(array $recipients, Authenticatable $owner, Request $request, RecipientPolicy $policy): int;
}
