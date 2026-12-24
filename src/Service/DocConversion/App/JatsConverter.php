<?php

namespace App\Service\DocConversion\App;

use App\Service\Automark\App\Automark;
use App\Service\Automark\App\CslGenerator;
use App\Service\DocConversion\Dom\DocConversionHandler;
use App\Service\DocConversion\Dom\DocxToJats;
use App\Service\DocConversion\Dom\JatsXmlPatchApplier;
use Psr\Log\LoggerInterface;

final class JatsConverter
{
    private JatsConverterOptions $options;
    private DocConversionHandler $conversionHandler;
    private Automark $automark;
    private CslGenerator $cslGenerator;
    private DocxConverter $docxConverter;
    private PdfConverter $pdfConverter;
    private FileWriter $fileWriter;
    private LoggerInterface $logger;
    private ?DocxGraphicsRasterizer $graphicsRasterizer;
    private ?JatsXmlPatchApplier $xmlPatchApplier;

    public function __construct(
        JatsConverterOptions $options,
        DocConversionHandler $conversionHandler,
        Automark $automark,
        CslGenerator $cslGenerator,
        DocxConverter $docxConverter,
        PdfConverter $pdfConverter,
        FileWriter $fileWriter,
        LoggerInterface $logger,
        ?DocxGraphicsRasterizer $graphicsRasterizer = null,
        ?JatsXmlPatchApplier $xmlPatchApplier = null
    ){
        $this->options = $options;
        $this->conversionHandler = $conversionHandler;
        $this->automark = $automark;
        $this->cslGenerator = $cslGenerator;
        $this->docxConverter = $docxConverter;
        $this->pdfConverter = $pdfConverter;
        $this->fileWriter = $fileWriter;
        $this->logger = $logger;
        $this->graphicsRasterizer = $graphicsRasterizer;
        $this->xmlPatchApplier = $xmlPatchApplier;
    }

