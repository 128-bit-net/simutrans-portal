<?php

declare(strict_types=1);

namespace Tests\Feature\Views\Components;

use Illuminate\Support\Facades\Blade;
use Tests\Feature\TestCase;

class LinkTest extends TestCase
{
    public function test_外部リンクは別のタブで開く(): void
    {
        $html = Blade::render('<x-ui.link url="https://example.com/" title="x" />');

        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $html);
    }

    public function test_サイト内のリンクは同じタブで開く(): void
    {
        $this->assertStringNotContainsString('target=', Blade::render('<x-ui.link url="/pages" title="x" />'));
    }
}
