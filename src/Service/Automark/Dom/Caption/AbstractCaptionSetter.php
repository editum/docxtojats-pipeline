<?php

namespace App\Service\Automark\Dom\Caption;

use App\Component\Xml\XmlUtils;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

abstract class AbstractCaptionSetter
{
    const REF_TYPE = '';
    const QUERY_ELEMENT = '';

    const DEFAULT_NOTE_KEYWORDS = [
        'nota',
        'notas',
        'note',
        'notes',
        'subtítulo',
        'subtitulo',
        'subtitle',
        'subtitles',
        'sous-titre',
        'anmerkung',
        'anmerkungen',
        'hinweis',
        'hinweise',
        'untertitel',
    ];

    const DEFAULT_ATTRIB_KEYWORDS = [
        'fuente',
        'fuentes',
        'source',
        'sources',
        'fonte',
        'fontes',
        'quelle',
        'quellen',
    ];

    static ?bool $titlePrecedesElement = null;

    protected string $elQuery;
    protected string $captionRegex;
    protected string $noteRegex;
    protected string $attribRegex;
    protected array $keywords;
    protected array $noteKeywords;
    protected array $attribKeywords;

    /**
     * @param array<string> $keywords Keywords used to identify plausible category titles.
     * @param array<string> $noteKeywords Keywords used to identify plausible note/subtitle paragraphs.
     * @param array<string> $attribKeywords Keywords used to identify plausible source/attribution paragraphs.
     */
    public function __construct(array $keywords, array $noteKeywords = [], array $attribKeywords = [])
    {
        $this->elQuery = static::QUERY_ELEMENT;
        $this->keywords = $keywords;
        $this->captionRegex = $this->getCaptionRegex();

        $mergedNoteKeywords = array_unique(array_merge(
            self::DEFAULT_NOTE_KEYWORDS,
            array_map('mb_strtolower', $noteKeywords)
        ));
        $this->noteKeywords = array_values($mergedNoteKeywords);
        $this->noteRegex = $this->getNoteRegex();

        $mergedAttribKeywords = array_unique(array_merge(
            self::DEFAULT_ATTRIB_KEYWORDS,
            array_map('mb_strtolower', $attribKeywords)
        ));
        $this->attribKeywords = array_values($mergedAttribKeywords);
        $this->attribRegex = $this->getAttribRegex();
    }

    /**
     * Reset the global title position.
     */
    public static function resetTitlePosition(): void
    {
        self::$titlePrecedesElement = null;
    }

    /**
     * It will try to find the title before and after the element.
     * Upon determination it will use the same position for consecutive objects.
     * Returns an array of label and node references to each element for replacements.
     * 
     * @param DOMXPath $xpath
     * @param bool $setTitleReference sets a reference to the image where the title is
     * @return array array of replacements ['label' => DomNode]
     */
    public function __invoke(DOMXPath $xpath, bool $setTitleReference): array
    {
        $replacements = [];

        if (! $elements = $xpath->query($this->elQuery))
            return [];

        foreach ($elements as $el) {
            if ($labelEl = $xpath->query('./label', $el)->item(0)) {
                $this->elementWithCaptionSetter($el, $labelEl, $xpath, $setTitleReference, $replacements);
            } else {
                $this->elementSetter($el, $xpath, $setTitleReference, $replacements);
            }
        }

        return $replacements;
    }

