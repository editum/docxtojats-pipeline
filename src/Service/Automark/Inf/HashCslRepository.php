<?php

namespace App\Service\Automark\Inf;

use App\Service\Automark\Dom\CitationTextNormalizer;
use App\Service\Automark\Dom\CslRepositoryInterface;
use InvalidArgumentException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use stdClass;

final class HashCslRepository implements CslRepositoryInterface, LoggerAwareInterface
{
    const DEBUG = false;

    private LoggerInterface $logger;

    /** @var array */
    private $cslArray;
    /** @var array */
    private $cslMap;

    public function __construct()
    {
        $this->clear();
    }

    public function add($id, stdClass $csl): void
    {
        $firstPage = $lastPage = 0;
        if ($page = $csl->page ?? null) {
            $page = CitationTextNormalizer::normalizePunctuation((string) $page);
            $pages = explode('-', $page);
            if (! empty($pages)) {
                $firstPage = trim(current($pages));
                $lastPage = trim(end($pages));
            }
        }

        // Add metadata to the CSL
        $csl->{self::ID} = $id;
        $csl->{self::FIRST_PAGE} = $firstPage;
        $csl->{self::LAST_PAGE} = $lastPage;
        if (property_exists($csl, self::CITATIONS)) {
            if (is_array($csl->{self::CITATIONS}) || $csl->{self::CITATIONS} instanceof stdClass) {
                $csl->{self::CITATIONS} = array_values(array_unique((array) $csl->{self::CITATIONS}));
            } elseif (is_string($csl->{self::CITATIONS})) {
                $csl->{self::CITATIONS} = [$csl->{self::CITATIONS}];
            } else {
                $csl->{self::CITATIONS} = [];
            }
        } else {
            $csl->{self::CITATIONS} = [];
        }

        // Add the object to the collection
        $this->cslArray[$id] = $csl;

        // Map by id
        $this->cslMap[self::SEARCHBY_ID][$id][] = $csl;

        // Map by citation
        foreach ($csl->{self::CITATIONS} as $citation) {
            $this->cslMap[self::CITATIONS][$citation] = $csl;
        }

        // Map authors (fall back to editor for edited books with no author)
        $authorsList = [];
        if (property_exists($csl, 'author') && is_array($csl->author) && ! empty($csl->author)) {
            $authorsList = $csl->author;
        } elseif (property_exists($csl, 'editor') && is_array($csl->editor) && ! empty($csl->editor)) {
            $authorsList = $csl->editor;
        }

        $note = (string) ($csl->{self::NOTE} ?? '');
        $countAuthors = 0;
        foreach ($authorsList as $author) {
            $aliases = $this->extractAuthorAliases($author, $countAuthors === 0 ? $note : '');
            if (empty($aliases)) {
                continue;
            }
            $countAuthors++;
            $bucket = ($countAuthors === 1)
                ? self::SEARCHBY_FIRST_AUTHOR
                : self::SEARCHBY_OTHER_AUTHOR;

            foreach ($aliases as $alias) {
                $this->cslMap[$bucket][$alias][] = $csl;
            }
        }

        $hasMultipleAuthors = ($countAuthors > 1);
        $this->cslMap[self::SEARCHBY_MULTIPLE_AUTHORS][$hasMultipleAuthors][] = $csl;
        // If AnyStyle collapsed "Author et al." into 1 author, also mark as multi-author
        if ($countAuthors === 1 && $note !== '' && preg_match('/\bet\s+al\.?/iu', $note)) {
            $this->cslMap[self::SEARCHBY_MULTIPLE_AUTHORS][true][] = $csl;
        }

        // Map titles (normalized + short title before colon)
        if (property_exists($csl, 'title') && is_string($csl->title) && trim($csl->title) !== '') {
            $titleNormalized = CitationTextNormalizer::normalizeForLookup(
                CitationTextNormalizer::stripEdgeSymbols($csl->title)
            );
            if ($titleNormalized !== '') {
                $this->cslMap[self::SEARCHBY_TITLE][$titleNormalized][] = $csl;
                $colonPos = strpos($titleNormalized, ':');
                if ($colonPos !== false) {
                    $shortTitle = trim(substr($titleNormalized, 0, $colonPos));
                    if ($shortTitle !== '' && $shortTitle !== $titleNormalized) {
                        $this->cslMap[self::SEARCHBY_TITLE][$shortTitle][] = $csl;
                    }
                }
            }
        }

        // Map years (supports string, int, object->year, date-parts, raw, literal, ranges, suffixes, note fallback)
        foreach ($this->extractYears($csl) as $yearKey) {
            $this->cslMap[self::SEARCHBY_YEAR][$yearKey][] = $csl;
        }

        if (self::DEBUG) {
            if (array_key_exists(self::SEARCHBY_FIRST_AUTHOR, $this->cslMap)) {
                ksort($this->cslMap[self::SEARCHBY_FIRST_AUTHOR]);
            }
            if (array_key_exists(self::SEARCHBY_OTHER_AUTHOR, $this->cslMap)) {
                ksort($this->cslMap[self::SEARCHBY_OTHER_AUTHOR]);
            }
        }
    }

