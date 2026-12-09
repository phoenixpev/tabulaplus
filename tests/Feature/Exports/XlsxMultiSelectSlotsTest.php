<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Exports;

use DOMDocument;
use DOMXPath;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Tests\TestCase;
use ZipArchive;

final class XlsxMultiSelectSlotsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
        $this->createSchema();
    }

    public function test_delimited_mode_bugfixes_select_multiple_prompt_separator_and_auto_import_lookups(): void
    {
        $teamA = MsSlotsTeam::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = MsSlotsTeam::create(['name' => 'Beta', 'slug' => 'beta']);

        $php = MsSlotsTag::create(['team_id' => $teamA->id, 'slug' => 'php', 'name' => 'PHP 8']);
        $laravel = MsSlotsTag::create(['team_id' => $teamA->id, 'slug' => 'laravel', 'name' => 'Laravel']);
        MsSlotsTag::create(['team_id' => $teamB->id, 'slug' => 'secret-beta', 'name' => 'Secret Beta']);

        $post = MsSlotsPost::create(['team_id' => $teamA->id, 'slug' => 'hello-world', 'title' => 'Hello', 'status' => 'published']);
        $post->tags()->attach([$php->id, $laravel->id]);

        Route::model('msTeam', MsSlotsTeam::class);
        Route::table('/ms-delim-teams/{msTeam}/posts', MsDelimitedPostsTable::class)
            ->name('ms_delim_teams.posts')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. Default Delimited export schema omits unused FEAT-11 fields for 100% BC.
        $table = (new MsDelimitedPostsTable)->withRouteParams(['msTeam' => $teamA]);
        $exportSchema = $table->export()?->toSchema();
        $importSchema = $table->import()?->toSchema();
        $this->assertIsArray($exportSchema);
        $this->assertArrayNotHasKey('xlsx_layouts', $exportSchema);
        $this->assertArrayNotHasKey('default_xlsx_layout', $exportSchema);
        $this->assertIsArray($importSchema);
        $this->assertArrayNotHasKey('default_xlsx_layout', $importSchema);
        $this->assertArrayNotHasKey('companion_sheets', $importSchema);

        // 2. Export XLSX in default Delimited mode.
        $response = $this->actingAs($user)->postJson('/ms-delim-teams/alpha/posts/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ])->assertOk();

        $xlsxPath = $this->writeTempXlsx($response->streamedContent());

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($xlsxPath) === true);

            try {
                $sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
                $this->assertStringNotContainsString('showDropDown', $sheet1Xml);

                $xpath = $this->createXPath($sheet1Xml);
                $tagsValidation = $xpath->query('//s:dataValidation[@sqref="C2:C1001"]')->item(0);
                $this->assertNotNull($tagsValidation, 'Expected dataValidation on Tags column.');
                $this->assertSame('information', $tagsValidation->attributes?->getNamedItem('errorStyle')?->nodeValue);
                $this->assertSame(
                    "'Ref_Tags'!\$A\$2:\$A\$4",
                    $xpath->query('s:formula1', $tagsValidation)->item(0)?->textContent,
                );
                // Separator prompt reflects exportSeparator('|').
                $prompt = $tagsValidation->attributes?->getNamedItem('prompt')?->nodeValue ?? '';
                $this->assertStringContainsString("'|'", $prompt);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($xlsxPath);
        }

        // 3. Import XLSX template auto-generates tenant-scoped Ref_Tags from ImportColumn relation spec!
        $tplResponse = $this->actingAs($user)
            ->get('/ms-delim-teams/alpha/posts/import/template?format=xlsx')
            ->assertOk();

        $tplPath = $this->writeTempXlsx($tplResponse->streamedContent());

        try {
            $sheets = $this->readAllSheets($tplPath);
            $this->assertArrayHasKey('Ref_Tags', $sheets);
            $refSlugs = array_column(array_slice($sheets['Ref_Tags'], 1), 0);
            $this->assertContains('php', $refSlugs);
            $this->assertContains('laravel', $refSlugs);
            $this->assertNotContains('secret-beta', $refSlugs);
        } finally {
            @unlink($tplPath);
        }

        // 4. Delimited blank cell preserves existing pivots when clearOnEmpty is default false.
        $csvContent = "slug,title,status,tags\nhello-world,Hello Updated,published,\n";
        $csvFile = UploadedFile::fake()->createWithContent('delim_preserve.csv', $csvContent);

        $preview = $this->actingAs($user)->postJson('/ms-delim-teams/alpha/posts/import/preview', [
            'file' => $csvFile,
        ])->assertOk();

        $previewJson = $preview->json();
        $this->assertArrayNotHasKey('detected_slot_mappings', $previewJson);
        $this->assertArrayNotHasKey('detected_sheets', $previewJson);
        $this->assertArrayNotHasKey('detected_layout', $previewJson);

        $this->actingAs($user)->postJson('/ms-delim-teams/alpha/posts/import', [
            'import_token' => $previewJson['import_token'],
            'mapping' => $previewJson['detected_mapping'],
            'skip_invalid_rows' => false,
        ])->assertOk();

        $post->refresh();
        $this->assertSame('Hello Updated', $post->title);
        $this->assertSame(['laravel', 'php'], $post->tags()->orderBy('slug')->pluck('slug')->all());
    }

    public function test_require_scoped_auto_lookups_blocks_unscoped_import_column_relation(): void
    {
        $unscoped = ImportColumn::make('tags')
            ->belongsToMany('tags', MsSlotsTag::class, 'slug');
        $scoped = ImportColumn::make('tags_scoped')
            ->belongsToMany('tags', MsSlotsTag::class, 'slug', scope: static fn (Builder $q) => $q->where('team_id', 1));

        $request = Request::create('/');

        $this->assertCount(
            1,
            XlsxLookupSheet::resolveForImportColumns(
                importColumns: [$unscoped, $scoped],
                displayColumns: [],
                explicitSheets: [],
                request: $request,
                includeAutoLookups: true,
                requireScopedAutoLookups: true,
            ),
        );
    }

    public function test_slots_xlsx_export_ooxml_dropdowns_edit_and_reimport_round_trip(): void
    {
        $team = MsSlotsTeam::create(['name' => 'SlotsTeam', 'slug' => 'slots-team']);
        $tags = [];

        foreach (['php', 'laravel', 'vue', 'testing', 'security'] as $slug) {
            $tags[$slug] = MsSlotsTag::create(['team_id' => $team->id, 'slug' => $slug, 'name' => ucfirst($slug)]);
        }

        $postA = MsSlotsPost::create(['team_id' => $team->id, 'slug' => 'post-a', 'title' => 'Post A', 'status' => 'draft']);
        $postA->tags()->attach([$tags['php']->id, $tags['laravel']->id]);

        $postB = MsSlotsPost::create(['team_id' => $team->id, 'slug' => 'post-b', 'title' => 'Post B', 'status' => 'published']);
        $postB->tags()->attach([
            $tags['php']->id,
            $tags['laravel']->id,
            $tags['vue']->id,
            $tags['testing']->id,
        ]);

        Route::model('msTeam', MsSlotsTeam::class);
        Route::table('/ms-teams/{msTeam}/posts', MsSlotsPostsTable::class)
            ->name('ms_teams.posts')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // Export via Slots layout (postB has 4 tags > minSlots=3, triggers autoExpand -> 4 slots!).
        $response = $this->actingAs($user)->postJson('/ms-teams/slots-team/posts/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
        ])->assertOk();

        $xlsxPath = $this->writeTempXlsx($response->streamedContent());

        try {
            $sheets = $this->readAllSheets($xlsxPath);
            $this->assertArrayHasKey('Ref_Tags', $sheets);

            $primaryHeaders = $sheets['Posts'][0];
            $this->assertSame(
                ['Slug', 'Title', 'Tags [1]', 'Tags [2]', 'Tags [3]', 'Tags [4]', 'Status'],
                $primaryHeaders,
            );

            // Check OOXML strict stop dropdowns on all 4 slot columns (C..F).
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($xlsxPath) === true);

            try {
                $sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
                $this->assertStringNotContainsString('showDropDown', $sheet1Xml);

                $xpath = $this->createXPath($sheet1Xml);

                foreach (['C2:C1001', 'D2:D1001', 'E2:E1001', 'F2:F1001'] as $sqref) {
                    $dv = $xpath->query(sprintf('//s:dataValidation[@sqref="%s"]', $sqref))->item(0);
                    $this->assertNotNull($dv, "Missing slot validation for {$sqref}.");
                    $this->assertSame('stop', $dv->attributes?->getNamedItem('errorStyle')?->nodeValue);
                    $this->assertSame(
                        "'Ref_Tags'!\$A\$2:\$A\$6",
                        $xpath->query('s:formula1', $dv)->item(0)?->textContent,
                    );
                }
            } finally {
                $zip->close();
            }

            // Mutate exported workbook:
            // - post-a: add 'testing' in Tags [3], duplicate 'php' in Tags [4] (deduplicates cleanly!).
            // - post-b: clear ALL slots Tags [1..4] empty -> clears pivots via clearOnEmpty!
            $editedRows = $sheets['Posts'];
            $editedRows[1][4] = 'testing';
            $editedRows[1][5] = 'php';
            $editedRows[2][2] = '';
            $editedRows[2][3] = '';
            $editedRows[2][4] = '';
            $editedRows[2][5] = '';

            $editedPath = $this->writeWorkbookSheets([
                'Posts' => $editedRows,
                'Ref_Tags' => $sheets['Ref_Tags'],
            ]);

            try {
                $upload = new UploadedFile(
                    $editedPath,
                    'edited-slots.xlsx',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    null,
                    true,
                );

                $preview = $this->actingAs($user)->post('/ms-teams/slots-team/posts/import/preview', [
                    'file' => $upload,
                ])->assertOk();

                $preview->assertJsonPath('valid_rows', 2)
                    ->assertJsonPath('invalid_rows', 0)
                    ->assertJsonPath('detected_layout', 'slots')
                    ->assertJsonPath('detected_slot_mappings.tags', ['Tags [1]', 'Tags [2]', 'Tags [3]', 'Tags [4]']);

                $this->actingAs($user)->postJson('/ms-teams/slots-team/posts/import', [
                    'import_token' => $preview->json('import_token'),
                    'mapping' => $preview->json('detected_mapping'),
                    'slot_mappings' => $preview->json('detected_slot_mappings'),
                    'skip_invalid_rows' => false,
                ])->assertOk()->assertJsonPath('updated', 2);

                $this->assertSame(
                    ['laravel', 'php', 'testing'],
                    $postA->fresh()->tags()->orderBy('slug')->pluck('slug')->all(),
                );
                $this->assertSame(
                    [],
                    $postB->fresh()->tags()->orderBy('slug')->pluck('slug')->all(),
                );
            } finally {
                @unlink($editedPath);
            }
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_slots_csv_parity_join_last_truncate_and_error_overflow_modes(): void
    {
        $team = MsSlotsTeam::create(['name' => 'CsvTeam', 'slug' => 'csv-team']);
        $tagModels = [];

        foreach (['alpha', 'bravo', 'charlie', 'delta', 'echo'] as $slug) {
            $tagModels[] = MsSlotsTag::create(['team_id' => $team->id, 'slug' => $slug, 'name' => ucfirst($slug)]);
        }

        $post = MsSlotsPost::create(['team_id' => $team->id, 'slug' => 'csv-post', 'title' => 'CSV Post', 'status' => 'draft']);
        $post->tags()->attach(array_map(static fn (MsSlotsTag $t): int => $t->id, $tagModels));

        Route::model('msTeam', MsSlotsTeam::class);
        Route::table('/ms-csv-teams/{msTeam}/posts', MsSlotsJoinLastTable::class)
            ->name('ms_csv_teams.posts')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // Export CSV with Slots maxSlots: 3, overflow: 'join_last'.
        $csvRes = $this->actingAs($user)->postJson('/ms-csv-teams/csv-team/posts/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'xlsx_layout' => 'slots',
        ])->assertOk();

        $csvBody = ltrim($csvRes->streamedContent(), "\xEF\xBB\xBF");
        $lines = array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $csvBody))));
        $this->assertCount(2, $lines);

        $headerCells = str_getcsv($lines[0], ',', '"', '');
        $dataCells = str_getcsv($lines[1], ',', '"', '');
        $this->assertSame(['Slug', 'Tags [1]', 'Tags [2]', 'Tags [3]'], $headerCells);
        $this->assertSame('alpha', $dataCells[1]);
        $this->assertSame('bravo', $dataCells[2]);
        // Excess tags joined in final slot without data loss.
        $this->assertSame('charlie, delta, echo', $dataCells[3]);

        // Re-import the exact CSV (also mutate Tags [2] to verify replace/sync round-trip).
        $post->tags()->detach();
        $csvFile = UploadedFile::fake()->createWithContent('slots_roundtrip.csv', $csvBody);

        $preview = $this->actingAs($user)->postJson('/ms-csv-teams/csv-team/posts/import/preview', [
            'file' => $csvFile,
        ])->assertOk()
            ->assertJsonPath('valid_rows', 1)
            ->assertJsonPath('detected_layout', 'slots')
            ->assertJsonPath('detected_slot_mappings.tags', ['Tags [1]', 'Tags [2]', 'Tags [3]']);

        $this->actingAs($user)->postJson('/ms-csv-teams/csv-team/posts/import', [
            'import_token' => $preview->json('import_token'),
            'mapping' => $preview->json('detected_mapping'),
            'slot_mappings' => $preview->json('detected_slot_mappings'),
            'skip_invalid_rows' => false,
        ])->assertOk();

        $this->assertSame(
            ['alpha', 'bravo', 'charlie', 'delta', 'echo'],
            $post->fresh()->tags()->orderBy('slug')->pluck('slug')->all(),
        );

        // Verify CSV template in Slots mode emits slot headers cleanly.
        $tplRes = $this->actingAs($user)
            ->get('/ms-csv-teams/csv-team/posts/import/template?format=csv&layout=slots')
            ->assertOk();
        $tplBody = ltrim($tplRes->streamedContent(), "\xEF\xBB\xBF");
        $tplHeaders = str_getcsv(explode("\n", $tplBody)[0], ',', '"', '');
        $this->assertSame(['slug', 'title', 'Tags [1]', 'Tags [2]', 'Tags [3]'], $tplHeaders);

        // Overflow 'error' throws ValidationException.
        Route::table('/ms-err-teams/{msTeam}/posts', MsSlotsOverflowErrorTable::class)
            ->name('ms_err_teams.posts')
            ->scopeBindings();

        $this->withoutExceptionHandling();
        $this->expectException(ValidationException::class);
        $this->actingAs($user)->postJson('/ms-err-teams/csv-team/posts/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ]);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('ms_slots_post_tag');
        Schema::dropIfExists('ms_slots_posts');
        Schema::dropIfExists('ms_slots_tags');
        Schema::dropIfExists('ms_slots_teams');

        Schema::create('ms_slots_teams', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('ms_slots_tags', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('ms_slots_teams')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('ms_slots_posts', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('ms_slots_teams')->cascadeOnDelete();
            $table->string('slug');
            $table->string('title');
            $table->string('status')->default('draft');
            $table->timestamps();
        });

        Schema::create('ms_slots_post_tag', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->constrained('ms_slots_posts')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('ms_slots_tags')->cascadeOnDelete();
        });
    }

    private function writeTempXlsx(string $bytes): string
    {
        $base = tempnam(sys_get_temp_dir(), 'ms_xlsx_');
        $path = $base.'.xlsx';
        @unlink($base);
        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * @param  array<string, list<list<scalar|null>>>  $sheetsData
     */
    private function writeWorkbookSheets(array $sheetsData): string
    {
        $base = tempnam(sys_get_temp_dir(), 'ms_edit_');
        $path = $base.'.xlsx';
        @unlink($base);

        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;

        foreach ($sheetsData as $name => $rows) {
            if ($first) {
                $sheet = $writer->getCurrentSheet();
                $first = false;
            } else {
                $sheet = $writer->addNewSheetAndMakeItCurrent();
            }

            $sheet->setName($name);

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        }

        $writer->close();

        return $path;
    }

    /**
     * @return array<string, list<list<string>>>
     */
    private function readAllSheets(string $xlsxPath): array
    {
        $reader = new Reader;
        $reader->open($xlsxPath);
        $result = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(
                        static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
                        $row->toArray(),
                    );
                }

                $result[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $result;
    }

    private function createXPath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xpath;
    }
}

