<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;
use Tabula\Enums\ActionType;

/**
 * Zero-round-trip single-record print action resolving print route/URL or component metadata ("frontend" primitive).
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class PrintRowAction extends Action
{
    protected ?string $printRouteName = null;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $printRouteParams = [];

    protected string|Closure|null $printUrlValue = null;

    protected ?string $printComponentName = null;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $printComponentProps = [];

    protected function setUp(): void
    {
        $this->type = ActionType::Frontend;
        $this->icon = 'printer';
        $this->frontend('tabula:print-row', []);
    }

    /**
     * @param  array<string, mixed>|Closure  $params
     */
    public function printRoute(string $routeName, array|Closure $params = []): static
    {
        $this->printRouteName = $routeName;
        $this->printRouteParams = $params;
        $this->printUrlValue = null;

        return $this->syncFrontendPayload();
    }

    public function printUrl(string|Closure $url): static
    {
        $this->printUrlValue = $url;
        $this->printRouteName = null;

        return $this->syncFrontendPayload();
    }

    /**
     * @param  array<string, mixed>|Closure  $props
     */
    public function printComponent(string $component, array|Closure $props = []): static
    {
        $this->printComponentName = $component;
        $this->printComponentProps = $props;

        return $this->syncFrontendPayload();
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveRowMeta(mixed $row, Request $request): array
    {
        $meta = parent::resolveRowMeta($row, $request);
        $data = [];

        if ($this->printUrlValue instanceof Closure) {
            $url = ($this->printUrlValue)($row, $request);

            if (is_string($url) && $url !== '') {
                $data['url'] = $url;
            }
        } elseif ($this->printRouteName !== null && $this->printRouteParams instanceof Closure) {
            $params = ($this->printRouteParams)($row, $request);
            $data['url'] = route($this->printRouteName, is_array($params) ? $params : [], false);
        }

        if ($this->printComponentProps instanceof Closure) {
            $props = ($this->printComponentProps)($row, $request);

            if (is_array($props)) {
                $data['props'] = $props;

                if ($this->printComponentName !== null) {
                    $data['component'] = $this->printComponentName;
                }
            }
        }

        if ($data !== []) {
            $meta['data'] = array_merge(is_array($meta['data'] ?? null) ? $meta['data'] : [], $data);

            if (isset($data['url'])) {
                $meta['url'] = $data['url'];
            }
        }

        return $meta;
    }

    private function syncFrontendPayload(): static
    {
        $static = [];

        if (is_string($this->printUrlValue) && $this->printUrlValue !== '') {
            $static['url'] = $this->printUrlValue;
        } elseif ($this->printRouteName !== null && is_array($this->printRouteParams)) {
            $static['url'] = route($this->printRouteName, $this->printRouteParams, false);
        }

        if ($this->printComponentName !== null) {
            $static['component'] = $this->printComponentName;
            $static['props'] = is_array($this->printComponentProps) ? $this->printComponentProps : [];
        }

        return $this->frontend('tabula:print-row', $static);
    }
}
