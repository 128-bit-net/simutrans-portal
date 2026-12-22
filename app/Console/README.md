# Console Commands ディレクトリ

Artisanカスタムコマンドを配置します。

## ディレクトリ構造

```
Console/
├── Commands/
│   ├── Article/
│   │   ├── CheckDeadLink.php                  # リンク切れチェック
│   │   ├── PublishReservation.php             # 予約投稿の公開
│   │   ├── RefreshArticlePopularities.php     # 人気順の順位を作り直す
│   │   └── RefreshPublicArticleSnapshot.php   # 新着・お知らせの表示データ生成
│   ├── Attachment/
│   │   ├── GenerateThumbnailsCommand.php      # サムネイル一括生成
│   │   ├── ReparsePakFilesCommand.php         # pak・zipの再解析
│   │   └── StripImageMetadataCommand.php      # 画像の撮影情報を一括除去
│   ├── Backup/
│   │   ├── MonitorUploadBackupsCommand.php    # アップロード同期の停滞を通知
│   │   ├── ReportSyncUploadsDigestCommand.php # 同期の前日分を通知
│   │   └── SyncUserUploadsCommand.php         # アップロードファイルの同期
│   ├── Sns/
│   │   └── XDailyDigestCommand.php            # Xへの集約投稿
│   ├── ArticleClosureNotifications.php        # 記事の非公開化の通知
│   ├── LangJsonExportCommand.php              # 翻訳JSONエクスポート
│   ├── MaskPersonalDataCommand.php            # 検証用DBの個人情報マスク
│   ├── MFASetupAutoRecovery.php               # 未完了の2FA設定を回復
│   └── RemoveUnusedTagsCommand.php            # 未使用タグ削除
└── Kernel.php                                 # コマンドカーネルとスケジュール
```

## コマンド一覧

定期実行の時刻と条件は `Kernel.php` の `schedule()` を参照してください。

### Article/CheckDeadLink

公開中のアドオン紹介記事の掲載先のリンク切れを確認します。リンク切れチェックを除外した記事と、無視リストに当たる URL は対象外です。
リンク切れが 3 回続いた記事は非公開にします。毎日実行します。

```bash
php artisan check:deadlink
```

### Article/PublishReservation

公開日時を過ぎた予約投稿を公開します。予約のときに SNS 通知を希望した記事は、公開と同時に告知し、X のまとめにも載せます。毎分の指定です（本番の cron は 2 分周期）。

```bash
php artisan article:publish-reservation
```

### Article/RefreshArticlePopularities

