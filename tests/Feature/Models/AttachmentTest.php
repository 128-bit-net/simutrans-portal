<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Models\Attachment;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\TestCase;

class AttachmentTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_削除すると原本とサムネイルのファイルも消える(): void
    {
        $attachment = $this->createWithFiles('a', 'thumbnails/a_thumb.webp');
        $other = $this->createWithFiles('b', 'thumbnails/b_thumb.webp');

        $attachment->delete();

        Storage::disk('public')->assertMissing('user/1/a.png');
        Storage::disk('public')->assertMissing('thumbnails/a_thumb.webp');
        Storage::disk('public')->assertExists($other->path);
        Storage::disk('public')->assertExists((string) $other->thumbnail_path);
    }

    public function test_サムネイルが無くても削除できる(): void
    {
        $attachment = $this->createWithFiles('a', null);

        $attachment->delete();

        Storage::disk('public')->assertMissing('user/1/a.png');
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    private function createWithFiles(string $name, ?string $thumbnailPath): Attachment
    {
        $path = 'user/1/'.$name.'.png';
        Storage::disk('public')->put($path, 'original');
        if ($thumbnailPath !== null) {
            Storage::disk('public')->put($thumbnailPath, 'thumbnail');
        }

        return Attachment::factory()->create(['path' => $path, 'thumbnail_path' => $thumbnailPath]);
    }
}
