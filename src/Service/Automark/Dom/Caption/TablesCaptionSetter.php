<?php

namespace App\Service\Automark\Dom\Caption;

use DOMElement;
use DOMNode;
use DOMXPath;

final class TablesCaptionSetter extends AbstractCaptionSetter
{
    const REF_TYPE = 'table';
    const QUERY_ELEMENT = '/article/body//table-wrap';
    const FIRST_PANEL_MAX_LENGTH = 300;

    /**
     * Processes multi-panel table groups first (unless excluded via $ungroupTablesIds),
     * then processes remaining standalone <table-wrap> elements.
     *
     * @param DOMXPath $xpath
     * @param bool $setTitleReference
     * @param bool $scieloCompatibility When true, merges grouped tables into a single <table-wrap>;
     *                                  when false, wraps them in a <table-wrap-group>.
     * @param array<string> $ungroupTablesIds Table IDs excluded from automatic grouping.
     * @return array array of replacements ['label' => DOMNode]
     */
    public function __invoke(
        DOMXPath $xpath,
        bool $setTitleReference,
        bool $scieloCompatibility = false,
        array $ungroupTablesIds = []
    ): array {
        $replacements = [];
        $processedNodes = [];

        $this->processTableGroups(
            $xpath,
            $setTitleReference,
            $scieloCompatibility,
            $ungroupTablesIds,
            $replacements,
            $processedNodes
        );

        if (! $elements = $xpath->query($this->elQuery)) {
            return $replacements;
        }

        foreach ($elements as $el) {
            if ($this->isNodeInList($el, $processedNodes)) {
                continue;
            }
            if ($el->parentNode && $el->parentNode->nodeName === 'table-wrap-group') {
                continue;
            }

            if ($labelEl = $xpath->query('./label', $el)->item(0)) {
                $this->elementWithCaptionSetter($el, $labelEl, $xpath, $setTitleReference, $replacements);
            } else {
                $this->elementSetter($el, $xpath, $setTitleReference, $replacements);
            }
        }

        return $replacements;
    }

