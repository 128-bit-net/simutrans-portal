<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\DropboxUploadGateway;
use App\Exceptions\UploadSessionLostException;
use RuntimeException;

/**
 * Dropboxの代わりにメモリ上へ保存する。位置の食い違い・セッション切れもDropbox同様に返す。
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
