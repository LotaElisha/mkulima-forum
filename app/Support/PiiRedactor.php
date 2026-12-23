<?php

namespace App\Support;

/**
 * Takes personal details out of text that is about to leave our database: log
 * lines, and prompts sent to an outside model.
 *
 * It catches what has a recognisable shape. It cannot recognise a name, so
 * code that builds a prompt must not put one in (ADR-004).
 */
final class PiiRedactor
{
    private const PATTERNS = [
        '/\b(Bearer\s+|Basic\s+)[A-Za-z0-9._~+\/|=-]{8,}/i' => '$1[redacted]',
        '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/' => '[email]',
        // NIDA number, 20 digits, usually written 19900101-12345-12345-12.
        '/(?<![\w-])\d{8}-?\d{5}-?\d{5}-?\d{2}(?![\w-])/' => '[national-id]',
        '/(?<![\w-])(?:\+|00)[1-9](?:[ -]?\d){8,13}(?![\w-])/' => '[phone]',
        '/(?<![\w-])255[ -]?[67]\d{2}[ -]?\d{3}[ -]?\d{3}(?![\w-])/' => '[phone]',
        '/(?<![\w-])0[67]\d{2}[ -]?\d{3}[ -]?\d{3}(?![\w-])/' => '[phone]',
        // Four or more decimals is a point on a farm, not a district.
        '/(?<![\w.-])-?\d{1,2}\.\d{4,},\s*-?\d{1,3}\.\d{4,}(?!\w)/' => '[location]',
    ];

    private const SECRET_KEYS = '/password|passwd|secret|token|api_?key|authorization|cookie|otp|^code$|id_number|kyc_documents/i';

    public static function text(string $text): string
    {
        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? '[unreadable text removed]';
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                is_string($key) && $value !== null && preg_match(self::SECRET_KEYS, $key) === 1 => '[redacted]',
                is_array($value) => self::array($value),
                is_string($value) => self::text($value),
                default => $value,
            };
        }

        return $data;
    }
}
