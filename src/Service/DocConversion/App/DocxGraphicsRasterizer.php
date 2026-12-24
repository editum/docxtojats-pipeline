<?php

namespace App\Service\DocConversion\App;

use App\Service\DocConversion\Dom\ExternalCommand\LibreOfficeInterface;
use App\Service\DocConversion\Dom\ExternalCommand\PdfToPngInterface;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use ZipArchive;

/**
 * Preprocesses a DOCX file to rasterize embedded vector graphics (charts, SmartArt,
 * drawing canvases, grouped shapes, WordArt, VML drawings) and EMF/WMF media files
 * into crisp 300 DPI PNG images using a single LibreOffice + pdftoppm pass.
 *
 * When a DOCX contains no rasterizable graphics or EMF/WMF media, it returns false
 * immediately with zero external process overhead.
 */
final class DocxGraphicsRasterizer
{
    private const NS_W    = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const NS_WP   = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
    private const NS_A    = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const NS_PIC  = 'http://schemas.openxmlformats.org/drawingml/2006/picture';
    private const NS_R    = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_RELS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const NS_CT   = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const NS_C    = 'http://schemas.openxmlformats.org/drawingml/2006/chart';
    private const NS_CX   = 'http://schemas.microsoft.com/office/drawing/2014/chartex';
    private const NS_DGM  = 'http://schemas.openxmlformats.org/drawingml/2006/diagram';
    private const NS_MC   = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
    private const NS_WPC  = 'http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas';
    private const NS_WPG  = 'http://schemas.microsoft.com/office/word/2010/wordprocessingGroup';
    private const NS_WPS  = 'http://schemas.microsoft.com/office/word/2010/wordprocessingShape';
    private const NS_V    = 'urn:schemas-microsoft-com:vml';
    private const IMAGE_REL_TYPE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';

    private const DEFAULT_DPI = 300;
    private const DEFAULT_EXTENT_CX = 5486400; // 6 inches in EMUs
    private const DEFAULT_EXTENT_CY = 3657600; // 4 inches in EMUs
    private const CROP_PADDING_PX = 16;

    private LibreOfficeInterface $libreOffice;
    private PdfToPngInterface $pdfToPng;
    private LoggerInterface $logger;
    private Filesystem $filesystem;

    public function __construct(
        LibreOfficeInterface $libreOffice,
        PdfToPngInterface $pdfToPng,
        LoggerInterface $logger
    ) {
        $this->libreOffice = $libreOffice;
        $this->pdfToPng = $pdfToPng;
        $this->logger = $logger;
        $this->filesystem = new Filesystem();
    }

    /**
     * Scans $inputDocx for embedded vector graphics / WordArt / EMF / WMF and writes
     * a modified copy to $outputDocx with those graphics replaced by 300 DPI PNGs.
     *
     * @return bool True if $outputDocx was generated with at least one rasterized graphic;
     *              false if no rasterizable graphics were found or rendering could not replace any.
     */
    public function __invoke(string $inputDocx, string $outputDocx, int $dpi = self::DEFAULT_DPI): bool
    {
        if (! is_file($inputDocx)) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($inputDocx) !== true) {
            $this->logger->warning('DocxGraphicsRasterizer: unable to open DOCX as ZIP', ['file' => $inputDocx]);
            return false;
        }

        $documentXml = $zip->getFromName('word/document.xml');
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        $contentTypesXml = $zip->getFromName('[Content_Types].xml');
        $zip->close();

        if ($documentXml === false) {
            return false;
        }

        $docDom = new DOMDocument();
        $docDom->preserveWhiteSpace = true;
        if (! @$docDom->loadXML($documentXml)) {
            $this->logger->warning('DocxGraphicsRasterizer: invalid word/document.xml', ['file' => $inputDocx]);
            return false;
        }

        $relsDom = new DOMDocument();
        $relsDom->preserveWhiteSpace = true;
        if ($relsXml !== false && @$relsDom->loadXML($relsXml)) {
            $relsMap = $this->parseRelationships($relsDom);
        } else {
            $relsDom = null;
            $relsMap = [];
        }

        $xpath = $this->createXPath($docDom);

        // 1. Collect vector/embedded graphics (charts, SmartArt, canvases, grouped shapes, WordArt, VML)
        //    and EMF/WMF picture relationships.
        $items = $this->collectRasterizableItems($docDom, $xpath, $relsMap);
        if (empty($items)) {
            return false;
        }

        $this->logger->info('DocxGraphicsRasterizer: found rasterizable graphics in DOCX', [
            'file' => basename($inputDocx),
            'count' => count($items),
            'types' => array_count_values(array_column($items, 'kind')),
        ]);

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('docx_raster_', true);
        $this->filesystem->mkdir($tmpDir);