    /**
     * Converts input file to jats.
     * The file and all it's assets will be created in the same directory as the output.
     * 
     * @param string $input docx file
     * @param string $output
     * @param JatsConverterOptions $options
     *
     * @return bool true if success
     *
     * @throws FileNotFoundException
     * @throws InvalidArgumentException
     */
    public function __invoke(
        string $input,
        string $output,
        bool $overwrite = false
    ): bool {
        $inputOrg = $input;
        $outpathinfo = pathinfo($output);
        /** @var string destination filename */
        $filename = $outpathinfo['filename'];
        /** @var string destination directory */
        $outputdir = $outpathinfo['dirname'].DIRECTORY_SEPARATOR;

        return $this->conversionHandler->convert($input, $output, $overwrite, function($input, $output) use ($filename, $outputdir): bool {
            // STEP 0: rasterize embedded graphics/WordArt/EMF/WMF on original DOCX before normalize
            // so LibreOffice renders Word's original charts/canvases/themes faithfully
            $rasterizedBeforeNormalize = false;
            if ($this->options->rasterizeGraphics && $this->graphicsRasterizer && $this->isDocxZip($input)) {
                $rasterizedFile = $this->conversionHandler->newTmpFile($outputdir.$filename.'_rasterized.docx');
                if (($this->graphicsRasterizer)($input, $rasterizedFile)) {
                    $this->logger->debug('Intermediate rasterized DOCX file: '.$rasterizedFile);
                    $input = $rasterizedFile;
                }
                $rasterizedBeforeNormalize = true;
            }

            // STEP 1: normalize document, it will change input
            if ($this->options->normalize) {
                $normalizedFile = $this->conversionHandler->newTmpFile($outputdir.$filename.'_normalized.docx');
                $this->logger->debug('Intermediate normalized DOCX file: '.$normalizedFile);
                if (! ($this->docxConverter)($input, $normalizedFile, true)) {
                    return false;
                }
                $input = $normalizedFile;
            }

            // If input was non-DOCX (e.g. .doc/.odt) and normalized into DOCX, rasterize now
            if ($this->options->rasterizeGraphics && $this->graphicsRasterizer && ! $rasterizedBeforeNormalize && $this->isDocxZip($input)) {
                $rasterizedFile = $this->conversionHandler->newTmpFile($outputdir.$filename.'_rasterized.docx');
                if (($this->graphicsRasterizer)($input, $rasterizedFile)) {
                    $this->logger->debug('Intermediate rasterized DOCX file (post-normalize): '.$rasterizedFile);
                    $input = $rasterizedFile;
                }
            }

            // STEP 2: docToJats
            $this->logger->debug('Converting to xml from: '.$input);
            $docxToJats = new DocxToJats($input);

            // STEP 3: extract CSL or use the one loaded in automark options
            // REVIEW if we don't want the csl to be saved with extra information, we need to clone it before automark
            $csl = null;
            if ($this->options->citationStyle) {
                // The CSL is in a JSON file
                if (isset($this->options->csl)) {
                    $csl = $this->options->csl;
                } else {
                    $csl = ($this->cslGenerator)($docxToJats->jatsDom);
                }

                // Falllback: Convert and extract bibliography from an intermediate PDF file
                if (empty($csl)) {
                    // REVIEW if conversion to pdf fails should throw ??
                    $pdfFile = $this->conversionHandler->newTmpFile($outputdir.$filename.'_csl.pdf');
                    if (($this->pdfConverter)($input, $pdfFile, true)) {
                        $csl = ($this->cslGenerator)($pdfFile);
                    }
                }

                if (empty($csl)) {
                    $this->logger->warning('CSL is empty');
                }
            }

            // STEP 4: automark
            $this->logger->debug('Calling automark...');
            $generateBibliography = ! empty($this->options->citationStyle) && ! empty($csl);

            ($this->automark)(
                $docxToJats->jatsDom,
                $this->options->citationStyle,
                $csl,
                $generateBibliography,
                $this->options->generateScieloMixedCitations && $generateBibliography,
                $generateBibliography,
                $this->options->setFiguresTitles,
                $this->options->setTablesTitles,
                $this->options->replaceTitlesWithReferences,
                $this->options->generateScieloMixedCitations,
                $this->options->ungroupTablesIds
            );

            // STEP 5: replace/set front
            if ($this->options->front) {
                $this->logger->debug('Replacing <front>');
                $docxToJats->setFront($this->options->front);
            }
            
            // STEP 6: remove sections
            if (! empty($this->options->removeSectionsIds)) {
                $this->logger->debug('Removing <section>: "'.implode('", "', $this->options->removeSectionsIds).'"');
                $docxToJats->removeSectionsById(...$this->options->removeSectionsIds);
            }

            // STEP 7: move appendix sections into <back><app-group>
            if (! empty($this->options->appendixSectionsIds)) {
                $this->logger->debug('Moving sections to <back><app-group>: "'.implode('", "', $this->options->appendixSectionsIds).'"');
                $docxToJats->moveSectionsToAppendices(
                    $this->options->appendixSectionsIds,
                    $this->options->generateScieloMixedCitations
                );
            }

            // STEP 8: replay structured XML patches from editor catalog
            $xmlPatchesReport = null;
            if (! empty($this->options->xmlPatches)) {
                $this->logger->debug('Applying '.count($this->options->xmlPatches).' XML patches...');
                $applier = $this->xmlPatchApplier ?? new JatsXmlPatchApplier();
                $xmlPatchesReport = $applier->apply($docxToJats->jatsDom, $this->options->xmlPatches);
                if ($xmlPatchesReport['invalid'] > 0) {
                    $this->logger->warning('XML patch replay finished with invalid patches', [
                        'applied' => $xmlPatchesReport['applied'],
                        'invalid' => $xmlPatchesReport['invalid'],
                    ]);
                }
            }

            // Prepare files, the xml name depends if it will be archived or not
            $files = [];
            $files[$this->options->archive ? $filename.'.xml' : pathinfo($output)['basename']] = $docxToJats->getContents();
            $files = array_merge($files, $docxToJats->getMediaFiles());

            if ($csl) {
                $files[$filename.'.json'] = json_encode($csl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            }
            if ($xmlPatchesReport !== null) {
                $files['xml_patches_report.json'] = json_encode($xmlPatchesReport, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            }

            // Write to fs or archive
            if ($this->options->archive) {
                $this->fileWriter->archive($output, $files);
            } else {
                $this->fileWriter->write($outputdir, $files);
            }

            return true;
        });
    }

    private function isDocxZip(string $filePath): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return false;
        }
        $hasDocXml = ($zip->locateName('word/document.xml') !== false);
        $zip->close();
        return $hasDocXml;
    }
}
