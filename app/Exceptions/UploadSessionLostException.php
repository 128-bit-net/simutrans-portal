<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Dropboxの分割アップロードのセッションを続けられない(位置が食い違った・期限切れ)。
 * 位置が食い違った場合はDropbox側が受け取り済みの位置が分かる。
 */
class UploadSessionLostException extends RuntimeException
{
    public function __construct(public readonly ?int $correctOffset = null)
    {
        parent::__construct('Dropbox upload session was lost.');
    }
}
