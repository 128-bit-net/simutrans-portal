<?php

declare(strict_types=1);

namespace App\Services\FileInfo;

class TextService
{
    public function removeBom(string $text): string
    {
        // Fast path: Check if BOM exists before regex
        if (! str_starts_with($text, "\xEF\xBB\xBF")) {
            return $text;
        }

        return substr($text, 3); // Remove 3-byte UTF-8 BOM
    }

    /**
     * mb_detect_encodingの候補指定では正しく読めないテキストをUTF-8にする.
     *
     * @return string|null 対象外ならnull
     */
    public function convertUtf16OrCp932(string $text): ?string
    {
        $utf16 = match (substr($text, 0, 2)) {
            "\xFF\xFE" => 'UTF-16LE',
            "\xFE\xFF" => 'UTF-16BE',
            default => null,
        };
        if ($utf16 !== null) {
            return mb_convert_encoding(substr($text, 2), 'UTF-8', $utf16);
        }

        // CP932固有文字(①、㈱、髙など)を含むとSJISとしては不正になる
        if (mb_check_encoding($text, 'SJIS') || mb_check_encoding($text, 'EUC-JP') || ! mb_check_encoding($text, 'CP932')) {
            return null;
        }

        $converted = mb_convert_encoding($text, 'UTF-8', 'CP932');

        // 欧文(Latin-1)もCP932として妥当になりうるため、外字を含まず、かな・全角記号などがある場合だけ日本語とみなす
        $isJapanese = preg_match('/[\x{E000}-\x{F8FF}]/u', $converted) === 0
            && preg_match('/[\x{2010}-\x{27BF}\x{3000}-\x{30FF}\x{3200}-\x{33FF}\x{FF01}-\x{FF60}]/u', $converted) === 1;

        return $isJapanese ? $converted : null;
    }

    public function encoding(string $text): string
    {
        // Skip encoding detection for already valid UTF-8 (performance optimization)
        if (mb_check_encoding($text, 'UTF-8')) {
            return trim($text);
        }

        // trimはUTF-16のNULバイトを削るため、変換してから行う
        $converted = $this->convertUtf16OrCp932($text);
        if ($converted !== null) {
            return trim($converted);
        }

        $enc = mb_detect_encoding($text, ['UTF-8', 'SJIS', 'EUC-JP']) ?: 'UTF-8';
        $encoded = mb_convert_encoding(trim($text), 'UTF-8', $enc);
        if ($encoded === false) {
            throw new InvalidEncodingException($text);
        }

        $result = json_encode([$encoded]);

        if ($result === false) {
            throw new InvalidEncodingException($text);
        }

        return $encoded;
    }
}
