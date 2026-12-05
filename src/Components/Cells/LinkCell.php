<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Closure;
use Illuminate\Http\Request;

/**
 * Clickable link cell component ("tabula:link") supporting Inertia visits or external anchor navigation.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends TextCell<TRow>
 */
class LinkCell extends TextCell
{
    protected string|Closure|null $urlResolver = null;

    protected bool $inertia = true;

    protected bool $external = false;

    public function component(): string
    {
        return 'tabula:link';
    }

    public function url(string|Closure|null $url): static
    {
        $this->urlResolver = $url;

        return $this;
    }

    public function inertia(bool $enabled = true): static
    {
        $this->inertia = $enabled;

        return $this;
    }

    public function external(bool $enabled = true): static
    {
        $this->external = $enabled;

        if ($enabled) {
            $this->inertia = false;
        }

        return $this;
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     inertia: bool,
     *     external: bool,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'inertia' => $this->inertia,
            'external' => $this->external,
        ];
    }

    /**
     * @return array{url?: string}
     */
    public function rowProps(mixed $row, mixed $value, Request $request): array
    {
        if ($this->urlResolver === null) {
            return [];
        }

        $url = $this->urlResolver instanceof Closure
            ? ($this->urlResolver)($row, $value, $request)
            : $this->urlResolver;

        return is_string($url) && $url !== '' ? ['url' => $url] : [];
    }
}
