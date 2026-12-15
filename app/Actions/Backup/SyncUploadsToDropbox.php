<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use App\Exceptions\UploadSessionLostException;
use App\Models\UploadBackupFile;
use App\Repositories\UploadBackupFileRepository;
use Closure;
use RuntimeException;
use Spatie\Dropbox\Exceptions\BadRequest;
use Throwable;

/**
 * ユーザーアップロードファイルをDropboxへ差分だけ送る。
 *
 * 送信済みかどうかはDBの台帳(サイズ・更新時刻)で判断し、Dropbox側の一覧は取らない。
 * 同期元で消えたファイルは宛先へ伝えない(ADR-0007)。
 * 共有サーバーは長時間のプロセスを強制終了するため、時間切れの合図で止まり、
 * 大きいファイルは分割アップロードの位置を台帳に残して次回に続きから送る。
 */
class SyncUploadsToDropbox
{
    private const int MAX_SESSION_RESTARTS = 2;

    /**
     * Dropboxのcontent_hashの計算単位。
     */
    private const int CONTENT_HASH_BLOCK_BYTES = 4 * 1024 * 1024;

    private const string SENT = 'sent';

    private const string ADOPTED = 'adopted';

    private const string PARTIAL = 'partial';

    public function __construct(
        private readonly UploadSourceScanner $scanner,
        private readonly DropboxUploadGateway $gateway,
        private readonly UploadBackupFileRepository $repository,
    ) {}

    /**
     * @param  Closure(): bool  $expired  この実行の持ち時間を使い切ったか
     */
    public function __invoke(Closure $expired): UploadSyncResult
    {
        $transferred = 0;
        $adopted = 0;
        $failed = 0;
        $failureCodes = [];

        foreach ($this->scanner->batches($this->source()) as $batch) {
            $rows = $this->repository->findByPaths(array_map(strval(...), array_keys($batch)));
            foreach ($batch as $path => $file) {
                $path = (string) $path;
                $row = $rows->get($path);
                if ($row instanceof UploadBackupFile && $row->isSyncedWith($file['size'], $file['mtime'])) {
                    continue;
                }

                if ($expired()) {
                    return new UploadSyncResult($transferred, $failed, false, array_values(array_unique($failureCodes)), $adopted);
                }

                try {
                    $outcome = $this->syncFile($path, $file['size'], $file['mtime'], $row, $expired);
                    if ($outcome === self::SENT) {
                        $transferred++;
                    } elseif ($outcome === self::ADOPTED) {
                        $adopted++;
                    } elseif ($outcome === self::PARTIAL) {
                        return new UploadSyncResult($transferred, $failed, false, $failureCodes, $adopted);
                    }
                } catch (Throwable $throwable) {
                    // 1つのファイルの失敗で後ろのファイルを止めない。障害の間も持ち時間で打ち切られる
                    $failed++;
                    $failureCodes[] = $this->failureCode($throwable);
                }
            }
        }

        return new UploadSyncResult($transferred, $failed, $failed === 0, array_values(array_unique($failureCodes)), $adopted);
    }

    /**
     * @param  Closure(): bool  $expired
     */
    private function syncFile(string $path, int $size, int $mtime, ?UploadBackupFile $row, Closure $expired): string
    {
        $absolute = $this->source().DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
        $remote = '/'.trim((string) config('upload_backup.dropbox_path'), '/').'/'.$path;

        // 台帳が空の状態(初回・台帳導入前にrcloneで送った分)は、Dropboxに同じ内容が既にあれば送らず台帳に記録する
        if (! $row instanceof UploadBackupFile && $this->isAlreadyUploaded($absolute, $remote, $size)) {
            $this->repository->markSynced($path, $size, $mtime);

            return self::ADOPTED;
        }

        $chunkBytes = max(1, (int) config('upload_backup.chunk_bytes'));
        if ($size <= $chunkBytes) {
            $contents = @file_get_contents($absolute);
            if ($contents === false) {
                throw new RuntimeException('Failed to read the source file.');
            }

            $this->gateway->upload($remote, $contents);
            $this->repository->markSynced($path, $size, $mtime);

            return self::SENT;
        }

        return $this->uploadInSessions($path, $absolute, $remote, $size, $mtime, $row, $chunkBytes, $expired);
    }