    /**
     * Generates normalized lookup aliases for a CSL author/editor object.
     *
     * @param mixed $author
     * @return string[]
     */
    private function extractAuthorAliases($author, string $noteForFirstAuthor = ''): array
    {
        $data = (array) $author;
        $rawLiteral = isset($data['literal']) && is_string($data['literal']) ? $data['literal'] : '';
        $rawFamily = isset($data['family']) && is_string($data['family']) ? $data['family'] : '';
        $rawGiven = isset($data['given']) && is_string($data['given']) ? $data['given'] : '';

        $particleParts = [];
        foreach (['dropping-particle', 'non-dropping-particle', 'particle'] as $pKey) {
            if (isset($data[$pKey]) && is_string($data[$pKey]) && trim($data[$pKey]) !== '') {
                $particleParts[] = CitationTextNormalizer::stripEdgeSymbols($data[$pKey]);
            }
        }
        $particle = trim(implode(' ', array_unique($particleParts)));

        $literal = $rawLiteral !== '' ? CitationTextNormalizer::stripEdgeSymbols($rawLiteral) : '';
        $family = $rawFamily !== '' ? CitationTextNormalizer::stripEdgeSymbols($rawFamily) : '';
        $given = $rawGiven !== '' ? CitationTextNormalizer::stripEdgeSymbols($rawGiven) : '';

        $rawAliases = [];

        if ($literal !== '') {
            $rawAliases[] = $literal;
            // Extract corporate name & acronym if formatted as "World Health Organization (WHO)" or "... [MSP]"
            if (preg_match('/^(.+?)\s*[\(\[]([^)\]]+)[\)\]]$/u', $literal, $m)) {
                $rawAliases[] = trim($m[1]);
                $rawAliases[] = trim($m[2]);
            }
            $acronym = $this->buildCorporateAcronym($literal);
            if ($acronym !== null) {
                $rawAliases[] = $acronym;
            }
        }

        $fullname = [];
        $surname = [];
        if ($given !== '') {
            $fullname[] = $given;
        }
        if ($particle !== '') {
            $fullname[] = $particle;
            $surname[] = $particle;
        }
        if ($family !== '') {
            $fullname[] = $family;
            $surname[] = $family;
            $rawAliases[] = $family;

            $firstWord = explode(' ', $family)[0];
            if ($firstWord !== '' && $firstWord !== $family) {
                $rawAliases[] = $firstWord;
            }
            // Allow matching hyphenated surnames written with a space (e.g. "Zadworna Cieslak")
            $normalizedHyphenFamily = CitationTextNormalizer::normalizePunctuation($family);
            if (strpos($normalizedHyphenFamily, '-') !== false) {
                $rawAliases[] = str_replace('-', ' ', $normalizedHyphenFamily);
            }
        } elseif ($given !== '') {
            // Handle malformed CSL entries where AnyStyle placed a surname in "given"
            $rawAliases[] = $given;
        }

        if (! empty($surname)) {
            $rawAliases[] = implode(' ', $surname);
        }
        if (! empty($fullname)) {
            $fullNameStr = implode(' ', $fullname);
            $rawAliases[] = $fullNameStr;
            // Detect corporate authors parsed by AnyStyle into given+family (no initials/dots, >= 3 words)
            // e.g. given="World Health", family="Organization" -> acronym "WHO"
            if ($given !== '' && $family !== '' && strpos($given, '.') === false) {
                $acronym = $this->buildCorporateAcronym($fullNameStr);
                if ($acronym !== null) {
                    $rawAliases[] = $acronym;
                }
            }
        }

        // For the first author, also detect explicit bracketed/parenthesized acronyms before the year in note
        // e.g. "Ministerio de Salud Pública [MSP] (2025)." or "World Health Organization (WHO) (2024)."
        if ($noteForFirstAuthor !== '') {
            if (preg_match('/^[^()]{2,120}[\[\(]([A-Z]{2,10})[\]\)]\s*\(/u', $noteForFirstAuthor, $acrMatch)) {
                $rawAliases[] = $acrMatch[1];
            }
        }

        $aliases = [];
        foreach ($rawAliases as $alias) {
            $normalized = CitationTextNormalizer::normalizeForLookup($alias);
            if ($normalized !== '') {
                $aliases[] = $normalized;
            }
        }

        return array_values(array_unique($aliases));
    }

