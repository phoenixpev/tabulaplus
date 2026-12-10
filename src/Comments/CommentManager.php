<?php

declare(strict_types=1);

namespace Tabula\Comments;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Comments\Stores\ArrayCommentStore;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Comments\Stores\NullCommentStore;
use Tabula\Contracts\CommentStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ScalarNormalizer;
use Tabula\TabulaManager;

/**
 * Resolves built-in (null, array, database), fake, and custom CommentStore drivers plus tenant scope.
 */
final class CommentManager extends AbstractDriverManager
{
    public const string GLOBAL_TENANT_SCOPE = CommentStoreSupport::GLOBAL_TENANT_SCOPE;

    private ?ArrayCommentStore $arrayStore = null;

    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $name = null, array $options = []): CommentStore
    {
        $tabula = $this->resolveTabulaManager();
        $fake = $tabula->fakeCommentStore();

        if ($fake !== null) {
            return $fake;
        }

        $driverName = ($name !== null && $name !== '')
            ? $name
            : $this->configString('tabula.comments.driver', 'null');

        $driverConfig = array_merge(
            $this->driverConfig('tabula.comments.drivers', $driverName),
            $options,
        );

        $custom = $this->resolveCustomExtension(
            $tabula->commentStoreExtensions(),
            $driverName,
            CommentStore::class,
            'comment store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullCommentStore,
            'array' => $this->arrayStore ??= new ArrayCommentStore,
            'database' => new DatabaseCommentStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                commentsTable: is_string($driverConfig['comments_table'] ?? null) && $driverConfig['comments_table'] !== ''
                    ? $driverConfig['comments_table']
                    : 'tabula_comments',
                mentionsTable: is_string($driverConfig['mentions_table'] ?? null) && $driverConfig['mentions_table'] !== ''
                    ? $driverConfig['mentions_table']
                    : 'tabula_comment_mentions',
                readsTable: is_string($driverConfig['reads_table'] ?? null) && $driverConfig['reads_table'] !== ''
                    ? $driverConfig['reads_table']
                    : 'tabula_comment_reads',
            ),
            default => throw new InvalidArgumentException("Unsupported comment store [{$driverName}]."),
        };
    }

    public function resolveForConfig(?CommentsConfig $config): CommentStore
    {
        if ($config === null) {
            return new NullCommentStore;
        }

        return $this->driver($config->getDriverName(), $config->getDriverOptions());
    }

    public function resolveTenantScope(Request $request, ?CommentsConfig $config = null): ?string
    {
        $dbConfig = $this->driverConfig('tabula.comments.drivers', 'database');
        $resolver = $config?->getScopeResolver()
            ?? ($config?->getDriverOptions()['scope_resolver'] ?? null)
            ?? ($dbConfig['scope_resolver'] ?? null);

        if ($resolver !== null) {
            $value = null;

            if ($resolver instanceof Closure) {
                $value = $resolver($request);
            } elseif (is_string($resolver) && $resolver !== '') {
                $instance = Container::getInstance()->make($resolver);
                $value = is_callable($instance) ? $instance($request) : null;
            } elseif (is_callable($resolver)) {
                $value = $resolver($request);
            }

            $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

            return ($normalized !== null && $normalized !== '') ? $normalized : null;
        }

        return $this->resolvePreferenceManager()->resolveTenantScope($request);
    }

    public function resetArrayStore(): void
    {
        $this->arrayStore?->reset();
        $this->arrayStore = null;
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager($this->resolveTabulaManager());
    }
}
