<?php

declare(strict_types=1);

namespace Tests\Unit\Actions\DeadLink;

use App\Actions\DeadLink\Check;
use App\Actions\DeadLink\GetHeaders;
use App\Jobs\Article\JobUpdateRelated;
use App\Models\Article;
use App\Models\Contents\AddonIntroductionContent;
use App\Repositories\ArticleLinkCheckHistoryRepository;
use App\Repositories\ArticleRepository;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\TestCase;

class CheckTest extends TestCase
{
    public function test_200(): void
    {
        $article = $this->mock(Article::class, function (MockInterface $mock): void {
            $mock->allows()->getAttribute('contents')
                ->andReturn(new AddonIntroductionContent(['link' => 'dummy', 'exclude_link_check' => false]));
        });
        $this->mock(ArticleRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $this->mock(GetHeaders::class, function (MockInterface $mock): void {
            $mock->expects()->__invoke('dummy')->once()->andReturn(['HTTP/1.1 200 OK']);
        });
        $this->mock(ArticleLinkCheckHistoryRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->clear($article)->once();
        });

        $fn = fn (): false => false;

        Queue::fake();
        $this->getSUT()($fn);
        Queue::assertNothingPushed();
    }

    public function test_200以外x2(): void
    {
        $article = $this->mock(Article::class, function (MockInterface $mock): void {
            $mock->allows()->getAttribute('contents')
                ->andReturn(new AddonIntroductionContent(['link' => 'dummy', 'exclude_link_check' => false]));
        });
        $this->mock(ArticleRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $this->mock(GetHeaders::class, function (MockInterface $mock): void {
            $mock->expects()->__invoke('dummy')
                ->times(2)->andReturn(['HTTP/1.1 500 Internal Server Error'])
                ->once()->andReturn(['HTTP/1.1 200 OK']);
        });
        $this->mock(ArticleLinkCheckHistoryRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->clear($article)->once();
        });

        $fn = fn (): true => true;

        Queue::fake();
        $this->getSUT()($fn);
        Queue::assertNothingPushed();
    }

    public function test_200以外x3(): void
    {
        $article = $this->mock(Article::class, function (MockInterface $mock): void {
            $mock->allows()->getAttribute('contents')
                ->andReturn(new AddonIntroductionContent(['link' => 'dummy', 'exclude_link_check' => false]));
        });
        $this->mock(ArticleRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $this->mock(GetHeaders::class, function (MockInterface $mock): void {
            $mock->expects()->__invoke('dummy')->times(3)->andReturn(['HTTP/1.1 500 Internal Server Error']);
        });

        $fn = fn (): true => true;

        Queue::fake();
        $this->getSUT()($fn);
        Queue::assertPushed(JobUpdateRelated::class);
    }

    /**
     * @param  list<list<string>|null>  $responses
     */
    #[DataProvider('dataStatus')]
    public function test_応答ごとの判定(array $responses, string $expected): void
    {
        $article = $this->mock(Article::class, function (MockInterface $mock): void {
            $mock->allows()->getAttribute('contents')
                ->andReturn(new AddonIntroductionContent(['link' => 'dummy', 'exclude_link_check' => false]));
        });
        $this->mock(ArticleRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $this->mock(GetHeaders::class, function (MockInterface $mock) use ($responses): void {
            $mock->expects()->__invoke('dummy')->times(count($responses))->andReturn(...$responses);
        });
        Sleep::fake();
        Queue::fake();

        $actual = 'inconclusive';
        $this->getSUT()(
            function () use (&$actual): bool {
                $actual = 'dead';

                return false;
            },
            null,
            function () use (&$actual): void {
                $actual = 'alive';
            },
        );

        $this->assertSame($expected, $actual);
    }

    public static function dataStatus(): \Generator
    {
        yield '理由句の無い200' => [[['HTTP/1.1 200']], 'alive'];
        yield '206' => [[['HTTP/1.1 206 Partial Content']], 'alive'];
        yield 'リダイレクト先が200' => [[['HTTP/1.1 302 Found', 'Location: /a', 'HTTP/1.1 200 OK']], 'alive'];
        yield 'リダイレクト先が404' => [array_fill(0, 3, ['HTTP/1.1 302 Found', 'X-Note: 200 OK', 'HTTP/1.1 404 Not Found']), 'dead'];
        yield '404' => [array_fill(0, 3, ['HTTP/1.1 404 Not Found']), 'dead'];
        yield '混雑' => [array_fill(0, 3, ['HTTP/1.1 429 Too Many Requests']), 'inconclusive'];
        yield 'メンテナンス中' => [array_fill(0, 3, ['HTTP/1.1 503 Service Unavailable']), 'inconclusive'];
        yield 'アクセスの拒否' => [array_fill(0, 3, ['HTTP/1.1 403 Forbidden']), 'inconclusive'];
        yield '一時的な障害に404が混ざる' => [[['HTTP/1.1 503'], null, ['HTTP/1.1 404']], 'dead'];
    }

    public function test_接続エラーが3回続く場合は非公開にせず履歴も変更しない(): void
    {
        $article = $this->mock(Article::class, function (MockInterface $mock): void {
            $mock->allows()->getAttribute('contents')
                ->andReturn(new AddonIntroductionContent(['link' => 'dummy', 'exclude_link_check' => false]));
        });
        $this->mock(ArticleRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $this->mock(GetHeaders::class, function (MockInterface $mock): void {
            $mock->expects()->__invoke('dummy')->times(3)->andReturn(null);
        });
        $this->mock(ArticleLinkCheckHistoryRepository::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('clear');
            $mock->shouldNotReceive('increment');
        });

        $fn = fn (): true => true;

        Queue::fake();
        $this->getSUT()($fn);
        Queue::assertNothingPushed();
    }

    public function test_除外指定時(): void
    {
        $article = $this->mock(Article::class, function (MockInterface $mock): void {
            $mock->allows()->getAttribute('contents')
                ->andReturn(new AddonIntroductionContent(['link' => 'dummy', 'exclude_link_check' => true]));
        });
        $this->mock(ArticleRepository::class, function (MockInterface $mock) use ($article): void {
            $mock->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $fn = fn (): true => true;

        Queue::fake();
        $this->getSUT()($fn);
        Queue::assertNothingPushed();
    }

    public function test_除外ドメイン(): void
    {
        $this->mock(ArticleRepository::class, function (MockInterface $m): void {
            $article = $this->mock(Article::class, function (MockInterface $mock): void {
                $mock->allows()->getAttribute('contents')
                    ->andReturn(new AddonIntroductionContent(['link' => 'https://getuploader.com/dummy']));
            });
            $m->expects()->cursorCheckLink()->once()->andReturn(LazyCollection::make([$article]));
        });
        $fn = fn (): true => true;

        Queue::fake();
        $this->getSUT()($fn);
        Queue::assertNothingPushed();
    }

    private function getSUT(): Check
    {
        return app(Check::class);
    }
}