    /**
     * Detects chains of 2+ consecutive untitled data tables separated by 0 or 1 paragraph
     * and associated with a single table caption (below the last or above the first),
     * grouping them according to SciELO compatibility mode.
     */
    private function processTableGroups(
        DOMXPath $xpath,
        bool $setTitleReference,
        bool $scieloCompatibility,
        array $ungroupTablesIds,
        array &$replacements,
        array &$processedNodes
    ): void {
        $tableList = $xpath->query($this->elQuery);
        if (!$tableList || $tableList->length < 2) {
            return;
        }

        // Snapshot into an array because we will mutate the DOM while iterating
        $tables = [];
        foreach ($tableList as $table) {
            $tables[] = $table;
        }

        $visited = [];
        foreach ($tables as $startTable) {
            if ($this->isNodeInList($startTable, $visited) || !$startTable->parentNode) {
                continue;
            }
            if (!$this->isGroupCandidateTable($xpath, $startTable)) {
                continue;
            }

            $chain = [
                ['table' => $startTable, 'panelParagraph' => null],
            ];
            $visited[] = $startTable;
            $hasInternalSeparators = false;
            $currTable = $startTable;

            while (true) {
                $next1 = $this->getNextSiblingElement($currTable);
                if (!$next1) {
                    break;
                }

                // Adjacent candidate table with no paragraph between
                if ($this->isGroupCandidateTable($xpath, $next1) && !$this->isNodeInList($next1, $visited)) {
                    $visited[] = $next1;
                    $chain[] = ['table' => $next1, 'panelParagraph' => null];
                    $currTable = $next1;
                    continue;
                }

                // Single separator paragraph followed by a candidate table
                if ($this->isPanelSeparatorParagraph($next1)) {
                    $next2 = $this->getNextSiblingElement($next1);
                    if ($next2 && $this->isGroupCandidateTable($xpath, $next2) && !$this->isNodeInList($next2, $visited)) {
                        $hasInternalSeparators = true;
                        $visited[] = $next2;
                        $chain[] = ['table' => $next2, 'panelParagraph' => $next1];
                        $currTable = $next2;
                        continue;
                    }
                }

                break;
            }

            if (count($chain) < 2) {
                continue;
            }

            // Skip grouping if any table in the chain is explicitly excluded via ungroup-tables
            if ($this->isChainExcluded($chain, $ungroupTablesIds)) {
                continue;
            }

            $firstTable = $chain[0]['table'];
            $lastTable = $chain[count($chain) - 1]['table'];

            $hasTrailingCaption = $this->hasTrailingCaption($lastTable);
            $precedingInfo = $hasTrailingCaption
                ? null
                : $this->findGroupPrecedingCaption($firstTable, $hasInternalSeparators);

            if (!$hasTrailingCaption && !$precedingInfo) {
                // No single caption associated with this chain; leave tables untouched
                continue;
            }

            // When caption is trailing and internal panel separators exist, absorb preceding panel title if eligible
            if ($hasTrailingCaption && $hasInternalSeparators) {
                $prev1 = $this->getPreviousSiblingElement($firstTable);
                if ($prev1 && $this->isFirstPanelCandidate($prev1)) {
                    $chain[0]['panelParagraph'] = $prev1;
                }
            } elseif ($precedingInfo && $precedingInfo['firstPanelParagraph']) {
                $chain[0]['panelParagraph'] = $precedingInfo['firstPanelParagraph'];
            }

            // Build the grouped structure (SciELO multi-table <table-wrap> vs standard <table-wrap-group>)
            if ($scieloCompatibility) {
                $groupEl = $this->mergeIntoSingleTableWrap($xpath, $chain);
                $metaTarget = $groupEl;
            } else {
                list($groupEl, $metaTarget) = $this->wrapInTableWrapGroup($xpath, $chain);
            }

            foreach ($chain as $entry) {
                $processedNodes[] = $entry['table'];
            }
            $processedNodes[] = $groupEl;

            $hasCaption = false;
            if ($precedingInfo) {
                if (null === self::$titlePrecedesElement) {
                    self::$titlePrecedesElement = true;
                }
                $this->applyCaption(
                    $groupEl,
                    $precedingInfo['captionParagraph'],
                    $precedingInfo['captionParts'],
                    $xpath,
                    $setTitleReference,
                    $replacements,
                    $metaTarget
                );
                foreach ($precedingInfo['precedingNotes'] as $noteParagraphEl) {
                    $this->setNote($xpath, $metaTarget, $noteParagraphEl);
                }
                $hasCaption = true;
            }

            // Process contiguous trailing caption (if below), notes, and attributions
            $this->processTrailingElements(
                $xpath,
                $groupEl,
                $setTitleReference,
                $replacements,
                $hasCaption,
                $metaTarget
            );
        }
    }

    /**
     * Merges all tables in $chain into the last <table-wrap> (SciELO-compatible multi-table <table-wrap>).
     * Preserves the last table's id on the resulting <table-wrap>.
     */
    private function mergeIntoSingleTableWrap(DOMXPath $xpath, array $chain): DOMElement
    {
        $lastWrap = $chain[count($chain) - 1]['table'];
        $doc = $lastWrap->ownerDocument;
        $insertAnchor = $xpath->query('./table', $lastWrap)->item(0);

        foreach ($chain as $entry) {
            /** @var DOMElement $tblWrap */
            $tblWrap = $entry['table'];
            /** @var ?DOMElement $panelP */
            $panelP = $entry['panelParagraph'];
            $tableEl = ($tblWrap === $lastWrap)
                ? $insertAnchor
                : $xpath->query('./table', $tblWrap)->item(0);

            if ($tableEl instanceof DOMElement && $panelP instanceof DOMElement) {
                $this->prependPanelTitleRow($xpath, $tableEl, $panelP);
                if ($panelP->parentNode) {
                    $panelP->parentNode->removeChild($panelP);
                }
            }

            if ($tblWrap !== $lastWrap) {
                if ($tableEl instanceof DOMElement) {
                    if ($insertAnchor) {
                        $lastWrap->insertBefore($tableEl, $insertAnchor);
                    } else {
                        $lastWrap->appendChild($tableEl);
                    }
                }
                if ($tblWrap->parentNode) {
                    $tblWrap->parentNode->removeChild($tblWrap);
                }
            }
        }

        // Ensure group has an id (fall back to first table's id if last lacked one)
        if ($lastWrap->getAttribute('id') === '' && $chain[0]['table']->getAttribute('id') !== '') {
            $lastWrap->setAttribute('id', $chain[0]['table']->getAttribute('id'));
        }

        return $lastWrap;
    }

