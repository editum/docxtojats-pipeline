<?php

namespace App\Service\DocConversion\App;

use App\Service\DocConversion\Dom\DocConversionHandler;
use App\Service\DocConversion\Dom\ExternalCommand\LibreOfficeInterface;
use docx2jats\objectModel\SymbolFontMapper;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

final class DocxConverter
{
    private const OMML_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/math';
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const XML_NS = 'http://www.w3.org/XML/1998/namespace';

    private DocConversionHandler $conversionHandler;
    private LibreOfficeInterface $libreOffice;
    
    public function __construct(
        DocConversionHandler $conversionHandler,
        LibreOfficeInterface $libreOffice
    ){
        $this->conversionHandler = $conversionHandler;
        $this->libreOffice = $libreOffice;
    }

    /**
     * Converts a file to docx.
     * 
     * @param string $input
     * @param string $output
     * @param bool $overwrite true to overwrte file if exists
     * @return bool true if success
     * @throws FileNotFoundException
     * @throws InvalidArgumentException
     * @throws InvalidArgumentException
     */
    public function __invoke(string $input, string $output, bool $overwrite = false): bool
    {
        return $this->conversionHandler->convert($input, $output, $overwrite, function($input, $output): bool {
            $preparedInput = $this->normalizeSymbolElements($input);
            $effectiveInput = $preparedInput ?? $input;
            try {
                $success = ($this->libreOffice)($effectiveInput, $output, 'docx');
                if ($success) {
                    $this->preserveOmmlFormulas($effectiveInput, $output);
                }
                return $success;
            } finally {
                if ($preparedInput !== null && is_file($preparedInput)) {
                    @unlink($preparedInput);
                }
            }
        });
    }

    /**
     * Converts OOXML <w:sym> nodes and legacy symbol-font text runs (Symbol, Wingdings,
     * MT Extra, or Windows Symbol PUA codepoints U+F020..U+F0FF) into standard Unicode
     * <w:t> runs on a temporary copy BEFORE LibreOffice normalizes the DOCX.
     *
     * Without this step, headless LibreOffice on Linux (without proprietary Microsoft Symbol
     * fonts) can drop <w:sym> nodes or emit Private Use Area characters (U+F0xx) that fail
     * to render in Lens, HTML, and PDF.
     */
    private function normalizeSymbolElements(string $sourceFile): ?string
    {
        $sourceZip = new ZipArchive();
        if ($sourceZip->open($sourceFile) !== true) {
            return null;
        }

        $partsToCheck = [];
        for ($i = 0; $i < $sourceZip->numFiles; $i++) {
            $name = $sourceZip->getNameIndex($i);
            if ($name === 'word/document.xml' || $name === 'word/footnotes.xml' || $name === 'word/endnotes.xml') {
                $partsToCheck[] = $name;
            }
        }

        $modifiedParts = [];
        foreach ($partsToCheck as $partName) {
            $xml = $sourceZip->getFromName($partName);
            if (!is_string($xml) || $xml === '') {
                continue;
            }
            $needsCheck = (
                strpos($xml, ':sym') !== false
                || strpos($xml, '<sym') !== false
                || stripos($xml, 'Symbol') !== false
                || stripos($xml, 'Wingdings') !== false
                || stripos($xml, 'MT Extra') !== false
                || preg_match('/[\x{F020}-\x{F0FF}]/u', $xml) === 1
            );
            if (!$needsCheck) {
                continue;
            }

            $updatedXml = $this->rewriteSymbolsInWordXml($xml);
            if ($updatedXml !== null) {
                $modifiedParts[$partName] = $updatedXml;
            }
        }
        $sourceZip->close();

        if (empty($modifiedParts)) {
            return null;
        }

        $tmpCopy = $this->conversionHandler->newTmpFile($sourceFile . '_symnorm.docx');
        if (!@copy($sourceFile, $tmpCopy)) {
            return null;
        }

        $targetZip = new ZipArchive();
        if ($targetZip->open($tmpCopy) !== true) {
            @unlink($tmpCopy);
            return null;
        }
        foreach ($modifiedParts as $partName => $updatedXml) {
            $targetZip->addFromString($partName, $updatedXml);
        }
        $targetZip->close();

        return $tmpCopy;
    }

    /**
     * Rewrites <w:sym> and legacy symbol-font <w:t> nodes inside a WordprocessingML part.
     * Returns updated XML string if any change was made, or null otherwise.
     */
    private function rewriteSymbolsInWordXml(string $xml): ?string
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (!@$dom->loadXML($xml)) {
            return null;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::W_NS);
        $changed = false;

