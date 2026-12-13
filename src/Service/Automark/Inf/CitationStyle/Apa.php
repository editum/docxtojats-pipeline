<?php

namespace App\Service\Automark\Inf\CitationStyle;

use App\Service\Automark\Dom\CitationStyle\AbstractCitationStyle;
use App\Service\Automark\Dom\CitationStyle\CitationPresetTrait;
use App\Service\Automark\Dom\CitationStyle\SupportPresetCitationsInterface;
use App\Service\Automark\Dom\CitationTextNormalizer;
use App\Service\Automark\Dom\CslRepositoryInterface;
use DOMDocument;
use DOMNode;
use stdClass;

/**
 * Citation Style
 * American Psychological Association (APA)
 */
final class Apa extends AbstractCitationStyle implements SupportPresetCitationsInterface
{
    use CitationPresetTrait;

    const DEBUG = true;

    const NAME            = 'apa';
    const DISPLAY_NAME    = 'America Psychological Association (APA)';
    const DOM_XPATH_QUERY = '/article/body//p | /article/body//td[not(.//p)] | /article/front//abstract//p';

    const REGEX_BALANCED_PARENTHESIS = '/\(((?:[^)(]+|(?R))*+)\)/u';

    /**
     * APA date/year token: 4-digit year (optional disambiguation letter a-z, optional range)
     * or APA undated/in-press markers.
     */
    private const DATE_TOKEN = '(?:(?:1[5-9]\d{2}|2\d{3})[a-z]?(?:[\s\h]*[-–—‐][\s\h]*(?:1[5-9]\d{2}|2\d{3})[a-z]?)?|in[\s\h]+press|en[\s\h]+prensa|n\.[\s\h]*d\.|s\.[\s\h]*f\.)';

    /**
     * APA 7th edition locators (English, Spanish & common variants):
     * - Pages: ", p. 15", ", pp. 15–20", ", pág. 12", ", págs. 12–14", ", pg. 5", ", p. iv", ", p. e123"
     * - Colon page notation: ": 15", ": 15–20"
     * - Specific parts: ", para. 4", ", párr. 3", ", chap. 2", ", cap. 2", ", sec. 3", ", equation 4", ", Table 1", etc.
     */
    private const PAGE_NUM = '(?:[a-z]?\d+[a-z]?|(?-i:[ivxlcdm]+))';

    private const LOCATOR_TOKEN =
        '(?:' .
            '(?:,[\s\h]*|[\s\h]*:[\s\h]*)(?:pp?\.?|págs?\.?|pgs?\.?)[\s\h]*' . self::PAGE_NUM .
                '(?:[\s\h]*[-–—‐][\s\h]*' . self::PAGE_NUM . ')?' .
                '(?:[\s\h]*,[\s\h]*' . self::PAGE_NUM . '(?:[\s\h]*[-–—‐][\s\h]*' . self::PAGE_NUM . ')?)*' .
            '|' .
            '[\s\h]*:[\s\h]*[a-z]?\d+[a-z]?(?:[\s\h]*[-–—‐][\s\h]*[a-z]?\d+[a-z]?)?(?:[\s\h]*,[\s\h]*[a-z]?\d+[a-z]?(?:[\s\h]*[-–—‐][\s\h]*[a-z]?\d+[a-z]?)?)*' .
            '|' .
            ',[\s\h]*(?:paras?\.?|párrs?\.?|chaps?\.?|caps?\.?|secs?\.?|seccs?\.?|tables?|tablas?|figs?\.?|figures?|figuras?|eqs?\.?|equations?|ecuaciones?|lines?|líneas?|slides?|parts?|partes?|vols?\.?|arts?\.?|nos?\.?|núms?\.?)[\s\h]*\d+[a-z]?(?:[\s\h]*[-–—‐][\s\h]*\d+[a-z]?)?' .
        ')';

    /**
     * Common lowercase surname particles across languages.
     */
    private const SURNAME_PARTICLES = [
        'de', 'del', 'dela', 'da', 'do', 'dos', 'das', 'di', 'du', 'des',
        'la', 'las', 'le', 'les', 'lo', 'los',
        'van', 'von', 'vom', 'der', 'den', 'ten', 'ter', 'te', 'op', 'aan',
        'al', 'el', 'bin', 'ben', 'ibn', 'abu', 'abou', 'st.', 'st', 'san', 'santa',
    ];

    /**
     * Leading signal phrases that commonly precede parenthetical APA citations.
     */
    private const REGEX_SIGNAL_PREFIX = '/^(?:' .
        'for[\s\h]+a[\s\h]+review|for[\s\h]+reviews|para[\s\h]+una[\s\h]+revisión|' .
        'see[\s\h]+also|see|véase[\s\h]+también|véase|ver[\s\h]+también|ver|' .
        'e\.[\s\h]*g\.?|i\.[\s\h]*e\.?|cfr?\.|compare|compárese|' .
        'p\.[\s\h]*ej\.?|por[\s\h]+ejemplo|for[\s\h]+example|for[\s\h]+instance|' .
        'as[\s\h]+cited[\s\h]+in|cited[\s\h]+in|citado[\s\h]+en|' .
        'adapted[\s\h]+from|adaptado[\s\h]+de|reviewed[\s\h]+in|reviewed[\s\h]+by|' .
        'as[\s\h]+in|como[\s\h]+en|según|among[\s\h]+others|entre[\s\h]+otros' .
    ')(?:[\s\h]*[,:][\s\h]*|[\s\h]+)/iu';

    private const REGEX_ET_AL_SUFFIX = '/(?:[\s\h]*,)?[\s\h]+(?:et|at)[\s\h]+al\.?(?:[\'’]s?)?[\s\h]*$/iu';

    private const REGEX_SPLIT_AUTHORS = '/[\s\h]*(?:,|&|(?:\band\b)|(?:\bet\b)|(?:\bund\b)|(?:\b[ye]\b(?!\.)))[\s\h]*/iu';

    private int $nextId = 1;

    public function generateId(string $plainreference)
    {
        return $this->nextId++;
    }

