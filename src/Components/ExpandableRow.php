<?php

declare(strict_types=1);

namespace Tabula\Components;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;

/**
 * RowComponent enabling expandable inline panels or slide-over detail drawers with actions and scoped sub-tables.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends RowComponent<TRow>
 */
class ExpandableRow extends RowComponent
{
    private const array VALID_DRAWER_WIDTHS = ['md', 'lg', 'xl', '2xl'];

    protected ExpandMode $mode = ExpandMode::Lazy;

    protected bool $allowMultiple = false;

    protected DetailPresentation $presentation = DetailPresentation::Inline;

    protected string $drawerWidth = 'lg';

    protected ?string $detailComponent = null;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected ?Closure $detailCallback = null;

    public function component(): string
    {
        return 'tabula:expandable-row';
    }

    public function mode(ExpandMode $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    public function getMode(): ExpandMode
    {
        return $this->mode;
    }

    public function allowMultiple(bool $allow = true): static
    {
        $this->allowMultiple = $allow;

        return $this;
    }

    public function allowsMultiple(): bool
    {
        return $this->allowMultiple;
    }

    public function presentation(DetailPresentation $presentation): static
    {
        $this->presentation = $presentation;

        return $this;
    }

    public function getPresentation(): DetailPresentation
    {
        return $this->presentation;
    }

    public function drawerWidth(string $width): static
    {
        if (! in_array($width, self::VALID_DRAWER_WIDTHS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid drawer width [%s]. Allowed widths: %s.',
                $width,
                implode(', ', self::VALID_DRAWER_WIDTHS),
            ));
        }

        $this->drawerWidth = $width;

        return $this;
    }

    public function getDrawerWidth(): string
    {
        return $this->drawerWidth;
    }

    public function detailComponent(?string $component): static
    {
        $this->detailComponent = $component;

        return $this;
    }

    public function getDetailComponent(): ?string
    {
        return $this->detailComponent;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function detail(Closure $callback): static
    {
        $this->detailCallback = $callback;

        return $this;
    }

    public function hasDetailCallback(): bool
    {
        return $this->detailCallback !== null;
    }

    /**
     * @param  TRow  $row
     */
    public function isExpandableFor(mixed $row, Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $callback = $this->authorize;
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($row, $request);
        }

        if (count($params) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $callback($request);
        }

        return (bool) $callback($request, $row);
    }

    /**
     * @param  TRow  $row
     */
    public function buildDetail(mixed $row, Request $request): RowDetail
    {
        $detail = new RowDetail($row, $request);

        if ($this->detailCallback === null) {
            return $detail;
        }

        $callback = $this->detailCallback;
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            $callback();

            return $detail;
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === RowDetail::class) {
            $callback($detail, $row, $request);

            return $detail;
        }

        $callback($detail, $row, $request);

        return $detail;
    }

    /**
     * @return array{
     *     mode: string,
     *     allow_multiple: bool,
     *     presentation: string,
     *     drawer_width: string,
     *     detail_component: string|null,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            'mode' => $this->mode->value,
            'allow_multiple' => $this->allowMultiple,
            'presentation' => $this->presentation->value,
            'drawer_width' => $this->drawerWidth,
            'detail_component' => $this->detailComponent,
        ];
    }
}
