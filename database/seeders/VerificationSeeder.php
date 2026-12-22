<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\DataMask\MaskPersonalData;
use App\Models\User;
use Database\Seeders\Verification\AccountSeeder;
use Database\Seeders\Verification\EdgeCaseSeeder;
use Database\Seeders\Verification\GeneralArticleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 画面の動作検証に使うダミーデータ一式。空の検証専用 DB にだけ投入できる
 *
 * 全アカウントのパスワードは {@see MaskPersonalData::PASSWORD}。アカウントの一覧は {@see AccountSeeder::ACCOUNTS}。
 */
class VerificationSeeder extends Seeder
{
    public function run(MaskPersonalData $maskPersonalData): void
    {
        $refusalReason = $maskPersonalData->refusalReason();
        if ($refusalReason !== null) {
            throw new RuntimeException($refusalReason);
        }

        // 実データにダミーを混ぜない。二重の投入もここで止まる
        if (User::withTrashed()->exists()) {
            throw new RuntimeException('ユーザーが登録済みの DB には投入できません。空の検証専用 DB を用意してください。');
        }

        DB::transaction(function (): void {
            $this->call([
                ProdSeeder::class,
                AccountSeeder::class,
                GeneralArticleSeeder::class,
                EdgeCaseSeeder::class,
                ArticleSearchIndexSeeder::class,
            ]);
        });

        foreach (['article:refresh-article-popularities', 'article:refresh-public-snapshot'] as $command) {
            if (Artisan::call($command) !== 0) {
                throw new RuntimeException($command.' に失敗しました。'.Artisan::output());
            }
        }

        $this->command?->table(
            ['メールアドレス', '用途'],
            array_map(fn (string $email, array $account): array => [$email, $account['purpose']], array_keys(AccountSeeder::ACCOUNTS), AccountSeeder::ACCOUNTS),
        );
        $this->command?->info('パスワードは全アカウント共通で '.MaskPersonalData::PASSWORD.' です。');
    }
}