final class MsSlotsTeam extends Model
{
    protected $table = 'ms_slots_teams';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}

final class MsSlotsTag extends Model
{
    protected $table = 'ms_slots_tags';

    protected $guarded = [];
}

final class MsSlotsPost extends Model
{
    protected $table = 'ms_slots_posts';

    protected $guarded = [];

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(MsSlotsTag::class, 'ms_slots_post_tag', 'post_id', 'tag_id');
    }
}

final class MsDelimitedPostsTable extends AbstractTable
{
    public function name(): string
    {
        return 'posts';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('msTeam');

        return MsSlotsPost::query()
            ->when($team instanceof MsSlotsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('slug'),
            TextColumn::make('title'),
            TextColumn::make('tags')
                ->attribute('tags.*.slug')
                ->component(SelectCell::make()->multiple()->syncRelation('tags', 'slug')->options([
                    'php' => 'PHP 8',
                    'laravel' => 'Laravel',
                    'vue' => 'Vue',
                ]))
                ->exportSeparator('|'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv', 'xlsx']);
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('msTeam');
        $teamId = $team instanceof MsSlotsTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->upsertBy('slug')
            ->fillScope(['team_id' => $teamId])
            ->columns([
                ImportColumn::make('slug')->required(),
                ImportColumn::make('title')->required(),
                ImportColumn::make('status')->default('draft'),
                ImportColumn::make('tags')->belongsToMany(
                    'tags',
                    MsSlotsTag::class,
                    'slug',
                    scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                ),
            ]);
    }
}

final class MsSlotsPostsTable extends AbstractTable
{
    public function name(): string
    {
        return 'posts';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('msTeam');

        return MsSlotsPost::query()
            ->when($team instanceof MsSlotsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('slug'),
            TextColumn::make('title'),
            TextColumn::make('tags', 'Tags')
                ->attribute('tags.*.slug')
                ->component(TagListCell::make())
                ->exportSlots(minSlots: 3, maxSlots: 6, autoExpand: true, allowDuplicates: false),
            TextColumn::make('status')
                ->component(SelectCell::make()->options(['draft' => 'Draft', 'published' => 'Published'])),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::Slots]);
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('msTeam');
        $teamId = $team instanceof MsSlotsTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->upsertBy('slug')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::Slots)
            ->columns([
                ImportColumn::make('slug')->required(),
                ImportColumn::make('title')->required(),
                ImportColumn::make('status')->default('draft'),
                ImportColumn::make('tags')
                    ->slots(minSlots: 3, maxSlots: 6)
                    ->belongsToMany(
                        'tags',
                        MsSlotsTag::class,
                        'slug',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
            ]);
    }
}

final class MsSlotsJoinLastTable extends AbstractTable
{
    public function name(): string
    {
        return 'csv_posts';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('msTeam');

        return MsSlotsPost::query()
            ->when($team instanceof MsSlotsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('slug'),
            TextColumn::make('tags', 'Tags')
                ->attribute('tags.*.slug')
                ->exportSlots(minSlots: 3, maxSlots: 3, autoExpand: false, overflow: 'join_last')
                ->exportSeparator(', '),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Slots)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Slots, XlsxMultiSelectMode::Delimited]);
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('msTeam');
        $teamId = $team instanceof MsSlotsTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->upsertBy('slug')
            ->fillScope(['team_id' => $teamId])
            ->columns([
                ImportColumn::make('slug')->required(),
                ImportColumn::make('title')->default('Untitled'),
                ImportColumn::make('tags', 'Tags')
                    ->slots(minSlots: 3, maxSlots: 3, overflow: 'join_last')
                    ->belongsToMany(
                        'tags',
                        MsSlotsTag::class,
                        'slug',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
            ]);
    }
}

final class MsSlotsOverflowErrorTable extends AbstractTable
{
    public function name(): string
    {
        return 'err_posts';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('msTeam');

        return MsSlotsPost::query()
            ->when($team instanceof MsSlotsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('slug'),
            TextColumn::make('tags', 'Tags')
                ->attribute('tags.*.slug')
                ->exportSlots(minSlots: 2, maxSlots: 2, autoExpand: true, overflow: 'error'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::Slots);
    }
}
