<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\DataMask\MaskPersonalData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MaskPersonalDataCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:mask-personal-data {--force : 確認を省略する（環境と接続先の確認は省略されません）}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '本番データを取り込んだ検証用DBの個人情報・認証情報をマスクします（local / testing のみ）';

    /**
     * Execute the console command.
     */
    public function handle(MaskPersonalData $maskPersonalData): int
    {
        $refusalReason = $maskPersonalData->refusalReason();
        if ($refusalReason !== null) {
            $this->error($refusalReason);

            return Command::FAILURE;
        }

        $connection = DB::connection();
        $this->warn(sprintf(
            '対象DB: %s@%s:%s（接続名 %s）',
            $connection->getDatabaseName(),
            $connection->getConfig('host'),
            $connection->getConfig('port'),
            $connection->getName(),
        ));

        if (! $this->option('force') && ! $this->confirm('このDBの個人情報・認証情報を書き換え・削除します。続行しますか？')) {
            $this->info('中止しました。');

            return Command::FAILURE;
        }

        $results = $maskPersonalData();

        $this->table(
            ['テーブル', '行数'],
            array_map(null, array_keys($results), array_values($results)),
        );
        $this->info(sprintf(
            '完了しました。ログインは dummy.{ユーザーID}@example.com / %s です。',
            MaskPersonalData::PASSWORD,
        ));

        return Command::SUCCESS;
    }
}
