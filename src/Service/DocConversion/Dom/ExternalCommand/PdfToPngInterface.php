<?php

namespace App\Service\DocConversion\Dom\ExternalCommand;

interface PdfToPngInterface
{
    /**
     * Converts each page of a PDF file into a PNG image in $outputDir.
     *
     * @param string $pdfPath Input PDF file path
     * @param string $outputDir Target directory where PNG files will be written
     * @param int $dpi Render resolution in dots per inch
     * @return string[] Ordered list of generated PNG file paths (page 1..N)
     *
     * @throws \InvalidArgumentException When input or output directory is invalid
     * @throws \RuntimeException When conversion fails
     */
    public function __invoke(string $pdfPath, string $outputDir, int $dpi = 300): array;
}
