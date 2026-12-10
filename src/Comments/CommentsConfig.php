<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Closure;
use InvalidArgumentException;
use Tabula\Contracts\MentionCandidateResolver;
use Tabula\Support\ContainerConfig;

/**
 * Fluent opt-in configuration for contextual row and cell comments on a table.
 */
final class CommentsConfig
{
    private const array VALID_DRAWER_WIDTHS = ['md', 'lg', 'xl', '2xl'];

    private ?string $driver = null;

    /** @var array<string, mixed> */
    private array $driverOptions = [];

    private Closure|string|null $scopeResolver = null;

    private bool $cellComments = true;

    /** @var list<string> */
    private array $excludedColumns = [];

    /** @var list<string>|null */
    private ?array $onlyColumns = null;

    private bool $rowIndicator = true;

    private bool $cellIndicators = true;

    private bool $replies = true;

    private bool $resolve = true;

    private bool $unread = true;

    private ?int $editWindowMinutes = null;

    private bool $hasExplicitEditWindow = false;

    private bool $authorDelete = true;

    private bool $moderatorEdit = false;

    private ?int $maxBodyLength = null;

    private ?int $maxMentionsPerComment = null;

    private ?int $maxCommentsPerRow = null;

    private ?int $maxRepliesPerThread = null;

    private string $drawerWidth = 'lg';

    private MentionCandidateResolver|Closure|string|null $mentionResolver = null;

    private bool $hasExplicitMentionResolver = false;

    private Closure|string|null $actorProfileResolver = null;

    private Closure|string|bool|null $authorizeViewUsing = null;

    private Closure|string|bool|null $authorizeCreateUsing = null;

    private Closure|string|bool|null $authorizeResolveUsing = null;