    public function buildCitationReferenceMapFromDetected(
        DOMDocument $doc,
        CslRepositoryInterface $repository,
        DOMNode $node,
        &$replacements
    ): void {
        $text = $node->textContent;
        if ($text === '' || $text === null) {
            return;
        }

        $logContext = [
            'style' => static::NAME,
        ];

        // 1. Detect parenthetical citations: (Author, 2020; Author2 et al., 2021, p. 15)
        $this->detectParentheticalCitations($doc, $repository, $text, $replacements, $logContext);

        // 2. Detect narrative citations: Author (2020), Author1 and Author2’s (2023), Author et al. (2020, p. 15)
        $this->detectNarrativeCitations($doc, $repository, $text, $replacements, $logContext);
    }

    /**
     * Scans balanced parenthesized groups (including nested parentheses) for parenthetical APA citations.
     */
    private function detectParentheticalCitations(
        DOMDocument $doc,
        CslRepositoryInterface $repository,
        string $text,
        array &$replacements,
        array $logContext
    ): void {
        if (! preg_match_all(self::REGEX_BALANCED_PARENTHESIS, $text, $multiCitations)) {
            return;
        }

        foreach ($multiCitations[1] as $group) {
            // Recurse into nested parentheses if present (e.g. "(see previous studies (Smith, 2020))")
            if (strpos($group, '(') !== false && strpos($group, ')') !== false) {
                $this->detectParentheticalCitations($doc, $repository, $group, $replacements, $logContext);
            }

            // APA 7th Section 8.11: citations nested inside parentheses use square brackets: (text [Author, 2020])
            if (strpos($group, '[') !== false && strpos($group, ']') !== false) {
                if (preg_match_all('/\[([^\[\]]+)\]/u', $group, $bracketMatches)) {
                    foreach ($bracketMatches[1] as $bracketGroup) {
                        $this->processParentheticalGroup($doc, $repository, $bracketGroup, $replacements, $logContext);
                    }
                }
            }

            $this->processParentheticalGroup($doc, $repository, $group, $replacements, $logContext);
        }
    }

    /**
     * Processes the contents of a single parenthesized group.
     */
    private function processParentheticalGroup(
        DOMDocument $doc,
        CslRepositoryInterface $repository,
        string $group,
        array &$replacements,
        array $logContext
    ): void {
        // Split by ';' while preserving exact separator substrings for multi-year reconstruction
        $parts = preg_split('/(;)/u', $group, -1, PREG_SPLIT_DELIM_CAPTURE);
        $segments = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            $segments[] = [
                'text' => $parts[$i],
                'sepAfter' => $parts[$i + 1] ?? '',
            ];
        }

        $bareYearRegex = '/^[\s\h]*(?<year>' . self::DATE_TOKEN . ')(?<locator>' . self::LOCATOR_TOKEN . ')?[\s\h]*$/iu';

