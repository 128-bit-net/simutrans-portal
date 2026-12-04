<?php

declare(strict_types=1);

namespace App\Actions\ArticleSearchIndex;

use Illuminate\Support\Facades\DB;

class UpdateOrCreateAction
{
    /**
     * 記事の検索索引を作り直す。
     *
     * 添付をJOINすると添付ごとに行ができて上書きし合うため、解析結果はサブクエリで1記事1行にまとめる。
     * GROUP_CONCAT は group_concat_max_len で切り詰められるので使わない。
     */
    public function __invoke(int $articleId): void
    {
        DB::statement(<<<'SQL'
    INSERT INTO article_search_index (article_id, text, created_at, updated_at)
    SELECT
        a.id AS article_id,
        CONCAT_WS(' ', a.title, a.contents, (
            SELECT JSON_ARRAYAGG(fi.data)
            FROM attachments att
            INNER JOIN file_infos fi
              ON fi.attachment_id = att.id
            WHERE att.attachmentable_id = a.id
              AND att.attachmentable_type = 'App\\Models\\Article'
        )) AS text,
        NOW(),
        NOW()
    FROM articles a
    WHERE a.id = ?
    ON DUPLICATE KEY UPDATE
        text = VALUES(text),
        updated_at = NOW()
SQL, [$articleId]);
    }
}
