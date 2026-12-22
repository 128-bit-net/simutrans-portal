<?php

declare(strict_types=1);

namespace Tests\Feature\Repositories\Attachment;

use App\Models\Attachment;
use App\Repositories\Attachment\FileInfoRepository;
use Tests\Feature\TestCase;

class FileInfoRepositoryTest extends TestCase
{
    private FileInfoRepository $fileInfoRepository;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->fileInfoRepository = app(FileInfoRepository::class);
    }

    public function test_update_or_create(): void
    {
        $search = ['attachment_id' => Attachment::factory()->create()->id];

        $created = $this->fileInfoRepository->updateOrCreate($search, ['data' => ['width' => 800]]);
        $updated = $this->fileInfoRepository->updateOrCreate($search, ['data' => ['width' => 1024]]);

        $this->assertSame($created->id, $updated->id);
        $this->assertSame(['width' => 1024], $updated->fresh()?->data);
    }
}