        $count = count($segments);
        for ($i = 0; $i < $count; $i++) {
            $rawSeg = $segments[$i]['text'];
            $trimmedSeg = trim($rawSeg);
            if ($trimmedSeg === '') {
                continue;
            }

            $logContext['citation'] = $trimmedSeg;

            // 1. Check preset citations directly on the trimmed segment
            if (! array_key_exists($trimmedSeg, $replacements)) {
                $sanitizedSeg = CitationTextNormalizer::normalizeWhitespace($trimmedSeg);
                $presetCriteria = [[CslRepositoryInterface::CITATIONS => $trimmedSeg]];
                if ($sanitizedSeg !== $trimmedSeg) {
                    $presetCriteria[] = [CslRepositoryInterface::CITATIONS => $sanitizedSeg];
                }
                if ($list = $repository->query($presetCriteria, CslRepositoryInterface::OR)) {
                    if (static::DEBUG) {
                        $this->logger->debug('Reference found by preset citation', $logContext);
                    }
                    $this->addCitationReference($doc, $trimmedSeg, $list[0], $replacements);
                    continue;
                }
            }

            // 2. Check if following ';'-separated segments are bare years belonging to the same author
            //    Case A: Author typo with ';' instead of ',' before year: "(Gilboa-Schechtman et al.; 2023)"
            if (
                $i + 1 < $count
                && ! preg_match('/' . self::DATE_TOKEN . '/iu', $rawSeg)
                && preg_match($bareYearRegex, $segments[$i + 1]['text'])
            ) {
                $joinedSeg = $rawSeg . $segments[$i]['sepAfter'] . $segments[$i + 1]['text'];
                $trailingAfterJoined = [];
                $lookahead = $i + 1;
                while ($lookahead + 1 < $count && preg_match($bareYearRegex, $segments[$lookahead + 1]['text'], $bareMatch)) {
                    $trailingAfterJoined[] = [
                        'rawPrefix' => $segments[$lookahead]['sepAfter'],
                        'rawText'   => $segments[$lookahead + 1]['text'],
                        'year'      => $bareMatch['year'],
                        'locator'   => $bareMatch['locator'] ?? '',
                    ];
                    $lookahead++;
                }
                $this->extractParentheticalMatchesFromSegment(
                    $doc,
                    $repository,
                    $joinedSeg,
                    $trailingAfterJoined,
                    $replacements,
                    $logContext
                );
                $i = $lookahead;
                continue;
            }

            //    Case B: Multi-year separated by ';': "(Marinho et al., 2017; 2019)"
            $trailingSemicolonYears = [];
            $lookahead = $i;
            while ($lookahead + 1 < $count && preg_match($bareYearRegex, $segments[$lookahead + 1]['text'], $bareMatch)) {
                $trailingSemicolonYears[] = [
                    'rawPrefix' => $segments[$lookahead]['sepAfter'],
                    'rawText'   => $segments[$lookahead + 1]['text'],
                    'year'      => $bareMatch['year'],
                    'locator'   => $bareMatch['locator'] ?? '',
                ];
                $lookahead++;
            }

            $this->extractParentheticalMatchesFromSegment(
                $doc,
                $repository,
                $rawSeg,
                $trailingSemicolonYears,
                $replacements,
                $logContext
            );

            // Skip bare-year segments already inspected with the preceding author
            if (! empty($trailingSemicolonYears)) {
                $i = $lookahead;
            }
        }
    }

    /**
     * Extracts one or more parenthetical citations from a single ';'-delimited segment
     * (handles leading signal phrases, comma-separated citations, multi-year citations, and APA locators).
     */
    private function extractParentheticalMatchesFromSegment(
        DOMDocument $doc,
        CslRepositoryInterface $repository,
        string $segment,
        array $trailingSemicolonYears,
        array &$replacements,
        array $logContext
    ): void {
        $pattern = '/' .
            '(?<authors>(?:(?!\b(?:1[5-9]\d{2}|2\d{3})\b)[^;()])+?)' .
            '(?<sep>[\s\h]*[,;][\s\h]*|[\s\h]+)' .
            '(?<year>' . self::DATE_TOKEN . ')' .
            '(?<tail>' .
                '(?:' . self::LOCATOR_TOKEN . ')' .
                '|' .
                '(?:[\s\h]*,[\s\h]*' . self::DATE_TOKEN . '(?:' . self::LOCATOR_TOKEN . ')?)+' .
            ')?' .
            '(?![\p{L}\p{N}])' .
            '/iu';

        if (! preg_match_all($pattern, $segment, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            if (static::DEBUG) {
                $this->logger->debug('Not a citation', $logContext);
            }
            return;
        }

        $totalMatches = count($matches);
        foreach ($matches as $mIdx => $match) {
            $rawAuthors = $match['authors'][0];
            $authorsOffset = $match['authors'][1];
            $sep = $match['sep'][0];
            $firstYear = $match['year'][0];
            $tail = isset($match['tail']) && $match['tail'][1] !== -1 ? $match['tail'][0] : '';

            // Determine whether $tail is a locator or a list of extra years (e.g. ", 2010")
            $firstLocator = '';
            $extraYearEntries = [];
            if ($tail !== '') {
                if ($this->isLocatorString($tail)) {
                    $firstLocator = $tail;
                } else {
                    $extraYearEntries = $this->parseExtraYearTail($tail);
                }
            }

            // Attach trailing '; 2019' entries only to the last match in this segment
            $isLastMatch = ($mIdx === $totalMatches - 1);
            if ($isLastMatch && ! empty($trailingSemicolonYears)) {
                foreach ($trailingSemicolonYears as $semEntry) {
                    $extraYearEntries[] = $semEntry;
                }
            }

            $firstPage = $this->extractFirstPageFromLocator($firstLocator);

            // Resolve author phrase (stripping leading punctuation, signal phrases, or prose prefixes)
            $resolved = $this->resolveParentheticalAuthorPhrase(
                $repository,
                $rawAuthors,
                $firstYear,
                $firstPage,
                $logContext
            );

            if ($resolved === null) {
                if (static::DEBUG) {
                    $this->logger->debug('Reference not found', array_merge($logContext, ['citation' => trim($match[0][0])]));
                }
                continue;
            }

            /** @var stdClass $firstCsl */
            $firstCsl = $resolved['csl'];
            $cleanAuthorText = $resolved['matchedText'];
            $parsedAuthors = $resolved['parsed'];

            $firstCitationText = $cleanAuthorText . $sep . $firstYear . $firstLocator;

            // Check if extra years also resolve to references in the repository
            $resolvedExtras = [];
            foreach ($extraYearEntries as $extra) {
                $extraPage = $this->extractFirstPageFromLocator($extra['locator']);
                $extraCsl = $this->findReference(
                    $repository,
                    $parsedAuthors['authors'],
                    $parsedAuthors['hasEtAl'],
                    $extra['year'],
                    $extraPage,
                    $parsedAuthors['raw'],
                    $logContext
                );
                if ($extraCsl !== null) {
                    $resolvedExtras[] = [
                        'prefix' => $extra['rawPrefix'],
                        'text'   => trim($extra['rawText']),
                        'leadingSpace' => $this->extractLeadingWhitespace($extra['rawText']),
                        'trailingSpace' => $this->extractTrailingWhitespace($extra['rawText']),
                        'csl'    => $extraCsl,
                    ];
                } else {
                    // Stop attaching extra years as soon as one doesn't resolve
                    break;
                }
            }

            if (empty($resolvedExtras)) {
                if (! array_key_exists($firstCitationText, $replacements)) {
                    if (static::DEBUG) {
                        $this->logger->debug('Reference found by search criteria', array_merge($logContext, ['citation' => $firstCitationText]));
                    }
                    $this->addCitationReference($doc, $firstCitationText, $firstCsl, $replacements);
                }
            } else {
                // Build a DocumentFragment for multi-year parenthetical citation:
                // e.g. "Alden & Taylor, 2004, 2010" => <xref rid="bib3">Alden & Taylor, 2004</xref>, <xref rid="bib4">2010</xref>
                $fullKey = $firstCitationText;
                $fragment = $doc->createDocumentFragment();
                $fragment->appendChild($this->createRefNode($doc, $firstCsl->{CslRepositoryInterface::ID}, $firstCitationText));

                // Record the full first author+year citation on the first CSL (never record bare years in _citations)
                if (! in_array($firstCitationText, $firstCsl->{CslRepositoryInterface::CITATIONS}, true)) {
                    $firstCsl->{CslRepositoryInterface::CITATIONS}[] = $firstCitationText;
                }

                foreach ($resolvedExtras as $ex) {
                    $sepText = $ex['prefix'] . $ex['leadingSpace'];
                    $fragment->appendChild($doc->createTextNode($sepText));
                    $fragment->appendChild($this->createRefNode($doc, $ex['csl']->{CslRepositoryInterface::ID}, $ex['text']));
                    $fullKey .= $sepText . $ex['text'];
                }

                if (! array_key_exists($fullKey, $replacements)) {
                    $replacements[$fullKey] = $fragment;
                }
            }
        }
    }

    /**
     * Tries to resolve the author portion of a parenthetical citation by progressively stripping
     * leading separators, APA signal phrases ("e.g.", "see", "véase"...), and leading non-author words.
     *
     * @return ?array{csl: stdClass, matchedText: string, parsed: array}
     */
    private function resolveParentheticalAuthorPhrase(
        CslRepositoryInterface $repository,
        string $rawAuthors,
        string $year,
        ?string $page,
        array $logContext
    ): ?array {
        $candidate = ltrim($rawAuthors, " \t\n\r\0\x0B\xC2\xA0,;:[");
        $candidate = rtrim($candidate);
        if ($candidate === '') {
            return null;
        }

        // Strip known leading APA signal prefixes (may be stacked, e.g. "for a review, see e.g., ")
        $stripped = $candidate;
        $guard = 0;
        while ($guard < 5 && preg_match(self::REGEX_SIGNAL_PREFIX, $stripped, $pm)) {
            $stripped = ltrim(substr($stripped, strlen($pm[0])), " \t\n\r\0\x0B\xC2\xA0,:");
            $guard++;
        }

        // Build candidate list from most cleaned to progressively trimmed leading words
        $attempts = [];
        if ($stripped !== '') {
            $attempts[] = $stripped;
        }
        if ($candidate !== $stripped) {
            $attempts[] = $candidate;
        }

        // If prose precedes the author inside parentheses (e.g. "as shown by Leary"),
        // generate suffixes starting at each uppercase word or surname particle before an uppercase word.
        $base = $stripped !== '' ? $stripped : $candidate;
        if (preg_match_all('/[^\s\h]+/u', $base, $wordMatches, PREG_OFFSET_CAPTURE)) {
            $words = $wordMatches[0];
            $wordCount = count($words);
            for ($w = 1; $w < $wordCount; $w++) {
                $word = $words[$w][0];
                $offset = $words[$w][1];
                $nextWord = $words[$w + 1][0] ?? null;
                if ($this->isValidAuthorStartWord($word, $nextWord)) {
                    $sub = trim(substr($base, $offset));
                    if ($sub !== '' && ! in_array($sub, $attempts, true)) {
                        $attempts[] = $sub;
                    }
                }
            }
        }

        foreach ($attempts as $attempt) {
            $parsed = $this->parseAuthorPhrase($attempt);
            if (empty($parsed['authors'])) {
                continue;
            }
            $csl = $this->findReference(
                $repository,
                $parsed['authors'],
                $parsed['hasEtAl'],
                $year,
                $page,
                $parsed['raw'],
                $logContext
            );
            if ($csl !== null) {
                return [
                    'csl'         => $csl,
                    'matchedText' => $attempt,
                    'parsed'      => $parsed,
                ];
            }
        }

        return null;
    }

    /**
     * Scans text for narrative APA citations of the form:
     *   Author (2020)
     *   Author’s (2020, p. 15)
     *   Author1 and Author2’s (2023)
     *   Author1, Author2, & Author3 (2020)
     *   Author et al. (2020)
     *   Author, et al. (2020, pp. 12–15)
     *   Corporate Author (2022)
     */
    private function detectNarrativeCitations(
        DOMDocument $doc,
        CslRepositoryInterface $repository,
        string $text,
        array &$replacements,
        array $logContext
    ): void {
        $anchorRegex = '/\([\s\h]*(?<year>' . self::DATE_TOKEN . ')' .
            '(?<tail>' .
                '(?:' . self::LOCATOR_TOKEN . ')' .
                '|' .
                '(?:[\s\h]*,[\s\h]*' . self::DATE_TOKEN . '(?:' . self::LOCATOR_TOKEN . ')?)+' .
            ')?' .
            '[\s\h]*\)/iu';

        if (! preg_match_all($anchorRegex, $text, $anchors, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($anchors as $anchor) {
            $parenFull = $anchor[0][0];
            $parenOffset = $anchor[0][1];
            $firstYear = $anchor['year'][0];
            $tail = isset($anchor['tail']) && $anchor['tail'][1] !== -1 ? $anchor['tail'][0] : '';

            if ($parenOffset === 0) {
                continue;
            }

            $firstLocator = '';
            $extraYearEntries = [];
            if ($tail !== '') {
                if ($this->isLocatorString($tail)) {
                    $firstLocator = $tail;
                } else {
                    $extraYearEntries = $this->parseExtraYearTail($tail);
                }
            }
            $firstPage = $this->extractFirstPageFromLocator($firstLocator);

            // Inspect up to 160 bytes before the opening '('
            $windowStart = max(0, $parenOffset - 160);
            $rawBefore = substr($text, $windowStart, $parenOffset - $windowStart);

            // Ensure there is at least whitespace or comma between author and '('
            if (! preg_match('/^([\s\S]*?)([\s\h]*(?:,[\s\h]*)?)$/u', $rawBefore, $sepMatch)) {
                continue;
            }
            $window = $sepMatch[1];
            $betweenAuthorAndParen = $sepMatch[2];
            if ($window === '') {
                continue;
            }

            // Cut window after hard sentence/clause boundaries that cannot be inside an author phrase
            $windowOffsetDelta = 0;
            if (preg_match('/^([\s\S]*[;:\(\)\[\]—–?!])([\s\S]*)$/u', $window, $boundMatch)) {
                $windowOffsetDelta = strlen($boundMatch[1]);
                $window = $boundMatch[2];
            }

            $resolved = $this->resolveNarrativeAuthorBeforeParen(
                $repository,
                $window,
                $firstYear,
                $firstPage,
                $logContext
            );

            if ($resolved === null) {
                continue;
            }

            /** @var stdClass $firstCsl */
            $firstCsl = $resolved['csl'];
            $authorText = $resolved['matchedText'];
            $parsedAuthors = $resolved['parsed'];

            $fullCitationText = $authorText . $betweenAuthorAndParen . $parenFull;

            // Check multi-year narrative: e.g. "Smith (2019, 2020)"
            $resolvedExtras = [];
            foreach ($extraYearEntries as $extra) {
                $extraPage = $this->extractFirstPageFromLocator($extra['locator']);
                $extraCsl = $this->findReference(
                    $repository,
                    $parsedAuthors['authors'],
                    $parsedAuthors['hasEtAl'],
                    $extra['year'],
                    $extraPage,
                    $parsedAuthors['raw'],
                    $logContext
                );
                if ($extraCsl !== null) {
                    $resolvedExtras[] = [
                        'prefix'        => $extra['rawPrefix'],
                        'text'          => trim($extra['rawText']),
                        'leadingSpace'  => $this->extractLeadingWhitespace($extra['rawText']),
                        'csl'           => $extraCsl,
                    ];
                } else {
                    break;
                }
            }

            if (empty($extraYearEntries)) {
                // Single-year narrative (including with page/locator):
                // <xref ref-type="bibr" rid="bibX">Bollen’s (1989, p. 197)</xref>
                if (! array_key_exists($fullCitationText, $replacements)) {
                    if (static::DEBUG) {
                        $this->logger->debug('Narrative reference found', array_merge($logContext, ['citation' => $fullCitationText]));
                    }
                    $this->addCitationReference($doc, $fullCitationText, $firstCsl, $replacements);
                }
            } else {
                // Multi-year narrative: Smith (<xref rid="bib1">2019</xref>, <xref rid="bib2">2020</xref>)
                if (! array_key_exists($fullCitationText, $replacements)) {
                    $fragment = $doc->createDocumentFragment();
                    $fragment->appendChild($doc->createTextNode($authorText . $betweenAuthorAndParen . '('));
                    $firstYearLabel = $firstYear . $firstLocator;
                    $fragment->appendChild($this->createRefNode($doc, $firstCsl->{CslRepositoryInterface::ID}, $firstYearLabel));

                    $consumedCount = count($resolvedExtras);
                    foreach ($resolvedExtras as $ex) {
                        $fragment->appendChild($doc->createTextNode($ex['prefix'] . $ex['leadingSpace']));
                        $fragment->appendChild($this->createRefNode($doc, $ex['csl']->{CslRepositoryInterface::ID}, $ex['text']));
                    }
                    // Preserve any unresolved trailing years as plain text
                    for ($u = $consumedCount; $u < count($extraYearEntries); $u++) {
                        $fragment->appendChild($doc->createTextNode($extraYearEntries[$u]['rawPrefix'] . $extraYearEntries[$u]['rawText']));
                    }
                    $fragment->appendChild($doc->createTextNode(')'));
                    $replacements[$fullCitationText] = $fragment;
                }
            }
        }
    }

    /**
     * Tries to match a narrative author phrase ending at the end of $window against the repository.
     * Priority: (1) et al. phrase, (2) conjunction multi-author phrase, (3) single / corporate author phrase.
     *
     * @return ?array{csl: stdClass, matchedText: string, parsed: array}
     */
    private function resolveNarrativeAuthorBeforeParen(
        CslRepositoryInterface $repository,
        string $window,
        string $year,
        ?string $page,
        array $logContext
    ): ?array {
        $candidates = [];

        // Priority 1: "Author et al." / "Author, et al." / "Author’s et al." / "Author et al.’s"
        if (preg_match('/((?:[\s\h]*,)?[\s\h]+(?:et|at)[\s\h]+al\.?(?:[\'’]s?)?)$/iu', $window, $etAlMatch, PREG_OFFSET_CAPTURE)) {
            $etAlSuffix = $etAlMatch[1][0];
            $beforeEtAl = substr($window, 0, $etAlMatch[1][1]);
            // Stop at commas/sentence punctuation before the surname
            if (preg_match('/(?:^|[,.\n\r])([^,.\n\r]+)$/u', $beforeEtAl, $leadMatch)) {
                $beforeEtAl = $leadMatch[1];
            }
            $wordTokens = $this->extractTrailingWords($beforeEtAl, 4);
            $tokenCount = count($wordTokens);
            for ($start = 0; $start < $tokenCount; $start++) {
                $word = $wordTokens[$start]['word'];
                $nextWord = $wordTokens[$start + 1]['word'] ?? null;
                if (! $this->isValidAuthorStartWord($word, $nextWord)) {
                    continue;
                }
                $surnameSpan = substr($beforeEtAl, $wordTokens[$start]['offset']);
                $candidates[] = trim($surnameSpan) . $etAlSuffix;
            }
        }

        // Priority 2: Multi-author with conjunction: "A and B", "A & B", "A y B", "A e B", "A, B, and C"
        // Greedy leading .* ensures we anchor on the LAST conjunction before '('
        $conjRegex = '/^.*(?<conj>(?:,[\s\h]*)?[\s\h]+(?:and|y|et|und|(?-i:e))[\s\h]+|[\s\h]*,[\s\h]*&[\s\h]*|[\s\h]*&[\s\h]*)(?<last>[^,.\n\r]+)$/isu';
        if (preg_match($conjRegex, $window, $conjMatch, PREG_OFFSET_CAPTURE)) {
            $conjText = $conjMatch['conj'][0];
            $conjOffset = $conjMatch['conj'][1];
            $lastAuthorRaw = trim($conjMatch['last'][0]);
            $lastWords = $this->extractTrailingWords($lastAuthorRaw, 3);

            // Last author must be 1..3 words and start like an author name
            if (
                ! empty($lastWords)
                && count($lastWords) === $this->countWords($lastAuthorRaw)
                && $this->isValidAuthorStartWord($lastWords[0]['word'], $lastWords[1]['word'] ?? null)
            ) {
                $beforeConj = substr($window, 0, $conjOffset);
                // Split $beforeConj by comma to support "A, B, and C" as well as "A and B"
                $commaParts = preg_split('/(,[\s\h]*)/u', $beforeConj, -1, PREG_SPLIT_DELIM_CAPTURE);
                $authorChunks = [];
                for ($c = count($commaParts) - 1; $c >= 0; $c -= 2) {
                    $chunk = $commaParts[$c];
                    $sepBefore = $commaParts[$c - 1] ?? '';
                    $authorChunks[] = ['text' => $chunk, 'sepBefore' => $sepBefore];
                    if (count($authorChunks) >= 6) {
                        break;
                    }
                }

                // Try progressively more preceding comma-separated authors (most authors first? No, try 1..N chunks,
                // longest chunk list first so "A, B, and C" wins over "B, and C")
                $maxChunks = count($authorChunks);
                for ($numChunks = $maxChunks; $numChunks >= 1; $numChunks--) {
                    $firstChunk = $authorChunks[$numChunks - 1]['text'];
                    // Stop at sentence-ending period inside the first chunk
                    if (preg_match('/\.[\s\h]+([^.]+)$/u', $firstChunk, $dotM)) {
                        $firstChunk = $dotM[1];
                    }
                    $middleSuffix = '';
                    $validMiddle = true;
                    for ($k = $numChunks - 2; $k >= 0; $k--) {
                        $midTrim = trim($authorChunks[$k]['text']);
                        $midWords = $this->extractTrailingWords($midTrim, 3);
                        if (
                            $midTrim === ''
                            || count($midWords) !== $this->countWords($midTrim)
                            || ! $this->isValidAuthorStartWord($midWords[0]['word'], $midWords[1]['word'] ?? null)
                        ) {
                            $validMiddle = false;
                            break;
                        }
                        $middleSuffix .= $authorChunks[$k + 1]['sepBefore'] . $authorChunks[$k]['text'];
                    }
                    if (! $validMiddle) {
                        continue;
                    }

                    $firstWords = $this->extractTrailingWords($firstChunk, 3);
                    $fCount = count($firstWords);
                    for ($start = 0; $start < $fCount; $start++) {
                        $w = $firstWords[$start]['word'];
                        $nw = $firstWords[$start + 1]['word'] ?? null;
                        if (! $this->isValidAuthorStartWord($w, $nw)) {
                            continue;
                        }
                        $leadSpan = substr($firstChunk, $firstWords[$start]['offset']);
                        // Preserve trailing whitespace before $middleSuffix/$conjText so the exact original text matches DOM
                        $phrase = ltrim($leadSpan) . $middleSuffix . $conjText . $lastAuthorRaw;
                        if (! in_array($phrase, $candidates, true)) {
                            $candidates[] = $phrase;
                        }
                    }
                }
            }
        }

        // Priority 3: Single author, compound surname, corporate author, or title (1..6 words)
        $singleWindow = $window;
        if (preg_match('/(?:^|[,.\n\r])([^,.\n\r]+)$/u', $singleWindow, $sMatch)) {
            $singleWindow = $sMatch[1];
        }
        $singleWords = $this->extractTrailingWords($singleWindow, 6);
        $sCount = count($singleWords);
        for ($start = 0; $start < $sCount; $start++) {
            $w = $singleWords[$start]['word'];
            $nw = $singleWords[$start + 1]['word'] ?? null;
            if (! $this->isValidAuthorStartWord($w, $nw)) {
                continue;
            }
            $phrase = trim(substr($singleWindow, $singleWords[$start]['offset']));
            if ($phrase !== '' && ! in_array($phrase, $candidates, true)) {
                $candidates[] = $phrase;
            }
        }

        foreach ($candidates as $candidate) {
            $parsed = $this->parseAuthorPhrase($candidate);
            if (empty($parsed['authors'])) {
                continue;
            }
            $csl = $this->findReference(
                $repository,
                $parsed['authors'],
                $parsed['hasEtAl'],
                $year,
                $page,
                $parsed['raw'],
                $logContext
            );
            if ($csl !== null) {
                return [
                    'csl'         => $csl,
                    'matchedText' => $candidate,
                    'parsed'      => $parsed,
                ];
            }
        }

        return null;
    }

    /**
     * Parses a raw author/title phrase into structured components:
     *   - authors: normalized array of author surnames (with possessive stripped)
     *   - hasEtAl: whether "et al." / "at al." was present
     *   - raw: cleaned full phrase (useful for corporate authors or titles with conjunctions)
     *
     * @return array{authors: string[], hasEtAl: bool, raw: string}
     */
    private function parseAuthorPhrase(string $phrase): array
    {
        $clean = CitationTextNormalizer::normalizeWhitespace($phrase);
        $hasEtAl = false;

        if (preg_match(self::REGEX_ET_AL_SUFFIX, $clean)) {
            $hasEtAl = true;
            $clean = trim(preg_replace(self::REGEX_ET_AL_SUFFIX, '', $clean));
        }

        $rawClean = $this->stripPossessive(rtrim($clean, ',;:. '));

        $parts = preg_split(self::REGEX_SPLIT_AUTHORS, $clean);
        $authors = [];
        foreach ($parts as $part) {
            $part = trim($part, " \t\n\r\0\x0B,;:");
            $part = $this->stripPossessive($part);
            $part = trim($part, " \t\n\r\0\x0B,;:");
            if ($part === '' || preg_match('/^al\.?$/iu', $part)) {
                continue;
            }
            $authors[] = $part;
        }

        return [
            'authors' => $authors,
            'hasEtAl' => $hasEtAl,
            'raw'     => $rawClean,
        ];
    }

    /**
     * Tries to find the corresponding CSL reference using tiered precision matching.
     *
     * @param string[] $authors
     */
    private function findReference(
        CslRepositoryInterface $repository,
        array $authors,
        bool $hasEtAl,
        string $year,
        ?string $page = null,
        string $rawPhrase = '',
        array $logContext = []
    ): ?stdClass {
        $nauthors = count($authors);
        if ($nauthors === 0 || $year === '') {
            return null;
        }

        $firstAuthor = $authors[0];
        $firstAuthorNoInitials = $this->stripLeadingInitials($firstAuthor);

        $firstAuthorVariants = [$firstAuthor];
        if ($firstAuthorNoInitials !== '' && $firstAuthorNoInitials !== $firstAuthor) {
            $firstAuthorVariants[] = $firstAuthorNoInitials;
        }

        foreach ($firstAuthorVariants as $author0) {
            // Tier 1: Strict match (first author + all other authors + multiplicity + year)
            $tier1 = [
                CslRepositoryInterface::SEARCHBY_FIRST_AUTHOR     => $author0,
                CslRepositoryInterface::SEARCHBY_MULTIPLE_AUTHORS => ($hasEtAl || $nauthors > 1),
                CslRepositoryInterface::SEARCHBY_YEAR             => $year,
            ];
            if (! $hasEtAl && $nauthors > 1) {
                for ($i = 1; $i < $nauthors; $i++) {
                    $other = $this->stripLeadingInitials($authors[$i]) ?: $authors[$i];
                    $tier1[CslRepositoryInterface::AND][] = [
                        CslRepositoryInterface::SEARCHBY_OTHER_AUTHOR => $other,
                    ];
                }
            }
            $list = $repository->query($tier1);
            if (! empty($list)) {
                return $this->pickBestCandidate($list, $author0, $year, $page, $logContext);
            }

            // Tier 2: Relaxed multiplicity (handles single-author et al. typos or AnyStyle collapsing authors)
            $tier2 = [
                CslRepositoryInterface::SEARCHBY_FIRST_AUTHOR => $author0,
                CslRepositoryInterface::SEARCHBY_YEAR         => $year,
            ];
            if (! $hasEtAl && $nauthors > 1) {
                for ($i = 1; $i < $nauthors; $i++) {
                    $other = $this->stripLeadingInitials($authors[$i]) ?: $authors[$i];
                    $tier2[CslRepositoryInterface::AND][] = [
                        CslRepositoryInterface::SEARCHBY_OTHER_AUTHOR => $other,
                    ];
                }
            }
            $list = $repository->query($tier2);
            if (! empty($list)) {
                return $this->pickBestCandidate($list, $author0, $year, $page, $logContext);
            }
        }

        // Tier 3: Full raw phrase as first author or title (handles corporate authors / titles with "and"/"&"/"y")
        if ($rawPhrase !== '') {
            $tier3 = [
                [
                    CslRepositoryInterface::OR => [
                        CslRepositoryInterface::SEARCHBY_FIRST_AUTHOR => $rawPhrase,
                        CslRepositoryInterface::SEARCHBY_TITLE        => $rawPhrase,
                    ],
                ],
                CslRepositoryInterface::SEARCHBY_YEAR => $year,
            ];
            $list = $repository->query($tier3);
            if (! empty($list)) {
                return $this->pickBestCandidate($list, $rawPhrase, $year, $page, $logContext);
            }
        }

        // Tier 4: Relaxed co-author matching for 2+ authors (when AnyStyle misparsed a middle/second author)
        if (! $hasEtAl && $nauthors > 1) {
            foreach ($firstAuthorVariants as $author0) {
                $tier4 = [
                    CslRepositoryInterface::SEARCHBY_FIRST_AUTHOR     => $author0,
                    CslRepositoryInterface::SEARCHBY_MULTIPLE_AUTHORS => true,
                    CslRepositoryInterface::SEARCHBY_YEAR             => $year,
                ];
                $list = $repository->query($tier4);
                if (count($list) === 1) {
                    return $list[0];
                }
                if (count($list) > 1) {
                    // Prefer a candidate where at least one other cited author matches
                    $orOthers = [];
                    for ($i = 1; $i < $nauthors; $i++) {
                        $other = $this->stripLeadingInitials($authors[$i]) ?: $authors[$i];
                        $orOthers[] = [CslRepositoryInterface::SEARCHBY_OTHER_AUTHOR => $other];
                    }
                    $refined = $repository->query([
                        CslRepositoryInterface::SEARCHBY_FIRST_AUTHOR     => $author0,
                        CslRepositoryInterface::SEARCHBY_MULTIPLE_AUTHORS => true,
                        CslRepositoryInterface::SEARCHBY_YEAR             => $year,
                        [CslRepositoryInterface::OR => $orOthers],
                    ]);
                    if (! empty($refined)) {
                        return $this->pickBestCandidate($refined, $author0, $year, $page, $logContext);
                    }
                }
            }
        }

        // Tier 5: Year-verified fallback against plain-text "note" (handles garbled AnyStyle CSL
        // and leading meta-analysis symbols like ✱ while ALWAYS requiring the year to match)
        return $this->findReferenceInNotes($repository, $authors, $hasEtAl, $year, $page, $logContext);
    }

    /**
     * Safe fallback over reference plain-text notes, requiring BOTH author start AND matching year.
     *
     * @param string[] $authors
     */
    private function findReferenceInNotes(
        CslRepositoryInterface $repository,
        array $authors,
        bool $hasEtAl,
        string $year,
        ?string $page,
        array $logContext
    ): ?stdClass {
        $normFirst = CitationTextNormalizer::normalizeForLookup($this->stripLeadingInitials($authors[0]) ?: $authors[0]);
        $normYear = CitationTextNormalizer::normalizeYear($year);
        if ($normFirst === '' || $normYear === '') {
            return null;
        }

        $firstPattern = '/^[^\p{L}\p{N}]*' . preg_quote($normFirst, '/') . '(?![\p{L}\p{N}])/u';
        $yearPattern = '/(?<!\d)' . preg_quote($normYear, '/') . '(?!\d)/u';

        $matches = [];
        foreach ($repository->getAll() as $entry) {
            $note = (string) ($entry->{CslRepositoryInterface::NOTE} ?? '');
            if ($note === '') {
                continue;
            }
            $normNote = CitationTextNormalizer::normalizeForLookup($note);
            if (! preg_match($firstPattern, $normNote)) {
                continue;
            }
            if (! preg_match($yearPattern, $normNote)) {
                continue;
            }
            // If multiple authors were cited without et al., verify other authors also appear in the note
            if (! $hasEtAl && count($authors) > 1) {
                $allPresent = true;
                for ($i = 1; $i < count($authors); $i++) {
                    $normOther = CitationTextNormalizer::normalizeForLookup($this->stripLeadingInitials($authors[$i]) ?: $authors[$i]);
                    if ($normOther !== '' && ! preg_match('/(?<![\p{L}\p{N}])' . preg_quote($normOther, '/') . '(?![\p{L}\p{N}])/u', $normNote)) {
                        $allPresent = false;
                        break;
                    }
                }
                if (! $allPresent) {
                    continue;
                }
            }
            $matches[] = $entry;
        }

        if (empty($matches)) {
            return null;
        }

        return $this->pickBestCandidate($matches, $authors[0], $year, $page, $logContext);
    }

    /**
     * Disambiguates when multiple CSL entries match a query using:
     * 1. Exact year suffix (e.g. 2020a vs 2020b)
     * 2. Exact diacritic-preserving surname match
     * 3. Page number inside reference [_firstPage, _lastPage]
     *
     * @param stdClass[] $candidates
     */
    private function pickBestCandidate(
        array $candidates,
        string $firstAuthor,
        string $year,
        ?string $page,
        array $logContext
    ): stdClass {
        if (count($candidates) === 1) {
            return current($candidates);
        }

        $pool = array_values($candidates);

        // 1. Prefer exact year (including letter suffix like 2020a)
        $normYear = CitationTextNormalizer::normalizeYear($year);
        if (preg_match('/^\d{4}[a-z]$/u', $normYear)) {
            $exactYear = array_values(array_filter($pool, static function (stdClass $csl) use ($normYear): bool {
                $issued = $csl->issued ?? null;
                if ((is_string($issued) || is_int($issued)) && CitationTextNormalizer::normalizeYear((string) $issued) === $normYear) {
                    return true;
                }
                $note = (string) ($csl->{CslRepositoryInterface::NOTE} ?? '');
                return $note !== '' && preg_match('/(?<!\d)' . preg_quote($normYear, '/') . '(?![a-z\d])/iu', $note) === 1;
            }));
            if (count($exactYear) === 1) {
                return $exactYear[0];
            }
            if (! empty($exactYear)) {
                $pool = $exactYear;
            }
        }

        // 2. Prefer exact (diacritic-preserving) first author surname match
        $exactAuthor = CitationTextNormalizer::normalizeExact($firstAuthor);
        $exactSurnamePool = array_values(array_filter($pool, static function (stdClass $csl) use ($exactAuthor): bool {
            $first = $csl->author[0] ?? ($csl->editor[0] ?? null);
            if (! $first) {
                return false;
            }
            $family = (string) ($first->family ?? ($first->literal ?? ''));
            $family = CitationTextNormalizer::stripEdgeSymbols($family);
            return CitationTextNormalizer::normalizeExact($family) === $exactAuthor;
        }));
        if (count($exactSurnamePool) === 1) {
            return $exactSurnamePool[0];
        }
        if (! empty($exactSurnamePool)) {
            $pool = $exactSurnamePool;
        }

        // 3. Narrow down by page range when a numeric page was cited
        if ($page !== null && ctype_digit($page)) {
            $pageNum = (int) $page;
            $pagePool = array_values(array_filter($pool, static function (stdClass $csl) use ($pageNum): bool {
                $fp = $csl->{CslRepositoryInterface::FIRST_PAGE} ?? 0;
                $lp = $csl->{CslRepositoryInterface::LAST_PAGE} ?? 0;
                if (is_numeric($fp) && is_numeric($lp) && (int) $fp > 0 && (int) $lp > 0) {
                    return $pageNum >= (int) $fp && $pageNum <= (int) $lp;
                }
                return false;
            }));
            if (count($pagePool) === 1) {
                return $pagePool[0];
            }
            if (! empty($pagePool)) {
                $pool = $pagePool;
            }
        }

        if (count($pool) > 1) {
            $this->logger->warning('Found more than one posible reference', $logContext);
        }
        return $pool[0];
    }

    /**
     * Checks whether a word can start an APA author/corporate name:
     * starts with an uppercase Unicode letter, OR is a known surname particle followed by an uppercase word.
     */
    private function isValidAuthorStartWord(string $word, ?string $nextWord = null): bool
    {
        if ($word === '') {
            return false;
        }
        if (preg_match('/^\p{Lu}/u', $word)) {
            return true;
        }
        $lower = mb_strtolower($word, 'UTF-8');
        if (in_array($lower, self::SURNAME_PARTICLES, true) && $nextWord !== null) {
            if (preg_match('/^\p{Lu}/u', $nextWord)) {
                return true;
            }
            // Support multi-word particles like "de la Fuente" or "van der Berg"
            $nextLower = mb_strtolower($nextWord, 'UTF-8');
            if (in_array($nextLower, self::SURNAME_PARTICLES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extracts up to $maxWords trailing whitespace-separated tokens with their byte offsets in $text.
     *
     * @return array<int, array{word: string, offset: int}>
     */
    private function extractTrailingWords(string $text, int $maxWords): array
    {
        if (! preg_match_all('/[^\s\h]+/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $tokens = $m[0];
        if (count($tokens) > $maxWords) {
            $tokens = array_slice($tokens, -$maxWords);
        }
        $result = [];
        foreach ($tokens as $t) {
            $result[] = [
                'word'   => $t[0],
                'offset' => $t[1],
            ];
        }
        return $result;
    }

    private function countWords(string $text): int
    {
        if (! preg_match_all('/[^\s\h]+/u', $text, $m)) {
            return 0;
        }
        return count($m[0]);
    }

    private function stripPossessive(string $text): string
    {
        return (string) preg_replace("/(?:'s|’s|'|’)$/u", '', $text);
    }

    private function stripLeadingInitials(string $author): string
    {
        return trim((string) preg_replace('/^(?:\p{Lu}\.[\s\h]*)+/u', '', $author));
    }

    private function isLocatorString(string $tail): bool
    {
        return preg_match('/^' . self::LOCATOR_TOKEN . '$/iu', $tail) === 1;
    }

    /**
     * Parses a multi-year tail like ", 2010, 2015, p. 3" into structured year entries.
     *
     * @return array<int, array{rawPrefix: string, rawText: string, year: string, locator: string}>
     */
    private function parseExtraYearTail(string $tail): array
    {
        $entries = [];
        $regex = '/(?<prefix>,)(?<ws>[\s\h]*)(?<year>' . self::DATE_TOKEN . ')(?<locator>' . self::LOCATOR_TOKEN . ')?/iu';
        if (preg_match_all($regex, $tail, $m, PREG_SET_ORDER)) {
            foreach ($m as $item) {
                $loc = $item['locator'] ?? '';
                $entries[] = [
                    'rawPrefix' => $item['prefix'],
                    'rawText'   => $item['ws'] . $item['year'] . $loc,
                    'year'      => $item['year'],
                    'locator'   => $loc,
                ];
            }
        }
        return $entries;
    }

    /**
     * Extracts the first numeric page from an APA locator (if present) for disambiguation.
     */
    private function extractFirstPageFromLocator(string $locator): ?string
    {
        if ($locator === '') {
            return null;
        }
        if (preg_match('/(?:pp?\.?|págs?\.?|pgs?\.?|:)[\s\h]*(\d+)/iu', $locator, $m)) {
            return $m[1];
        }
        return null;
    }

    private function extractLeadingWhitespace(string $text): string
    {
        if (preg_match('/^([\s\h]+)/u', $text, $m)) {
            return $m[1];
        }
        return '';
    }

    private function extractTrailingWhitespace(string $text): string
    {
        if (preg_match('/([\s\h]+)$/u', $text, $m)) {
            return $m[1];
        }
        return '';
    }
}
