<?php

declare(strict_types=1);

namespace App\Actions\Backup;

/**
 * 1つの宛先への1回の同期の結果。
 */
final readonly class UploadSyncResult
{
    /**
     * @param  int  $transferred  この実行で送信・複製を終えたファイル数
     * @param  int  $failed  失敗したファイル数
     * @param  bool  $complete  同期元の全ファイルが宛先に揃った(時間切れ・失敗による中断がない)
     * @param  list<string>  $failureCodes  失敗の種類(例外クラス名など。メッセージは認証情報を含みうるので持たない)
     */
    public function __construct(
        public int $transferred,
        public int $failed,
        public bool $complete,
        public array $failureCodes = [],
    ) {}
}