一覧の人気順の順位を作り直します。毎時実行します。詳しくは[一覧の人気順](#一覧の人気順)を参照してください。

```bash
php artisan article:refresh-article-popularities
```

### Article/RefreshPublicArticleSnapshot

新着・お知らせと件数の表示データを生成します。10 分ごとに実行します。詳しくは[新着・お知らせのスナップショット](#新着お知らせのスナップショット)を参照してください。

```bash
php artisan article:refresh-public-snapshot
```

### ArticleClosureNotifications

記事の非公開化を知らせるまとめ通知の、未完了分の再開・状態の確認・再送を行います。`--recover` 付きで 2 分ごとに実行します。

```bash
# 未完了の実行と送信待ちを再開する
php artisan article:closure-notifications --recover

# 直近の送信状態を表示する
php artisan article:closure-notifications --status

# 失敗・結果不明のバッチを指定して再送する（結果不明のものは二重に届くことがある）
php artisan article:closure-notifications --retry={バッチID}
```

### Attachment/GenerateThumbnailsCommand

アップロード済み画像のサムネイルを一括生成します。

**オプション**:

- `--force`: サムネイルが既に存在する場合も再生成
- `--limit=N`: 処理する件数の上限を指定
- `--sync`: キューを使わず同期実行

```bash
# サムネイル未生成の画像を処理
php artisan attachment:generate-thumbnails

# 全画像を再生成（上限100件）
php artisan attachment:generate-thumbnails --force --limit=100

# 同期実行（キューワーカー不要）
php artisan attachment:generate-thumbnails --sync
```

### Attachment/ReparsePakFilesCommand

pak・zip の添付ファイルを解析し直して、メタデータを取り出します。

**引数・オプション**:

- `id`: 対象の添付ファイルID（省略すると全件）
- `--limit=N`: 処理する件数の上限を指定
- `--max-size=N`: 対象にするファイルサイズの上限（MB。既定は 500、0 は無制限）
- `--sync`: キューを使わず同期実行

```bash
php artisan attachment:reparse-pak-files
```

### Attachment/StripImageMetadataCommand

アップロード済み画像から撮影情報（EXIF・XMP・IPTC・コメント）を取り除きます。新しいアップロードは保存時に除去されるため、手動で一度実行するコマンドです。

```bash
# 対象を数えるだけ（書き換えない）
php artisan attachment:strip-image-metadata

# 書き換える（--id で対象を絞れる）
php artisan attachment:strip-image-metadata --execute
```

- 原本は `storage/app/image-metadata-backup/` に退避します。撮影情報が残ったままなので、確認が済んだら削除してください。
- 戻すときは退避先の中身を `storage/app/public/` へ上書きコピーします。
- `backup:sync-uploads` の同期先にあるファイルも、次回の同期で書き換え後の内容になります。

### Backup

ユーザーアップロードファイルのバックアップ用です。

| コマンド                            | 内容                                                             | 定期実行 |
| ----------------------------------- | ---------------------------------------------------------------- | -------- |
| `backup:sync-uploads`               | アップロードファイルを PHP で Dropbox・ローカルへ差分同期する    | 毎分     |
| `backup:monitor-uploads`            | 保存先ごとに 6 時間以上同期が完了していなければ通知する          | 毎時     |
| `backup:report-sync-uploads-digest` | 前日分の転送件数・エラー件数を Discord へ通知する                | 毎日     |

`backup:sync-uploads` の仕組み:

- 同期元は `storage/app/public/user`、設定は `config/upload_backup.php`。rclone は使わない（本番の共有サーバーが rclone を起動直後に SIGKILL するため）。
- Dropbox へは `spatie/dropbox-api` で送る。送信済みかどうかは DB の台帳 `upload_backup_files`（パス・サイズ・更新時刻）で決め、Dropbox 側の一覧は取らない。サイズか更新時刻が変わったファイルは上書きで送り直す。
- 台帳が空のファイルは、Dropbox に同じ内容（`content_hash` 一致）があれば送らず台帳に記録する。台帳の導入前に rclone で送った分はこれで追いつく。
- 1 つの宛先に使う時間は約 25 秒（`UPLOAD_BACKUP_MAX_DURATION_SECONDS`）。次のファイル・次の分割へ進む前に確認するので、実際はこれに 1 回の送信分が足される。残りは次の回で続きから送る。
- 8MB（`UPLOAD_BACKUP_CHUNK_BYTES`。4〜32MiB に収める）を超えるファイルは Dropbox の分割アップロード（upload session）で送り、セッションと送信済みの位置を 1 分割ごとに台帳へ書く。打ち切られても強制終了されても、次の回はその位置から続ける（セッションが切れていたら先頭から）。確定（finish）が容量不足・権限・パスの競合（`path/*`）で失敗したときはセッションを残し、次の回は確定だけをやり直す。セッション自体が使えない（`lookup_failed/*`）ときだけ捨てて先頭から送り直す。
- Dropbox への通信は `dropbox_upload` ディスク（`config/filesystems.php`。認証は毎日のバックアップの `dropbox` ディスクと同じ）で、接続 5 秒・全体 20 秒のタイムアウトと再試行 1 回を付ける。毎日のバックアップは大きい zip を送るので、タイムアウトを共有しない。
- 同期元で消えたファイルは Dropbox にもローカルの複製先にも残す（[ADR-0007](../../docs/adr/0007-purge-soft-deleted-data.md)）。
- Dropbox の同期先は、DB バックアップのフォルダ（`config('backup.backup.name')`）の外に置く（`UPLOAD_BACKUP_DROPBOX_PATH`、既定は `<APP_NAME> uploads`）。中に置くと、`backup:clean` が配下の zip を古いバックアップとして削除し、台帳は送信済みのままなので送り直されない。中を指している（またはバックアップ名が空の）場合、同期は何も送らずに失敗する（`finished` ログの `exception_class` が `UploadBackupDestinationUnsafeException`）。
- ローカルの複製先は `backups/user-uploads`。サイズと更新時刻が同じファイルは飛ばす。
- 保存先ごとに「同期元の全ファイルが揃った」回だけ `UploadBackupHealth` の最終成功時刻を更新する。時間切れで残りがある回は更新しない。
- 実行の記録は `storage/logs/backup-sync-*.log`（開始・終了、状態、転送数、失敗の種類、失敗したファイルの相対パス先頭 5 件）。Dropbox の応答本文や例外メッセージは認証情報を含みうるので書かない。

DB のバックアップ（`backup:run`・`backup:clean`）は `spatie/laravel-backup` のコマンドです。

### LangJsonExportCommand

`lang/{ロケール}/*.php` の翻訳を、フロントエンド用の `resources/js/utils/{ロケール}.json` に書き出します。

```bash
php artisan lang:export-json

# 対象のロケールを指定する（カンマ区切り、既定は ja）
php artisan lang:export-json --locales=ja,en
```

### MaskPersonalDataCommand

本番のダンプを取り込んだ検証用 DB の、個人情報と認証情報をマスクします。元には戻せません。

```bash
php artisan app:mask-personal-data
```

**オプション**:

- `--force`: 確認を省略する（CI 用）。下の実行条件は省略されない

**実行条件**（満たさなければ何も変えずに失敗する）:

- 起動時の環境と `APP_ENV` の設定値の両方が `local` か `testing`
- 接続先の DB ホストが `127.0.0.1`・`localhost`・`::1` のいずれかで、ソケット（`DB_SOCKET`）を指定していない

SSH トンネルなどで手元のポートを本番 DB につないでいると、このチェックでは見分けられない。確認に表示される対象 DB を確かめること。

**内容**:

- 全ユーザー（退会済みを含む）: `email` を `dummy.{ユーザーID}@example.com`、`password` を `localtest` にする
- 全ユーザー: 二要素認証の設定、`remember_token`、`invitation_code` を空にする
- `article_closure_batches.last_error` を空にする
- `personal_access_tokens`・`password_resets`・`sessions`・`oauth_tokens`・`login_histories`・`jobs`・`failed_jobs`・`cache`・`cache_locks` の全行を削除する

**残るもの**: ユーザー名・表示名、プロフィール、記事（下書き・非公開を含む。検索用の本文も残る）、マイリスト（非公開を含む）、添付ファイルなど利用者の投稿内容。
マスク後の DB も外部に渡さないこと。

テーブルを追加したら、`MaskPersonalData` で処理するか、テストの残すテーブル一覧に加える（どちらもしないとテストが失敗する）。

### MFASetupAutoRecovery

2 要素認証の設定を始めて確認を終えていないユーザー（15 分以上経過）の設定を取り消し、通知します。毎時実行します。

```bash
php artisan app:mfa-setup-auto-recovery
```

### PurgeDeletedDataCommand

論理削除から 90 日を過ぎたユーザー・記事を、紐づくデータと添付ファイルごと物理削除します。取り消せません。毎時実行し、1 回は約 20 秒で区切ります。
`--dry-run` で対象の ID だけを表示します。止めるときは `.env` に `PURGE_ENABLED=false` を書きます。
経緯は [ADR-0007](../../docs/adr/0007-purge-soft-deleted-data.md) を参照してください。

```bash
php artisan app:purge-deleted-data --dry-run
php artisan app:purge-deleted-data
```

### RemoveUnusedTagsCommand

どの記事にも付いていないタグ（最終更新から 3 日を超えたもの）を削除します。確認は出ません。毎日実行します。

```bash
php artisan app:remove-unused-tags
```

### Sns/XDailyDigestCommand

前回の成功以降に公開・更新した記事を、X へまとめて投稿します。毎週月・木の 21:30（JST）に実行します。
経緯は [ADR-0005](../../docs/adr/0005-x-daily-digest-notifications.md) を参照してください。

```bash
php artisan sns:x-daily-digest
```

## コマンド実装パターン

### 基本構造

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ExampleCommand extends Command
{
    protected $signature = 'example:command {argument} {--option=}';
    protected $description = 'コマンドの説明';

    public function handle(): int
    {
        $this->info('処理を開始します');

        // 処理

        $this->info('完了しました');
        return self::SUCCESS;
    }
}
```

### 引数とオプション

```php
// 必須引数
protected $signature = 'article:convert {article}';

// オプション引数
protected $signature = 'article:convert {article?}';

// オプション（デフォルト値付き）
protected $signature = 'article:check {--force} {--limit=10}';

// 配列引数
protected $signature = 'article:convert {articles*}';

// 説明付き
protected $signature = 'article:convert
    {article : The ID of the article}
    {--force : Force the operation}';
```

### 入力の取得

```php
public function handle(): int
{
    $articleId = $this->argument('article');
    $force = $this->option('force');
    $limit = $this->option('limit');

    // ...
}
```

### 出力

```php
// 通常メッセージ
$this->info('情報メッセージ');

// エラーメッセージ
$this->error('エラーメッセージ');

// 警告メッセージ
$this->warn('警告メッセージ');

// 成功メッセージ
$this->comment('コメント');

// プログレスバー
$bar = $this->output->createProgressBar(count($items));
$bar->start();

foreach ($items as $item) {
    // 処理
    $bar->advance();
}

$bar->finish();
```

### 確認プロンプト

```php
if ($this->confirm('本当に削除しますか?')) {
    // 削除処理
}

// デフォルトでYes
if ($this->confirm('続行しますか?', true)) {
    // 処理
}
```

### テーブル表示

```php
$this->table(
    ['ID', 'Title', 'Status'],
    $articles->map(fn($article) => [
        $article->id,
        $article->title,
        $article->status->value,
    ])
);
```

## スケジュール実行

`app/Console/Kernel.php` の `schedule()` に登録します。

```php
$schedule->command('check:deadlink')->dailyAt('10:00')
    ->withoutOverlapping()
    ->appendOutputTo($output);
```

出力は `storage/logs/schedule-{日付}.log` に追記します。

### cron設定

サーバーの cron から `schedule:run` を呼びます。本番はサーバー都合で 2 分周期のため、時刻は偶数分に合わせます。

```bash
*/2 * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

### スケジュール確認

```bash
# 登録されているスケジュール一覧
php artisan schedule:list

# 手元でスケジュールを動かし続ける
php artisan schedule:work
```

### 本番のキャッシュストア切り替え

本番では Web と cron が同じホスト上の同じアプリを使う。既定キャッシュを
`file` に切り替えると、スケジュールの一時停止と重複防止ロックは
`storage/framework/cache/data` に保存される。セッションは `file`、
キューは `database` のまま運用する。レート制限は並行更新時のカウンターを
保つため `CACHE_LIMITER_STORE=database` で従来のストアを使う。

1. この手順に対応したコードを先に反映し、cron と同じ PHP で
   `config:show cache.default`、`config:show cache.limiter` を確認する。
   Web と CLI が同じキャッシュパスに書き込めることを確認する。
   各実行経路で一意な短寿命キーを相互に読み取り、同じキーのロックを
   片方が保持している間は他方で取得できず、解放後に取得できることを確認する。
   確認用の値とロックだけを削除する。
2. ポータルの cron を止め、新規の手動実行も止める。実行中の
   `schedule:run`、バックグラウンドの `backup:sync-uploads`、
   `schedule:finish`、キューワーカーなどが終了したことを確認する。
   手動のバックアップ同期は通常運用でも定期実行と重ねない。
   Web をメンテナンス状態にして既存リクエストの終了を待ち、二要素認証の
   使用済みコードが失効してから切り替える。現行本番の受入範囲では終了後2分を取る。
3. 現行ストアから切り替え先へ、停止状態とバックアップの稼働情報を引き継ぐ。
   現行ストアでキーが失効済みまたは存在しない場合は、切り替え先に残っている
   同じキーだけを削除する。
   - スケジュールの `illuminate:schedule:paused` と、設定済みのキュー停止キー
     `illuminate:queues:paused`、`illuminate:queue:paused:<connection>:<queue>`
   - `backup-sync-uploads-health:{dropbox|local_backup}:{first-observed|last-complete|alerted}`
   - `backup-sync-uploads-digest:{transferred|errors}:{YYYY-MM-DD}` の有効な日付分
   - `alerted` と集計値は残りの有効期間を引き継ぐ。実行中の処理がないことを
     確認してから、切り替え先に残ったスケジュールロックだけを必要に応じて解除する。
4. 本番環境で `CACHE_DRIVER=file` と `CACHE_LIMITER_STORE=database` を設定する。
   `SCHEDULE_CACHE_DRIVER` または `SCHEDULE_CACHE_STORE` の上書きがないことを確認し、
   cron と同じ PHP で `config:cache` を実行する。Web と CLI の実効設定と停止状態を確認する。
   メンテナンス状態を解除し、cron を再開して実行ログとバックアップの集計を確認する。

切り戻しでも Web と cron と手動実行を同じ手順で停止し、停止状態と稼働情報を
現在のストアから戻し先に同期する。`CACHE_DRIVER=database` に戻して
設定キャッシュを再生成し、実効設定を確認して Web と cron を再開する。
通常のデプロイではアプリのキャッシュを保持する。切り替えや切り戻しでも
`cache:clear` による一括削除は行わない。

### 新着・お知らせのスナップショット

`article:refresh-public-snapshot` は10分ごとに実行し、公開中の新着と
お知らせ、主要4 pak（128-japan・128・64・256-longscale）× 種類ごとの公開記事数を
`storage/app/public-article-snapshot.json` に一括保存する。
件数はトップの「種類から探す」と pak 別一覧の種類の切り替えに表示し、閲覧時に集計しない。
件数が無い旧形式（version 1）や件数だけが壊れたデータでは、新着とお知らせを表示し、件数を省略する。
新着カードは一覧ページと同じカード（`ArticleCard.tsx`）で表示するため、投稿形式（`post_type`）、
pak・種類のカテゴリ（`categories`）、作者名と表示名（`user`）も保存する。
ダウンロード・掲載先・作者の URL は表示時に保存した ID から組み立て、一覧と同じ CV 経路を使う。
記事の pak の slug（`paks`）は、旧コードへ戻したときに pak のタグを出せるよう残す。
これらは version 2 のまま追加した任意項目で、無い・壊れているカードは入手の操作・タグ・作者だけを省略する。
Web と CLI は同じパスと実行ユーザーを使用する。生成ログで成功時刻と失敗を確認できる。
通常の公開・予約公開、タイトル・URL・画像・pak・種類・作者名の変更は次回成功時に反映する。
生成失敗時は前回成功結果を最大24時間使う。未生成、破損、期限切れの場合は
一覧の内容を省略してリンクを表示する。

非公開化・削除・退会では、DB 更新前に対象の記事だけをスナップショットの新着とお知らせから除く。
ほかの記事の表示は残し、同時に生成していた古い結果は破棄する。件数と、除いた分の補充は次回成功時に反映する。
記事の ID（`id`）が無い旧形式のお知らせは対象か判別できないため、このときにすべて除く。
読み取り時の新着とお知らせのための DB 接続は不要。
ページの認証や、リンク先の記事・一覧には DB が必要な場合がある。

### 一覧の人気順

`article:refresh-article-popularities` は毎時 34 分に実行し（`withoutOverlapping(10)`）、
前日までの直近 90 日の CV（ダウンロードと掲載先クリック）を記事ごとに合計して、
順位表 `article_popularities`（記事ごとに 1 行。`article_id` 主キー、`rank` 一意、`conversion_count`）を作り直す。
人気は記事本体の情報ではないので `articles` には持たない。一覧の「人気順」（`?sort=popular`）は
この表を結合して `rank` の昇順に並べ、表示時に `conversion_counts` を集計・結合しない。

- 集計するのは日次行（`type=1`、`period` が `Ymd`）だけ。日付はアプリのタイムゾーンで決め、当日分は含めない。
- 削除済み・非公開も含めて全記事に行を作る（期間内に CV が無い記事は 0）。順位は CV 合計・公開日時・id の降順。
  公開状態は一覧の表示時に絞る。記事を物理削除すると行も消える（外部キーの cascade）。
- ロックしない読み取りで合計してから、1 つのトランザクションで全行を消して 500 件ずつ入れ直す。
  失敗したら取り消して前回の順位を残し、`FAILURE` で終える。
- 数えるのは前日までの日次なので、CV 合計は 1 日 1 回しか変わらない。毎時作り直すのは、新しい記事や公開日時の変更を
  人気順にも早く反映するため。最後の作り直しより後に作られた記事は、次の作り直し（最大 1 時間）まで人気順の一覧に出ない（ほかの並び順には出る）。
- 出力に期間・CV のある記事数・行数・所要時間を出す。

表を作るマイグレーションは、`conversion_counts` を読まずに全記事へ仮の順位（CV 0、公開が新しい順）を入れる。
デプロイ直後の人気順は公開が新しい順と同じ並びになり、次の毎時 34 分の実行（最大 1 時間後）で実際の人気順になる。
すぐに反映したいときはこのコマンドを手動で実行してよい（同じ日なら何度実行しても同じ結果）。
手動実行は、定期実行と重ならないよう毎時 34 分前後を避ける。

```bash
php artisan article:refresh-article-popularities
```

マイグレーションが途中で失敗したとき（MySQL の DDL はトランザクションに入らないので、表の作成後に仮の順位の投入が失敗すると、表だけが残りマイグレーションは記録されない）は、`DROP TABLE article_popularities` の後に `php artisan migrate --force` をやり直す。

戻すときは次のどちらかにする。旧タグに戻してから `migrate:rollback` してもマイグレーションのファイルが無いので表は消えない。

- 案A: コードだけ旧タグに戻し、表は残す（旧コードは参照しないので無害）。
- 案B: 表も消すときは、新しいコードのまま `php artisan migrate:rollback --step=1 --force` を実行してから旧タグに戻す。

## テスト

コマンドのテストは `tests/Feature/Console/Commands/` に配置します。

```php
public function test_missing_locale_reports_warning_without_exporting(): void
{
    $this->artisan('lang:export-json', ['--locales' => 'nonexistent-test-locale'])
        ->expectsOutput("⚠️  Locale 'nonexistent-test-locale' not found in resources/lang/")
        ->assertSuccessful();
}
```

## キューとの連携

時間のかかる処理はジョブにしてディスパッチします（例: `attachment:generate-thumbnails` は `JobGenerateThumbnail` を投入します）。
本番は常駐ワーカーを置かず、スケジュールから `queue:work --stop-when-empty` を呼びます。

```bash
# キューワーカー起動
php artisan queue:work

# 特定のキューのみ
php artisan queue:work --queue=high,default
```

## ベストプラクティス

### ✅ 推奨

- コマンド名は `分類:内容` 形式（`article:publish-reservation`, `app:remove-unused-tags`）
- `handle()` の戻り値は `self::SUCCESS` または `self::FAILURE`
- 処理の進捗を表示（`$this->info()`, プログレスバー）
- 長時間実行はキューを使用
- スケジュール実行はログを記録

### ❌ 避けるべき

- ビジネスロジックをコマンドに記述（Actionに委譲）
- 確認なしでデータ削除
- エラーハンドリングなし
- 無限ループ

### コマンド vs Job

| 用途         | コマンド         | Job          |
| ------------ | ---------------- | ------------ |
| **実行方法** | `php artisan`    | キュー       |
| **実行時間** | 短時間           | 長時間OK     |
| **並列処理** | 不可             | 可能         |
| **失敗時**   | エラーログ       | リトライ可能 |
| **例**       | インデックス更新 | 画像変換     |

## 関連ドキュメント

- **[Services と Actions の責務分離](../../docs/adr/0001-services-actions-separation.md)** - ビジネスロジックの置き場所
- **[README.md](../../README.md)** - プロジェクト概要
