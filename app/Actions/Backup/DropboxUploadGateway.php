<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use App\Exceptions\UploadSessionLostException;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;
use Spatie\Dropbox\UploadSessionCursor;
use Spatie\FlysystemDropbox\DropboxAdapter;
use Throwable;

/**
 * Dropboxへの送信に必要な操作だけを、spatie/dropbox-apiのClientの上に薄く載せたもの。
 * 毎日の spatie バックアップと同じ'dropbox'ディスクの認証を使う。
 * ディスクの解決時にトークン取得の通信が走るため、実際に送るものがあるときまでClientを作らない。
 */
class DropboxUploadGateway
{
    private ?Throwable $clientFailure = null;

    public function __construct(private ?Client $client = null) {}

    /**
     * @return array{size: int, content_hash: string|null}|null ファイルが無ければnull
     */
    public function metadata(string $path): ?array
    {
        try {
            $metadata = $this->client()->getMetadata($path);
        } catch (BadRequest $badRequest) {
            if (str_contains($badRequest->getMessage(), 'not_found')) {
                return null;
            }

            throw $badRequest;
        }

        if (($metadata['.tag'] ?? null) !== 'file') {
            return null;
        }

        return [
            'size' => (int) ($metadata['size'] ?? 0),
            'content_hash' => is_string($metadata['content_hash'] ?? null) ? $metadata['content_hash'] : null,
        ];
    }

    /**
     * 1回のリクエストで送る(150MB以下)。同じパスにあれば上書きする。
     */
    public function upload(string $path, string $contents): void
    {
        $this->client()->upload($path, $contents, 'overwrite');
    }

    /**
     * 分割アップロードを始めて、最初の分を送る。
     *
     * @return string セッションID
     */
    public function sessionStart(string $chunk): string
    {
        return $this->client()->uploadSessionStart($chunk)->session_id;
    }

    /**
     * @throws UploadSessionLostException
     */
    public function sessionAppend(string $sessionId, int $offset, string $chunk): void
    {
        $this->translating(fn () => $this->client()->uploadSessionAppend($chunk, new UploadSessionCursor($sessionId, $offset)));
    }

    /**
     * 受け取り済みのデータをファイルとして確定する。同じパスにあれば上書きする。
     *
     * @throws UploadSessionLostException
     */
    public function sessionFinish(string $sessionId, int $offset, string $path): void
    {
        $this->translating(fn () => $this->client()->uploadSessionFinish('', new UploadSessionCursor($sessionId, $offset), '/'.ltrim($path, '/'), 'overwrite'));
    }

    private function translating(callable $call): void
    {
        try {
            $call();
        } catch (BadRequest $badRequest) {
            $message = $badRequest->getMessage();
            if (str_contains($message, 'incorrect_offset')) {
                throw new UploadSessionLostException($this->correctOffset($badRequest));
            }

            if (str_contains($message, 'not_found')) {
                throw new UploadSessionLostException;
            }

            throw $badRequest;
        }
    }

    private function correctOffset(BadRequest $badRequest): ?int
    {
        $body = $badRequest->response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $decoded = json_decode((string) $body, true);
        $found = null;
        if (is_array($decoded)) {
            array_walk_recursive($decoded, function (mixed $value, int|string $key) use (&$found): void {
                if ($key === 'correct_offset' && is_int($value)) {
                    $found = $value;
                }
            });
        }

        return $found;
    }

    private function client(): Client
    {
        if ($this->client instanceof Client) {
            return $this->client;
        }

        // トークン取得に失敗している間は、ファイルごとに取得し直さない(認証サーバーへの連打を避ける)
        if ($this->clientFailure instanceof Throwable) {
            throw $this->clientFailure;
        }

        try {
            $adapter = Storage::disk('dropbox')->getAdapter();
            if (! $adapter instanceof DropboxAdapter) {
                throw new RuntimeException('The dropbox disk does not use the Dropbox adapter.');
            }

            return $this->client = $adapter->getClient();
        } catch (Throwable $throwable) {
            $this->clientFailure = $throwable;

            throw $throwable;
        }
    }
}
