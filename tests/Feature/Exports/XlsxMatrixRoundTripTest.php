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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Tests\TestCase;
use ZipArchive;

final class XlsxMatrixRoundTripTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        MxRtUsersTable::$maxOptions = 50;
        MxRtUsersTable::$onOverflow = 'fallback';

        parent::tearDown();
    }

    public function test_matrix_export_ooxml_ref_toggle_truthy_round_trip_and_authoritative_precedence(): void
    {
        $team = MxRtTeam::create(['name' => 'MatrixOrg', 'slug' => 'matrix-org']);
        $admin = MxRtRole::create(['team_id' => $team->id, 'slug' => 'admin', 'name' => 'Admin']);
        $editor = MxRtRole::create(['team_id' => $team->id, 'slug' => 'editor', 'name' => 'Editor']);
        MxRtRole::create(['team_id' => $team->id, 'slug' => 'billing', 'name' => 'Billing']);
        $viewer = MxRtRole::create(['team_id' => $team->id, 'slug' => 'viewer', 'name' => 'Viewer']);

        $alice = MxRtUser::create(['team_id' => $team->id, 'email' => 'alice@acme.test', 'name' => 'Alice']);
        $alice->roles()->attach([$admin->id, $editor->id]);

        $bob = MxRtUser::create(['team_id' => $team->id, 'email' => 'bob@acme.test', 'name' => 'Bob']);
        $bob->roles()->attach([$viewer->id]);

        Route::model('mxTeam', MxRtTeam::class);
        Route::table('/mx-teams/{mxTeam}/users', MxRtUsersTable::class)
            ->name('mx_teams.users')
            ->scopeBindings();

        $authUser = new GenericUser(['id' => 1]);

        $exportRes = $this->actingAs($authUser)->postJson('/mx-teams/matrix-org/users/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ])->assertOk();

        $xlsxPath = $this->writeTempXlsx($exportRes->streamedContent());

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($xlsxPath) === true);

            try {
                $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
                $this->assertSame(['Users', 'Matrix_Roles', 'Ref_Toggle'], $this->extractWorkbookSheetNames($workbookXml));

                $sheet2Xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
                $this->assertStringNotContainsString('showDropDown', $sheet2Xml);

                $xpath2 = $this->createXPath($sheet2Xml);
                $parentDv = $xpath2->query('//s:dataValidation[@sqref="A2:A1001"]')->item(0);
                $this->assertNotNull($parentDv);
                $this->assertSame('stop', $parentDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
                $this->assertSame("'Users'!\$A\$2:\$A\$1001", $xpath2->query('s:formula1', $parentDv)->item(0)?->textContent);

                $gridDv = $xpath2->query('//s:dataValidation[@sqref="B2:E1001"]')->item(0);
                $this->assertNotNull($gridDv);
                $this->assertSame('stop', $gridDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
                $this->assertSame("'Ref_Toggle'!\$A\$2:\$A\$3", $xpath2->query('s:formula1', $gridDv)->item(0)?->textContent);
            } finally {
                $zip->close();
            }

            $sheets = $this->readAllSheets($xlsxPath);
            $this->assertSame(['Value'], $sheets['Ref_Toggle'][0]);
            $this->assertSame([['Value'], ['Yes'], ['No']], $sheets['Ref_Toggle']);
            $this->assertSame(['Email', 'admin', 'editor', 'billing', 'viewer'], $sheets['Matrix_Roles'][0]);
            $this->assertSame(['alice@acme.test', 'Yes', 'Yes', '', ''], $sheets['Matrix_Roles'][1]);

            // Authoritative precedence: give stale Sheet 1 summary for Alice & Bob,
            // toggle Alice with varied truthy tokens ('X', 'true', '1') and Bob with 'No'/blank -> clears Bob!
            $editedUsers = $sheets['Users'];
            $editedUsers[1][2] = 'viewer'; // Stale summary ignored when Matrix_Roles is present!

            $editedPath = $this->writeWorkbookSheets([
                'Users' => $editedUsers,
                'Matrix_Roles' => [
                    ['Email', 'admin', 'editor', 'billing', 'viewer'],
                    ['alice@acme.test', 'X', 'true', '1', '✓'],
                    ['bob@acme.test', 'No', '', '0', 'false'],
                ],
                'Ref_Toggle' => $sheets['Ref_Toggle'],
            ]);

            try {
                $preview = $this->actingAs($authUser)->post('/mx-teams/matrix-org/users/import/preview', [
                    'file' => new UploadedFile($editedPath, 'matrix-edited.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
                ])->assertOk()
                    ->assertJsonPath('valid_rows', 2)
                    ->assertJsonPath('invalid_rows', 0)
                    ->assertJsonPath('detected_layout', 'matrix');

                $this->actingAs($authUser)->postJson('/mx-teams/matrix-org/users/import', [
                    'import_token' => $preview->json('import_token'),
                    'mapping' => $preview->json('detected_mapping'),
                    'skip_invalid_rows' => false,
                ])->assertOk()->assertJsonPath('updated', 2);

                $this->assertSame(
                    ['admin', 'billing', 'editor', 'viewer'],
                    $alice->fresh()->roles()->orderBy('slug')->pluck('slug')->all(),
                );
                $this->assertSame(
                    [],
                    $bob->fresh()->roles()->orderBy('slug')->pluck('slug')->all(),
                );
            } finally {
                @unlink($editedPath);
            }
        } finally {
            @unlink($xlsxPath);
        }
    }

    public function test_matrix_validation_errors_template_and_overflow_guardrail(): void
    {
        $team = MxRtTeam::create(['name' => 'GuardOrg', 'slug' => 'guard-org']);

        foreach (['admin', 'editor', 'billing', 'viewer'] as $slug) {
            MxRtRole::create(['team_id' => $team->id, 'slug' => $slug, 'name' => ucfirst($slug)]);
        }

        MxRtUser::create(['team_id' => $team->id, 'email' => 'alice@acme.test', 'name' => 'Alice']);

        Route::model('mxTeam', MxRtTeam::class);
        Route::table('/mx-teams/{mxTeam}/users', MxRtUsersTable::class)
            ->name('mx_teams.users')
            ->scopeBindings();

        $authUser = new GenericUser(['id' => 1]);

        // 1. Unknown Matrix option header, invalid toggle cell value, and orphan parent key produce sheet-qualified errors.
        $badPath = $this->writeWorkbookSheets([
            'Users' => [
                ['email', 'name', 'roles'],
                ['alice@acme.test', 'Alice', ''],
            ],
            'Matrix_Roles' => [
                ['Email', 'admin', 'super_admin'],
                ['alice@acme.test', 'Maybe', 'Yes'],
                ['orphan@acme.test', 'Yes', 'No'],
            ],
        ]);

        try {
            $preview = $this->actingAs($authUser)->post('/mx-teams/guard-org/users/import/preview', [
                'file' => new UploadedFile($badPath, 'matrix-bad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $errors = $preview->json('errors');
            $this->assertGreaterThanOrEqual(3, count($errors));
            $this->assertSame('Matrix_Roles', $errors[0]['sheet']);
            $this->assertSame(1, $errors[0]['row']);
            $this->assertSame("Unknown Roles option 'super_admin'.", $errors[0]['message']);

            $this->actingAs($authUser)->postJson('/mx-teams/guard-org/users/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['sheets.Matrix_Roles.1.super_admin']);
        } finally {
            @unlink($badPath);
        }

        // 2. Import template with layout=matrix includes Matrix_Roles and Ref_Toggle.
        $tplRes = $this->actingAs($authUser)
            ->get('/mx-teams/guard-org/users/import/template?format=xlsx&layout=matrix')
            ->assertOk();

        $tplPath = $this->writeTempXlsx($tplRes->streamedContent());

        try {
            $tplSheets = $this->readAllSheets($tplPath);
            $this->assertArrayHasKey('Matrix_Roles', $tplSheets);
            $this->assertArrayHasKey('Ref_Toggle', $tplSheets);
            $this->assertSame(['Email', 'admin', 'editor', 'billing', 'viewer'], $tplSheets['Matrix_Roles'][0]);
            $this->assertSame('Yes', $tplSheets['Matrix_Roles'][1][1]);
        } finally {
            @unlink($tplPath);
        }

        // 3. maxOptions overflow fallback emits single-sheet Delimited XLSX without throwing.
        MxRtUsersTable::$maxOptions = 2;
        MxRtUsersTable::$onOverflow = 'fallback';
        $fallbackRes = $this->actingAs($authUser)->postJson('/mx-teams/guard-org/users/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ])->assertOk();
        $fallbackPath = $this->writeTempXlsx($fallbackRes->streamedContent());

        try {
            $fallbackSheets = $this->readAllSheets($fallbackPath);
            $this->assertArrayNotHasKey('Matrix_Roles', $fallbackSheets);
            $this->assertArrayHasKey('Ref_Roles', $fallbackSheets);
        } finally {
            @unlink($fallbackPath);
        }

        // 4. maxOptions overflow throw raises InvalidArgumentException.
        MxRtUsersTable::$onOverflow = 'throw';
        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);
        $this->actingAs($authUser)->postJson('/mx-teams/guard-org/users/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ]);
    }

    public function test_matrix_csv_export_falls_back_to_delimited_with_header(): void
    {
        $team = MxRtTeam::create(['name' => 'CsvMxOrg', 'slug' => 'csv-mx-org']);
        $admin = MxRtRole::create(['team_id' => $team->id, 'slug' => 'admin', 'name' => 'Admin']);
        $alice = MxRtUser::create(['team_id' => $team->id, 'email' => 'alice@acme.test', 'name' => 'Alice']);
        $alice->roles()->attach([$admin->id]);

        Route::model('mxTeam', MxRtTeam::class);
        Route::table('/mx-teams/{mxTeam}/users', MxRtUsersTable::class)
            ->name('mx_teams.users')
            ->scopeBindings();

        $res = $this->actingAs(new GenericUser(['id' => 1]))->postJson('/mx-teams/csv-mx-org/users/export', [
            'format' => 'csv',
            'scope' => 'filtered',
        ])->assertOk();

        $this->assertSame('delimited', $res->headers->get('X-Tabula-Export-Fallback'));
        $csv = ltrim($res->streamedContent(), "\xEF\xBB\xBF");
        $this->assertStringContainsString('alice@acme.test,Alice,admin', $csv);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('mx_rt_role_user');
        Schema::dropIfExists('mx_rt_users');
        Schema::dropIfExists('mx_rt_roles');
        Schema::dropIfExists('mx_rt_teams');

        Schema::create('mx_rt_teams', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('mx_rt_roles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('mx_rt_teams')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('mx_rt_users', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('mx_rt_teams')->cascadeOnDelete();
            $table->string('email');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('mx_rt_role_user', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('mx_rt_users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('mx_rt_roles')->cascadeOnDelete();
        });
    }

    private function writeTempXlsx(string $bytes): string
    {
        $base = tempnam(sys_get_temp_dir(), 'mx_xlsx_');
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
        $base = tempnam(sys_get_temp_dir(), 'mx_edit_');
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

    /**
     * @return list<string>
     */
    private function extractWorkbookSheetNames(string $workbookXml): array
    {
        $xpath = $this->createXPath($workbookXml);
        $names = [];

        foreach ($xpath->query('//s:sheets/s:sheet') as $node) {
            $name = $node->attributes?->getNamedItem('name')?->nodeValue;

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }
}

final class MxRtTeam extends Model
{
    protected $table = 'mx_rt_teams';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}

final class MxRtRole extends Model
{
    protected $table = 'mx_rt_roles';

    protected $guarded = [];
}

final class MxRtUser extends Model
{
    protected $table = 'mx_rt_users';

    protected $guarded = [];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(MxRtRole::class, 'mx_rt_role_user', 'user_id', 'role_id');
    }
}

final class MxRtUsersTable extends AbstractTable
{
    public static int $maxOptions = 50;

    public static string $onOverflow = 'fallback';

    public function name(): string
    {
        return 'users';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('mxTeam');

        return MxRtUser::query()
            ->when($team instanceof MxRtTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        $team = $this->context()->route('mxTeam');
        $teamId = $team instanceof MxRtTeam ? $team->id : 0;
        $roleOptions = MxRtRole::query()->where('team_id', $teamId)->orderBy('id')->pluck('name', 'slug')->all();

        return [
            TextColumn::make('email', 'Email'),
            TextColumn::make('name', 'Name'),
            TextColumn::make('roles', 'Roles')
                ->attribute('roles.*.slug')
                ->component(SelectCell::make()->multiple()->syncRelation('roles', 'slug')->options($roleOptions))
                ->exportMatrix(sheetName: 'Matrix_Roles', checkedValue: 'Yes', maxOptions: self::$maxOptions),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx', 'csv'])
            ->multiSelectMode(XlsxMultiSelectMode::Matrix)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::Matrix])
            ->onMatrixOverflow(self::$onOverflow);
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('mxTeam');
        $teamId = $team instanceof MxRtTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['xlsx', 'csv'])
            ->parentKey('email')
            ->upsertBy('email')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::Matrix)
            ->columns([
                ImportColumn::make('email')->required()->example('alice@acme.test'),
                ImportColumn::make('name')->required()->example('Alice'),
                ImportColumn::make('roles')
                    ->matrix(sheetName: 'Matrix_Roles', checkedValue: 'Yes', maxOptions: self::$maxOptions)
                    ->example('admin')
                    ->belongsToMany(
                        'roles',
                        MxRtRole::class,
                        'slug',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
            ]);
    }
}
