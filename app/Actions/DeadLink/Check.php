<?php

declare(strict_types=1);

namespace App\Actions\DeadLink;

use App\Jobs\Article\JobUpdateRelated;
use App\Models\Article;
use App\Models\Contents\AddonIntroductionContent;
use App\Repositories\ArticleLinkCheckHistoryRepository;
use App\Repositories\ArticleRepository;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Sleep;

class Check
{
    private const int FAILED_LIMIT = 3;

    private const int INTERVAL_SEC = 1;

    /**
     * リンク先が無いとは言い切れない応答（アクセスの拒否・混雑・一時的な障害）
     *
     * @var list<int>
     */
    private const array INCONCLUSIVE_STATUSES = [403, 408, 425, 429, 502, 503, 504];

    private bool $changeAnyArticle = false;

    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly ArticleLinkCheckHistoryRepository $articleLinkCheckHistoryRepository,
        private readonly InIgnoreList $inIgnoreList,
        private readonly GetHeaders $getHeaders,
    ) {}

    /**
     * @param  callable(Article $article):bool  $onDead
     * @param  (callable():bool)|null  $onProgress
     * @param  (callable(Article):void)|null  $onAlive
     */
    public function __invoke(callable $onDead, ?callable $onProgress = null, ?callable $onAlive = null): void
    {
        $this->changeAnyArticle = false;
        foreach ($this->getArticles() as $article) {
            if ($onProgress !== null && ! $onProgress()) {
                break;
            }
            if ($this->shouldProcess($article)) {
                $isDead = $this->isDead($article);

                if ($isDead === null) {
                    // 判定不能（一度も応答を受け取れなかった）。既存の履歴に手を付けない。
                    continue;
                }

                if ($isDead === false) {
                    if ($onAlive !== null) {
                        $onAlive($article);
                    } else {
                        $this->articleLinkCheckHistoryRepository->clear($article);
                    }

                    continue;
                }

                $changed = $onDead($article);
                if (! $this->changeAnyArticle && $changed) {
                    $this->changeAnyArticle = true;
                }
            }
        }

        if ($this->changeAnyArticle) {
            dispatch_sync(new JobUpdateRelated);
        }
    }

    /**
     * @return LazyCollection<int,Article>
     */
    private function getArticles(): LazyCollection
    {
        return $this->articleRepository->cursorCheckLink();
    }

    private function shouldProcess(Article $article): bool
    {
        if (! $article->contents instanceof AddonIntroductionContent) {
            return false;
        }

        return $article->contents->link
            && ($this->inIgnoreList)($article->contents->link) === false
            && $article->contents->exclude_link_check === false;
    }

    /**
     * リンク切れかどうかを判定する。
     *
     * 戻り値は3値:
     * - true: リンク切れ確定（成功の応答が無く、リンク切れを示す応答が1回以上あった）
     * - false: 生存確認済み（2xxを受信した）
     * - null: 判定不能（接続できない、またはINCONCLUSIVE_STATUSESの応答だけだった。
     *   「生存」と同一視して履歴をクリアしないよう、呼び出し元で
     *   このケースは何もせずスキップする）
     */
    private function isDead(Article $article): ?bool
    {
        if (! $article->contents instanceof AddonIntroductionContent) {
            return false;
        }

        $foundDead = false;

        for ($i = 0; $i < self::FAILED_LIMIT; $i++) {
            if (! in_array($article->contents->link, [null, '', '0'], true)) {
                $info = ($this->getHeaders)($article->contents->link);

                if ($info === null) {
                    logger('[DeadLinkChecker] could not connect.', [$article->contents->link]);
                } else {
                    $status = $this->finalStatus($info);
                    if ($status >= 200 && $status < 300) {
                        return false;
                    }

                    $foundDead = $foundDead || ! in_array($status, self::INCONCLUSIVE_STATUSES, true);

                    logger('[DeadLinkChecker] status check failed.', [$article->contents->link, ...$info]);
                }
            }

            if ($i < self::FAILED_LIMIT - 1) {
                Sleep::for(self::INTERVAL_SEC)->second();
            }
        }

        return $foundDead ? true : null;
    }

    /**
     * リダイレクトをたどった最後の応答のステータスコード。読み取れなければ null
     *
     * @param  array<string>  $headers
     */
    private function finalStatus(array $headers): ?int
    {
        $status = null;
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/i', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }
}