    /**
     * Regular case where the elements have no label.
     */
    protected function elementSetter(
        DOMElement $el,
        DOMXPath $xpath,
        bool $setTitleReference,
        array &$replacements
    ): void {
        $hasCaption = false;

        // Check for caption before the element first unless titles are known to follow elements
        if (false !== self::$titlePrecedesElement) {
            if ($preceding = $this->findPrecedingCaption($el)) {
                list($captionParagraphEl, $captionParts, $precedingNotes) = $preceding;
                if (null === self::$titlePrecedesElement) {
                    self::$titlePrecedesElement = true;
                }
                $this->applyCaption($el, $captionParagraphEl, $captionParts, $xpath, $setTitleReference, $replacements);
                foreach ($precedingNotes as $noteParagraphEl) {
                    $this->setNote($xpath, $el, $noteParagraphEl);
                }
                $hasCaption = true;
            }
        }

        // Scan contiguous trailing paragraphs (caption, notes, attributions in any order)
        // and stop as soon as a non-matching sibling is reached
        $hasCaption = $this->processTrailingElements($xpath, $el, $setTitleReference, $replacements, $hasCaption);

        // Fallback: if titles usually follow elements but none was found after, check before
        if (!$hasCaption && false === self::$titlePrecedesElement) {
            if ($preceding = $this->findPrecedingCaption($el)) {
                list($captionParagraphEl, $captionParts, $precedingNotes) = $preceding;
                $this->applyCaption($el, $captionParagraphEl, $captionParts, $xpath, $setTitleReference, $replacements);
                foreach ($precedingNotes as $noteParagraphEl) {
                    $this->setNote($xpath, $el, $noteParagraphEl);
                }
            }
        }
    }

    /**
     * Special case when the elements have already a label.
     */
    protected function elementWithCaptionSetter(
        DOMElement $el,
        DOMElement $labelEl,
        DOMXPath $xpath,
        bool $setTitleReference,
        array &$replacements
    ): void {
        $doc = $el->ownerDocument;
        $rid = $el->getAttribute('id');

        $label = $labelEl->textContent;
        $title = null;

        if ($titleEl = $xpath->query('./caption/title', $el)->item(0)) {
            $this->stripLeadingTitleSeparator($titleEl);
            $title = trim($titleEl->textContent);
        } elseif ($captionParts = $this->extractCaption($labelEl)) {
            // Normalize the label when there is no title

            list($category, $id, $title, $description) = $captionParts;
            $label = $this->formatLabel($category, $id);
            $title = $this->formatTitle($title);
            $description = $this->formatDescription($description);
            $this->setCaption($xpath, $el, $label, $title, $description);
        }

        // Replacements for the node
        $xrefNode = $this->createRefNode($doc, $rid, $label);
        $replacements[$label] = $xrefNode;

        // Add a reference before or after the image
        if ($setTitleReference) {
            $content = $label;
            if ($title) {
                $content .= ': '.$title;
            }
            $xrefNode = clone $xrefNode;
            $xrefNode->nodeValue = $content;
            if (null === self::$titlePrecedesElement) {
                self::$titlePrecedesElement = false;
            }
            $paragraph = $doc->createElement('p');
            $paragraph->appendChild($xrefNode);
            if (self::$titlePrecedesElement) {
                $el->parentNode->insertBefore($paragraph, $el);
            } else {
                $el->parentNode->insertBefore($paragraph, $el->nextSibling);
            }
        }

        // Process any contiguous trailing note/attribution paragraphs adjacent to the element
        $this->processTrailingElements($xpath, $el, $setTitleReference, $replacements, true);
    }

    /**
     * Strips stray leading separator punctuation (e.g. ". ", ": ", "— ") from an
     * existing caption <title> element while preserving any inline markup children.
     */
    protected function stripLeadingTitleSeparator(DOMElement $titleEl): void
    {
        $child = $titleEl->firstChild;
        while ($child && $child->nodeType === XML_TEXT_NODE) {
            $next = $child->nextSibling;
            $cleaned = preg_replace('/^[\s.:;—–-]+/u', '', $child->nodeValue);
            if ($cleaned === '') {
                $titleEl->removeChild($child);
                $child = $next;
                continue;
            }
            if ($cleaned !== $child->nodeValue) {
                $child->nodeValue = $cleaned;
            }
            break;
        }
    }

    /**
     * Finds a caption paragraph preceding the element (and any note paragraphs between them).
     *
     * @return ?array{0: DOMElement, 1: array, 2: array<DOMElement>}
     */
    protected function findPrecedingCaption(DOMElement $el): ?array
    {
        $prev1 = $this->getPreviousSiblingElement($el);
        $prev2 = $prev1 ? $this->getPreviousSiblingElement($prev1) : null;

        $captionParagraphEl = null;
        $captionParts = null;

        if ($captionParts = $this->extractCaption($prev1)) {
            $captionParagraphEl = $prev1;
        } elseif ($this->isNoteParagraph($prev1) && ($captionParts = $this->extractCaption($prev2))) {
            $captionParagraphEl = $prev2;
        }

        if (!$captionParagraphEl || !$captionParts) {
            return null;
        }

        $precedingNotes = [];
        $curr = $captionParagraphEl->nextSibling;
        while ($curr && $curr !== $el) {
            $next = $curr->nextSibling;
            if ($this->isNoteParagraph($curr)) {
                $precedingNotes[] = $curr;
            }
            $curr = $next;
        }

        return [$captionParagraphEl, $captionParts, $precedingNotes];
    }