    private Closure|string|bool|null $authorizeModerateUsing = null;

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $driver, array $options = []): self
    {
        $this->driver = ($driver !== null && $driver !== '') ? $driver : null;
        $this->driverOptions = $options;

        return $this;
    }

    public function scopeResolver(Closure|string|null $resolver): self
    {
        $this->scopeResolver = $resolver;

        return $this;
    }

    public function allowCellComments(bool $enabled = true): self
    {
        $this->cellComments = $enabled;

        return $this;
    }

    /**
     * @param  list<string>  $columnKeys
     */
    public function excludeColumns(array $columnKeys): self
    {
        $this->excludedColumns = array_values(array_unique(array_filter(
            $columnKeys,
            static fn (mixed $key): bool => is_string($key) && $key !== '',
        )));

        return $this;
    }

    /**
     * @param  list<string>  $columnKeys
     */
    public function onlyColumns(array $columnKeys): self
    {
        $this->onlyColumns = array_values(array_unique(array_filter(
            $columnKeys,
            static fn (mixed $key): bool => is_string($key) && $key !== '',
        )));

        return $this;
    }

    public function showRowIndicator(bool $show = true): self
    {
        $this->rowIndicator = $show;

        return $this;
    }

    public function showCellIndicators(bool $show = true): self
    {
        $this->cellIndicators = $show;

        return $this;
    }

    public function allowReplies(bool $enabled = true): self
    {
        $this->replies = $enabled;

        return $this;
    }

    public function allowResolve(bool $enabled = true): self
    {
        $this->resolve = $enabled;

        return $this;
    }

    public function trackUnread(bool $enabled = true): self
    {
        $this->unread = $enabled;

        return $this;
    }

    /**
     * Configure author edit window in minutes (`null` = unlimited, `0` = disabled).
     */
    public function allowEditWindowMinutes(?int $minutes = 15): self
    {
        $this->hasExplicitEditWindow = true;
        $this->editWindowMinutes = $minutes !== null ? max(0, $minutes) : null;

        return $this;
    }

    public function allowAuthorDelete(bool $enabled = true): self
    {
        $this->authorDelete = $enabled;

        return $this;
    }

    public function allowModeratorEdit(bool $enabled = false): self
    {
        $this->moderatorEdit = $enabled;

        return $this;
    }

    public function maxBodyLength(int $length = 2000): self
    {
        $this->maxBodyLength = max(1, min(10000, $length));

        return $this;
    }

    public function maxMentionsPerComment(int $max = 10): self
    {
        $this->maxMentionsPerComment = max(0, min(25, $max));

        return $this;
    }

    public function maxCommentsPerRow(int $max = 500): self
    {
        $this->maxCommentsPerRow = max(1, $max);

        return $this;
    }

    public function maxRepliesPerThread(int $max = 100): self
    {
        $this->maxRepliesPerThread = max(1, $max);

        return $this;
    }

    public function drawerWidth(string $width = 'lg'): self
    {
        if (! in_array($width, self::VALID_DRAWER_WIDTHS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid comment drawer width [%s]. Allowed widths: %s.',
                $width,
                implode(', ', self::VALID_DRAWER_WIDTHS),
            ));
        }

        $this->drawerWidth = $width;

        return $this;
    }

    /**
     * @param  MentionCandidateResolver|Closure|class-string<MentionCandidateResolver>|null  $resolver
     */
    public function mentions(MentionCandidateResolver|Closure|string|null $resolver): self
    {
        $this->hasExplicitMentionResolver = true;
        $this->mentionResolver = $resolver;

        return $this;
    }

    public function actorProfileResolver(Closure|string|null $resolver): self
    {
        $this->actorProfileResolver = $resolver;

        return $this;
    }

    public function authorizeView(Closure|string|bool|null $abilityOrCallback): self
    {
        $this->authorizeViewUsing = $abilityOrCallback;

        return $this;
    }

    public function authorizeCreate(Closure|string|bool|null $abilityOrCallback): self
    {
        $this->authorizeCreateUsing = $abilityOrCallback;

        return $this;
    }

    public function authorizeResolve(Closure|string|bool|null $abilityOrCallback): self
    {
        $this->authorizeResolveUsing = $abilityOrCallback;

        return $this;
    }

    public function authorizeModerate(Closure|string|bool|null $abilityOrCallback): self
    {
        $this->authorizeModerateUsing = $abilityOrCallback;

        return $this;
    }

    public function getDriverName(): ?string
    {
        return $this->driver;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDriverOptions(): array
    {
        return $this->driverOptions;
    }

    public function getScopeResolver(): Closure|string|null
    {
        return $this->scopeResolver;
    }

    public function allowsCellComments(): bool
    {
        return $this->cellComments;
    }

    /**
     * @return list<string>
     */
    public function getExcludedColumns(): array
    {
        return $this->excludedColumns;
    }

    /**
     * @return list<string>|null
     */
    public function getOnlyColumns(): ?array
    {
        return $this->onlyColumns;
    }

    public function showsRowIndicator(): bool
    {
        return $this->rowIndicator;
    }

    public function showsCellIndicators(): bool
    {
        return $this->cellIndicators;
    }

    public function allowsReplies(): bool
    {
        return $this->replies;
    }

    public function allowsResolve(): bool
    {
        return $this->resolve;
    }

    public function tracksUnread(): bool
    {
        return $this->unread;
    }

    public function getEditWindowMinutes(): ?int
    {
        if ($this->hasExplicitEditWindow) {
            return $this->editWindowMinutes;
        }

        $configured = ContainerConfig::get('tabula.comments.edit_window_minutes', 15);

        if ($configured === null) {
            return null;
        }

        return is_numeric($configured) ? max(0, (int) $configured) : 15;
    }

    public function allowsAuthorDelete(): bool
    {
        return $this->authorDelete;
    }

    public function allowsModeratorEdit(): bool
    {
        return $this->moderatorEdit;
    }

    public function getMaxBodyLength(): int
    {
        if ($this->maxBodyLength !== null) {
            return $this->maxBodyLength;
        }

        return max(1, min(10000, ContainerConfig::int('tabula.comments.max_body_length', 2000, 1)));
    }

    public function getMaxMentionsPerComment(): int
    {
        if ($this->maxMentionsPerComment !== null) {
            return $this->maxMentionsPerComment;
        }

        return max(0, min(25, ContainerConfig::int('tabula.comments.max_mentions_per_comment', 10, 0)));
    }

    public function getMaxCommentsPerRow(): int
    {
        return $this->maxCommentsPerRow
            ?? ContainerConfig::int('tabula.comments.max_comments_per_row', 500, 1);
    }

    public function getMaxRepliesPerThread(): int
    {
        return $this->maxRepliesPerThread
            ?? ContainerConfig::int('tabula.comments.max_replies_per_thread', 100, 1);
    }

    public function getDrawerWidth(): string
    {
        return $this->drawerWidth;
    }

    public function getMentionResolver(): MentionCandidateResolver|Closure|string|null
    {
        if ($this->hasExplicitMentionResolver) {
            return $this->mentionResolver;
        }

        return ContainerConfig::nullableString('tabula.comments.mention_resolver');
    }

    public function getActorProfileResolver(): Closure|string|null
    {
        return $this->actorProfileResolver
            ?? ContainerConfig::nullableString('tabula.comments.actor_profile_resolver');
    }

    public function getAuthorizeView(): Closure|string|bool|null
    {
        return $this->authorizeViewUsing;
    }

    public function getAuthorizeCreate(): Closure|string|bool|null
    {
        return $this->authorizeCreateUsing;
    }

    public function getAuthorizeResolve(): Closure|string|bool|null
    {
        return $this->authorizeResolveUsing;
    }

    public function getAuthorizeModerate(): Closure|string|bool|null
    {
        return $this->authorizeModerateUsing;
    }

    /**
     * Serialize exact wire TableCommentsSchema block.
     *
     * @param  list<string>  $commentableColumns
     * @return array<string, mixed>
     */
    public function toSchema(
        array $commentableColumns,
        bool $canCreate,
        bool $canResolve,
        bool $canModerate,
        bool $mentionsEnabled,
    ): array {
        return [
            'enabled' => true,
            'allow_cell_comments' => $this->cellComments && $commentableColumns !== [],
            'allow_replies' => $this->replies,
            'allow_resolve' => $this->resolve,
            'track_unread' => $this->unread,
            'mentions_enabled' => $mentionsEnabled && $this->getMaxMentionsPerComment() > 0,
            'show_row_indicator' => $this->rowIndicator,
            'show_cell_indicators' => $this->cellComments && $this->cellIndicators && $commentableColumns !== [],
            'can_create' => $canCreate,
            'can_resolve' => $canResolve,
            'can_moderate' => $canModerate,
            'max_body_length' => $this->getMaxBodyLength(),
            'max_mentions' => $this->getMaxMentionsPerComment(),
            'edit_window_minutes' => $this->getEditWindowMinutes(),
            'drawer_width' => $this->drawerWidth,
            'commentable_columns' => $commentableColumns,
        ];
    }
}
