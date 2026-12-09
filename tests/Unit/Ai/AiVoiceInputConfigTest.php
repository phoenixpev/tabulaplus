<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Columns\TextColumn;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiVoiceInputConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
    }

    public function test_ai_config_voice_defaults_and_opt_in_invariants(): void
    {
        $this->assertSame(30, config('tabula.ai.voice_max_duration_seconds'));
        $this->assertNull(config('tabula.ai.voice_input'));
        $this->assertNull(config('tabula.ai.voice_auto_submit_to_preview'));

        $default = AiConfig::make();
        $this->assertFalse($default->allowsVoiceInput());
        $this->assertFalse($default->allowsVoiceAutoSubmitToPreview());
        $this->assertSame(30, $default->getVoiceMaxDurationSeconds());

        // Auto-submit cannot activate while voiceInput is false.
        $autoWithoutVoice = AiConfig::make()->voiceAutoSubmitToPreview(true);
        $this->assertFalse($autoWithoutVoice->allowsVoiceInput());
        $this->assertFalse($autoWithoutVoice->allowsVoiceAutoSubmitToPreview());

        // Fluent voiceInput enables voice, optional auto-submit, and clamped duration.
        $enabled = AiConfig::make()->voiceInput(true, autoSubmitToPreview: true, maxDurationSeconds: 45);
        $this->assertTrue($enabled->allowsVoiceInput());
        $this->assertTrue($enabled->allowsVoiceAutoSubmitToPreview());
        $this->assertSame(45, $enabled->getVoiceMaxDurationSeconds());

        // Disabling voiceInput immediately turns off both voice input and auto-submit.
        $enabled->voiceInput(false);
        $this->assertFalse($enabled->allowsVoiceInput());
        $this->assertFalse($enabled->allowsVoiceAutoSubmitToPreview());
    }

    public function test_ai_config_voice_duration_clamping_and_no_global_enable_switch(): void
    {
        $this->assertSame(5, AiConfig::make()->voiceMaxDurationSeconds(-10)->getVoiceMaxDurationSeconds());
        $this->assertSame(5, AiConfig::make()->voiceMaxDurationSeconds(4)->getVoiceMaxDurationSeconds());
        $this->assertSame(60, AiConfig::make()->voiceMaxDurationSeconds(61)->getVoiceMaxDurationSeconds());
        $this->assertSame(60, AiConfig::make()->voiceMaxDurationSeconds(999)->getVoiceMaxDurationSeconds());
        $this->assertSame(5, AiConfig::make()->voiceInput(true, maxDurationSeconds: 1)->getVoiceMaxDurationSeconds());
        $this->assertSame(60, AiConfig::make()->voiceInput(true, maxDurationSeconds: 120)->getVoiceMaxDurationSeconds());

        config()->set('tabula.ai.voice_max_duration_seconds', 120);
        config()->set('tabula.ai.voice_input', true);
        config()->set('tabula.ai.voice_auto_submit_to_preview', true);

        $fromHighConfig = AiConfig::make();
        $this->assertSame(60, $fromHighConfig->getVoiceMaxDurationSeconds());
        $this->assertFalse($fromHighConfig->allowsVoiceInput());
        $this->assertFalse($fromHighConfig->allowsVoiceAutoSubmitToPreview());

        config()->set('tabula.ai.voice_max_duration_seconds', 2);
        $this->assertSame(5, AiConfig::make()->getVoiceMaxDurationSeconds());

        config()->set('tabula.ai.voice_max_duration_seconds', 'invalid');
        $this->assertSame(30, AiConfig::make()->getVoiceMaxDurationSeconds());
    }

    public function test_payload_serializer_emits_and_double_gates_voice_input_flags(): void
    {
        $noAiTable = $this->makeTable(null);
        $noAiPayload = $this->serializeTable($noAiTable, Request::create('/orders'));
        $this->assertSame(1, TabulaManager::CONTRACT_VERSION);
        $this->assertSame(1, $noAiPayload['contract_version']);
        $this->assertFalse($noAiPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertNull($noAiPayload['schema']['ai']);

        $defaultQueryTable = $this->makeTable(AiConfig::make()->query(true));
        $defaultQueryPayload = $this->serializeTable($defaultQueryTable, Request::create('/orders'));
        $this->assertFalse($defaultQueryPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertFalse($defaultQueryPayload['schema']['ai']['voice_input']);
        $this->assertFalse($defaultQueryPayload['schema']['ai']['voice_auto_submit_to_preview']);
        $this->assertSame(30, $defaultQueryPayload['schema']['ai']['voice_max_duration_seconds']);

        $voiceOnlyTable = $this->makeTable(AiConfig::make()->query(true)->voiceInput(true));
        $voiceOnlyPayload = $this->serializeTable($voiceOnlyTable, Request::create('/orders'));
        $this->assertTrue($voiceOnlyPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertTrue($voiceOnlyPayload['schema']['ai']['voice_input']);
        $this->assertFalse($voiceOnlyPayload['schema']['ai']['voice_auto_submit_to_preview']);
        $this->assertSame(30, $voiceOnlyPayload['schema']['ai']['voice_max_duration_seconds']);

        $queryDisabledTable = $this->makeTable(AiConfig::make()->query(false)->voiceInput(true, autoSubmitToPreview: true));
        $queryDisabledPayload = $this->serializeTable($queryDisabledTable, Request::create('/orders'));
        $this->assertFalse($queryDisabledPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertNull($queryDisabledPayload['schema']['ai']);

        $summarizeOnlyTable = $this->makeTable(
            AiConfig::make()->query(false)->summarize(true)->voiceInput(true, autoSubmitToPreview: true),
        );
        $summarizeOnlyPayload = $this->serializeTable($summarizeOnlyTable, Request::create('/orders'));
        $this->assertFalse($summarizeOnlyPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertIsArray($summarizeOnlyPayload['schema']['ai']);
        $this->assertFalse($summarizeOnlyPayload['schema']['ai']['voice_input']);
        $this->assertFalse($summarizeOnlyPayload['schema']['ai']['voice_auto_submit_to_preview']);
    }

    public function test_payload_serializer_isolates_voice_authorization_across_requests_for_octane(): void
    {
        $table = $this->makeTable(
            AiConfig::make()
                ->query(true)
                ->summarize(true)
                ->voiceInput(true, autoSubmitToPreview: true, maxDurationSeconds: 45)
                ->authorizeQuery(static fn (?GenericUser $user): bool => ($user?->role ?? null) === 'analyst'),
        );

        $guestRequest = Request::create('/orders');
        $analystRequest = Request::create('/orders');
        $analystRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 10, 'role' => 'analyst']));
        $secondGuestRequest = Request::create('/orders');

        $guestPayload = $this->serializeTable($table, $guestRequest);
        $analystPayload = $this->serializeTable($table, $analystRequest);
        $secondGuestPayload = $this->serializeTable($table, $secondGuestRequest);

        $this->assertFalse($guestPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertFalse($guestPayload['schema']['ai']['voice_input']);
        $this->assertFalse($guestPayload['schema']['ai']['voice_auto_submit_to_preview']);

        $this->assertTrue($analystPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertTrue($analystPayload['schema']['ai']['voice_input']);
        $this->assertTrue($analystPayload['schema']['ai']['voice_auto_submit_to_preview']);
        $this->assertSame(45, $analystPayload['schema']['ai']['voice_max_duration_seconds']);

        $this->assertFalse($secondGuestPayload['schema']['capabilities']['ai_voice_input']);
        $this->assertFalse($secondGuestPayload['schema']['ai']['voice_input']);
        $this->assertFalse($secondGuestPayload['schema']['ai']['voice_auto_submit_to_preview']);
        $this->assertNotSame($guestPayload['schema_hash'], $analystPayload['schema_hash']);
    }

    public function test_strip_payload_for_embed_disables_ai_voice_input(): void
    {
        $table = $this->makeTable(
            AiConfig::make()->query(true)->voiceInput(true, autoSubmitToPreview: true),
            publicEmbed: true,
        );
        $config = $table->resolveConfig();
        $request = Request::create('/orders');
        $payload = $this->serializeTable($table, $request);

        $this->assertTrue($payload['schema']['capabilities']['ai_voice_input']);
        $this->assertIsArray($payload['schema']['ai']);

        $serializer = $this->app->make(TablePayloadSerializer::class);
        $stripped = $serializer->stripPayloadForEmbed($payload, $table, $config, $request);

        $this->assertFalse($stripped['schema']['capabilities']['ai_voice_input']);
        $this->assertFalse($stripped['schema']['capabilities']['ai_query']);
        $this->assertNull($stripped['schema']['ai']);
        $this->assertNull($stripped['endpoints']['ai_query']);
    }

    public function test_voice_input_has_zero_impact_on_ai_schema_sanitizer_and_output_json_schema(): void
    {
        $table = $this->makeTable(null);
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        $sanitizer = new AiSchemaSanitizer;
        $withoutVoice = $sanitizer->buildSchema(
            $table,
            $config,
            AiConfig::make()->query(true)->voiceInput(false),
            $request,
        );
        $withVoice = $sanitizer->buildSchema(
            $table,
            $config,
            AiConfig::make()->query(true)->voiceInput(true, autoSubmitToPreview: true, maxDurationSeconds: 60),
            $request,
        );

        $this->assertSame($withoutVoice->schemaHash, $withVoice->schemaHash);
        $this->assertSame($withoutVoice->toArray(), $withVoice->toArray());
        $this->assertSame($withoutVoice->toOutputJsonSchema(), $withVoice->toOutputJsonSchema());
    }

    public function test_english_voice_translation_keys_are_registered(): void
    {
        $expected = [
            'voice_start' => 'Start voice input',
            'voice_stop' => 'Stop voice input',
            'voice_listening' => 'Listening...',
            'voice_listening_status' => 'Listening for voice query...',
            'voice_ready' => 'Voice input stopped. Review your prompt before submitting.',
            'voice_privacy_notice' => 'Transcribed by your browser. No audio is sent to the server, and queries are never auto-applied.',
            'voice_mode_append' => 'Append',
            'voice_mode_replace' => 'Replace',
            'voice_truncated' => 'Transcript reached the maximum prompt length.',
            'voice_error_permission' => 'Microphone access was blocked. Allow microphone permission in your browser settings and try again.',
            'voice_error_no_speech' => 'No speech was detected. Try speaking closer to your microphone.',
            'voice_error_no_mic' => 'No microphone was found. Check that a microphone is connected and enabled.',
            'voice_error_network' => 'Voice recognition requires a network connection in this browser. Check your connection or type your query.',
            'voice_error_generic' => 'Voice input stopped unexpectedly. Please try again or type your query.',
        ];

        foreach ($expected as $key => $value) {
            $this->assertSame($value, trans("tabula::tabula.ai.{$key}"));
        }

        $this->assertSame(
            'Voice listening limit reached (30 s).',
            trans('tabula::tabula.ai.voice_timeout', ['seconds' => 30]),
        );
        $this->assertSame(
            'Voice recognition is not supported for language ar-SA.',
            trans('tabula::tabula.ai.voice_error_language', ['locale' => 'ar-SA']),
        );
    }

    private function makeTable(?AiConfig $aiConfig, bool $publicEmbed = false): AbstractTable
    {
        return new class($aiConfig, $publicEmbed) extends AbstractTable
        {
            public function __construct(
                private readonly ?AiConfig $aiConfig,
                private readonly bool $publicEmbed,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                if ($this->publicEmbed) {
                    $config->publicEmbed(true);
                }

                if ($this->aiConfig !== null) {
                    $config->ai($this->aiConfig);
                }
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable()->searchable(),
                    TextColumn::make('status')->sortable(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                ];
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTable(AbstractTable $table, Request $request): array
    {
        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-09T00:00:00Z', timezone: 'UTC');
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $execution = $engine->execute($table, $config, $state, $request);

        return $serializer->serialize($table, $config, $state, $execution, $request);
    }
}
