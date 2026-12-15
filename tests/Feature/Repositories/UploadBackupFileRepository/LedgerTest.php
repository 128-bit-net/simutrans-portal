<?php

declare(strict_types=1);

namespace Tests\Feature\Repositories\UploadBackupFileRepository;

use App\Models\UploadBackupFile;
use App\Repositories\UploadBackupFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\TestCase;

class LedgerTest extends TestCase
{
    private UploadBackupFileRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = app(UploadBackupFileRepository::class);
    }

    public function test_find_by_paths_returns_rows_keyed_by_path(): void
    {
        UploadBackupFile::factory()->create(['path' => '1/a.zip']);
        UploadBackupFile::factory()->create(['path' => '2/b.zip']);
        UploadBackupFile::factory()->create(['path' => '3/c.zip']);

        $rows = $this->repository->findByPaths(['1/a.zip', '3/c.zip', '9/none.zip']);

        $this->assertSame(['1/a.zip', '3/c.zip'], $rows->keys()->sort()->values()->all());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pathsThatLookTheSameToACaseInsensitiveCollationProvider(): array
    {
        return [
            'case' => ['1/Abc.zip', '1/abc.zip'],
            'dakuten' => ['1/ハハ.zip', '1/パパ.zip'],
            'trailing space' => ['1/a.zip', '1/a.zip '],
        ];
    }

    #[DataProvider('pathsThatLookTheSameToACaseInsensitiveCollationProvider')]
    public function test_paths_that_only_differ_by_case_kana_marks_or_trailing_space_are_separate_rows(string $first, string $second): void
    {
        // 既定の照合順序(utf8mb4_unicode_ci)だと同じ値として扱われ、2つのファイルが1行を取り合う
        $this->repository->markSynced($first, 10, 1_700_000_000);
        $this->repository->markSynced($second, 20, 1_700_000_001);

        $this->assertSame(2, UploadBackupFile::query()->count());
        $rows = $this->repository->findByPaths([$first, $second]);
        $this->assertCount(2, $rows);
        $this->assertSame(10, $rows->get($first)?->synced_size);
        $this->assertSame(20, $rows->get($second)?->synced_size);
    }

    public function test_mark_synced_creates_or_updates_the_row_and_clears_the_session(): void
    {
        $this->repository->saveSession('1/a.zip', 'sid', 20, 100, 1_700_000_000);

        $this->repository->markSynced('1/a.zip', 100, 1_700_000_000);

        $row = UploadBackupFile::query()->where('path', '1/a.zip')->sole();
        $this->assertTrue($row->isSyncedWith(100, 1_700_000_000));
        $this->assertNull($row->session_id);
        $this->assertSame(0, $row->session_offset);
    }

    public function test_save_session_keeps_the_previous_synced_state_until_the_resend_finishes(): void
    {
        $this->repository->markSynced('1/a.zip', 100, 1_700_000_000);

        $this->repository->saveSession('1/a.zip', 'sid', 20, 200, 1_700_000_900);

        $row = UploadBackupFile::query()->where('path', '1/a.zip')->sole();
        $this->assertTrue($row->isSyncedWith(100, 1_700_000_000));
        $this->assertTrue($row->hasSessionFor(200, 1_700_000_900));
        $this->assertFalse($row->hasSessionFor(200, 1_700_000_901));
        $this->assertSame(20, $row->session_offset);
    }

    public function test_clear_session_removes_only_the_session(): void
    {
        $this->repository->markSynced('1/a.zip', 100, 1_700_000_000);
        $this->repository->saveSession('1/a.zip', 'sid', 20, 200, 1_700_000_900);

        $this->repository->clearSession('1/a.zip');

        $row = UploadBackupFile::query()->where('path', '1/a.zip')->sole();
        $this->assertNull($row->session_id);
        $this->assertTrue($row->isSyncedWith(100, 1_700_000_000));
    }
}