    /**
     * Builds an initialism (e.g. "WHO", "ITC", "APA", "MSP") for multi-word corporate names (>= 3 content words,
     * or >= 2 words when explicitly capitalized without initials).
     */
    private function buildCorporateAcronym(string $name): ?string
    {
        $clean = preg_replace('/[\(\[].*?[\)\]]/u', '', $name);
        $words = preg_split('/[\s\h]+/u', trim($clean), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 3) {
            return null;
        }

        $stopWords = ['of', 'the', 'and', 'for', 'in', 'on', 'to', 'de', 'del', 'la', 'las', 'el', 'los', 'y', 'e', 'en', 'por', 'para', 'et', 'du', 'des', '&'];
        $letters = [];
        foreach ($words as $w) {
            $lower = mb_strtolower($w, 'UTF-8');
            if (in_array($lower, $stopWords, true)) {
                continue;
            }
            // Skip if any token looks like a person initial (e.g. "J." or single letter)
            if (mb_strlen($w, 'UTF-8') < 2 || strpos($w, '.') !== false) {
                return null;
            }
            if (! preg_match('/^\p{Lu}/u', $w)) {
                return null;
            }
            $letters[] = mb_substr($w, 0, 1, 'UTF-8');
        }

        if (count($letters) < 2) {
            return null;
        }

        return implode('', $letters);
    }

    /**
     * Extracts all indexable year / date keys from a CSL object and its note.
     *
     * @return string[]
     */
    private function extractYears(stdClass $csl): array
    {
        $rawCandidates = [];
        $issued = $csl->issued ?? null;

        if (is_string($issued) || is_int($issued)) {
            $rawCandidates[] = (string) $issued;
        } elseif (is_object($issued)) {
            if (isset($issued->{'date-parts'}) && is_array($issued->{'date-parts'})) {
                $firstPart = $issued->{'date-parts'}[0] ?? null;
                if (is_array($firstPart) && isset($firstPart[0]) && $firstPart[0] !== '') {
                    $rawCandidates[] = (string) $firstPart[0];
                }
            }
            if (isset($issued->year) && $issued->year !== '') {
                $rawCandidates[] = (string) $issued->year;
            }
            if (isset($issued->raw) && is_string($issued->raw) && trim($issued->raw) !== '') {
                $rawCandidates[] = $issued->raw;
            }
            if (isset($issued->literal) && is_string($issued->literal) && trim($issued->literal) !== '') {
                $rawCandidates[] = $issued->literal;
            }
        } elseif (is_array($issued)) {
            if (isset($issued['date-parts'][0][0])) {
                $rawCandidates[] = (string) $issued['date-parts'][0][0];
            } elseif (isset($issued['year'])) {
                $rawCandidates[] = (string) $issued['year'];
            }
        }

        $note = (string) ($csl->{self::NOTE} ?? '');
        if ($note !== '') {
            // Look for parenthesized APA date in note: (2020), (2020a), (1998–2017), (in press), (en prensa), (n.d.), (s.f.)
            if (preg_match('/\(\s*((?:1[5-9]\d{2}|2\d{3})[a-z]?(?:\s*[-–—]\s*(?:1[5-9]\d{2}|2\d{3})[a-z]?)?|in\s+press|en\s+prensa|n\.\s*d\.|s\.\s*f\.)(?:\s*,[^)]*)?\s*\)/iu', $note, $m)) {
                $rawCandidates[] = $m[1];
            } elseif (empty($rawCandidates) && preg_match('/\b(1[5-9]\d{2}|2\d{3})([a-z])?\b/u', $note, $m)) {
                $rawCandidates[] = $m[0];
            }
        }

        $years = [];
        foreach ($rawCandidates as $raw) {
            $norm = CitationTextNormalizer::normalizeYear($raw);
            if ($norm === '') {
                continue;
            }

            if (preg_match('/^(\d{4})([a-z])?-(\d{4})([a-z])?$/u', $norm, $m)) {
                $years[] = $norm;
                $years[] = $m[1];
                $years[] = $m[3];
                if (! empty($m[2])) {
                    $years[] = $m[1] . $m[2];
                }
                if (! empty($m[4])) {
                    $years[] = $m[3] . $m[4];
                }
            } elseif (preg_match('/^(\d{4})([a-z])$/u', $norm, $m)) {
                $years[] = $norm;
                $years[] = $m[1];
            } elseif (preg_match('/^(\d{4})$/u', $norm, $m)) {
                $years[] = $m[1];
            } elseif (preg_match('/^(in press|en prensa|n\.d\.|s\.f\.)$/u', $norm, $m)) {
                $years[] = $m[1];
            } elseif (preg_match('/\b(1[5-9]\d{2}|2\d{3})([a-z])?\b/u', $norm, $m)) {
                $years[] = $m[1];
                if (! empty($m[2])) {
                    $years[] = $m[1] . $m[2];
                }
            }
        }

        return array_values(array_unique($years));
    }