    /**
     * Applies extracted caption parts to the target element and removes or replaces the source paragraph.
     */
    protected function applyCaption(
        DOMElement $el,
        DOMElement $captionParagraphEl,
        array $captionParts,
        DOMXPath $xpath,
        bool $setTitleReference,
        array &$replacements,
        ?DOMElement $noteAttribTarget = null
    ): void {
        $doc = $el->ownerDocument;
        $rid = $el->getAttribute('id');
        $metaTarget = $noteAttribTarget ?? $el;

        list($category, $id, $title, $description) = $captionParts;

        // Format caption parts
        $label = $this->formatLabel($category, $id);
        $title = $this->formatTitle($title);
        $description = $this->formatDescription($description);

        // Extract inline trailing attribution (Fuente:/Source:) and note (Nota./Note.)
        // when the author wrote title + note + source in the same paragraph.
        $inlineNoteText = null;
        $inlineAttribText = null;
        if ($description !== null && $description !== '') {
            list($remainingDesc, $inlineAttribText) = $this->splitTrailingAttribText($description);
            if ($remainingDesc !== '' && $this->isNoteText($remainingDesc)) {
                $inlineNoteText = $remainingDesc;
                $description = null;
            } else {
                $description = $remainingDesc !== '' ? $remainingDesc : null;
            }
        }

        // Set the caption nodes
        $this->setCaption($xpath, $el, $label, $title, $description);

        if ($inlineNoteText !== null) {
            $noteP = $doc->createElement('p');
            $noteP->appendChild($doc->createTextNode($inlineNoteText));
            $this->setNote($xpath, $metaTarget, $noteP);
        }

        if ($inlineAttribText !== null) {
            $attribEl = $doc->createElement('attrib');
            $attribEl->appendChild($doc->createTextNode($inlineAttribText));
            $metaTarget->appendChild($attribEl);
        }

        // Add the replacement for the node
        $xrefNode = $this->createRefNode($doc, $rid, $label);
        $replacements[$label] = $xrefNode;

        // Remove or replace with reference the caption paragraph
        if ($setTitleReference) {
            $xrefNode = clone $xrefNode;
            $xrefNode->nodeValue = $captionParagraphEl->textContent;
            $captionParagraphEl->textContent = '';
            $captionParagraphEl->appendChild($xrefNode);
        } else {
            $captionParagraphEl->parentNode->removeChild($captionParagraphEl);
        }
    }

    /**
     * Scans contiguous sibling elements immediately following the target element,
     * attaching caption (if not yet set), notes, and source attributions in any order.
     * Stops as soon as a sibling does not match any of those prefixes.
     *
     * @param ?DOMElement $noteAttribTarget Optional distinct target element for notes/attribs (e.g., last child of <table-wrap-group>).
     */
    protected function processTrailingElements(
        DOMXPath $xpath,
        DOMElement $el,
        bool $setTitleReference,
        array &$replacements,
        bool $hasCaption,
        ?DOMElement $noteAttribTarget = null
    ): bool {
        $rid = $el->getAttribute('id');
        $metaTarget = $noteAttribTarget ?? $el;
        $curr = $this->getNextSiblingElement($el, $rid);

        while ($curr) {
            if (!$hasCaption && ($captionParts = $this->extractCaption($curr))) {
                $next = $this->getNextSiblingElement($curr, $rid);
                if (null === self::$titlePrecedesElement) {
                    self::$titlePrecedesElement = false;
                }
                $this->applyCaption($el, $curr, $captionParts, $xpath, $setTitleReference, $replacements, $metaTarget);
                $hasCaption = true;
                $curr = $next;
                continue;
            }

            if ($this->isNoteParagraph($curr)) {
                $next = $this->getNextSiblingElement($curr, $rid);
                $this->setNote($xpath, $metaTarget, $curr);
                $curr = $next;
                continue;
            }

            if ($this->isAttribParagraph($curr)) {
                $next = $this->getNextSiblingElement($curr, $rid);
                $this->setAttrib($xpath, $metaTarget, $curr);
                $curr = $next;
                continue;
            }

            break;
        }

        return $hasCaption;
    }

