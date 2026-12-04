<?php

declare(strict_types=1);

namespace Tests\Unit\Services\FileInfo;

use App\Models\Attachment;
use App\Models\Attachment\FileInfo;
use App\Repositories\Attachment\FileInfoRepository;
use App\Services\FileInfo\Extractors\DatExtractor;
use App\Services\FileInfo\Extractors\ReadmeExtractor;
use App\Services\FileInfo\Extractors\TabExtractor;
use App\Services\FileInfo\FileInfoService;
use App\Services\FileInfo\TextService;
use App\Services\FileInfo\ZipArchiveParser;
use Tests\Unit\TestCase;
use ZipArchive;

class FileInfoServiceTest extends TestCase
{
    /**
     * zip内で先に現れたファイルが、同じ拡張子の後続ファイルの扱いを決めないことを確認する。
     */
    public function test_readme_is_extracted_after_other_text_file(): void
    {
        $data = $this->extractFromZip([
            'ja-tab.txt' => 'tab note',
            'readme.txt' => 'read me',
        ]);

        $this->assertSame(['readmes' => ['readme.txt' => ['read me']]], $data);
    }

    public function test_other_text_file_after_readme_is_not_treated_as_readme(): void
    {
        $data = $this->extractFromZip([
            'readme.txt' => 'read me',
            'license.txt' => 'license',
        ]);

        $this->assertSame(['readmes' => ['readme.txt' => ['read me']]], $data);
    }

    public function test_file_names_are_matched_case_insensitively(): void
    {
        $data = $this->extractFromZip([
            'A.DAT' => "obj=building\nname=upper\ntype=res\n",
            'b.dat' => "obj=building\nname=lower\ntype=res\n",
            'JA.Tab' => "upper\n大文字\n",
            'Readme.TXT' => 'read me',
        ]);

        $this->assertSame([
            'dats' => ['A.DAT' => ['upper'], 'b.dat' => ['lower']],
            'tabs' => ['JA.Tab' => ['upper' => '大文字']],
            'readmes' => ['Readme.TXT' => ['read me']],
        ], $data);
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, mixed>
     */
    private function extractFromZip(array $files): array
    {
        $path = tempnam(sys_get_temp_dir(), 'test_zip_').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        $attachment = \Mockery::mock(Attachment::class);
        $attachment->shouldReceive('getAttribute')->with('full_path')->andReturn($path);
        $attachment->shouldReceive('getAttribute')->with('id')->andReturn(1);

        $saved = [];
        $repository = \Mockery::mock(FileInfoRepository::class);
        $repository->shouldReceive('updateOrCreate')->once()->andReturnUsing(function (array $search, array $values) use (&$saved): FileInfo {
            $saved = $values['data'];

            return new FileInfo;
        });

        $service = new FileInfoService($repository, app(ZipArchiveParser::class), new TextService, [
            app(DatExtractor::class),
            app(TabExtractor::class),
            app(ReadmeExtractor::class),
        ]);

        try {
            $service->updateOrCreateFromZip($attachment);
        } finally {
            unlink($path);
        }

        return $saved;
    }
}
