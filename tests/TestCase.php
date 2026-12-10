<?php

declare(strict_types=1);

namespace Tabula\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Tabula\Ai\AiFormattingSchemaBuilder;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\TableAiIntentRouter;
use Tabula\Comments\CommentService;
use Tabula\Comments\Stores\DatabaseCommentStore;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\History\ChangeHistoryContext;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableBuilder;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function tearDown(): void
    {
        TableBuilder::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        AiSchemaSanitizer::flushRequestCache();
        AiFormattingSchemaBuilder::flushRequestCache();
        TableAiIntentRouter::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();
        ChangeHistoryContext::flush();
        FrozenSnapshotSigner::flushRequestCache();
        CommentService::flushRequestCache();
        DatabaseCommentStore::clearTableExistsCache();
        SchemaColumnCache::clear();

        parent::tearDown();

        gc_collect_cycles();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            TabulaServiceProvider::class,
        ];
    }

    /**
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'Tabula' => Tabula::class,
        ];
    }
}
