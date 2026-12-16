<?php

declare(strict_types=1);

return [
    /*
     * ユーザーアップロードファイルの同期元(ローカル)。
     */
    'source' => storage_path('app/public/user'),

    /*
     * Dropbox側の同期先(Dropboxのルートからのパス)。
     * 認証情報はfilesystems.php の 'dropbox' ディスクと同じもの
     * (DROPBOX_APP_KEY/DROPBOX_APP_SECRET/DROPBOX_REFRESH_TOKEN)を使う。
     *
     * spatie/laravel-backupのフォルダ(config('backup.backup.name'))の中には置かないこと。
     * backup:cleanは配下のzipをすべて古いDBバックアップとみなして削除する。台帳は送信済みのままなので
     * 消えたファイルは送り直されない。
     */
    'dropbox_path' => env('UPLOAD_BACKUP_DROPBOX_PATH', config('backup.backup.name').' uploads'),

    /*
     * ユーザーアップロードファイルのローカル側の複製先。
     * spatie backupの'local_backup'ディスク(base_path('backups'))と同様、
     * Dropboxが利用不能な場合の冗長なコピーとして保持する。
     */
    'local_backup' => base_path('backups/user-uploads'),

    /*
     * 1回の実行で1つの宛先に使う時間(秒)。共有レンタルサーバーは長時間動くプロセスを
     * 強制終了(SIGKILL)するため短く区切り、残りは次回の実行で続きから送る。
     * 時間は次のファイル・次の分割へ進む前に確認するため、実際はこの値より最大で1回の送信分だけ長くなる。
     */
    'max_duration_seconds' => (int) env('UPLOAD_BACKUP_MAX_DURATION_SECONDS', 25),

    /*
     * Dropboxへ1回のリクエストで送る最大サイズ(byte)。これを超えるファイルは分割アップロードにする。
     * 本番PHPのmemory_limit(128MB)でチャンクを文字列として持てる大きさにする。
     * 範囲は4MiB〜32MiB(SyncUploadsToDropboxが範囲に収める)。範囲外の値は端の値になる。
     */
    'chunk_bytes' => (int) env('UPLOAD_BACKUP_CHUNK_BYTES', 8 * 1024 * 1024),
];
