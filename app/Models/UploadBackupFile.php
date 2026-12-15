<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\UploadBackupFileFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Dropboxへ送信済みのユーザーアップロードファイルの台帳(`backup:sync-uploads`用)。
 * Dropbox側の一覧を毎回取得せずに差分だけを送るため、送信が完了した時点のサイズ・更新時刻を持つ。
 * 大きいファイルは分割アップロードの途中経過(session_*)も持ち、打ち切られた次回に続きから送る。
 * 同期元で消えたファイルの行は消さない(削除はバックアップ先へ伝えない。ADR-0007)。
 *
 * @property int $id
 * @property string $path 同期元からの相対パス
 * @property int|null $synced_size 送信完了時のサイズ(byte)
 * @property int|null $synced_mtime 送信完了時の更新時刻(UNIX秒)
 * @property string|null $session_id 分割アップロードのセッションID
 * @property int $session_offset セッションへ送信済みの位置(byte)
 * @property int|null $session_size セッション開始時のファイルサイズ
 * @property int|null $session_mtime セッション開始時のファイル更新時刻
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @method static UploadBackupFileFactory factory($count = null, $state = [])
 * @method static Builder<static> newModelQuery()
 * @method static Builder<static> newQuery()
 * @method static Builder<static> query()
 *
 * @mixin \Eloquent
 */
class UploadBackupFile extends Model
{
    /** @use HasFactory<UploadBackupFileFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'path',
        'synced_size',
        'synced_mtime',
        'session_id',
        'session_offset',
        'session_size',
        'session_mtime',
    ];

    public function isSyncedWith(int $size, int $mtime): bool
    {
        return $this->synced_size === $size && $this->synced_mtime === $mtime;
    }

    public function hasSessionFor(int $size, int $mtime): bool
    {
        return $this->session_id !== null && $this->session_size === $size && $this->session_mtime === $mtime;
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'synced_size' => 'integer',
            'synced_mtime' => 'integer',
            'session_offset' => 'integer',
            'session_size' => 'integer',
            'session_mtime' => 'integer',
        ];
    }
}
