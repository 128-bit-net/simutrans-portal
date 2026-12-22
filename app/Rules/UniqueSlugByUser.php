<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Article;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Translation\PotentiallyTranslatedString;

class UniqueSlugByUser implements ValidationRule
{
    /**
     * @param  Article|null  $current  編集中の記事。重複の相手から除く
     */
    public function __construct(private readonly ?Article $current = null) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            $fail('user not logged in');

            return;
        }

        // $valueはリクエスト入力由来の生のスラッグ。DBのslugカラムは
        // Slugable::setSlugAttribute()により正規化+urlencode()済みで保存されるため、
        // 同じ変換を通してから比較しないと、非ASCII文字を含むスラッグの重複を
        // 検出できない（{@see \App\Traits\Slugable::normalizeSlug()}）。
        $normalizedSlug = Article::normalizeSlug((string) $value);

        // 列の長さは変換後の値に効くので、入力の文字数（max:255）だけでは足りない
        if (strlen($normalizedSlug) > 255) {
            $fail('validation.slugTooLong')->translate();

            return;
        }

        if ($user->isAdmin()) {
            $this->passedForAdmin($normalizedSlug, $fail);
        } else {
            $this->passedForUser($user, $normalizedSlug, $fail);
        }

        // 削除済みの記事も物理削除されるまでは一意制約（user_id, slug）の対象なので、保存前に止める
        $usedByTrashed = Article::onlyTrashed()
            ->where('user_id', $this->current->user_id ?? $user->id)
            ->where('slug', $normalizedSlug)
            ->exists();
        if ($usedByTrashed) {
            $fail('validation.uniqueTrashed')->translate();
        }
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function passedForAdmin(mixed $value, Closure $fail): void
    {
        $builder = Article::query()->where('slug', $value);
        // exclude myself
        if ($this->current instanceof Article) {
            $builder->where('id', '<>', $this->current->id);
        }

        if ($builder->exists()) {
            $fail('validation.unique')->translate();
        }
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    private function passedForUser(User $user, mixed $value, Closure $fail): void
    {
        $adminIds = User::admin()->pluck('id');

        $existsInAdmin = Article::query()
            ->whereIn('user_id', $adminIds)
            ->where('slug', $value)
            ->exists();
        if ($existsInAdmin) {
            $fail('validation.uniqueAdmin')->translate();

            return;
        }

        $builder = Article::query()->where('user_id', $user->id)->where('slug', $value);
        // exclude myself
        if ($this->current instanceof Article) {
            $builder->where('id', '<>', $this->current->id);
        }

        if ($builder->exists()) {
            $fail('validation.unique')->translate();

            return;
        }
    }
}
