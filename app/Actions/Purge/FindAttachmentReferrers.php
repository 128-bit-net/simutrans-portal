<?php

declare(strict_types=1);

namespace App\Actions\Purge;

use App\Models\Article;
use App\Models\Attachment;
use App\Models\User\Profile;
use Illuminate\Support\Facades\DB;

/**
 * 添付を本文（サムネイル・配布ファイル・画像セクション）やプロフィール画像として使っている記事・プロフィールを探す。
 *
 * 記事を保存すると、使っている添付はその記事に付け直される（ArticleRepository::syncAttachments）。
 * 同じ添付を複数の記事で使うと、添付が「付いている記事」と「使っている記事」が食い違うので、
 * 付いている記事を消しても、使っている記事が残るなら添付は消してはいけない。
 */
final class FindAttachmentReferrers
{
    /**
     * @param  list<int>  $exceptArticleIds  探す対象から外す記事（いま消している記事）
     * @return list<array{type: string, id: int, user_id: int}> 論理削除されていない記事、論理削除済みの記事、プロフィールの順
     */
    public function __invoke(Attachment $attachment, array $exceptArticleIds = []): array
    {
        $id = (string) $attachment->id;
        $articles = DB::table('articles')
            ->select(['id', 'user_id', 'contents', 'deleted_at'])
            ->where('contents', 'like', '%'.$id.'%')
            ->whereNotIn('id', $exceptArticleIds)
            ->orderByRaw('deleted_at is not null')
            ->orderBy('id')
            ->get()
            ->filter(fn (object $row): bool => in_array($id, $this->articleAttachmentIds($row->contents), true));

        $profiles = DB::table('profiles')
            ->select(['id', 'user_id', 'data'])
            ->where('data', 'like', '%'.$id.'%')
            ->orderBy('id')
            ->get()
            ->filter(fn (object $row): bool => $this->stringify(data_get($this->decode($row->data), 'avatar')) === $id);

        $articleType = (new Article)->getMorphClass();
        $profileType = (new Profile)->getMorphClass();

        return [
            ...$articles->map(fn (object $row): array => ['type' => $articleType, 'id' => (int) $row->id, 'user_id' => (int) $row->user_id])->values()->all(),
            ...$profiles->map(fn (object $row): array => ['type' => $profileType, 'id' => (int) $row->id, 'user_id' => (int) $row->user_id])->values()->all(),
        ];
    }

    /**
     * 記事の保存時に添付として付け直す ID と同じもの（SyncRelatedModels）
     *
     * @return list<string>
     */
    private function articleAttachmentIds(mixed $contents): array
    {
        $decoded = $this->decode($contents);
        $sectionIds = data_get($decoded, 'sections.*.id', []);

        return array_values(array_filter(array_map(
            $this->stringify(...),
            [data_get($decoded, 'thumbnail'), data_get($decoded, 'file'), ...(is_array($sectionIds) ? $sectionIds : [])],
        ), fn (?string $value): bool => $value !== null));
    }

    private function decode(mixed $json): mixed
    {
        return is_string($json) ? json_decode($json, true) : null;
    }

    private function stringify(mixed $value): ?string
    {
        return is_int($value) || (is_string($value) && $value !== '') ? (string) $value : null;
    }
}
