<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Purge;

use App\Console\Commands\Attachment\StripImageMetadataCommand;
use App\Models\Article;
use App\Models\ArticleLinkCheckHistory;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\MyList;
use App\Models\Redirect;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 物理削除のテスト用に、ユーザー・記事とそれに紐づくデータ・ファイルを全部そろえて作る。
 * 対象と対照を同じ形で作り、対象だけが消えて対照が残ることを確かめるために使う。
 */
trait BuildsPurgeFixtures
{
    /**
     * 種類ごとに ID の値をずらす。ユーザー・記事・添付・マイリストの ID が同じ値だと、取り違えてもテストで見つからない
     */
    private function shiftIds(): void
    {
        $filler = User::factory()->create();
        Article::factory()->count(7)->create(['user_id' => $filler->id]);
        Attachment::factory()->count(13)->create(['user_id' => $filler->id]);
        MyList::factory()->count(3)->create(['user_id' => $filler->id]);
    }

    /**
     * @return array{user: User, invitee: User, articles: list<Article>, attachments: list<Attachment>, files: list<string>, localFiles: list<string>, mylist: MyList, tag: Tag}
     */
    private function createUserWithData(): array
    {
        $user = User::factory()->create();
        $invitee = User::factory()->create(['invited_by' => $user->id]);

        $liveArticle = Article::factory()->publish()->create(['user_id' => $user->id]);
        $trashedArticle = Article::factory()->publish()->create(['user_id' => $user->id]);
        $trashedArticle->delete();

        $files = [];
        $localFiles = [];
        $attachments = [];
        foreach ([$liveArticle, $trashedArticle] as $article) {
            $attachments[] = $this->createStoredAttachment($user, $article, $files);
            $this->createArticleRows($article);
        }

        $attachments[] = $this->createStoredAttachment($user, $user->profile, $files);
        $attachments[] = $this->createStoredAttachment($user, null, $files);

        // 記録の無い残骸と、撮影情報を消す前の原本の退避
        $stray = 'user/'.$user->id.'/stray-'.Str::random(8).'.txt';
        Storage::disk('public')->put($stray, 'stray');
        $files[] = $stray;
        $backup = StripImageMetadataCommand::BACKUP_DIRECTORY.'/'.$attachments[0]->path;
        Storage::disk('local')->put($backup, 'original');
        $localFiles[] = $backup;

        $mylist = MyList::factory()->create(['user_id' => $user->id]);
        DB::table('mylist_items')->insert(['list_id' => $mylist->id, 'article_id' => $liveArticle->id, 'position' => 1]);

        $runId = DB::table('article_closure_runs')->insertGetId(['kind' => 'test', 'started_at' => now(), 'heartbeat_at' => now()]);
        $batchId = DB::table('article_closure_batches')->insertGetId(['run_id' => $runId, 'user_id' => $user->id]);
        DB::table('article_closure_items')->insert([
            'batch_id' => $batchId,
            'article_id' => $liveArticle->id,
            'title' => 't',
            'url' => 'u',
            'edit_url' => 'e',
            'reason' => 'r',
            'closed_at' => now(),
        ]);

        $user->createToken('test');
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('password_resets')->insert(['email' => $user->email, 'token' => Str::random(20), 'created_at' => now()]);
        Redirect::factory()->create(['user_id' => $user->id]);
        $user->loginHistories()->create();
        $tag = Tag::factory()->create(['created_by' => $user->id, 'last_modified_by' => $user->id]);

        return [
            'user' => $user,
            'invitee' => $invitee,
            'articles' => [$liveArticle, $trashedArticle],
            'attachments' => $attachments,
            'files' => $files,
            'localFiles' => $localFiles,
            'mylist' => $mylist,
            'tag' => $tag,
        ];
    }

    /**
     * @param  list<string>  $files
     */
    private function createStoredAttachment(User $user, ?Model $attachmentable, array &$files): Attachment
    {
        $name = Str::random(40);
        $path = 'user/'.$user->id.'/'.$name.'.png';
        $thumbnailPath = 'thumbnails/'.$name.'_thumb.webp';
        Storage::disk('public')->put($path, 'original');
        Storage::disk('public')->put($thumbnailPath, 'thumbnail');
        $files[] = $path;
        $files[] = $thumbnailPath;

        $attachment = Attachment::factory()->create([
            'user_id' => $user->id,
            'attachmentable_type' => $attachmentable?->getMorphClass(),
            'attachmentable_id' => $attachmentable?->getKey(),
            'path' => $path,
            'thumbnail_path' => $thumbnailPath,
        ]);
        DB::table('file_infos')->insert(['attachment_id' => $attachment->id, 'data' => '{}']);

        return $attachment;
    }

    private function createArticleRows(Article $article): void
    {
        $article->categories()->attach(Category::query()->value('id'));
        $article->tags()->attach(Tag::factory()->create());
        foreach (['view_counts', 'conversion_counts'] as $table) {
            DB::table($table)->insert(['article_id' => $article->id, 'user_id' => $article->user_id, 'type' => 1, 'period' => '20261205', 'count' => 1]);
        }

        DB::table('article_search_index')->insert(['article_id' => $article->id, 'text' => 'text']);
        ArticleLinkCheckHistory::factory()->create(['article_id' => $article->id]);
        DB::table('article_popularities')->insert(['article_id' => $article->id, 'rank' => $article->id, 'conversion_count' => 1]);
    }

    /**
     * 記事 $from の関連記事に $to を加える（articlables は $from 側が article_id、$to 側が articlable_id）
     */
    private function relateArticles(Article $from, Article $to): void
    {
        DB::table('articlables')->insert([
            'article_id' => $from->id,
            'articlable_type' => $to->getMorphClass(),
            'articlable_id' => $to->id,
        ]);
    }

    private function softDeleteDaysAgo(Model $model, int $days): void
    {
        DB::table($model->getTable())->where('id', $model->getKey())->update(['deleted_at' => now()->subDays($days)]);
    }

    /**
     * 記事に紐づく行の数（記事側・関連記事として参照される側の両方）
     *
     * @param  list<int>  $articleIds
     * @return array<string, int>
     */
    private function countArticleRows(array $articleIds): array
    {
        $counts = [];
        foreach (['article_search_index', 'articlables', 'article_category', 'article_tag', 'view_counts', 'conversion_counts', 'article_link_check_histories', 'article_popularities', 'mylist_items', 'article_closure_items'] as $table) {
            $counts[$table] = DB::table($table)->whereIn('article_id', $articleIds)->count();
        }

        $counts['articlables(articlable_id)'] = DB::table('articlables')->whereIn('articlable_id', $articleIds)->count();
        $counts['articles'] = DB::table('articles')->whereIn('id', $articleIds)->count();
        $counts['attachments'] = DB::table('attachments')->where('attachmentable_type', (new Article)->getMorphClass())->whereIn('attachmentable_id', $articleIds)->count();

        return $counts;
    }
}
