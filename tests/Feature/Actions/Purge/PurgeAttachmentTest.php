<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Purge;

use App\Actions\Purge\PurgeAttachment;
use App\Models\Attachment;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\Feature\TestCase;

class PurgeAttachmentTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_ファイルを消せなければ行を残して例外にする(): void
    {
        $attachment = Attachment::factory()->create(['path' => 'user/1/a.png', 'thumbnail_path' => null]);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->with('user/1/a.png')->andReturnTrue();
        $disk->shouldReceive('delete')->with('user/1/a.png')->andReturnFalse();
        Storage::set('public', $disk);

        try {
            app(PurgeAttachment::class)($attachment);
            $this->fail('例外になるはず');
        } catch (RuntimeException) {
            // 行が残っていれば、次の実行でやり直せる
            $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        }
    }

    public function test_ファイルが既に無くても行は消す(): void
    {
        Storage::fake('public');
        $attachment = Attachment::factory()->create(['path' => 'user/1/missing.png', 'thumbnail_path' => 'thumbnails/missing_thumb.webp']);

        app(PurgeAttachment::class)($attachment);

        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }
}