    /**
     * Wraps all tables in $chain into a <table-wrap-group> (standard JATS 1.1 mode).
     * The group receives the last table's id; children receive deterministic sub-IDs (e.g. tbl3a, tbl3b, tbl3c).
     *
     * @return array{0: DOMElement, 1: DOMElement} [table-wrap-group element, last child table-wrap for notes/attribs]
     */
    private function wrapInTableWrapGroup(DOMXPath $xpath, array $chain): array
    {
        $lastWrap = $chain[count($chain) - 1]['table'];
        $doc = $lastWrap->ownerDocument;

        $groupId = $lastWrap->getAttribute('id');
        if ($groupId === '') {
            $groupId = $chain[0]['table']->getAttribute('id');
        }

        $groupEl = $doc->createElement('table-wrap-group');
        if ($groupId !== '') {
            $groupEl->setAttribute('id', $groupId);
        }

        $lastWrap->parentNode->insertBefore($groupEl, $lastWrap);

        foreach ($chain as $idx => $entry) {
            /** @var DOMElement $tblWrap */
            $tblWrap = $entry['table'];
            /** @var ?DOMElement $panelP */
            $panelP = $entry['panelParagraph'];

            if ($groupId !== '') {
                $tblWrap->setAttribute('id', $groupId . $this->indexToLetters($idx));
            }

            if ($panelP instanceof DOMElement) {
                $captionEl = $doc->createElement('caption');
                $titleEl = $doc->createElement('title');
                while ($panelP->firstChild) {
                    $titleEl->appendChild($panelP->firstChild);
                }
                $captionEl->appendChild($titleEl);
                if ($tblWrap->firstChild) {
                    $tblWrap->insertBefore($captionEl, $tblWrap->firstChild);
                } else {
                    $tblWrap->appendChild($captionEl);
                }
                if ($panelP->parentNode) {
                    $panelP->parentNode->removeChild($panelP);
                }
            }

            $groupEl->appendChild($tblWrap);
        }

        return [$groupEl, $lastWrap];
    }

    /**
     * Prepends a full-width <tr content-type="panel-title"><th colspan="N">...</th></tr> row
     * inside a <table> for SciELO multi-table mode, preserving inline markup.
     */
    private function prependPanelTitleRow(DOMXPath $xpath, DOMElement $tableEl, DOMElement $panelP): void
    {
        $doc = $tableEl->ownerDocument;
        $colCount = $this->calculateTableColumns($xpath, $tableEl);

        $tr = $doc->createElement('tr');
        $tr->setAttribute('content-type', 'panel-title');

        $th = $doc->createElement('th');
        if ($colCount > 1) {
            $th->setAttribute('colspan', (string) $colCount);
        }
        while ($panelP->firstChild) {
            $th->appendChild($panelP->firstChild);
        }
        $tr->appendChild($th);

        // Insert into <thead> if present, else into first <tbody>, else directly into <table>
        $container = $xpath->query('./thead', $tableEl)->item(0)
            ?? $xpath->query('./tbody', $tableEl)->item(0)
            ?? $tableEl;

        if ($container->firstChild) {
            $container->insertBefore($tr, $container->firstChild);
        } else {
            $container->appendChild($tr);
        }
    }