    /**
     * @param  Closure(): bool  $expired
     */
    private function uploadInSessions(string $path, string $absolute, string $remote, int $size, int $mtime, ?UploadBackupFile $row, int $chunkBytes, Closure $expired): string
    {
        $handle = @fopen($absolute, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Failed to open the source file.');
        }

        try {
            $session = $row instanceof UploadBackupFile && $row->hasSessionFor($size, $mtime) && $row->session_offset <= $size
                ? ['id' => (string) $row->session_id, 'offset' => $row->session_offset]
                : $this->startSession($path, $handle, $size, $mtime, $chunkBytes);
            $restarts = 0;

            while (true) {
                try {
                    while ($session['offset'] < $size) {
                        if ($expired()) {
                            return self::PARTIAL;
                        }

                        $chunk = $this->readChunk($handle, $session['offset'], $chunkBytes);
                        $this->gateway->sessionAppend($session['id'], $session['offset'], $chunk);
                        $session['offset'] += strlen($chunk);
                        $this->repository->saveSession($path, $session['id'], $session['offset'], $size, $mtime);
                    }

                    $this->gateway->sessionFinish($session['id'], $session['offset'], $remote);
                    $this->repository->markSynced($path, $size, $mtime);

                    return self::SENT;
                } catch (BadRequest $badRequest) {
                    // 続けられない種類の失敗を台帳に残すと、次回以降も同じ呼び出しが失敗し続ける。先頭から送り直す
                    if (! str_starts_with($badRequest->getMessage(), 'too_many_')) {
                        $this->repository->clearSession($path);
                    }

                    throw $badRequest;
                } catch (UploadSessionLostException $lost) {
                    if (++$restarts > self::MAX_SESSION_RESTARTS) {
                        throw $lost;
                    }

                    // 確定(finish)の直後に強制終了されて台帳へ書けなかった場合は、Dropboxに全部揃っているので送り直さない
                    if ($session['offset'] >= $size && $this->isAlreadyUploaded($absolute, $remote, $size)) {
                        $this->repository->markSynced($path, $size, $mtime);

                        return self::ADOPTED;
                    }

                    // 送信した直後に強制終了されて台帳へ書けなかった場合は、Dropboxが受け取り済みの位置から続ける
                    if ($lost->correctOffset !== null && $lost->correctOffset <= $size && $lost->correctOffset !== $session['offset']) {
                        $session['offset'] = $lost->correctOffset;
                        $this->repository->saveSession($path, $session['id'], $session['offset'], $size, $mtime);

                        continue;
                    }

                    $this->repository->clearSession($path);
                    $session = $this->startSession($path, $handle, $size, $mtime, $chunkBytes);
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * 最初の分を送って分割アップロードを始め、その位置を台帳に残す。
     *
     * @param  resource  $handle
     * @return array{id: string, offset: int}
     */
    private function startSession(string $path, $handle, int $size, int $mtime, int $chunkBytes): array
    {
        $chunk = $this->readChunk($handle, 0, $chunkBytes);
        $session = ['id' => $this->gateway->sessionStart($chunk), 'offset' => strlen($chunk)];
        $this->repository->saveSession($path, $session['id'], $session['offset'], $size, $mtime);

        return $session;
    }

    /**
     * @param  resource  $handle
     */
    private function readChunk($handle, int $offset, int $length): string
    {
        if (fseek($handle, $offset) !== 0) {
            throw new RuntimeException('Failed to seek the source file.');
        }

        $chunk = fread($handle, max(1, $length));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('The source file changed while it was being read.');
        }

        return $chunk;
    }

    private function isAlreadyUploaded(string $absolute, string $remote, int $size): bool
    {
        $metadata = $this->gateway->metadata($remote);
        if ($metadata === null || $metadata['size'] !== $size || $metadata['content_hash'] === null) {
            return false;
        }

        return hash_equals($metadata['content_hash'], $this->contentHash($absolute));
    }

    /**
     * Dropboxのcontent_hash: 4MBごとのSHA-256を連結してもう一度SHA-256にかけたもの。
     */
    private function contentHash(string $absolute): string
    {
        $handle = @fopen($absolute, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Failed to open the source file.');
        }

        try {
            $blockHashes = '';
            while (! feof($handle)) {
                $block = fread($handle, self::CONTENT_HASH_BLOCK_BYTES);
                if ($block === false || $block === '') {
                    break;
                }

                $blockHashes .= hash('sha256', $block, true);
            }
        } finally {
            fclose($handle);
        }

        return hash('sha256', $blockHashes);
    }

    private function failureCode(Throwable $throwable): string
    {
        if ($throwable instanceof BadRequest && $throwable->dropboxCode !== null) {
            return 'BadRequest:'.$throwable->dropboxCode;
        }

        return class_basename($throwable);
    }

    private function source(): string
    {
        return (string) config('upload_backup.source');
    }
}
