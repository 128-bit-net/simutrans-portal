<?php

declare(strict_types=1);

namespace App\Actions\Purge;

use App\Models\Article;
use App\Models\Attachment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 論理削除済みの記事（または論理削除済みユーザーの記事）を、紐づくデータとファイルごと物理削除する。
 *
 * 外部キーの CASCADE は環境によって付いていないものがある（本番の view_counts など）ため、子テーブルはすべて明示的に消す。
 * ファイルを先に消し、DB は後で消す。途中で止まっても記事の行が残るので、次回の実行で続きからやり直せる。
 */
final class PurgeArticle
{
    /**
     * article_id で記事に紐づくテーブル
     */
    private const array ARTICLE_ID_TABLES = [
        'article_search_index',
        'articlables',
        'article_category',
        'article_tag',
        'view_counts',
        'conversion_counts',
        'article_link_check_histories',
        'article_popularities',
        'mylist_items',
        'article_closure_items',
    ];

    public function __construct(
        private readonly PurgeAttachment $purgeAttachment,
        private readonly FindAttachmentReferrers $findAttachmentReferrers,
    ) {}

    public function __invoke(Article $article): void
    {
        $this->ensurePurgeable($article);

        $attachments = Attachment::query()
            ->where('attachmentable_type', $article->getMorphClass())
            ->where('attachmentable_id', $article->id)
            ->get();
        foreach ($attachments as $attachment) {
            // 他の記事・プロフィールが使っている添付は消さず、使っている側に付け替える（保存し直したときと同じ状態にする）
            $referrers = ($this->findAttachmentReferrers)($attachment, [$article->id]);
            if ($referrers !== []) {
                DB::table('attachments')->where('id', $attachment->id)->update([
                    'attachmentable_type' => $referrers[0]['type'],
                    'attachmentable_id' => $referrers[0]['id'],
                ]);

                continue;
            }

            ($this->purgeAttachment)($attachment);
        }

        DB::transaction(function () use ($article): void {
            foreach (self::ARTICLE_ID_TABLES as $table) {
                DB::table($table)->where('article_id', $article->id)->delete();
            }

            // 他の記事から「関連記事」として参照されている側
            DB::table('articlables')
                ->where('articlable_type', $article->getMorphClass())
                ->where('articlable_id', $article->id)
                ->delete();

            $article->forceDelete();
        });
    }

    /**
     * 公開中の記事を誤って消さないよう、記事か投稿者が論理削除済みであることを確かめる
     */
    private function ensurePurgeable(Article $article): void
    {
        if ($article->trashed()) {
            return;
        }

        $owner = User::withTrashed()->find($article->user_id);
        if ($owner === null || $owner->trashed()) {
            return;
        }

        throw new LogicException(sprintf('論理削除されていない記事は物理削除できません: article_id=%d', $article->id));
    }
}