    /**
     * Attaches a note paragraph to the target element (table or figure).
     */
    abstract protected function setNote(DOMXPath $xpath, DOMElement $el, DOMElement $noteParagraphEl): void;

    /**
     * Converts a source/attribution paragraph into an <attrib> element inside the target element,
     * preserving inline markup.
     */
    protected function setAttrib(DOMXPath $xpath, DOMElement $el, DOMElement $attribParagraphEl): void
    {
        $attribEl = $el->ownerDocument->createElement('attrib');
        while ($attribParagraphEl->firstChild) {
            $attribEl->appendChild($attribParagraphEl->firstChild);
        }
        if ($attribParagraphEl->parentNode) {
            $attribParagraphEl->parentNode->removeChild($attribParagraphEl);
        }
        $el->appendChild($attribEl);
    }

    /**
     * Processes following note paragraphs adjacent to the element (or after its reference)
     * and attaches them to the element.
     */
    protected function processFollowingNotes(DOMXPath $xpath, DOMElement $el): void
    {
        $rid = $el->getAttribute('id');

        while (($next = $this->getNextSiblingElement($el, $rid)) && $this->isNoteParagraph($next)) {
            $this->setNote($xpath, $el, $next);
        }
    }

    /**
     * Processes any note paragraphs (following notes) and attaches them to the element.
     */
    protected function processNotes(DOMXPath $xpath, DOMElement $el): void
    {
        $this->processFollowingNotes($xpath, $el);
    }

    /**
     * Checks if node $a precedes node $b as a sibling under the same parent.
     */
    protected function isPrecedingSibling(DOMNode $a, DOMNode $b): bool
    {
        if ($a->parentNode !== $b->parentNode) {
            return false;
        }
        $curr = $a->nextSibling;
        while ($curr) {
            if ($curr === $b) {
                return true;
            }
            $curr = $curr->nextSibling;
        }
        return false;
    }