    /**
     * Estimates the number of columns in a JATS <table> from its first row.
     */
    private function calculateTableColumns(DOMXPath $xpath, DOMElement $tableEl): int
    {
        $firstRow = $xpath->query('.//tr[1]', $tableEl)->item(0);
        if (!$firstRow instanceof DOMElement) {
            return 1;
        }

        $total = 0;
        $cells = $xpath->query('./td | ./th', $firstRow);
        foreach ($cells as $cell) {
            if ($cell instanceof DOMElement) {
                $span = (int) $cell->getAttribute('colspan');
                $total += ($span > 0) ? $span : 1;
            }
        }

        return max(1, $total);
    }

    /**
     * Checks whether a <table-wrap> can participate in a multi-panel table group.
     */
    private function isGroupCandidateTable(DOMXPath $xpath, DOMNode $node): bool
    {
        if (!$node instanceof DOMElement || $node->nodeName !== 'table-wrap') {
            return false;
        }
        if ($node->parentNode && $node->parentNode->nodeName === 'table-wrap-group') {
            return false;
        }
        if ($xpath->query('./label', $node)->length > 0) {
            return false;
        }
        if ($xpath->query('./table', $node)->length !== 1) {
            return false;
        }
        if ($this->isEquationLayoutTable($xpath, $node)) {
            return false;
        }
        return true;
    }

    /**
     * Detects 1-row 2-cell MathML equation layout tables (which must never be grouped with data tables).
     */
    private function isEquationLayoutTable(DOMXPath $xpath, DOMElement $tableWrap): bool
    {
        $rows = $xpath->query('./table/tbody/tr | ./table/tr', $tableWrap);
        if ($rows->length !== 1) {
            return false;
        }
        $cells = $xpath->query('./td', $rows->item(0));
        if ($cells->length !== 2) {
            return false;
        }
        $hasMath = $xpath->query(".//*[local-name()='math']", $cells->item(0))->length > 0;
        if (!$hasMath) {
            return false;
        }
        $labelText = trim($cells->item(1)->textContent);
        return (bool) preg_match('/^(\([A-Za-z0-9.\-]+\)|\[[A-Za-z0-9.\-]+\])$/', $labelText);
    }

    /**
     * Checks if a node is a valid single-paragraph separator between two grouped tables.
     */
    private function isPanelSeparatorParagraph(?DOMNode $node): bool
    {
        if (!$node instanceof DOMElement || $node->nodeName !== 'p') {
            return false;
        }
        if (trim($node->textContent) === '') {
            return false;
        }
        if ($this->isAnyReferenceParagraph($node)) {
            return false;
        }
        if ($this->extractCaption($node) !== null) {
            return false;
        }
        if ($this->isNoteParagraph($node) || $this->isAttribParagraph($node)) {
            return false;
        }
        return true;
    }