        try {
            $renderDocx = $tmpDir . DIRECTORY_SEPARATOR . 'render_batch.docx';
            $renderPdf = $tmpDir . DIRECTORY_SEPARATOR . 'render_batch.pdf';
            $pngDir = $tmpDir . DIRECTORY_SEPARATOR . 'pages';
            $this->filesystem->mkdir($pngDir);

            // 2. Build cloned DOCX containing one isolated graphic per page
            $this->buildRenderDocx($inputDocx, $renderDocx, $docDom, $items);

            // 3. Single LibreOffice DOCX -> PDF pass
            if (! ($this->libreOffice)($renderDocx, $renderPdf, 'pdf') || ! is_file($renderPdf)) {
                $this->logger->warning('DocxGraphicsRasterizer: LibreOffice PDF conversion failed; keeping original DOCX');
                return false;
            }

            // 4. Single pdftoppm PDF -> PNG pass (300 DPI)
            $pagePngs = ($this->pdfToPng)($renderPdf, $pngDir, $dpi);
            if (empty($pagePngs)) {
                $this->logger->warning('DocxGraphicsRasterizer: pdftoppm produced no PNG pages');
                return false;
            }

            if (count($pagePngs) !== count($items)) {
                $this->logger->warning('DocxGraphicsRasterizer: rendered page count differs from graphic count', [
                    'expected' => count($items),
                    'actual' => count($pagePngs),
                ]);
            }

            // 5. Auto-crop each PNG and apply replacements to document.xml + rels + media
            $newMediaFiles = []; // zipEntryPath => localFilePath
            $replacedCount = 0;

            if ($relsDom === null) {
                $relsDom = new DOMDocument('1.0', 'UTF-8');
                $relsDom->appendChild($relsDom->createElementNS(self::NS_RELS, 'Relationships'));
            }

            $nextRelNum = $this->findNextRelNumber($relsMap);
            $nextDocPrId = $this->findNextDocPrId($xpath);

            foreach ($items as $idx => $item) {
                if (! isset($pagePngs[$idx]) || ! is_file($pagePngs[$idx])) {
                    continue;
                }

                $croppedPath = $tmpDir . DIRECTORY_SEPARATOR . sprintf('rasterized_graphic_%d.png', $idx + 1);
                $dims = $this->cropWhiteMargins($pagePngs[$idx], $croppedPath);
                if ($dims === null) {
                    $this->logger->warning('DocxGraphicsRasterizer: rendered page appears blank, skipping item', [
                        'index' => $idx,
                        'kind' => $item['kind'],
                    ]);
                    continue;
                }

                $mediaFileName = sprintf('rasterized_graphic_%d.png', $idx + 1);
                $mediaZipPath = 'word/media/' . $mediaFileName;
                $newMediaFiles[$mediaZipPath] = $croppedPath;

                if ($item['mode'] === 'emf_rel') {
                    // Replace the existing relationship Target in word/_rels/document.xml.rels
                    $this->updateRelationshipTarget($relsDom, $item['relId'], 'media/' . $mediaFileName);
                    $replacedCount++;
                } else {
                    // Create a new image relationship and replace the OOXML graphic node with a standard <w:drawing>
                    $newRelId = 'rIdRaster' . ($nextRelNum++);
                    $this->appendImageRelationship($relsDom, $newRelId, 'media/' . $mediaFileName);

                    $targetExtent = $this->computeTargetExtent(
                        $item['cx'],
                        $item['cy'],
                        $dims['width'],
                        $dims['height']
                    );

                    $drawingNode = $this->createPictureDrawingNode(
                        $docDom,
                        $newRelId,
                        $nextDocPrId++,
                        $item['name'] !== '' ? $item['name'] : ('Graphic ' . ($idx + 1)),
                        $targetExtent['cx'],
                        $targetExtent['cy']
                    );

                    /** @var DOMElement $origNode */
                    $origNode = $item['node'];
                    if ($origNode->parentNode) {
                        $origNode->parentNode->replaceChild($drawingNode, $origNode);
                        $replacedCount++;
                    }
                }
            }

            if ($replacedCount === 0) {
                return false;
            }

            // 6. Write updated DOCX copy
            $this->filesystem->copy($inputDocx, $outputDocx, true);
            $outZip = new ZipArchive();
            if ($outZip->open($outputDocx) !== true) {
                throw new RuntimeException('Unable to open output DOCX for writing: ' . $outputDocx);
            }

            foreach ($newMediaFiles as $zipEntry => $localPath) {
                $outZip->addFile($localPath, $zipEntry);
            }
            $outZip->addFromString('word/document.xml', $docDom->saveXML());
            $outZip->addFromString('word/_rels/document.xml.rels', $relsDom->saveXML());

            if ($contentTypesXml !== false) {
                $updatedContentTypes = $this->ensurePngContentType($contentTypesXml);
                $outZip->addFromString('[Content_Types].xml', $updatedContentTypes);
            }

            $outZip->close();

            $this->logger->info('DocxGraphicsRasterizer: rasterization completed', [
                'output' => basename($outputDocx),
                'replaced' => $replacedCount,
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('DocxGraphicsRasterizer: unexpected failure, falling back to original DOCX', [
                'error' => $e->getMessage(),
            ]);
            if (is_file($outputDocx)) {
                @unlink($outputDocx);
            }
            return false;
        } finally {
            $this->filesystem->remove($tmpDir);
        }
    }

    /**
     * Collects all rasterizable vector/embedded graphic nodes and EMF/WMF image references.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectRasterizableItems(DOMDocument $docDom, DOMXPath $xpath, array $relsMap): array
    {
        $items = [];
        $seenEmfRelIds = [];

        $body = $xpath->query('/w:document/w:body')->item(0);
        if (! $body instanceof DOMElement) {
            return [];
        }

        // Walk the body top-down so nested graphics inside a canvas/group/AlternateContent are treated as a single unit.
        $this->scanNodeForGraphics($body, $xpath, $relsMap, $items, $seenEmfRelIds);

        return $items;
    }

    /**
     * Recursively walks DOM nodes in document order, stopping descent inside any matched graphic container.
     */
    private function scanNodeForGraphics(
        DOMNode $node,
        DOMXPath $xpath,
        array $relsMap,
        array &$items,
        array &$seenEmfRelIds
    ): void {
        if (! $node->hasChildNodes()) {
            return;
        }

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $ns = $child->namespaceURI;
            $local = $child->localName;

            if (
                ($ns === self::NS_MC && $local === 'AlternateContent') ||
                ($ns === self::NS_W && $local === 'drawing') ||
                ($ns === self::NS_W && $local === 'pict')
            ) {
                $classification = $this->classifyGraphicNode($child, $xpath, $relsMap);
                if ($classification !== null) {
                    if ($classification['mode'] === 'emf_rel') {
                        $relId = $classification['relId'];
                        if (! isset($seenEmfRelIds[$relId])) {
                            $seenEmfRelIds[$relId] = true;
                            $items[] = $classification;
                        }
                    } else {
                        $items[] = $classification;
                    }
                    // Do not descend inside a matched graphic container
                    continue;
                }

                // If it's an AlternateContent or drawing that is a normal picture (not rasterized), still don't descend
                // unless it's a plain textbox that might itself contain a chart/graphic inside w:txbxContent.
                $hasTxbx = $xpath->query('.//w:txbxContent', $child)->length > 0;
                if (! $hasTxbx) {
                    continue;
                }
            }

            $this->scanNodeForGraphics($child, $xpath, $relsMap, $items, $seenEmfRelIds);
        }
    }

