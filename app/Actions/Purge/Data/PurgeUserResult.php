<?php

declare(strict_types=1);

namespace App\Actions\Purge\Data;

final readonly class PurgeUserResult
{
    /**
     * @param  bool  $completed  ユーザーの行まで消し終えたか（時間切れで途中までなら false。次回の実行で続きから消す）
     * @param  list<int>  $articleIds  消した記事
     * @param  list<int>  $inviteeIds  招待元を外したユーザー（BAN の調査で招待の連鎖を追えるよう、監査ログに残す）
     */
    public function __construct(
        public bool $completed,
        public array $articleIds,
        public array $inviteeIds,
    ) {}
}
