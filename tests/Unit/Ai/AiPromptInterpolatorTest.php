<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tabula\Ai\Prompts\AiPromptInterpolator;
use Tabula\Ai\Prompts\AiPromptParameter;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Tests\TestCase;

enum SampleStatusWithLabel: string
{
    case Paid = 'paid';
    case PendingReview = 'pending_review';

    public function label(): string
    {
        return match ($this) {
            self::Paid => 'Paid in Full',
            self::PendingReview => 'Pending Review',
        };
    }
}

enum SamplePlainEnum: string
{
    case HighPriority = 'high';
    case LowPriority = 'low';
}

final class AiPromptInterpolatorTest extends TestCase
{
    private AiPromptInterpolator $interpolator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->interpolator = new AiPromptInterpolator;
    }

    public function test_extracts_unique_placeholders_in_first_appearance_order(): void
    {
        $placeholders = $this->interpolator->extractPlaceholders(
            'Show {status} orders for {customer} over {amount} and compare with {status}',
        );

        $this->assertSame(['status', 'customer', 'amount'], $placeholders);
    }

    public function test_parameter_builder_handles_all_option_formats_and_enum_types(): void
    {
        $assoc = AiPromptParameter::enum('status', 'Status')->options([
            'paid' => 'Paid',
            'unpaid' => 'Unpaid',
        ])->toDefinitionArray();
        $this->assertSame([
            ['value' => 'paid', 'label' => 'Paid'],
            ['value' => 'unpaid', 'label' => 'Unpaid'],
        ], $assoc['options']);

        $list = AiPromptParameter::select('tier', 'Tier', ['gold', 'silver'])->toDefinitionArray();
        $this->assertSame([
            ['value' => 'gold', 'label' => 'gold'],
            ['value' => 'silver', 'label' => 'silver'],
        ], $list['options']);

        $numericKeys = AiPromptParameter::enum('code', 'Code', [
            10 => 'Ten',
            20 => 'Twenty',
        ])->toDefinitionArray();
        $this->assertSame([
            ['value' => '10', 'label' => 'Ten'],
            ['value' => '20', 'label' => 'Twenty'],
        ], $numericKeys['options']);

        $mapList = AiPromptParameter::enum('region', 'Region', [
            ['value' => 'na', 'label' => 'North America'],
            ['value' => 'eu', 'label' => 'Europe'],
        ])->toDefinitionArray();
        $this->assertSame([
            ['value' => 'na', 'label' => 'North America'],
            ['value' => 'eu', 'label' => 'Europe'],
        ], $mapList['options']);

        $labeledEnum = AiPromptParameter::enum('enum_labeled', null, SampleStatusWithLabel::class)->toDefinitionArray();
        $this->assertSame([
            ['value' => 'paid', 'label' => 'Paid in Full'],
            ['value' => 'pending_review', 'label' => 'Pending Review'],
        ], $labeledEnum['options']);

        $plainEnum = AiPromptParameter::enum('enum_plain', null, SamplePlainEnum::class)->toDefinitionArray();
        $this->assertSame([
            ['value' => 'high', 'label' => 'High Priority'],
            ['value' => 'low', 'label' => 'Low Priority'],
        ], $plainEnum['options']);

        $fromFilter = AiPromptParameter::fromFilter('status', 'Order Status', 'order_status')->toDefinitionArray();
        $this->assertSame('order_status', $fromFilter['key']);
        $this->assertSame(['type' => 'filter', 'filter_key' => 'status'], $fromFilter['options_source']);
    }

    public function test_parameter_builder_rejects_invalid_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AiPromptParameter::string('InvalidKey');
    }

    public function test_validate_definition_rejects_malformed_placeholders_and_mismatched_parity(): void
    {
        foreach (['Show {Bad} orders', 'Show {{status}} orders', 'Show {1bad} orders', 'Show {bad-key}', 'Show {status', 'Show status}'] as $badTemplate) {
            try {
                $this->interpolator->validateDefinition($badTemplate, [], 500);
                $this->fail("Expected ValidationException for template [{$badTemplate}].");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('template', $e->errors());
            }
        }

        // Missing parameter definition for {status}.
        try {
            $this->interpolator->validateDefinition('Show {status} orders', [], 500);
            $this->fail('Expected ValidationException for missing parameter definition.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parameters', $e->errors());
        }

        // Unreferenced extra parameter definition.
        try {
            $this->interpolator->validateDefinition('Show paid orders', [
                ['key' => 'status', 'type' => 'string'],
            ], 500);
            $this->fail('Expected ValidationException for unreferenced parameter.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parameters', $e->errors());
        }
    }

    public function test_validate_definition_rejects_prototype_pollution_at_any_depth(): void
    {
        foreach (['__proto__', 'constructor', 'prototype'] as $protoKey) {
            try {
                $this->interpolator->validateDefinition('Show {customer}', [
                    [
                        'key' => 'customer',
                        'type' => 'string',
                        'nested' => [$protoKey => ['polluted' => true]],
                    ],
                ], 500);
                $this->fail("Expected prototype pollution rejection for [{$protoKey}].");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('parameters', $e->errors());
            }
        }
    }

    public function test_single_pass_non_recursive_interpolation_and_control_byte_stripping(): void
    {
        $params = $this->interpolator->validateDefinition(
            'Show {status} orders for {customer} over {amount} since {since}',
            [
                AiPromptParameter::enum('status', 'Status', ['paid' => 'Paid'])->toDefinitionArray(),
                AiPromptParameter::string('customer', 'Customer')->maxLength(80)->toDefinitionArray(),
                AiPromptParameter::number('amount', 'Amount')->min(0)->toDefinitionArray(),
                AiPromptParameter::date('since', 'Since')->min('2025-01-01')->max('2027-12-31')->toDefinitionArray(),
            ],
            500,
        );

        $rendered = $this->interpolator->interpolate(
            'Show {status} orders for {customer} over {amount} since {since}',
            $params,
            [
                'status' => 'paid',
                'customer' => "Acme\x00\r\n{status}\tCorp",
                'amount' => '1000.00',
                'since' => '2026-03-15',
            ],
            500,
        );

        $this->assertSame('Show Paid orders for Acme {status} Corp over 1000 since 2026-03-15', $rendered);
    }

    public function test_validates_typed_parameters_defaults_optional_collapsing_and_max_prompt_length(): void
    {
        $params = $this->interpolator->validateDefinition(
            'Show {status} orders for {customer} over {amount} since {since}',
            [
                AiPromptParameter::enum('status', 'Status', ['paid' => 'Paid', 'unpaid' => 'Unpaid'])->default('paid')->toDefinitionArray(),
                AiPromptParameter::string('customer', 'Customer')->optional()->minLength(2)->maxLength(20)->toDefinitionArray(),
                AiPromptParameter::number('amount', 'Amount')->min(10)->max(500)->toDefinitionArray(),
                AiPromptParameter::date('since', 'Since')->min('2026-01-01')->max('2026-12-31')->toDefinitionArray(),
            ],
            500,
        );

        // Missing optional customer & defaulted status uses defaults and collapses whitespace.
        $rendered = $this->interpolator->interpolate(
            'Show {status} orders for {customer} over {amount} since {since}',
            $params,
            [
                'amount' => 25.50,
                'since' => '2026-06-01',
            ],
            500,
        );
        $this->assertSame('Show Paid orders for over 25.5 since 2026-06-01', $rendered);

        // Invalid enum, out-of-range number, invalid calendar date (Feb 30), too-short string.
        try {
            $this->interpolator->interpolate(
                'Show {status} orders for {customer} over {amount} since {since}',
                $params,
                [
                    'status' => 'hacked',
                    'customer' => 'A',
                    'amount' => 9999,
                    'since' => '2026-02-30',
                ],
                500,
            );
            $this->fail('Expected ValidationException for invalid param values.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertArrayHasKey('template_params.status', $errors);
            $this->assertArrayHasKey('template_params.customer', $errors);
            $this->assertArrayHasKey('template_params.amount', $errors);
            $this->assertArrayHasKey('template_params.since', $errors);
        }

        // Max prompt length enforced.
        try {
            $this->interpolator->interpolate(
                'Show {status} orders for {customer} over {amount} since {since}',
                $params,
                [
                    'customer' => 'Acme Corporation',
                    'amount' => 100,
                    'since' => '2026-06-01',
                ],
                30,
            );
            $this->fail('Expected ValidationException when rendered prompt exceeds maxPromptLength.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('prompt', $e->errors());
        }

        // Prototype pollution in runtime template_params rejected.
        try {
            $this->interpolator->interpolate(
                'Show {status} orders',
                [AiPromptParameter::enum('status', 'Status', ['paid' => 'Paid'])->toDefinitionArray()],
                ['status' => 'paid', '__proto__' => ['x' => 1]],
                500,
            );
            $this->fail('Expected prototype pollution rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('template_params', $e->errors());
        }
    }

    public function test_code_template_visibility_callbacks_and_dto_wire_redaction(): void
    {
        $admin = new GenericUser(['id' => 1, 'role' => 'admin']);
        $viewer = new GenericUser(['id' => 2, 'role' => 'viewer']);

        $adminReq = Request::create('/orders');
        $adminReq->setUserResolver(static fn () => $admin);

        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn () => $viewer);

        $tplUserParam = AiPromptTemplate::make('admin_only', 'Admin Only')
            ->template('Show paid orders')
            ->visible(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'admin');

        $this->assertSame('code:admin_only', $tplUserParam->getId());
        $this->assertTrue($tplUserParam->isVisible($adminReq));
        $this->assertFalse($tplUserParam->isVisible($viewerReq));

        $tplReqUser = AiPromptTemplate::make('req_user')
            ->template('Show all')
            ->visible(static fn (Request $req, ?GenericUser $user): bool => $req->is('orders') && $user !== null);
        $this->assertTrue($tplReqUser->isVisible($adminReq));

        $dto = new AiPromptTemplateData(
            id: 'tpl-1',
            title: 'Team Template',
            template: 'Show paid',
            source: 'stored',
            scope: 'team',
            canEdit: false,
            canDelete: false,
            ownerType: 'App\\Models\\User',
            ownerId: '1',
            ownerName: 'Alice',
            tenantScope: 'tenant-1',
            visibleToRoles: ['finance'],
            sharedWithUsers: ['2'],
            sharedWithTeams: ['10'],
        );

        $nonEditorWire = $dto->toWireArray();
        $this->assertArrayNotHasKey('owner_type', $nonEditorWire);
        $this->assertArrayNotHasKey('owner_id', $nonEditorWire);
        $this->assertArrayNotHasKey('tenant_scope', $nonEditorWire);
        $this->assertNull($nonEditorWire['visible_to_roles']);
        $this->assertNull($nonEditorWire['shared_with_teams']);
        $this->assertNull($nonEditorWire['shared_with_users']);
        $this->assertSame('Alice', $nonEditorWire['owner_name']);

        $editorWire = $dto->withPermissions(true, true)->toWireArray();
        $this->assertSame(['finance'], $editorWire['visible_to_roles']);
        $this->assertSame(['10'], $editorWire['shared_with_teams']);
        $this->assertSame(['2'], $editorWire['shared_with_users']);
    }
}