        // 1. Replace <w:sym w:font="..." w:char="..."/> with standard Unicode <w:t>
        $symNodes = $xpath->query('//w:sym');
        if ($symNodes && $symNodes->length > 0) {
            $toReplace = [];
            foreach ($symNodes as $symNode) {
                if ($symNode instanceof DOMElement) {
                    $toReplace[] = $symNode;
                }
            }
            foreach ($toReplace as $symNode) {
                $runNode = ($symNode->parentNode instanceof DOMElement && $symNode->parentNode->localName === 'r')
                    ? $symNode->parentNode
                    : null;
                $runFont = $runNode ? SymbolFontMapper::extractRunFont($runNode, $xpath) : null;
                $symFont = $symNode->hasAttributeNS(self::W_NS, 'font')
                    ? $symNode->getAttributeNS(self::W_NS, 'font')
                    : ($symNode->hasAttribute('w:font') ? $symNode->getAttribute('w:font') : $runFont);
                $symChar = $symNode->hasAttributeNS(self::W_NS, 'char')
                    ? $symNode->getAttributeNS(self::W_NS, 'char')
                    : ($symNode->hasAttribute('w:char') ? $symNode->getAttribute('w:char') : '');

                $decoded = SymbolFontMapper::decodeSym($symFont, $symChar);
                if ($decoded === '' || !$symNode->parentNode) {
                    continue;
                }

                $tEl = $dom->createElementNS(self::W_NS, 'w:t');
                $tEl->setAttributeNS(self::XML_NS, 'xml:space', 'preserve');
                $tEl->appendChild($dom->createTextNode($decoded));
                $symNode->parentNode->replaceChild($tEl, $symNode);
                $changed = true;
            }
        }

        // 2. Decode <w:t> inside legacy symbol-font runs or containing PUA U+F020..U+F0FF
        $runNodes = $xpath->query('//w:r[w:t]');
        if ($runNodes && $runNodes->length > 0) {
            foreach ($runNodes as $runNode) {
                if (!$runNode instanceof DOMElement) {
                    continue;
                }
                $runFont = SymbolFontMapper::extractRunFont($runNode, $xpath);
                $isLegacyFont = SymbolFontMapper::isLegacySymbolFont($runFont);
                $tNodes = $xpath->query('./w:t', $runNode);
                if (!$tNodes || $tNodes->length === 0) {
                    continue;
                }

                $runChanged = false;
                foreach ($tNodes as $tNode) {
                    $orig = $tNode->nodeValue;
                    if ($orig === '') {
                        continue;
                    }
                    if (!$isLegacyFont && preg_match('/[\x{F020}-\x{F0FF}]/u', $orig) !== 1) {
                        continue;
                    }
                    $decoded = SymbolFontMapper::decodeText($orig, $runFont);
                    if ($decoded !== $orig) {
                        $tNode->nodeValue = '';
                        $tNode->appendChild($dom->createTextNode($decoded));
                        $runChanged = true;
                        $changed = true;
                    }
                }

                // Strip legacy symbol font from w:rFonts so LibreOffice renders standard Unicode
                if ($runChanged && $isLegacyFont) {
                    $rFontsNodes = $xpath->query('./w:rPr/w:rFonts', $runNode);
                    if ($rFontsNodes && $rFontsNodes->length > 0) {
                        $rFontsEl = $rFontsNodes->item(0);
                        if ($rFontsEl && $rFontsEl->parentNode) {
                            $rFontsEl->parentNode->removeChild($rFontsEl);
                        }
                    }
                }
            }
        }

        if (!$changed) {
            return null;
        }

        $result = $dom->saveXML();
        return is_string($result) ? $result : null;
    }

    /**
     * Restores original OMML (<m:oMath>) nodes when normalizing a DOCX file with LibreOffice,
     * preventing LibreOffice's internal StarMath filter from truncating or altering equations.
     */
    private function preserveOmmlFormulas(string $sourceFile, string $targetFile): void
    {
        $sourceZip = new ZipArchive();
        if ($sourceZip->open($sourceFile) !== true) {
            return;
        }
        $sourceXml = $sourceZip->getFromName('word/document.xml');
        $sourceZip->close();

        if (!is_string($sourceXml) || strpos($sourceXml, 'oMath') === false) {
            return;
        }

        $sourceDom = new DOMDocument();
        if (!@$sourceDom->loadXML($sourceXml)) {
            return;
        }
        $sourceXpath = new DOMXPath($sourceDom);
        $sourceXpath->registerNamespace('m', self::OMML_NS);
        $sourceNodes = $sourceXpath->query('//m:oMath[not(ancestor::m:oMath)]');
        if (!$sourceNodes || $sourceNodes->length === 0) {
            return;
        }

        $targetZip = new ZipArchive();
        if ($targetZip->open($targetFile) !== true) {
            return;
        }
        $targetXml = $targetZip->getFromName('word/document.xml');
        if (!is_string($targetXml)) {
            $targetZip->close();
            return;
        }

        $targetDom = new DOMDocument();
        if (!@$targetDom->loadXML($targetXml)) {
            $targetZip->close();
            return;
        }
        $targetXpath = new DOMXPath($targetDom);
        $targetXpath->registerNamespace('m', self::OMML_NS);
        $targetNodes = $targetXpath->query('//m:oMath[not(ancestor::m:oMath)]');

        if ($targetNodes && $targetNodes->length === $sourceNodes->length) {
            for ($i = 0; $i < $sourceNodes->length; $i++) {
                $sourceNode = $sourceNodes->item($i);
                $targetNode = $targetNodes->item($i);
                if ($sourceNode && $targetNode && $targetNode->parentNode) {
                    $imported = $targetDom->importNode($sourceNode, true);
                    $targetNode->parentNode->replaceChild($imported, $targetNode);
                }
            }
            $updatedXml = $targetDom->saveXML();
            if ($updatedXml !== false) {
                $targetZip->addFromString('word/document.xml', $updatedXml);
            }
        }

        $targetZip->close();
    }
}
