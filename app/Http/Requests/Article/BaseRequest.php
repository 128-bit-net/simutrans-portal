<?php

declare(strict_types=1);

namespace App\Http\Requests\Article;

use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Enums\CategoryType;
use App\Models\Article;
use App\Models\User;
use App\Rules\ImageAttachment;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

abstract class BaseRequest extends FormRequest
{
    /**
     * @return array<mixed>
     */
    final public function rules(): array
    {
        $postType = ArticlePostType::tryFrom((string) $this->string('article.post_type', ''));

        return array_merge($this->baseRule(), match ($postType) {
            ArticlePostType::AddonPost => $this->addonPost(),
            ArticlePostType::AddonIntroduction => $this->addonIntroductiuon(),
            ArticlePostType::Page => $this->page(),
            ArticlePostType::Markdown => $this->markdown(),
            default => [],
        });
    }

    /**
     * @return array<mixed>
     */
    abstract protected function baseRule(): array;

    /**
     * @return array<mixed>
     */
    protected function addonPost(): array
    {
        return [
            'article.categories' => 'present|array',
            'article.categories.*' => ['required', $this->selectableCategory()],
            'article.tags' => 'present|array',
            'article.tags.*' => 'required|exists:tags,id',
            'article.contents.thumbnail' => ['nullable', 'exists:attachments,id,user_id,'.Auth::id(), resolve(ImageAttachment::class)],
            'article.contents.author' => 'nullable|max:255',
            'article.contents.file' => $this->requiredUnlessDraft().'|exists:attachments,id,user_id,'.Auth::id(),
            'article.contents.description' => $this->requiredUnlessDraft().'|string|max:2048',
            'article.contents.thanks' => 'nullable|string|max:2048',
            'article.contents.license' => 'nullable|string|max:2048',
        ];
    }

    /**
     * @return array<mixed>
     */
    protected function addonIntroductiuon(): array
    {
        return [
            'article.categories' => 'present|array',
            'article.categories.*' => ['required', $this->selectableCategory()],
            'article.tags' => 'present|array',
            'article.tags.*' => 'required|exists:tags,id',
            'article.contents.thumbnail' => ['nullable', 'exists:attachments,id,user_id,'.Auth::id(), resolve(ImageAttachment::class)],
            'article.contents.author' => $this->requiredUnlessDraft().'|max:255',
            'article.contents.link' => $this->requiredUnlessDraft().'|url|max:255',
            'article.contents.link_type' => ['nullable', Rule::in(['page', 'file'])],
            'article.contents.description' => $this->requiredUnlessDraft().'|string|max:2048',
            'article.contents.agreement' => 'nullable',
            'article.contents.exclude_link_check' => 'nullable',
            'article.contents.thanks' => 'nullable|string|max:2048',
            'article.contents.license' => 'nullable|string|max:2048',
        ];
    }

    /**
     * @return array<mixed>
     */
    protected function page(): array
    {
        return [
            'article.categories' => 'present|array',
            'article.categories.*' => ['required', $this->selectableCategory()->where('type', CategoryType::Page->value)],
            'article.contents.thumbnail' => ['nullable', 'exists:attachments,id,user_id,'.Auth::id(), resolve(ImageAttachment::class)],
            'article.contents.sections' => $this->requiredUnlessDraft('required|min:1').'|array',
            'article.contents.sections.*.type' => 'required|in:caption,text,url,image',
            'article.contents.sections.*.caption' => $this->requiredUnlessDraft('required_if:article.contents.sections.*.type,caption').'|string|max:255',
            'article.contents.sections.*.text' => $this->requiredUnlessDraft('required_if:article.contents.sections.*.type,text').'|string|max:2048',
            'article.contents.sections.*.url' => $this->requiredUnlessDraft('required_if:article.contents.sections.*.type,url').'|url|max:255',
            'article.contents.sections.*.id' => [$this->requiredUnlessDraft('required_if:article.contents.sections.*.type,image'), 'exists:attachments,id,user_id,'.Auth::id(), resolve(ImageAttachment::class)],
        ];
    }

    /**
     * @return array<mixed>
     */
    protected function markdown(): array
    {
        return [
            'article.categories' => 'present|array',
            'article.categories.*' => ['required', $this->selectableCategory()->where('type', CategoryType::Page->value)],
            'article.contents.thumbnail' => ['nullable', 'exists:attachments,id,user_id,'.Auth::id(), resolve(ImageAttachment::class)],
            'article.contents.markdown' => $this->requiredUnlessDraft().'|string|max:65535',
        ];
    }

    /**
     * 更新する記事。新規作成のときは null。
     * 除外や権限の判断には、書き換えられる入力の article.id ではなくルートの記事を使う
     */
    protected function currentArticle(): ?Article
    {
        $article = $this->route('article');

        return $article instanceof Article ? $article : null;
    }

    /**
     * 選べる関連記事。新しく付けられるのは公開中の記事だけ。
     * 既に付いているものは、後から公開中でなくなっても編集を妨げないよう認める
     */
    protected function selectableArticle(): Exists
    {
        $attachedIds = $this->currentArticle()?->articles()->pluck('articles.id')->all() ?? [];

        return Rule::exists('articles', 'id')->where(fn (Builder $query) => $query->where(
            fn (Builder $query) => $query->where('status', ArticleStatus::Publish->value)->orWhereIn('id', $attachedIds)
        ));
    }

    /**
     * 選べるカテゴリ。管理者専用のものは管理者だけが新しく付けられる。
     * 既に付いているものは画面に出ず外せないので、編集を妨げないよう認める
     */
    private function selectableCategory(): Exists
    {
        $rule = Rule::exists('categories', 'id');
        $user = Auth::user();
        if ($user instanceof User && $user->isAdmin()) {
            return $rule;
        }

        $attachedIds = $this->currentArticle()?->categories()->pluck('categories.id')->all() ?? [];

        return $rule->where(fn (Builder $query) => $query->where(
            fn (Builder $query) => $query->where('need_admin', false)->orWhereIn('id', $attachedIds)
        ));
    }

    /**
     * 本文の項目の必須ルール。下書きとゴミ箱は書きかけのまま保存できるよう、未入力を許す。
     * 公開・予約・非公開にするときは同じ項目を必須で確かめ直す
     */
    private function requiredUnlessDraft(string $rule = 'required'): string
    {
        $status = ArticleStatus::tryFrom((string) $this->string('article.status', ''));

        return in_array($status, [ArticleStatus::Draft, ArticleStatus::Trash], true) ? 'nullable' : $rule;
    }
}