    /**
     * Checks if the paragraph immediately preceding the first table of a confirmed group
     * is eligible to be absorbed as the first panel's subtitle.
     */
    private function isFirstPanelCandidate(?DOMNode $node): bool
    {
        if (!$this->isPanelSeparatorParagraph($node)) {
            return false;
        }

        $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
        $len = mb_strlen($text);

        // Styled heading-like paragraphs (e.g. wrapped in <bold>/<italic>) are accepted even if slightly longer
        $isStyled = false;
        if ($node instanceof DOMElement) {
            $styledNodes = [];
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE && trim($child->textContent) === '') {
                    continue;
                }
                $styledNodes[] = $child;
            }
            if (count($styledNodes) === 1
                && $styledNodes[0] instanceof DOMElement
                && in_array($styledNodes[0]->nodeName, ['bold', 'italic'], true)
            ) {
                $isStyled = true;
            }
        }

        if ($isStyled) {
            return $len <= self::FIRST_PANEL_MAX_LENGTH;
        }

        if ($len > self::FIRST_PANEL_MAX_LENGTH) {
            return false;
        }

        // Guard against absorbing a multi-sentence narrative prose paragraph
        if ($len > 160 && preg_match('/[.!?]\s+\p{Lu}/u', $text)) {
            return false;
        }

        return true;
    }

    /**
     * Checks whether any table in the chain has an ID listed in $ungroupTablesIds.
     */
    private function isChainExcluded(array $chain, array $ungroupTablesIds): bool
    {
        if (empty($ungroupTablesIds)) {
            return false;
        }
        foreach ($chain as $entry) {
            $id = $entry['table']->getAttribute('id');
            if ($id !== '' && in_array($id, $ungroupTablesIds, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks without mutating the DOM if a contiguous trailing (caption | note | attrib) block
     * after $lastTable contains a valid table caption.
     */
    private function hasTrailingCaption(DOMElement $lastTable): bool
    {
        $curr = $this->getNextSiblingElement($lastTable);
        while ($curr) {
            if ($this->extractCaption($curr) !== null) {
                return true;
            }
            if ($this->isNoteParagraph($curr) || $this->isAttribParagraph($curr)) {
                $curr = $this->getNextSiblingElement($curr);
                continue;
            }
            break;
        }
        return false;
    }

    /**
     * Looks for a global table caption preceding the first table of a chain (supporting APA style
     * where the caption sits above the first panel subtitle or directly above the first table).
     *
     * @return ?array{captionParagraph: DOMElement, captionParts: array, precedingNotes: array<DOMElement>, firstPanelParagraph: ?DOMElement}
     */
    private function findGroupPrecedingCaption(DOMElement $firstTable, bool $hasInternalSeparators): ?array
    {
        $prev1 = $this->getPreviousSiblingElement($firstTable);
        if (!$prev1) {
            return null;
        }

        // Case 1: caption directly before first table (or with a note between)
        if ($preceding = $this->findPrecedingCaption($firstTable)) {
            return [
                'captionParagraph' => $preceding[0],
                'captionParts' => $preceding[1],
                'precedingNotes' => $preceding[2],
                'firstPanelParagraph' => null,
            ];
        }

        // Case 2: caption above the first panel's subtitle paragraph
        if ($hasInternalSeparators && $this->isFirstPanelCandidate($prev1)) {
            $prev2 = $this->getPreviousSiblingElement($prev1);
            $prev3 = $prev2 ? $this->getPreviousSiblingElement($prev2) : null;

            if ($prev2 && ($captionParts = $this->extractCaption($prev2))) {
                return [
                    'captionParagraph' => $prev2,
                    'captionParts' => $captionParts,
                    'precedingNotes' => [],
                    'firstPanelParagraph' => $prev1,
                ];
            }
            if ($prev2 && $this->isNoteParagraph($prev2) && $prev3 && ($captionParts = $this->extractCaption($prev3))) {
                return [
                    'captionParagraph' => $prev3,
                    'captionParts' => $captionParts,
                    'precedingNotes' => [$prev2],
                    'firstPanelParagraph' => $prev1,
                ];
            }
        }

        return null;
    }

    /**
     * Checks whether a DOMNode matches any node in $list using DOM identity (isSameNode),
     * since PHP's ext-dom may return distinct PHP wrapper objects across separate XPath queries.
     *
     * @param DOMNode $node
     * @param array<DOMNode> $list
     */
    private function isNodeInList(DOMNode $node, array $list): bool
    {
        foreach ($list as $item) {
            if ($node->isSameNode($item)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Converts a 0-based index into spreadsheet-style lowercase letters (0 => 'a', 1 => 'b', ..., 26 => 'aa').
     */
    private function indexToLetters(int $index): string
    {
        $result = '';
        $n = $index;
        do {
            $result = chr(ord('a') + ($n % 26)) . $result;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);

        return $result;
    }

    protected function setNote(DOMXPath $xpath, DOMElement $el, DOMElement $noteParagraphEl): void
    {
        $footEl = $xpath->query('./table-wrap-foot', $el)->item(0);
        if (!$footEl) {
            $footEl = $el->ownerDocument->createElement('table-wrap-foot');
            $firstAttrib = $xpath->query('./attrib', $el)->item(0);
            if ($firstAttrib) {
                $el->insertBefore($footEl, $firstAttrib);
            } else {
                $el->appendChild($footEl);
            }
        }
        $footEl->appendChild($noteParagraphEl);
    }
}