    public function clear(): void
    {
        $this->cslArray = [];
        $this->cslMap = [
            self::CITATIONS                 => [],
            self::SEARCHBY_ID               => [],
            self::SEARCHBY_TITLE            => [],
            self::SEARCHBY_FIRST_AUTHOR     => [],
            self::SEARCHBY_OTHER_AUTHOR     => [],
            self::SEARCHBY_MULTIPLE_AUTHORS => [],
            self::SEARCHBY_YEAR             => [],
        ];
    }

    public function isEmpty(): bool
    {
        return empty($this->cslArray);
    }

    public function getAll(): array
    {
        return $this->cslArray;
    }

    public function getById(int $id): ?stdClass
    {
        return $this->cslArray[$id] ?? null;
    }

    public function query(array $criteria, string $op = self::AND): array
    {
        assert($op == self::AND || $op == self::OR, 'Operation must be AND or OR.');

        $entries = [];
        $first = true;
        foreach ($criteria as $key => $value) {
            // Found the leaf that may have the entries
            if (! is_array($value)) {
                // Check for valid key
                if (! array_key_exists($key, $this->cslMap)) {
                    throw new InvalidArgumentException('Search criteria not valid: ' . $key);
                }
                if (in_array($key, [self::SEARCHBY_FIRST_AUTHOR, self::SEARCHBY_OTHER_AUTHOR, self::SEARCHBY_TITLE], true)) {
                    $value = CitationTextNormalizer::normalizeForLookup((string) $value);
                } elseif ($key === self::SEARCHBY_YEAR) {
                    $value = CitationTextNormalizer::normalizeYear((string) $value);
                }
                // Some maps could be a single object like citations map.
                $b = $this->cslMap[$key][$value] ?? [];
                if (is_object($b)) {
                    $b = [$b];
                }
            }
            // We assume it's an operation when $value is an array and $key not numeric
            elseif (! is_numeric($key)) {
                $b = $this->query($value, $key);
            }
            // Nested group
            else {
                $b = $this->query($value);
            }

            switch ($op) {
                case self::AND:
                    if ($first) {
                        $entries = $b;
                        $first = false;
                    } else {
                        $entries = array_values(array_uintersect(
                            $entries,
                            $b,
                            static function ($a, $b) {
                                return strcmp(spl_object_hash($a), spl_object_hash($b));
                            }
                        ));
                    }
                    if (empty($entries)) {
                        return [];
                    }
                    break;
                case self::OR:
                    $seen = [];
                    foreach ($entries as $item) {
                        $seen[spl_object_hash($item)] = true;
                    }
                    foreach ($b as $item) {
                        $hash = spl_object_hash($item);
                        if (! isset($seen[$hash])) {
                            $entries[] = $item;
                            $seen[$hash] = true;
                        }
                    }
                    break;
            }
        }
        return $entries;
    }

    public function queryPattern(string $pattern): ?stdClass
    {
        foreach ($this->cslArray as $entry) {
            if ($note = ($entry->{self::NOTE} ?? null)) {
                if ($result = @preg_match($pattern, $note)) {
                    return $entry;
                } elseif ($result === false) {
                    return null;
                }
            }
        }
        return null;
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }
}
