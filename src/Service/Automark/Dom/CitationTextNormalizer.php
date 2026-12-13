<?php

namespace App\Service\Automark\Dom;

use Normalizer;

final class CitationTextNormalizer
{
    /**
     * Characters that do not decompose to ASCII base letters under Unicode NFD.
     */
    private const TRANSLITERATION_MAP = [
        'ı' => 'i',
        'İ' => 'i',
        'ł' => 'l',
        'ø' => 'o',
        'ß' => 'ss',
        'đ' => 'd',
        'ð' => 'd',
        'þ' => 'th',
        'æ' => 'ae',
        'œ' => 'oe',
        'ħ' => 'h',
        'ŋ' => 'n',
        'ŧ' => 't',
    ];

    /**
     * Fallback diacritic map used only when the intl extension (Normalizer) is unavailable.
     */
    private const FALLBACK_DIACRITICS_MAP = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ĩ' => 'i', 'ī' => 'i', 'ĭ' => 'i', 'į' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o', 'ō' => 'o', 'ŏ' => 'o', 'ő' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ũ' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ñ' => 'n', 'ń' => 'n', 'ņ' => 'n', 'ň' => 'n',
        'ç' => 'c', 'ć' => 'c', 'ĉ' => 'c', 'ċ' => 'c', 'č' => 'c',
        'ś' => 's', 'ŝ' => 's', 'ş' => 's', 'š' => 's', 'ș' => 's',
        'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
        'ğ' => 'g', 'ĝ' => 'g', 'ġ' => 'g', 'ģ' => 'g',
        'ý' => 'y', 'ÿ' => 'y', 'ŷ' => 'y',
        'ŕ' => 'r', 'ŗ' => 'r', 'ř' => 'r',
        'ť' => 't', 'ţ' => 't', 'ț' => 't',
        'ď' => 'd', 'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l', 'ķ' => 'k', 'ĥ' => 'h', 'ĵ' => 'j', 'ŵ' => 'w',
    ];

    /**
     * Replaces all Unicode whitespace and invisible spaces with a single ASCII space.
     */
    public static function normalizeWhitespace(string $text): string
    {
        $text = preg_replace('/[\x{200B}\x{FEFF}]/u', '', $text);
        $text = preg_replace('/[\s\h\x{00A0}\x{202F}\x{2009}\x{2007}\x{200A}]+/u', ' ', $text);
        return trim($text);
    }

    /**
     * Normalizes typographic hyphens/dashes and apostrophes to ASCII equivalents.
     */
    public static function normalizePunctuation(string $text): string
    {
        $text = preg_replace('/[\x{2010}\x{2011}\x{2012}\x{2013}\x{2014}\x{2212}]/u', '-', $text);
        $text = preg_replace('/[\x{2018}\x{2019}\x{02BC}\x{00B4}`]/u', "'", $text);
        return $text;
    }

    /**
     * Strips leading/trailing decorative symbols (such as meta-analysis asterisks ✱, *, bullets).
     */
    public static function stripEdgeSymbols(string $text): string
    {
        $text = self::normalizeWhitespace($text);
        $text = preg_replace('/^[^\p{L}\p{N}]+/u', '', $text);
        $text = preg_replace('/[^\p{L}\p{N}.]+$/u', '', $text);
        return trim($text);
    }

    /**
     * Lowercases and removes diacritics across Latin and international scripts.
     */
    public static function foldDiacritics(string $text): string
    {
        // Map Turkish dotted capital İ before lowercasing to avoid locale/combining dot artifacts
        $text = str_replace('İ', 'i', $text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, self::TRANSLITERATION_MAP);

        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $text = preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        } else {
            $text = strtr($text, self::FALLBACK_DIACRITICS_MAP);
        }

        return $text;
    }

    /**
     * Produces a canonical, accent-folded, punctuation-normalized lookup key for author/title matching.
     */
    public static function normalizeForLookup(string $text): string
    {
        $text = self::normalizeWhitespace($text);
        $text = self::normalizePunctuation($text);
        $text = self::foldDiacritics($text);
        $text = preg_replace('/\s*-\s*/u', '-', $text);
        return trim($text);
    }

    /**
     * Produces a lowercase, punctuation-normalized form preserving diacritics (for tie-breaking exact matches).
     */
    public static function normalizeExact(string $text): string
    {
        $text = self::normalizeWhitespace($text);
        $text = self::normalizePunctuation($text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/\s*-\s*/u', '-', $text);
        return trim($text);
    }

    /**
     * Normalizes a citation year / APA date token (e.g. "2020a", "1998–2017", "in press", "s. f.").
     */
    public static function normalizeYear(string $year): string
    {
        $year = self::normalizeWhitespace($year);
        $year = self::normalizePunctuation($year);
        $year = mb_strtolower($year, 'UTF-8');
        $year = preg_replace('/\s*-\s*/u', '-', $year);
        $year = preg_replace('/^([ns])\.\s*([df])\.$/u', '$1.$2.', $year);
        return trim($year);
    }
}