    /**
     * Determines whether a graphic container (<mc:AlternateContent>, <w:drawing>, <w:pict>)
     * should be rasterized into a PNG.
     *
     * @return array<string, mixed>|null
     */
    private function classifyGraphicNode(DOMElement $node, DOMXPath $xpath, array $relsMap): ?array
    {
        $dims = $this->extractExtent($node, $xpath);
        $name = $this->extractGraphicName($node, $xpath);

        // 1. Embedded Chart (Word/Excel chart or ChartEx)
        if ($xpath->query('.//c:chart | .//cx:chart', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'chart',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        // 2. SmartArt diagram
        if ($xpath->query('.//dgm:relIds', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'smartart',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        // 3. Drawing Canvas (<wpc:wpc>) or Grouped Shapes (<wpg:wgp>)
        if ($xpath->query('.//wpc:wpc | .//wpg:wgp', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'diagram',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        // 4. WordArt (DrawingML preset text warp or legacy VML textpath)
        if ($xpath->query('.//a:prstTxWarp | .//v:textpath', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'wordart',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        // 5. Standard picture (<pic:pic> / <a:blip>) or VML imagedata:
        //    Only rasterize if the underlying media target is EMF or WMF.
        $blip = $xpath->query('.//a:blip[@r:embed]', $node)->item(0);
        if ($blip instanceof DOMElement) {
            $relId = $blip->getAttributeNS(self::NS_R, 'embed');
            if ($relId !== '' && isset($relsMap[$relId]) && $this->isEmfOrWmfTarget($relsMap[$relId])) {
                return [
                    'mode' => 'emf_rel',
                    'kind' => 'emf_wmf',
                    'node' => $node,
                    'relId' => $relId,
                    'cx' => $dims['cx'],
                    'cy' => $dims['cy'],
                    'name' => $name,
                ];
            }
            return null;
        }

        $vmlImage = $xpath->query('.//v:imagedata[@r:id]', $node)->item(0);
        if ($vmlImage instanceof DOMElement) {
            $relId = $vmlImage->getAttributeNS(self::NS_R, 'id');
            if ($relId !== '' && isset($relsMap[$relId]) && $this->isEmfOrWmfTarget($relsMap[$relId])) {
                return [
                    'mode' => 'emf_rel',
                    'kind' => 'emf_wmf',
                    'node' => $node,
                    'relId' => $relId,
                    'cx' => $dims['cx'],
                    'cy' => $dims['cy'],
                    'name' => $name,
                ];
            }
            return null;
        }

        // 6. DrawingML shape (<wps:wsp> / connector <wps:cxnSp>)
        if ($xpath->query('.//wps:cxnSp', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'shape',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        $wspNodes = $xpath->query('.//wps:wsp', $node);
        if ($wspNodes->length > 0) {
            // Multiple shapes together -> diagram
            if ($wspNodes->length > 1) {
                return [
                    'mode' => 'replace_node',
                    'kind' => 'diagram',
                    'node' => $node,
                    'cx' => $dims['cx'],
                    'cy' => $dims['cy'],
                    'name' => $name,
                ];
            }

            // Single shape: avoid rasterizing plain textboxes (e.g. LibreOffice figure captions or text frames)
            $hasTxbx = $xpath->query('.//w:txbxContent', $node)->length > 0;
            $prstGeom = $xpath->query('.//a:prstGeom', $node)->item(0);
            $geomType = ($prstGeom instanceof DOMElement) ? $prstGeom->getAttribute('prst') : '';
            $isNonRectShape = ($geomType !== '' && $geomType !== 'rect');

            if (! $hasTxbx || $isNonRectShape) {
                return [
                    'mode' => 'replace_node',
                    'kind' => 'shape',
                    'node' => $node,
                    'cx' => $dims['cx'],
                    'cy' => $dims['cy'],
                    'name' => $name,
                ];
            }

            return null;
        }

        // 7. Legacy VML group or non-textbox vector shape inside <w:pict>
        if ($xpath->query('.//v:group', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'vml_group',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        if ($xpath->query('.//v:oval | .//v:line | .//v:polyline | .//v:curve | .//v:arc', $node)->length > 0) {
            return [
                'mode' => 'replace_node',
                'kind' => 'vml_shape',
                'node' => $node,
                'cx' => $dims['cx'],
                'cy' => $dims['cy'],
                'name' => $name,
            ];
        }

        return null;
    }

    /**
     * Builds a temporary cloned DOCX with ONLY the rasterizable items, each isolated on its own page,
     * with no headers/footers and page dimensions large enough to fit every graphic without clipping.
     */
    private function buildRenderDocx(string $inputDocx, string $renderDocx, DOMDocument $origDocDom, array $items): void
    {
        $this->filesystem->copy($inputDocx, $renderDocx, true);

        $tempDom = new DOMDocument('1.0', 'UTF-8');
        $tempDom->preserveWhiteSpace = true;
        $tempDom->loadXML($origDocDom->saveXML());

        $tempXpath = $this->createXPath($tempDom);
        $tempBody = $tempXpath->query('/w:document/w:body')->item(0);
        if (! $tempBody instanceof DOMElement) {
            throw new RuntimeException('DOCX document.xml has no w:body');
        }

        // Clear existing body content
        while ($tempBody->firstChild) {
            $tempBody->removeChild($tempBody->firstChild);
        }

        $maxCx = 0;
        $maxCy = 0;

        foreach ($items as $idx => $item) {
            $cx = (int) ($item['cx'] ?: self::DEFAULT_EXTENT_CX);
            $cy = (int) ($item['cy'] ?: self::DEFAULT_EXTENT_CY);
            if ($cx > $maxCx) {
                $maxCx = $cx;
            }
            if ($cy > $maxCy) {
                $maxCy = $cy;
            }

            $p = $tempDom->createElementNS(self::NS_W, 'w:p');
            if ($idx > 0) {
                $pPr = $tempDom->createElementNS(self::NS_W, 'w:pPr');
                $pPr->appendChild($tempDom->createElementNS(self::NS_W, 'w:pageBreakBefore'));
                $p->appendChild($pPr);
            }

            $r = $tempDom->createElementNS(self::NS_W, 'w:r');
            /** @var DOMElement $imported */
            $imported = $tempDom->importNode($item['node'], true);
            $this->convertAnchorsToInline($tempDom, $imported);
            $r->appendChild($imported);
            $p->appendChild($r);
            $tempBody->appendChild($p);
        }

        // Compute generous page size (twips = EMUs / 635) with 0.5" (720 twips) margins and NO headers/footers
        $marginTwips = 720;
        $neededWidth = (int) ceil($maxCx / 635) + ($marginTwips * 2) + 720;
        $neededHeight = (int) ceil($maxCy / 635) + ($marginTwips * 2) + 720;

        $pageWidth = min(28800, max(11906, $neededWidth));
        $pageHeight = min(28800, max(16838, $neededHeight));

        // If the largest graphic is clearly landscape, use landscape proportions
        if ($maxCx > $maxCy && $pageWidth < $pageHeight && $neededWidth > 11906) {
            $pageWidth = min(28800, max(16838, $neededWidth));
            $pageHeight = min(28800, max(11906, $neededHeight));
        }

        $sectPr = $tempDom->createElementNS(self::NS_W, 'w:sectPr');
        $pgSz = $tempDom->createElementNS(self::NS_W, 'w:pgSz');
        $pgSz->setAttributeNS(self::NS_W, 'w:w', (string) $pageWidth);
        $pgSz->setAttributeNS(self::NS_W, 'w:h', (string) $pageHeight);
        if ($pageWidth > $pageHeight) {
            $pgSz->setAttributeNS(self::NS_W, 'w:orient', 'landscape');
        }
        $sectPr->appendChild($pgSz);

        $pgMar = $tempDom->createElementNS(self::NS_W, 'w:pgMar');
        $pgMar->setAttributeNS(self::NS_W, 'w:top', (string) $marginTwips);
        $pgMar->setAttributeNS(self::NS_W, 'w:right', (string) $marginTwips);
        $pgMar->setAttributeNS(self::NS_W, 'w:bottom', (string) $marginTwips);
        $pgMar->setAttributeNS(self::NS_W, 'w:left', (string) $marginTwips);
        $pgMar->setAttributeNS(self::NS_W, 'w:header', '0');
        $pgMar->setAttributeNS(self::NS_W, 'w:footer', '0');
        $pgMar->setAttributeNS(self::NS_W, 'w:gutter', '0');
        $sectPr->appendChild($pgMar);

        $tempBody->appendChild($sectPr);

        $zip = new ZipArchive();
        if ($zip->open($renderDocx) !== true) {
            throw new RuntimeException('Unable to open temporary render DOCX: ' . $renderDocx);
        }
        $zip->addFromString('word/document.xml', $tempDom->saveXML());
        $zip->close();
    }

    /**
     * Converts any floating <wp:anchor> inside a cloned graphic into <wp:inline> so LibreOffice
     * renders it cleanly inside the page flow without clipping or negative offset drift.
     */
    private function convertAnchorsToInline(DOMDocument $dom, DOMElement $root): void
    {
        $xpath = $this->createXPath($dom);
        $anchors = [];
        foreach ($xpath->query('.//wp:anchor', $root) as $anchor) {
            if ($anchor instanceof DOMElement) {
                $anchors[] = $anchor;
            }
        }

        foreach ($anchors as $anchor) {
            $inline = $dom->createElementNS(self::NS_WP, 'wp:inline');
            $inline->setAttribute('distT', '0');
            $inline->setAttribute('distB', '0');
            $inline->setAttribute('distL', '0');
            $inline->setAttribute('distR', '0');

            // Strictly preserve OOXML wp:inline child sequence
            $orderedLocalNames = ['extent', 'effectExtent', 'docPr', 'cNvGraphicFramePr', 'graphic'];
            foreach ($orderedLocalNames as $targetLocal) {
                foreach ($anchor->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === $targetLocal) {
                        $inline->appendChild($child->cloneNode(true));
                        break;
                    }
                }
            }

            if ($anchor->parentNode) {
                $anchor->parentNode->replaceChild($inline, $anchor);
            }
        }
    }

    /**
     * Trims surrounding white margins from a rendered PNG using PHP GD (coarse-then-fine scan).
     *
     * @return array{width:int,height:int}|null Cropped image dimensions, or null if blank/unreadable
     */
    private function cropWhiteMargins(string $inputPng, string $outputPng): ?array
    {
        if (! function_exists('imagecreatefrompng')) {
            $this->filesystem->copy($inputPng, $outputPng, true);
            $info = @getimagesize($outputPng);
            return $info ? ['width' => (int) $info[0], 'height' => (int) $info[1]] : null;
        }

        $img = @imagecreatefrompng($inputPng);
        if ($img === false) {
            return null;
        }

        $width = imagesx($img);
        $height = imagesy($img);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($img);
            return null;
        }

        $isContentPixel = static function ($gd, int $x, int $y): bool {
            $rgba = imagecolorat($gd, $x, $y);
            $alpha = ($rgba & 0x7F000000) >> 24;
            if ($alpha >= 120) {
                return false;
            }
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            return ($r < 248 || $g < 248 || $b < 248);
        };

        // Coarse pass (stride = 4) for fast bounding-box detection on 300 DPI pages
        $step = 4;
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $height; $y += $step) {
            for ($x = 0; $x < $width; $x += $step) {
                if ($isContentPixel($img, $x, $y)) {
                    if ($x < $minX) $minX = $x;
                    if ($x > $maxX) $maxX = $x;
                    if ($y < $minY) $minY = $y;
                    if ($y > $maxY) $maxY = $y;
                }
            }
        }

        if ($maxX < 0 || $maxY < 0) {
            // Fallback: finer scan (stride = 1) in case only very thin 1px lines existed
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    if ($isContentPixel($img, $x, $y)) {
                        if ($x < $minX) $minX = $x;
                        if ($x > $maxX) $maxX = $x;
                        if ($y < $minY) $minY = $y;
                        if ($y > $maxY) $maxY = $y;
                    }
                }
            }
        }

        if ($maxX < 0 || $maxY < 0) {
            imagedestroy($img);
            return null;
        }

        // Refine edges by checking up to $step pixels outside coarse bounds
        $refineTop = max(0, $minY - $step);
        for ($y = $refineTop; $y < $minY; $y++) {
            for ($x = max(0, $minX - $step); $x <= min($width - 1, $maxX + $step); $x++) {
                if ($isContentPixel($img, $x, $y)) {
                    $minY = $y;
                    break 2;
                }
            }
        }

        $refineBottom = min($height - 1, $maxY + $step);
        for ($y = $refineBottom; $y > $maxY; $y--) {
            for ($x = max(0, $minX - $step); $x <= min($width - 1, $maxX + $step); $x++) {
                if ($isContentPixel($img, $x, $y)) {
                    $maxY = $y;
                    break 2;
                }
            }
        }

        $refineLeft = max(0, $minX - $step);
        for ($x = $refineLeft; $x < $minX; $x++) {
            for ($y = $minY; $y <= $maxY; $y++) {
                if ($isContentPixel($img, $x, $y)) {
                    $minX = $x;
                    break 2;
                }
            }
        }

        $refineRight = min($width - 1, $maxX + $step);
        for ($x = $refineRight; $x > $maxX; $x--) {
            for ($y = $minY; $y <= $maxY; $y++) {
                if ($isContentPixel($img, $x, $y)) {
                    $maxX = $x;
                    break 2;
                }
            }
        }

        $pad = self::CROP_PADDING_PX;
        $cropX = max(0, $minX - $pad);
        $cropY = max(0, $minY - $pad);
        $cropRight = min($width - 1, $maxX + $pad);
        $cropBottom = min($height - 1, $maxY + $pad);
        $cropW = ($cropRight - $cropX) + 1;
        $cropH = ($cropBottom - $cropY) + 1;

        $cropped = imagecreatetruecolor($cropW, $cropH);
        $white = imagecolorallocate($cropped, 255, 255, 255);
        imagefill($cropped, 0, 0, $white);
        imagecopy($cropped, $img, 0, 0, $cropX, $cropY, $cropW, $cropH);
        imagepng($cropped, $outputPng, 6);

        imagedestroy($cropped);
        imagedestroy($img);

        return ['width' => $cropW, 'height' => $cropH];
    }

    /**
     * Builds a standard OOXML inline picture <w:drawing> referencing $relId via <a:blip r:embed="..."/>.
     */
    private function createPictureDrawingNode(
        DOMDocument $dom,
        string $relId,
        int $docPrId,
        string $name,
        int $cx,
        int $cy
    ): DOMElement {
        $drawing = $dom->createElementNS(self::NS_W, 'w:drawing');
        $inline = $dom->createElementNS(self::NS_WP, 'wp:inline');
        $inline->setAttribute('distT', '0');
        $inline->setAttribute('distB', '0');
        $inline->setAttribute('distL', '0');
        $inline->setAttribute('distR', '0');
        $drawing->appendChild($inline);

        $extent = $dom->createElementNS(self::NS_WP, 'wp:extent');
        $extent->setAttribute('cx', (string) $cx);
        $extent->setAttribute('cy', (string) $cy);
        $inline->appendChild($extent);

        $effectExtent = $dom->createElementNS(self::NS_WP, 'wp:effectExtent');
        $effectExtent->setAttribute('l', '0');
        $effectExtent->setAttribute('t', '0');
        $effectExtent->setAttribute('r', '0');
        $effectExtent->setAttribute('b', '0');
        $inline->appendChild($effectExtent);

        $docPr = $dom->createElementNS(self::NS_WP, 'wp:docPr');
        $docPr->setAttribute('id', (string) $docPrId);
        $docPr->setAttribute('name', $name);
        $inline->appendChild($docPr);

        $cNvGraphicFramePr = $dom->createElementNS(self::NS_WP, 'wp:cNvGraphicFramePr');
        $frameLocks = $dom->createElementNS(self::NS_A, 'a:graphicFrameLocks');
        $frameLocks->setAttribute('noChangeAspect', '1');
        $cNvGraphicFramePr->appendChild($frameLocks);
        $inline->appendChild($cNvGraphicFramePr);

        $graphic = $dom->createElementNS(self::NS_A, 'a:graphic');
        $inline->appendChild($graphic);

        $graphicData = $dom->createElementNS(self::NS_A, 'a:graphicData');
        $graphicData->setAttribute('uri', self::NS_PIC);
        $graphic->appendChild($graphicData);

        $pic = $dom->createElementNS(self::NS_PIC, 'pic:pic');
        $graphicData->appendChild($pic);

        $nvPicPr = $dom->createElementNS(self::NS_PIC, 'pic:nvPicPr');
        $cNvPr = $dom->createElementNS(self::NS_PIC, 'pic:cNvPr');
        $cNvPr->setAttribute('id', (string) $docPrId);
        $cNvPr->setAttribute('name', $name);
        $nvPicPr->appendChild($cNvPr);
        $cNvPicPr = $dom->createElementNS(self::NS_PIC, 'pic:cNvPicPr');
        $nvPicPr->appendChild($cNvPicPr);
        $pic->appendChild($nvPicPr);

        $blipFill = $dom->createElementNS(self::NS_PIC, 'pic:blipFill');
        $blip = $dom->createElementNS(self::NS_A, 'a:blip');
        $blip->setAttributeNS(self::NS_R, 'r:embed', $relId);
        $blipFill->appendChild($blip);
        $stretch = $dom->createElementNS(self::NS_A, 'a:stretch');
        $stretch->appendChild($dom->createElementNS(self::NS_A, 'a:fillRect'));
        $blipFill->appendChild($stretch);
        $pic->appendChild($blipFill);

        $spPr = $dom->createElementNS(self::NS_PIC, 'pic:spPr');
        $xfrm = $dom->createElementNS(self::NS_A, 'a:xfrm');
        $off = $dom->createElementNS(self::NS_A, 'a:off');
        $off->setAttribute('x', '0');
        $off->setAttribute('y', '0');
        $xfrm->appendChild($off);
        $ext = $dom->createElementNS(self::NS_A, 'a:ext');
        $ext->setAttribute('cx', (string) $cx);
        $ext->setAttribute('cy', (string) $cy);
        $xfrm->appendChild($ext);
        $spPr->appendChild($xfrm);
        $prstGeom = $dom->createElementNS(self::NS_A, 'a:prstGeom');
        $prstGeom->setAttribute('prst', 'rect');
        $prstGeom->appendChild($dom->createElementNS(self::NS_A, 'a:avLst'));
        $spPr->appendChild($prstGeom);
        $pic->appendChild($spPr);

        return $drawing;
    }

    private function createXPath(DOMDocument $dom): DOMXPath
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS_W);
        $xpath->registerNamespace('wp', self::NS_WP);
        $xpath->registerNamespace('a', self::NS_A);
        $xpath->registerNamespace('pic', self::NS_PIC);
        $xpath->registerNamespace('r', self::NS_R);
        $xpath->registerNamespace('c', self::NS_C);
        $xpath->registerNamespace('cx', self::NS_CX);
        $xpath->registerNamespace('dgm', self::NS_DGM);
        $xpath->registerNamespace('mc', self::NS_MC);
        $xpath->registerNamespace('wpc', self::NS_WPC);
        $xpath->registerNamespace('wpg', self::NS_WPG);
        $xpath->registerNamespace('wps', self::NS_WPS);
        $xpath->registerNamespace('v', self::NS_V);
        return $xpath;
    }

    /**
     * @return array<string, string> relId => Target
     */
    private function parseRelationships(DOMDocument $relsDom): array
    {
        $map = [];
        foreach ($relsDom->getElementsByTagName('Relationship') as $rel) {
            if ($rel instanceof DOMElement) {
                $id = $rel->getAttribute('Id');
                $target = $rel->getAttribute('Target');
                if ($id !== '') {
                    $map[$id] = $target;
                }
            }
        }
        return $map;
    }

    private function isEmfOrWmfTarget(string $target): bool
    {
        $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
        return in_array($ext, ['emf', 'wmf'], true);
    }

    /**
     * @return array{cx:int,cy:int}
     */
    private function extractExtent(DOMElement $node, DOMXPath $xpath): array
    {
        $extent = $xpath->query('.//wp:extent', $node)->item(0);
        if ($extent instanceof DOMElement) {
            $cx = (int) $extent->getAttribute('cx');
            $cy = (int) $extent->getAttribute('cy');
            if ($cx > 0 && $cy > 0) {
                return ['cx' => $cx, 'cy' => $cy];
            }
        }

        // Try VML style="width:400pt;height:250pt"
        $vmlNode = $xpath->query('.//v:group[@style] | .//v:shape[@style]', $node)->item(0);
        if ($vmlNode instanceof DOMElement) {
            $style = $vmlNode->getAttribute('style');
            $cx = $this->parseCssLengthToEmu($style, 'width');
            $cy = $this->parseCssLengthToEmu($style, 'height');
            if ($cx > 0 && $cy > 0) {
                return ['cx' => $cx, 'cy' => $cy];
            }
        }

        return ['cx' => self::DEFAULT_EXTENT_CX, 'cy' => self::DEFAULT_EXTENT_CY];
    }

    private function parseCssLengthToEmu(string $style, string $prop): int
    {
        if (! preg_match('/\b' . preg_quote($prop, '/') . '\s*:\s*([0-9.]+)\s*(pt|in|cm|mm|px)?/i', $style, $m)) {
            return 0;
        }
        $val = (float) $m[1];
        $unit = strtolower($m[2] ?? 'pt');
        switch ($unit) {
            case 'in':
                return (int) round($val * 914400);
            case 'cm':
                return (int) round($val * 360000);
            case 'mm':
                return (int) round($val * 36000);
            case 'px':
                return (int) round($val * 9525);
            case 'pt':
            default:
                return (int) round($val * 12700);
        }
    }

    private function extractGraphicName(DOMElement $node, DOMXPath $xpath): string
    {
        $docPr = $xpath->query('.//wp:docPr[@name]', $node)->item(0);
        if ($docPr instanceof DOMElement) {
            return trim($docPr->getAttribute('name'));
        }
        return '';
    }

    /**
     * @return array{cx:int,cy:int}
     */
    private function computeTargetExtent(int $origCx, int $origCy, int $imgW, int $imgH): array
    {
        $cx = $origCx > 0 ? $origCx : self::DEFAULT_EXTENT_CX;
        if ($imgW > 0 && $imgH > 0) {
            $cy = (int) round($cx * ($imgH / $imgW));
            return ['cx' => $cx, 'cy' => max(91440, $cy)];
        }
        return ['cx' => $cx, 'cy' => $origCy > 0 ? $origCy : self::DEFAULT_EXTENT_CY];
    }

    private function findNextRelNumber(array $relsMap): int
    {
        $max = 100;
        foreach (array_keys($relsMap) as $id) {
            if (preg_match('/(\d+)$/', $id, $m)) {
                $num = (int) $m[1];
                if ($num >= $max) {
                    $max = $num + 1;
                }
            }
        }
        return $max;
    }

    private function findNextDocPrId(DOMXPath $xpath): int
    {
        $max = 1000;
        foreach ($xpath->query('//wp:docPr[@id]') as $el) {
            if ($el instanceof DOMElement) {
                $id = (int) $el->getAttribute('id');
                if ($id >= $max) {
                    $max = $id + 1;
                }
            }
        }
        return $max;
    }

    private function updateRelationshipTarget(DOMDocument $relsDom, string $relId, string $newTarget): void
    {
        foreach ($relsDom->getElementsByTagName('Relationship') as $rel) {
            if ($rel instanceof DOMElement && $rel->getAttribute('Id') === $relId) {
                $rel->setAttribute('Target', $newTarget);
                return;
            }
        }
    }

    private function appendImageRelationship(DOMDocument $relsDom, string $relId, string $target): void
    {
        $root = $relsDom->documentElement;
        if (! $root) {
            return;
        }
        $rel = $relsDom->createElementNS(self::NS_RELS, 'Relationship');
        $rel->setAttribute('Id', $relId);
        $rel->setAttribute('Type', self::IMAGE_REL_TYPE);
        $rel->setAttribute('Target', $target);
        $root->appendChild($rel);
    }

    private function ensurePngContentType(string $contentTypesXml): string
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;
        if (! @$dom->loadXML($contentTypesXml) || ! $dom->documentElement) {
            return $contentTypesXml;
        }

        foreach ($dom->getElementsByTagName('Default') as $def) {
            if ($def instanceof DOMElement && strtolower($def->getAttribute('Extension')) === 'png') {
                return $contentTypesXml;
            }
        }

        $pngDef = $dom->createElementNS(self::NS_CT, 'Default');
        $pngDef->setAttribute('Extension', 'png');
        $pngDef->setAttribute('ContentType', 'image/png');
        $dom->documentElement->appendChild($pngDef);

        return $dom->saveXML();
    }
}
