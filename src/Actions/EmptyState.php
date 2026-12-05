<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Security\PolicyResolver;
use Tabula\TableConfig;

/**
 * Configurable empty-state copy, icon, and CTA distinguishing empty tables from empty filtered results.
 */
final class EmptyState
{
    private string $heading;

    private string $description;

    private ?string $icon = 'inbox';

    private ?Action $action = null;

    private string $filteredHeading;

    private string $filteredDescription;

    private function __construct()
    {
        $this->heading = trans('tabula::tabula.empty.heading');
        $this->description = trans('tabula::tabula.empty.description');
        $this->filteredHeading = trans('tabula::tabula.empty.filtered_heading');
        $this->filteredDescription = trans('tabula::tabula.empty.filtered_description');
    }

    public static function make(): self
    {
        return new self;
    }

    public function heading(string $heading): self
    {
        $this->heading = $heading;

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function icon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function action(?Action $action): self
    {
        $this->action = $action;

        return $this;
    }

    public function filteredHeading(string $heading): self
    {
        $this->filteredHeading = $heading;

        return $this;
    }

    public function filteredDescription(string $description): self
    {
        $this->filteredDescription = $description;

        return $this;
    }

    public function getAction(): ?Action
    {
        return $this->action;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array{
     *     heading: string,
     *     description: string,
     *     icon: string|null,
     *     action: array<string, mixed>|null,
     *     filtered_heading: string,
     *     filtered_description: string,
     * }
     */
    public function toSchema(Request $request, ?AbstractTable $table = null, ?TableConfig $config = null): array
    {
        $actionSchema = null;

        if ($this->action !== null) {
            $authorized = $table !== null
                ? PolicyResolver::authorizeActionForSchema($this->action, $table, $config ?? $table->resolveConfig(), $request)
                : $this->action->isAuthorizedForSchema($request);

            if ($authorized) {
                $actionSchema = $this->action->toSchema($request);
            }
        }

        return [
            'heading' => $this->heading,
            'description' => $this->description,
            'icon' => $this->icon,
            'action' => $actionSchema,
            'filtered_heading' => $this->filteredHeading,
            'filtered_description' => $this->filteredDescription,
        ];
    }
}
