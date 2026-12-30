<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use Illuminate\Support\Facades\File;
use Tests\Unit\TestCase;

/**
 * Feature テストは withoutVite() でビルド結果を読まないので、@vite の指定の誤りをここで見つける
 */
class ViteEntryPointsTest extends TestCase
{
    public function test_viteで読み込むファイルがビルドの入力にある(): void
    {
        $this->assertSame(1, preg_match('/input:\s*\[(.*?)\]/s', File::get(base_path('vite.config.ts')), $input));
        preg_match_all('/"([^"]+)"/', $input[1], $inputs);

        $used = [];
        foreach (File::allFiles(resource_path('views')) as $view) {
            preg_match_all('/@vite\((.*?)\)/s', $view->getContents(), $directives);
            foreach ($directives[1] as $arguments) {
                preg_match_all('/[\'"]([^\'"]+)[\'"]/', $arguments, $paths);
                $this->assertNotEmpty($paths[1], $view->getRelativePathname());
                $used = [...$used, ...$paths[1]];
            }
        }

        $this->assertNotEmpty($used);
        $this->assertSame([], array_values(array_diff(array_unique($used), $inputs[1])));
        foreach ($inputs[1] as $path) {
            $this->assertFileExists(base_path($path));
        }
    }
}
