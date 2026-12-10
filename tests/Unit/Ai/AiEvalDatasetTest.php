<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use InvalidArgumentException;
use Tabula\Ai\Evals\AiEvalCase;
use Tabula\Ai\Evals\AiEvalDataset;
use Tabula\Tests\TestCase;

final class AiEvalDatasetTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/tabula-eval-dataset-'.uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.'/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_loads_valid_dataset_and_exposes_data_provider(): void
    {
        $dataset = AiEvalDataset::fromFile(__DIR__.'/../../Fixtures/Ai/golden.json');

        $this->assertSame('golden', $dataset->name);
        $this->assertNotEmpty($dataset->cases);

        $provided = iterator_to_array($dataset->asDataProvider());
        $this->assertArrayHasKey('fmt-pending-amber', $provided);
        $this->assertInstanceOf(AiEvalCase::class, $provided['fmt-pending-amber'][0]);
    }

    public function test_from_path_loads_sorted_json_files_from_directory(): void
    {
        $payloadA = json_encode([
            'name' => 'b-set',
            'version' => 1,
            'cases' => [
                ['id' => 'b-1', 'table' => 'OrdersTable', 'capability' => 'query', 'prompt' => 'Test B'],
            ],
        ], JSON_THROW_ON_ERROR);
        $payloadB = json_encode([
            'name' => 'a-set',
            'version' => 1,
            'cases' => [
                ['id' => 'a-1', 'table' => 'OrdersTable', 'capability' => 'query', 'prompt' => 'Test A'],
            ],
        ], JSON_THROW_ON_ERROR);

        file_put_contents($this->tempDir.'/02-b.json', $payloadA);
        file_put_contents($this->tempDir.'/01-a.json', $payloadB);

        $datasets = AiEvalDataset::fromPath($this->tempDir);

        $this->assertCount(2, $datasets);
        $this->assertSame('a-set', $datasets[0]->name);
        $this->assertSame('b-set', $datasets[1]->name);
    }

    public function test_rejects_unknown_top_level_keys(): void
    {
        $path = $this->tempDir.'/bad-top.json';
        file_put_contents($path, json_encode([
            'name' => 'bad',
            'version' => 1,
            'unexpected' => true,
            'cases' => [],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidArgumentException::class);
        AiEvalDataset::fromFile($path);
    }

    public function test_rejects_duplicate_case_ids(): void
    {
        $path = $this->tempDir.'/dup.json';
        file_put_contents($path, json_encode([
            'name' => 'dup',
            'version' => 1,
            'cases' => [
                ['id' => 'same', 'table' => 'OrdersTable', 'capability' => 'query', 'prompt' => 'First'],
                ['id' => 'same', 'table' => 'OrdersTable', 'capability' => 'query', 'prompt' => 'Second'],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidArgumentException::class);
        AiEvalDataset::fromFile($path);
    }

    public function test_rejects_non_scalar_prompt_and_missing_required_keys(): void
    {
        $path = $this->tempDir.'/non-scalar.json';
        file_put_contents($path, json_encode([
            'name' => 'bad-prompt',
            'version' => 1,
            'cases' => [
                ['id' => 'c1', 'table' => 'OrdersTable', 'capability' => 'query', 'prompt' => ['nested' => 'bad']],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidArgumentException::class);
        AiEvalDataset::fromFile($path);
    }

    public function test_rejects_malformed_json(): void
    {
        $path = $this->tempDir.'/malformed.json';
        file_put_contents($path, '{not valid json');

        $this->expectException(InvalidArgumentException::class);
        AiEvalDataset::fromFile($path);
    }
}
