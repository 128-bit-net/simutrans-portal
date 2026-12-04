<?php

declare(strict_types=1);

namespace Tests\Unit\Services\FileInfo;

use App\Services\FileInfo\TextService;
use Tests\Unit\TestCase;

class TextServiceTest extends TestCase
{
    public function test_remove_bom(): void
    {
        $text = pack('H*', 'EFBBBF').'dummy';
        $result = $this->getSUT()->removeBom($text);
        $this->assertSame('dummy', $result);
    }

    public function test_encoding(): void
    {
        $text = 'dummy';
        $result = $this->getSUT()->encoding($text);
        $this->assertSame('dummy', $result);
    }

    public function test_encoding_sjis(): void
    {
        $text = mb_convert_encoding('dummy', 'SJIS');
        $result = $this->getSUT()->encoding($text);
        $this->assertSame('dummy', $result);
    }

    public function test_encoding_cp932_vendor_characters(): void
    {
        $text = '①SKSタウルスセット';
        $result = $this->getSUT()->encoding(mb_convert_encoding($text, 'CP932', 'UTF-8'));
        $this->assertSame($text, $result);
    }

    public function test_encoding_utf16_with_bom(): void
    {
        $text = 'タウルスセット';
        $result = $this->getSUT()->encoding("\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));
        $this->assertSame($text, $result);
    }

    private function getSUT(): TextService
    {
        return app(TextService::class);
    }
}
