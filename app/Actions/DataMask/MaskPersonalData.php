<?php

declare(strict_types=1);

namespace App\Actions\DataMask;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 本番データを取り込んだ検証用 DB の個人情報・認証情報をマスクする
 */
class MaskPersonalData
{
    public const string PASSWORD = 'localtest';

    /**
     * 全行を削除するテーブル
     */
    public const array DELETE_TABLES = [
        'personal_access_tokens',
        'password_resets',
        'sessions',
        'oauth_tokens',
        'login_histories',
        'jobs',
        'failed_jobs',
        // ログイン試行の制限キーに、メールアドレスと IP が平文で入る
        'cache',
        'cache_locks',
    ];

    private const array ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    private const array ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    /**
     * @return array<string, int> テーブル名 => 更新・削除した行数
     */
    public function __invoke(): array
    {
        $refusalReason = $this->refusalReason();
        if ($refusalReason !== null) {
            throw new RuntimeException($refusalReason);
        }

        // truncate は暗黙コミットするので使わない
        return DB::transaction(function (): array {
            $results = [
                'users' => $this->maskUsers(),
                // 送信エラーの文面に宛先のメールアドレスが入り得る
                'article_closure_batches' => DB::table('article_closure_batches')
                    ->whereNotNull('last_error')
                    ->update(['last_error' => null]),
            ];

            foreach (self::DELETE_TABLES as $table) {
                $results[$table] = DB::table($table)->delete();
            }

            return $results;
        });
    }

    /**
     * 実行してはいけない場合はその理由を返す
     */
    public function refusalReason(): ?string
    {
        // 起動時の指定（--env や環境変数）と設定値の両方を確かめる
        if (! App::environment(self::ALLOWED_ENVIRONMENTS) || ! in_array(config('app.env'), self::ALLOWED_ENVIRONMENTS, true)) {
            return sprintf('%s 環境でのみ実行できます。', implode(' / ', self::ALLOWED_ENVIRONMENTS));
        }

        // 環境の判定をすり抜けても、手元以外の DB は書き換えない
        if (! in_array(DB::connection()->getConfig('host'), self::ALLOWED_HOSTS, true)) {
            return sprintf('接続先ホストが %s の DB でのみ実行できます。', implode(' / ', self::ALLOWED_HOSTS));
        }

        // ソケットを指定すると host を無視して接続するので、上の判定が効かない
        if (! in_array(DB::connection()->getConfig('unix_socket'), [null, ''], true)) {
            return 'ソケット接続（DB_SOCKET）の DB では実行できません。';
        }

        return null;
    }

    /**
     * ソフトデリート済みを含む全ユーザーを対象にする
     */
    private function maskUsers(): int
    {
        // 書き換え先のメールアドレスを他の行が使っていると一意制約に反するので、一旦重ならない値にする
        $temporaryPrefix = 'mask-'.Str::uuid()->toString().'-';
        DB::update('UPDATE users SET email = CONCAT(?, id)', [$temporaryPrefix]);

        return DB::table('users')->update([
            'email' => DB::raw("CONCAT('dummy.', id, '@example.com')"),
            'password' => Hash::make(self::PASSWORD),
            // 本番の APP_KEY で暗号化されていて復号できないので、残すとログインできない
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'remember_token' => null,
            'invitation_code' => null,
        ]);
    }
}
