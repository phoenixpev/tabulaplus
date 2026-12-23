<?php

declare(strict_types=1);

namespace Tabula\Portals;

use Illuminate\Http\Request;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;

/**
 * Octane-safe request-scoped context carrying the active partner portal grant, session, and config.
 */
final readonly class PartnerPortalContext
{
    public const string ATTR_GRANT = 'tabula.portal_grant';

    public const string ATTR_SESSION = 'tabula.portal_session';

    public const string ATTR_CONFIG = 'tabula.portal_config';

    public const string ATTR_SCOPE = 'tabula.portal_scope';

    public const string ATTR_ACTOR_ID = 'tabula.actor_id';

    public const string ATTR_CSRF = 'tabula.portal_csrf';

    public function __construct(
        public PartnerPortalGrantRecord $grant,
        public ?PartnerPortalSessionRecord $session = null,
        public ?PartnerPortalConfig $config = null,
    ) {}

    public static function portalScopeForGrant(string $grantId): string
    {
        return 'portal:'.$grantId;
    }

    public static function actorIdForSession(string $grantId, string $sessionId): string
    {
        return 'portal:'.$grantId.':'.$sessionId;
    }

    public static function isPortalRequest(?Request $request): bool
    {
        return $request !== null && $request->attributes->get(self::ATTR_GRANT) !== null;
    }

    public static function grant(?Request $request): ?PartnerPortalGrantRecord
    {
        $grant = $request?->attributes->get(self::ATTR_GRANT);

        return $grant instanceof PartnerPortalGrantRecord ? $grant : null;
    }

    public static function session(?Request $request): ?PartnerPortalSessionRecord
    {
        $session = $request?->attributes->get(self::ATTR_SESSION);

        return $session instanceof PartnerPortalSessionRecord ? $session : null;
    }

    public static function fromRequest(?Request $request): ?self
    {
        $grant = self::grant($request);

        if ($grant === null) {
            return null;
        }

        $config = $request?->attributes->get(self::ATTR_CONFIG);

        return new self(
            grant: $grant,
            session: self::session($request),
            config: $config instanceof PartnerPortalConfig ? $config : null,
        );
    }

    public static function attach(
        Request $request,
        PartnerPortalGrantRecord $grant,
        ?PartnerPortalSessionRecord $session = null,
        ?PartnerPortalConfig $config = null,
        ?string $csrfToken = null,
    ): void {
        $request->attributes->set(self::ATTR_GRANT, $grant);
        $request->attributes->set(self::ATTR_SCOPE, self::portalScopeForGrant($grant->id));

        if ($session !== null) {
            $request->attributes->set(self::ATTR_SESSION, $session);
            $request->attributes->set(self::ATTR_ACTOR_ID, self::actorIdForSession($grant->id, $session->id));
        } else {
            $request->attributes->remove(self::ATTR_SESSION);
            $request->attributes->set(self::ATTR_ACTOR_ID, self::actorIdForSession($grant->id, 'anonymous'));
        }

        if ($config !== null) {
            $request->attributes->set(self::ATTR_CONFIG, $config);
        }

        if ($csrfToken !== null && $csrfToken !== '') {
            $request->attributes->set(self::ATTR_CSRF, $csrfToken);
        }
    }

    public function scopeString(): string
    {
        return self::portalScopeForGrant($this->grant->id);
    }

    public function actorId(): string
    {
        return self::actorIdForSession($this->grant->id, $this->session !== null ? $this->session->id : 'anonymous');
    }

    public function allowsColumn(string $column): bool
    {
        if (! $this->grant->allowsColumn($column)) {
            return false;
        }

        return $this->config === null || in_array($column, $this->config->getAllowedColumns(), true);
    }

    public function allowsEditableColumn(string $column): bool
    {
        if (! $this->allowsColumn($column) || ! $this->grant->allowsEditableColumn($column)) {
            return false;
        }

        return $this->config === null || in_array($column, $this->config->getAllowedEditableColumns(), true);
    }

    public function allowsAction(string $actionKey): bool
    {
        if (! $this->grant->allowsAction($actionKey)) {
            return false;
        }

        return $this->config === null || in_array($actionKey, $this->config->getAllowedActions(), true);
    }

    public function allowsBulkActions(): bool
    {
        return $this->config !== null && $this->config->allowsBulkActions();
    }

    public function allowsAttachmentsView(): bool
    {
        return $this->grant->allowAttachmentsView
            && ($this->config === null || $this->config->allowsAttachmentsView());
    }

    public function allowsAttachmentsUpload(): bool
    {
        return $this->grant->allowAttachmentsUpload
            && ($this->config === null || $this->config->allowsAttachmentsUpload());
    }

    public function allowsAttachmentsDelete(): bool
    {
        return $this->grant->allowAttachmentsDelete
            && ($this->config === null || $this->config->allowsAttachmentsDelete());
    }

    public function allowsCommentsView(): bool
    {
        return $this->grant->allowCommentsView
            && ($this->config === null || $this->config->allowsCommentsView());
    }

    public function allowsCommentsCreate(): bool
    {
        return $this->grant->allowCommentsCreate
            && ($this->config === null || $this->config->allowsCommentsCreate());
    }

    public function allowsExports(?string $format = null): bool
    {
        if (! $this->grant->allowExports) {
            return false;
        }

        if ($this->config !== null && ! $this->config->allowsExports()) {
            return false;
        }

        if ($format === null) {
            return true;
        }

        $normalized = strtolower(trim($format));

        if (! $this->grant->allowsExportFormat($normalized)) {
            return false;
        }

        return $this->config === null || in_array($normalized, $this->config->getAllowedExportFormats(), true);
    }
}
