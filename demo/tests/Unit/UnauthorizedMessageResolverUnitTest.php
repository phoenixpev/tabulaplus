<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableConfig;
use Tests\TestCase;

final class UnauthorizedMessageResolverUnitTest extends TestCase
{
    public function test_resolves_guest_and_authenticated_messages_with_generic_and_custom_exceptions(): void
    {
        $guestRequest = Request::create('/orders', 'POST');
        $userRequest = Request::create('/orders', 'POST');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 42]));

        $this->assertSame(
            'Sign in required: guests do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($guestRequest),
        );
        $this->assertSame(
            'Sign in required: guests do not have permission to upload attachments.',
            UnauthorizedMessageResolver::resolve($guestRequest, "  upload attachments \t "),
        );
        $this->assertSame(
            'You do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($userRequest, "  \n "),
        );
        $this->assertSame(
            'You do not have permission to upload attachments.',
            UnauthorizedMessageResolver::resolve($userRequest, 'upload attachments'),
        );

        $custom = new AuthorizationException('Custom fiscal freeze in effect.');
        $this->assertSame(
            'Custom fiscal freeze in effect.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'export data', $custom),
        );

        $laravelDefault = new AuthorizationException('This action is unauthorized.');
        $wrapped = UnauthorizedMessageResolver::exception($userRequest, 'revert changes', $laravelDefault);
        $this->assertSame('You do not have permission to revert changes.', $wrapped->getMessage());
        $this->assertSame($laravelDefault, $wrapped->getPrevious());
    }

    public function test_non_english_locale_without_action_keys_falls_back_to_localized_generic_keys(): void
    {
        $guestRequest = Request::create('/orders', 'GET');
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 11]));

        $originalLocale = app()->getLocale();
        $originalFallback = config('app.fallback_locale');

        try {
            app()->setLocale('fr');
            config()->set('app.fallback_locale', 'de');

            Lang::addLines([
                'tabula.errors.unauthorized' => 'Acces refuse.',
                'tabula.errors.guest_unauthorized' => 'Connexion requise.',
                'tabula.errors.action_unauthorized' => 'tabula::tabula.errors.action_unauthorized',
                'tabula.errors.guest_action_unauthorized' => 'tabula::tabula.errors.guest_action_unauthorized',
            ], 'fr', 'tabula');

            $this->assertSame(
                'Connexion requise.',
                UnauthorizedMessageResolver::resolve($guestRequest, 'export data'),
            );
            $this->assertSame(
                'Acces refuse.',
                UnauthorizedMessageResolver::resolve($userRequest, 'export data'),
            );
        } finally {
            app()->setLocale($originalLocale);
            config()->set('app.fallback_locale', $originalFallback);
        }
    }

    public function test_policy_resolver_preserves_before_hook_and_gate_define_deny_and_isolates_boolean_denials(): void
    {
        Gate::policy(UnitResolverModel::class, UnitResolverDenyPolicy::class);
        Gate::define('unit-dlp-gate', static fn (mixed $user = null): AccessResponse => AccessResponse::deny('Gate blocked download due to compliance hold.'));

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return UnitResolverModel::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('id'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };

        $config = $table->resolveConfig();
        $guestRequest = Request::create('/orders', 'GET');

        $inspection = PolicyResolver::inspectTable($table, $config, $guestRequest);
        $this->assertFalse($inspection['allowed']);
        $this->assertSame('Policy::before denied table view.', $inspection['message']);
        $this->assertSame(
            'Policy::before denied table view.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'view this table'),
        );

        // Consumed once -> cleared on next resolve.
        $this->assertNull(PolicyResolver::consumeLastDenialMessage($guestRequest));

        // Subsequent boolean-false ability clears any stale denial and uses actor-aware fallback.
        $this->assertFalse(PolicyResolver::allows($guestRequest, $config, $table, 'delete'));
        $this->assertSame(
            'Sign in required: guests do not have permission to delete records.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'delete records'),
        );

        // Standalone Gate ability returning Response::deny() is preserved.
        $this->assertFalse(PolicyResolver::allows($guestRequest, $config, $table, 'unit-dlp-gate'));
        $this->assertSame(
            'Gate blocked download due to compliance hold.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'export data'),
        );
    }

    public function test_english_locale_falls_back_cleanly_when_vendor_lang_overrides_use_legacy_strings(): void
    {
        $guestRequest = Request::create('/orders', 'GET');
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 22]));

        Lang::addLines([
            'tabula.errors.unauthorized' => 'This action is unauthorized.',
            'tabula.errors.action_unauthorized' => 'tabula::tabula.errors.action_unauthorized',
            'tabula.errors.guest_unauthorized' => '',
            'tabula.errors.guest_action_unauthorized' => 'tabula::tabula.errors.guest_action_unauthorized',
        ], 'en', 'tabula');

        $this->assertSame(
            'Sign in required: guests do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($guestRequest),
        );
        $this->assertSame(
            'Sign in required: guests do not have permission to manage comments.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'manage comments'),
        );
        $this->assertSame(
            'You do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($userRequest),
        );
        $this->assertSame(
            'You do not have permission to manage comments.',
            UnauthorizedMessageResolver::resolve($userRequest, 'manage comments'),
        );
    }

    public function test_unconditional_policy_before_does_not_shadow_gate_define_when_ability_method_is_absent(): void
    {
        Gate::policy(UnitBeforeTestModel::class, UnitBeforeAlwaysDenyPolicy::class);
        Gate::define('unit-gate-fallback-ability', static fn (mixed $user = null): AccessResponse => AccessResponse::deny('Gate hook blocked export due to DLP rule.'));

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return UnitBeforeTestModel::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('id'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };

        $config = $table->resolveConfig();
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 5]));

        $this->assertFalse(PolicyResolver::authorizeTable($table, $config, $userRequest));
        $this->assertSame(
            'Audit embargo active: policy::before denied access.',
            UnauthorizedMessageResolver::resolve($userRequest, 'view this table'),
        );

        $this->assertFalse(PolicyResolver::allows($userRequest, $config, $table, 'unit-gate-fallback-ability'));
        $this->assertSame(
            'Gate hook blocked export due to DLP rule.',
            UnauthorizedMessageResolver::resolve($userRequest, 'export data'),
        );
    }
}

final class UnitResolverModel extends Model {}

final class UnitBeforeTestModel extends Model {}

final class UnitBeforeAlwaysDenyPolicy
{
    public function before(mixed $user = null, string $ability = ''): AccessResponse
    {
        return AccessResponse::deny('Audit embargo active: policy::before denied access.');
    }

    public function viewAny(mixed $user = null): bool
    {
        return true;
    }
}

final class UnitResolverDenyPolicy
{
    public function before(mixed $user = null, string $ability = ''): ?AccessResponse
    {
        if ($ability === 'viewAny') {
            return AccessResponse::deny('Policy::before denied table view.');
        }

        return null;
    }

    public function viewAny(mixed $user = null): bool
    {
        return true;
    }

    public function delete(mixed $user = null, ?UnitResolverModel $model = null): bool
    {
        return false;
    }
}
