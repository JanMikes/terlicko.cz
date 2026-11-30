<?php

declare(strict_types=1);

namespace Terlicko\Web\Services\Ai;

final class TextSanitizer
{
    /**
     * One well-formed UTF-8 character (RFC 3629), ASCII included.
     */
    private const string UTF8_CHAR = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
        . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    /**
     * Return valid UTF-8 without destroying text that is ALREADY UTF-8.
     *
     * PDF extraction often yields UTF-8 with a few stray single-byte (Windows-1250) runs from
     * one embedded font. Re-encoding the whole text as ISO-8859-1 in that case turned entire
     * newsletters into mojibake ("TÄ›rlicko"). Only the invalid bytes are repaired: each is
     * decoded as Windows-1250 (Czech), the encoding such runs come from.
     */
    public static function sanitizeUtf8(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $repaired = preg_replace_callback(
            '/((?:' . self::UTF8_CHAR . ')+)|([\x80-\xFF])/s',
            static function (array $match): string {
                if (($match[2] ?? '') === '') {
                    return $match[1];
                }

                $decoded = @iconv('Windows-1250', 'UTF-8', $match[2]);

                return $decoded === false ? '' : $decoded;
            },
            $text,
        );

        return mb_scrub($repaired ?? $text, 'UTF-8');
    }
}
