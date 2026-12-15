<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\DropboxUploadGateway;
use App\Exceptions\UploadSessionLostException;
use RuntimeException;

/**
 * Dropboxの代わりにメモリ上へ保存する。位置の食い違い・セッション切れもDropbox同様に返す。
 *
 * 本物のDropboxとの違い(このFakeで通ったことが、本物で通ることを保証しない点):
 * - 本物はUploadSessionLostExceptionではなくBadRequest(lookup_failed/*)を返し、DropboxUploadGatewayが読み替える。
 *   読み替えの正しさはDropboxUploadGatewayTestとSyncUploadsToDropboxTest::test_closed_*(本物のゲートウェイ+偽の応答)で確かめる。
 * - 確定(finish)済みのセッションは、本物では残って`closed`を返す。ここでは消して「見つからない」を返す(どちらもLostに読み替わり、同じ扱いになる)。
 * - 確定が`path/*`で失敗した場合、本物ではセッションとその内容が残る。ここでもfinishFailureを投げるだけでセッションを消さない点は同じ。
 * - 本物はセッションの有効期限(約1週間)・チャンクの大きさの上限・同時実行の制限・通信の遅さ/タイムアウトを持つが、ここでは再現しない。
 */
class FakeDropboxUploadGateway extends DropboxUploadGateway
{
    /** @var array<string, string> */
    public array $files = [];

    /** @var array<string, string> セッションID => 受け取り済みのデータ */
    public array $sessions = [];

    /** @var list<string> */
    public array $calls = [];

    public int $failUploads = 0;

    /** sessionFinishで投げる例外(1回だけ) */
    public ?\Throwable $finishFailure = null;

    /** sessionAppendが成功した直後に呼ぶ(送信中のファイルの変化を再現する) */
    public ?\Closure $afterAppend = null;

    private int $sessionCounter = 0;

    public function __construct() {}

    #[\Override]
    public function metadata(string $path): ?array
    {
        $this->calls[] = 'metadata:'.$path;
        if (! isset($this->files[$path])) {
            return null;
        }

        return ['size' => strlen($this->files[$path]), 'content_hash' => self::contentHash($this->files[$path])];
    }

    #[\Override]
    public function upload(string $path, string $contents): void
    {
        $this->calls[] = 'upload:'.$path;
        if ($this->failUploads > 0) {
            $this->failUploads--;
            throw new RuntimeException('secret-token');
        }

        $this->files[$path] = $contents;
    }

    #[\Override]
    public function sessionStart(string $chunk): string
    {
        $this->calls[] = 'start';
        $id = 'session-'.++$this->sessionCounter;
        $this->sessions[$id] = $chunk;

        return $id;
    }

    #[\Override]
    public function sessionAppend(string $sessionId, int $offset, string $chunk): void
    {
        $this->calls[] = 'append:'.$offset;
        $this->assertOffset($sessionId, $offset);
        $this->sessions[$sessionId] .= $chunk;
        if ($this->afterAppend instanceof \Closure) {
            ($this->afterAppend)();
        }
    }

    #[\Override]
    public function sessionFinish(string $sessionId, int $offset, string $path): void
    {
        $this->calls[] = 'finish:'.$path;
        if ($this->finishFailure instanceof \Throwable) {
            $failure = $this->finishFailure;
            $this->finishFailure = null;

            throw $failure;
        }

        $this->assertOffset($sessionId, $offset);
        $this->files[$path] = $this->sessions[$sessionId];
        unset($this->sessions[$sessionId]);
    }

    public static function contentHash(string $contents): string
    {
        $hashes = '';
        foreach (str_split($contents, 4 * 1024 * 1024) as $block) {
            $hashes .= hash('sha256', $block, true);
        }

        return hash('sha256', $hashes);
    }

    /**
     * @return list<string>
     */
    public function callsOf(string $prefix): array
    {
        return array_values(array_filter($this->calls, fn (string $call): bool => str_starts_with($call, $prefix)));
    }

    private function assertOffset(string $sessionId, int $offset): void
    {
        if (! isset($this->sessions[$sessionId])) {
            throw new UploadSessionLostException;
        }

        if (strlen($this->sessions[$sessionId]) !== $offset) {
            throw new UploadSessionLostException(strlen($this->sessions[$sessionId]));
        }
    }
}
