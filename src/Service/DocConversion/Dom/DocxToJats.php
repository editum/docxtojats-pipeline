<?php

namespace App\Service\DocConversion\Dom;

use docx2jats\DOCXArchive;
use docx2jats\jats\Document as JatsDom;
use DOMNode;
use DOMXPath;
use ZipArchive;

/**
 * doc2jats wrapper
 */
class DocxToJats
{
    private string $input;

    public DOCXArchive $docxArchive;
    public JatsDom $jatsDom;
    public DOMXPath $jatsXpath;

    public function __construct(string $input)
    {
        // Supress malformed xml errors
        libxml_use_internal_errors(true);

        $this->input = $input;

        $errorReporting = error_reporting(E_ALL & ~E_NOTICE & ~E_USER_NOTICE & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        try {
            $this->docxArchive = new DOCXArchive($input);
            $this->jatsDom = new JatsDom($this->docxArchive);
        } catch (\Throwable $th) {
            throw $th;
        } finally {
            error_reporting($errorReporting);
        }
        $this->jatsXpath = new DOMXPath($this->jatsDom);
    }

        /**
     * @param string $output the zip file name
     * @param array $extraFiles extra files to write in the archive [{'filename':'data'},...]
     */
    public function archive(string $output, array $extraFiles = []): void
    {
        $zip = new ZipArchive();
        if (! $zip->open($output, ZipArchive::CREATE)) {
            throw new \Exception("Couldn't create archive ".$output, 1);
        }
        // Write XML
        $zip->addFromString(pathinfo($output)['filename'].'.xml', $this->jatsDom->saveXML());
        // Write media files
        foreach ($this->docxArchive->getMediaFilesContent() as $mediaFile => $data) {
            $zip->addFromString(pathinfo($mediaFile)['basename'], $data);
        }
        // Write extra files
        foreach ($extraFiles as $filename => $data) {
            $zip->addFromString($filename, $data);
        }
        $zip->close();
    }

    public function getContents(): string
    {
        return $this->jatsDom->saveXML();
    }

    public function getMediaFiles(): array
    {
        $files = [];
        foreach ($this->docxArchive->getMediaFilesContent() as $mediaFile => $data) {
            $files[pathinfo($mediaFile)['basename']] = $data;
        }
        return $files;
    }

    public function getFiles(string $outputname)
    {
        if (! $outputname) {
            $outputname = pathinfo($this->input)['filename'];
        }
        //$errorReporting = error_reporting(E_ERROR | E_PARSE);
        $errorReporting = error_reporting(E_ALL & ~E_NOTICE & ~E_USER_NOTICE & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        try {
            $files = [
                $outputname.'.xml' => $this->jatsDom->saveXML(),
            ];
            foreach ($this->docxArchive->getMediaFilesContent() as $mediaFile => $data) {
                $files[pathinfo($mediaFile)['basename']] = $data;
            }
        } catch (\Throwable $th) {
            throw $th;
        } finally {
            error_reporting($errorReporting);
        }
        return $files;
    }

    public function removeSectionsById(string ...$ids): void
    {
        foreach ($ids as $id) {
            // REVIEW For this to work we need the dtd and the document validated...
            // if ($node = $this->jatsDom->getElementById($id)) {
            //     $node->parentNode->removeChild($node);
            // }
            $nodes = $this->jatsXpath->query("//sec[@id='$id']");
            foreach ($nodes as $node) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    /**
     * Moves selected top-level <body><sec> elements into <back><app-group><app>
     * after <ref-list>, compliant with JATS and SciELO Publishing Schema (SPS).
     *
     * @param string[] $ids Top-level section IDs to convert into appendices
     * @param bool $scieloMode Enforce SciELO PS requirements (mandatory <label> inside <app>)
     */
    public function moveSectionsToAppendices(array $ids, bool $scieloMode = false): void
    {
        $targetIds = array_values(array_unique(array_filter(array_map('trim', $ids), function ($id) {
            return $id !== '';
        })));
        if (empty($targetIds)) {
            return;
        }
        $targetSet = array_flip($targetIds);

        $articleEl = $this->jatsXpath->query('//article')->item(0);
        if (! $articleEl) {
            return;
        }

        // Collect matching top-level body sections in document order
        $sectionsToMove = [];
        $bodySecs = $this->jatsXpath->query('./body/sec[@id]', $articleEl);
        if ($bodySecs) {
            foreach ($bodySecs as $sec) {
                $secId = $sec->getAttribute('id');
                if (isset($targetSet[$secId])) {
                    $sectionsToMove[] = $sec;
                }
            }
        }

        if (empty($sectionsToMove)) {
            return;
        }

        // Ensure <back> exists at the end of <article>
        $backEl = $this->jatsXpath->query('./back', $articleEl)->item(0);
        if (! $backEl) {
            $backEl = $this->jatsDom->createElement('back');
            $articleEl->appendChild($backEl);
        }

        // Reuse existing <app-group> or append a new one at the end of <back> (after <ref-list>)
        $appGroupEl = $this->jatsXpath->query('./app-group', $backEl)->item(0);
        if (! $appGroupEl) {
            $appGroupEl = $this->jatsDom->createElement('app-group');
            $backEl->appendChild($appGroupEl);
        }

        // Collect existing IDs to avoid collisions when assigning app1, app2, ...
        $existingIds = [];
        $allIdNodes = $this->jatsXpath->query('//*[@id]');
        if ($allIdNodes) {
            foreach ($allIdNodes as $n) {
                $existingIds[$n->getAttribute('id')] = true;
            }
        }
        $nextAppNum = 1;

        $lang = strtolower((string) $articleEl->getAttribute('xml:lang'));
        $fallbackPrefix = 'Appendix';
        if (strpos($lang, 'es') === 0) {
            $fallbackPrefix = 'Apéndice';
        } elseif (strpos($lang, 'pt') === 0) {
            $fallbackPrefix = 'Apêndice';
        } elseif (strpos($lang, 'fr') === 0) {
            $fallbackPrefix = 'Annexe';
        }

        $idMap = [];
        foreach ($sectionsToMove as $sec) {
            $oldId = $sec->getAttribute('id');

            while (isset($existingIds['app'.$nextAppNum])) {
                $nextAppNum++;
            }
            $appId = 'app'.$nextAppNum;
            $existingIds[$appId] = true;
            $nextAppNum++;

            $appEl = $this->jatsDom->createElement('app');
            $appEl->setAttribute('id', $appId);

            // Process direct <title> into JATS / SciELO compliant <label> and/or <title>
            $titleNode = $this->jatsXpath->query('./title', $sec)->item(0);
            if ($titleNode) {
                $rawTitle = trim($titleNode->textContent);
                if (preg_match('/^(?i:ap[eéê]ndice|appendix|annexe|anexo)(?:\s+(?:[A-Z](?:\.\d+)*|\d+(?:\.\d+)*|[IVXLCDM]+))?(?=$|[\s.:–—-])/u', $rawTitle, $m)) {
                    $labelText = trim($m[0]);
                    $rest = trim(substr($rawTitle, strlen($m[0])));
                    $rest = ltrim($rest, " \t.:–—-");
                    $rest = trim($rest);

                    $labelEl = $this->jatsDom->createElement('label');
                    $labelEl->appendChild($this->jatsDom->createTextNode($labelText));
                    $appEl->appendChild($labelEl);

                    if ($rest !== '') {
                        $newTitleEl = $this->jatsDom->createElement('title');
                        $newTitleEl->appendChild($this->jatsDom->createTextNode($rest));
                        $appEl->appendChild($newTitleEl);
                    }
                } elseif ($scieloMode) {
                    // SciELO PS requires <label> inside every <app>
                    $labelEl = $this->jatsDom->createElement('label');
                    while ($titleNode->firstChild) {
                        $labelEl->appendChild($titleNode->firstChild);
                    }
                    $appEl->appendChild($labelEl);
                } else {
                    $appEl->appendChild($titleNode);
                }
            } elseif ($scieloMode) {
                $labelEl = $this->jatsDom->createElement('label');
                $labelEl->appendChild($this->jatsDom->createTextNode($fallbackPrefix.' '.($nextAppNum - 1)));
                $appEl->appendChild($labelEl);
            }

            // Move all remaining child nodes (<p>, <sec>, <table-wrap>, <fig>, <list>, etc.) into <app>
            $children = [];
            foreach ($sec->childNodes as $child) {
                if ($child !== $titleNode) {
                    $children[] = $child;
                }
            }
            foreach ($children as $child) {
                $appEl->appendChild($child);
            }

            $appGroupEl->appendChild($appEl);
            if ($sec->parentNode) {
                $sec->parentNode->removeChild($sec);
            }
            $idMap[$oldId] = $appId;
        }

        // Update any cross-references (<xref rid="secX">) pointing to moved sections
        foreach ($idMap as $oldId => $appId) {
            $xrefs = $this->jatsXpath->query("//xref[@rid='$oldId']");
            if ($xrefs) {
                foreach ($xrefs as $xref) {
                    $xref->setAttribute('rid', $appId);
                    $xref->setAttribute('ref-type', 'app');
                }
            }
        }
    }

    public function setFront(DOMNode $front): void
    {
        $newFront = $this->jatsDom->importNode($front, true);
        $oldFront = $this->jatsDom->getElementsByTagName('front')->item(0);
        $oldFront->parentNode->replaceChild($newFront, $oldFront);
    }
}
