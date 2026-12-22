<?php

declare(strict_types=1);

namespace App\Services\FileInfo\Extractors\Pak;

/**
 * Extract text from TEXT node
 */
class TextNodeExtractor
{
    /**
     * Extract null-terminated string from node data as UTF-8
     */
    public static function extract(Node $node): string
    {
        $nullPos = strpos($node->data, "\0");

        return self::toUtf8($nullPos === false ? $node->data : substr($node->data, 0, $nullPos));
    }

    /**
     * pak は文字コードを持たないため、UTF-8・CP932・欧文(Windows-1252)のどれかをバイト列から決める。
     */
    private static function toUtf8(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return mb_convert_encoding($text, 'UTF-8', self::isJapanese($text) ? 'CP932' : 'Windows-1252');
    }

    /**
     * 欧文の「häuser」や「© 2004」もCP932として妥当なので、欧文ではまず現れないバイトがあるときだけ日本語とみなす。
     * 0x81-0x9F はかな・全角記号・常用漢字の1バイト目、0xA1-0xDF の連続は半角カナ。
     */
    private static function isJapanese(string $text): bool
    {
        return mb_check_encoding($text, 'CP932')
            && preg_match('/[\x81-\x9F]|[\xA1-\xDF]{2}/', $text) === 1;
    }
}
