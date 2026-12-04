<?php

declare(strict_types=1);

/**
 * 論理削除済みデータの物理削除（app:purge-deleted-data）
 *
 * 決めた理由は docs/adr/0007-purge-soft-deleted-data.md
 */
return [
    // false にすると定期実行でも何も消さない（--dry-run は動く）
    'enabled' => (bool) env('PURGE_ENABLED', true),

    // 論理削除からこの日数が過ぎたものを物理削除する。DB バックアップは1〜2日分しか残らないため、実質この期間だけが取り消せる期間になる
    'grace_days' => (int) env('PURGE_GRACE_DAYS', 90),

    // 1回の実行で取り出す件数の上限
    'max_users_per_run' => 10,
    'max_articles_per_run' => 50,

    // 共有レンタルサーバーでは長時間のプロセスが強制終了されるため、この秒数を過ぎたら新しい対象に手を付けない
    'time_budget_seconds' => 20,
];