    /**
     * Checks if a paragraph is a generated reference paragraph containing only a single <xref>.
     */
    protected function isAnyReferenceParagraph(?DOMNode $node): bool
    {
        if (null === $node || $node->nodeType !== XML_ELEMENT_NODE || $node->nodeName !== 'p') {
            return false;
        }

        $xrefs = [];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE && trim($child->textContent) === '') {
                continue;
            }
            if ($child->nodeType === XML_ELEMENT_NODE && $child->nodeName === 'xref') {
                $xrefs[] = $child;
                continue;
            }
            return false;
        }

        return count($xrefs) === 1;
    }

    /**
     * Checks if a paragraph is a generated reference paragraph containing an xref to this element.
     */
    protected function isReferenceParagraph(?DOMNode $node, string $rid): bool
    {
        if (!$this->isAnyReferenceParagraph($node)) {
            return false;
        }

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE && $child->nodeName === 'xref') {
                return $child->getAttribute('rid') === $rid;
            }
        }

        return false;
    }

    /**
     * Gets the previous sibling element, skipping whitespace text nodes and empty paragraphs.
     */
    protected function getPreviousSiblingElement(?DOMNode $node): ?DOMNode
    {
        $curr = $node ? $node->previousSibling : null;
        while ($curr) {
            if ($curr->nodeType === XML_TEXT_NODE && trim($curr->textContent) === '') {
                $curr = $curr->previousSibling;
                continue;
            }
            if ($curr->nodeType === XML_ELEMENT_NODE && $curr->nodeName === 'p' && trim($curr->textContent) === '') {
                $curr = $curr->previousSibling;
                continue;
            }
            break;
        }
        return ($curr && $curr->nodeType === XML_ELEMENT_NODE) ? $curr : null;
    }

    /**
     * Gets the next sibling element, skipping whitespace text nodes, empty paragraphs,
     * and optionally a reference paragraph pointing to $skipRid.
     */
    protected function getNextSiblingElement(?DOMNode $node, ?string $skipRid = null): ?DOMNode
    {
        $curr = $node ? $node->nextSibling : null;
        while ($curr) {
            if ($curr->nodeType === XML_TEXT_NODE && trim($curr->textContent) === '') {
                $curr = $curr->nextSibling;
                continue;
            }
            if ($curr->nodeType === XML_ELEMENT_NODE && $curr->nodeName === 'p' && trim($curr->textContent) === '') {
                $curr = $curr->nextSibling;
                continue;
            }
            if ($skipRid && $this->isReferenceParagraph($curr, $skipRid)) {
                $curr = $curr->nextSibling;
                continue;
            }
            break;
        }
        return ($curr && $curr->nodeType === XML_ELEMENT_NODE) ? $curr : null;
    }

    /**
     * Regex used to find a valid note or subtitle paragraph.
     */
    protected function getNoteRegex(): string
    {
        $escaped = array_map(function ($kw) {
            return preg_quote($kw, '/');
        }, $this->noteKeywords);

        return '/^(' . implode('|', $escaped) . ')(\s*[:.,;—–-]|\s+(?:\d+|[a-zA-Z*]{1,3})[:.,;—–-]|\s+|$)/iu';
    }

    /**
     * Checks if a raw string starts with a note or subtitle prefix.
     */
    protected function isNoteText(string $text): bool
    {
        $clean = preg_replace('/^\s+/u', '', $text);
        return (bool) preg_match($this->noteRegex, $clean);
    }

    /**
     * Checks if a DOM node is a paragraph representing a note or subtitle.
     */
    protected function isNoteParagraph(?DOMNode $el): bool
    {
        if (null !== $el
            && $el->nodeType === XML_ELEMENT_NODE
            && $el->nodeName === 'p'
        ) {
            return $this->isNoteText($el->textContent);
        }
        return false;
    }

    /**
     * Splits a trailing source attribution clause (e.g., "Fuente: elaboración propia.",
     * "Source: ...") from the end of a caption description or note text.
     *
     * @return array{0: string, 1: ?string} [remaining text before attribution, extracted attribution or null]
     */
    protected function splitTrailingAttribText(string $text): array
    {
        $escaped = array_map(function ($kw) {
            return preg_quote($kw, '/');
        }, $this->attribKeywords);

        $pattern = '/(?:^|(?<=[.!?;]))\s*((' . implode('|', $escaped) . ')(?:\s*[:.,;—–-]|\s+(?:\d+|[a-zA-Z*]{1,3})\s*[:.,;—–-])[\s\S]*)$/iu';
        if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
            $attribText = trim($match[1][0]);
            $before = trim(substr($text, 0, $match[0][1]));
            if ($attribText !== '') {
                return [$before, $attribText];
            }
        }

        return [trim($text), null];
    }

    /**
     * Regex used to find a valid source/attribution paragraph.
     * Requires a punctuation separator (e.g., "Fuente:", "Source.") to avoid false positives in prose.
     */
    protected function getAttribRegex(): string
    {
        $escaped = array_map(function ($kw) {
            return preg_quote($kw, '/');
        }, $this->attribKeywords);

        return '/^(' . implode('|', $escaped) . ')(?:\s*[:.,;—–-]|\s+(?:\d+|[a-zA-Z*]{1,3})\s*[:.,;—–-])/iu';
    }

    /**
     * Checks if a DOM node is a paragraph representing a source attribution.
     */
    protected function isAttribParagraph(?DOMNode $el): bool
    {
        if (null !== $el
            && $el->nodeType === XML_ELEMENT_NODE
            && $el->nodeName === 'p'
        ) {
            $text = preg_replace('/^\s+/u', '', $el->textContent);
            return (bool) preg_match($this->attribRegex, $text);
        }
        return false;
    }

    /**
     * Creates an <xref> element for a given reference ID and label.
     *
     * The resulting node will have the appropriate attributes and label text,
     * and will belong to the given DOMDocument.
     *
     * @param DOMDocument $doc   The DOM document to which the node will belong.
     * @param string      $rid   The reference ID (value for the `rid` attribute).
     * @param string      $label The human-readable label to use as the node's text content.
     *
     * @return DOMElement The created <xref> element.
     */
    protected function createRefNode(DOMDocument $doc, string $rid, string $label): DOMElement
    {
        $xrefNode = $doc->createElement('xref', $label);
        $xrefNode->setAttribute('ref-type', static::REF_TYPE);
        $xrefNode->setAttribute('rid', $rid);
        return $xrefNode;
    }

    /**
     * Formats the label. Example "Figure 1"
     */
    protected function formatLabel(string $category, string $id): string
    {
        return sprintf('%s %s', ucfirst($category), $id);
    }

    /**
     * Formats the title. "Mi figure"
     */
    protected function formatTitle(string $title): string
    {
        return ucfirst($title);
    }

    protected function formatDescription(?string $description): ?string
    {
        return $description;
    }

    /**
     * Regex used to find a valid title. Example: "Table 1: text", "Tabla III. text", "Figura 1.1. text", "Figura 1a. text"
     * Restricts the ID capture to numeric, compound numeric, Roman numeral, or single-letter identifiers
     * so missing spaces after the separator (e.g. "Tabla I.Distribución...") never swallow the title.
     */
    protected function getCaptionRegex(): string
    {
        $roman = '(?:M{1,4}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})|(?:CM|CD|D?C{1,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})|(?:XC|XL|L?X{1,3})(?:IX|IV|V?I{0,3})|(?:IX|IV|V?I{1,3}))';
        $idPattern = '(?:(?:[A-Z]\s*[.-]?\s*)?\d+(?:[.-]\d+)*(?:[.-]?[a-zA-Z])?|' . $roman . '(?:[.-]\d+|[a-zA-Z])?|[A-Z])';

        return '/^\s*(' . implode('|', $this->keywords) . ')\s+(' . $idPattern . ')\s*[:.,;—–-]\s*([^.]+)(?:\.\s*)?(.*)?$/iu';
    }

    /**
     * Extracts the title parts that match the regex expression from the
     * textContent of an element.
     *
     * @param ?DOMNode $el
     * @return null|array ['label', 'id', 'title', 'description' ], null if regex doesn't match
     */
    protected function extractCaption(?DOMNode $el): ?array
    {
        if (null != $el 
            && ($el->nodeName === 'p' || $el->nodeName === 'label')
            && preg_match($this->captionRegex, $el->textContent, $parts)
        ) {
            return [ $parts[1], $parts[2], trim($parts[3]), trim($parts[4] ?? '') ];
        }
        return null;
    }

    /**
     * Sets the element label, title and caption.
     * The caption is modified only when is empty.
     *
     * @param DOMXPath $xpath
     * @param DOMNode $el the context node
     * @param string $label
     * @param ?string $title
     */
    protected function setCaption(DOMXPath $xpath, DOMNode $el, string $label, ?string $title, ?string $description): void
    {
        // Write the caption with the title
        if ($title || $description) {
            $captionEl = $xpath->query('./caption', $el)->item(0);
            if (! $captionEl) {
                $captionEl = XmlUtils::prependNewElementTo($el, 'caption');
                if (! empty($description))
                    XmlUtils::appendNewElementTo($captionEl, 'p', $description);
            } elseif (! empty($description) && ! $xpath->query('./title', $captionEl)->item(0)) {
                $descEl = $el->ownerDocument->createElement('p');
                $descEl->appendChild($el->ownerDocument->createTextNode($description));
                if ($captionEl->firstChild) {
                    $captionEl->insertBefore($descEl, $captionEl->firstChild);
                } else {
                    $captionEl->appendChild($descEl);
                }
            }
        }

        if ($title) {
            if (! $titleEl = $xpath->query('./title', $captionEl)->item(0))
                $titleEl = XmlUtils::prependNewElementTo($captionEl, 'title', $title);
            else
                $titleEl->nodeValue = $title;
        }

        // Write the label
        if (! $labelEl = $xpath->query('./label', $el)->item(0))
            XmlUtils::prependNewElementTo($el, 'label', $label);
        else
            $labelEl->nodeValue = $label;
    }
}
