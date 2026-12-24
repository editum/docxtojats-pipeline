<?php

namespace App\Tests\Jats;

use App\Service\DocConversion\App\DocxGraphicsRasterizer;
use App\Service\DocConversion\Dom\ExternalCommand\LibreOfficeInterface;
use App\Service\DocConversion\Dom\ExternalCommand\PdfToPngInterface;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ZipArchive;

class DocxGraphicsRasterizerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('raster_unit_', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testSkipsDocxWithOnlyStandardPngAndPlainTextbox(): void
    {
        $inputDocx = $this->tmpDir . '/normal.docx';
        $outputDocx = $this->tmpDir . '/out.docx';

        $docXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
            xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
            xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"
            xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
            xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">
  <w:body>
    <w:p>
      <w:r>
        <w:drawing>
          <wp:inline>
            <wp:extent cx="1000000" cy="1000000"/>
            <wp:docPr id="1" name="Picture 1"/>
            <a:graphic>
              <a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">
                <pic:pic>
                  <pic:blipFill><a:blip r:embed="rId1"/></pic:blipFill>
                </pic:pic>
              </a:graphicData>
            </a:graphic>
          </wp:inline>
        </w:drawing>
      </w:r>
    </w:p>
    <w:p>
      <w:r>
        <w:drawing>
          <wp:inline>
            <wp:extent cx="1000000" cy="500000"/>
            <wp:docPr id="2" name="Plain Textbox"/>
            <a:graphic>
              <a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">
                <wps:wsp>
                  <wps:spPr><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></wps:spPr>
                  <wps:txbx><w:txbxContent><w:p><w:r><w:t>Caption text</w:t></w:r></w:p></w:txbxContent></wps:txbx>
                </wps:wsp>
              </a:graphicData>
            </a:graphic>
          </wp:inline>
        </w:drawing>
      </w:r>
    </w:p>
  </w:body>
</w:document>
XML;

        $relsXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/>
</Relationships>
XML;

        $this->createMinimalDocx($inputDocx, $docXml, $relsXml);

        $libreOffice = $this->createMock(LibreOfficeInterface::class);
        $libreOffice->expects($this->never())->method('__invoke');

        $pdfToPng = $this->createMock(PdfToPngInterface::class);
        $pdfToPng->expects($this->never())->method('__invoke');

        $rasterizer = new DocxGraphicsRasterizer($libreOffice, $pdfToPng, new NullLogger());
        $this->assertFalse($rasterizer($inputDocx, $outputDocx));
        $this->assertFileDoesNotExist($outputDocx);
    }

    public function testRasterizesChartCanvasWordArtAndEmfInSingleBatchAndCropsMargins(): void
    {
        $inputDocx = $this->tmpDir . '/mixed.docx';
        $outputDocx = $this->tmpDir . '/mixed_out.docx';

        $docXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
            xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"
            xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"
            xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
            xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"
            xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"
            xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas"
            xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">
  <w:body>
    <w:p>
      <w:r>
        <w:drawing>
          <wp:inline>
            <wp:extent cx="4572000" cy="2743200"/>
            <wp:docPr id="10" name="Chart 1"/>
            <a:graphic>
              <a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">
                <c:chart r:id="rIdChart1"/>
              </a:graphicData>
            </a:graphic>
          </wp:inline>
        </w:drawing>
      </w:r>
    </w:p>
    <w:p>
      <w:r>
        <mc:AlternateContent>
          <mc:Choice Requires="wpc">
            <w:drawing>
              <wp:inline>
                <wp:extent cx="6000000" cy="2500000"/>
                <wp:docPr id="11" name="Canvas 1"/>
                <a:graphic>
                  <a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas">
                    <wpc:wpc>
                      <wps:wsp><wps:txbx><w:txbxContent><w:p><w:r><w:t>Node A</w:t></w:r></w:p></w:txbxContent></wps:txbx></wps:wsp>
                    </wpc:wpc>
                  </a:graphicData>
                </a:graphic>
              </wp:inline>
            </w:drawing>
          </mc:Choice>
        </mc:AlternateContent>
      </w:r>
    </w:p>
    <w:p>
      <w:r>
        <w:drawing>
          <wp:anchor>
            <wp:extent cx="3000000" cy="1000000"/>
            <wp:docPr id="12" name="WordArt 1"/>
            <a:graphic>
              <a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape">
                <wps:wsp>
                  <wps:bodyPr><a:prstTxWarp prst="textArchUp"/></wps:bodyPr>
                  <wps:txbx><w:txbxContent><w:p><w:r><w:t>Styled Title</w:t></w:r></w:p></w:txbxContent></wps:txbx>
                </wps:wsp>
              </a:graphicData>
            </a:graphic>
          </wp:anchor>
        </w:drawing>
      </w:r>
    </w:p>
    <w:p>
      <w:r>
        <w:drawing>
          <wp:inline>
            <wp:extent cx="2000000" cy="1500000"/>
            <wp:docPr id="13" name="EMF Picture"/>
            <a:graphic>
              <a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">
                <pic:pic>
                  <pic:blipFill><a:blip r:embed="rIdEmf1"/></pic:blipFill>
                </pic:pic>
              </a:graphicData>
            </a:graphic>
          </wp:inline>
        </w:drawing>
      </w:r>
    </w:p>
  </w:body>
</w:document>
XML;

        $relsXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rIdChart1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="charts/chart1.xml"/>
  <Relationship Id="rIdEmf1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.emf"/>
</Relationships>
XML;

        $this->createMinimalDocx($inputDocx, $docXml, $relsXml, false);

        $capturedRenderDocxXml = null;
        $libreOffice = $this->createMock(LibreOfficeInterface::class);
        $libreOffice->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (string $in, string $out, string $to) use (&$capturedRenderDocxXml): bool {
                $this->assertSame('pdf', $to);
                $z = new ZipArchive();
                $z->open($in);
                $capturedRenderDocxXml = $z->getFromName('word/document.xml');
                $z->close();
                file_put_contents($out, '%PDF-1.4 fake');
                return true;
            });

        $pdfToPng = $this->createMock(PdfToPngInterface::class);
        $pdfToPng->expects($this->once())
            ->method('__invoke')
            ->willReturnCallback(function (string $pdf, string $dir, int $dpi): array {
                $this->assertSame(300, $dpi);
                $paths = [];
                for ($i = 1; $i <= 4; $i++) {
                    $p = $dir . '/page-' . $i . '.png';
                    $img = imagecreatetruecolor(400, 300);
                    $white = imagecolorallocate($img, 255, 255, 255);
                    $blue = imagecolorallocate($img, 30, 90, 180);
                    imagefill($img, 0, 0, $white);
                    imagefilledrectangle($img, 100, 80, 299, 179, $blue); // 200x100 content box
                    imagepng($img, $p);
                    imagedestroy($img);
                    $paths[] = $p;
                }
                return $paths;
            });

        $rasterizer = new DocxGraphicsRasterizer($libreOffice, $pdfToPng, new NullLogger());
        $this->assertTrue($rasterizer($inputDocx, $outputDocx));
        $this->assertFileExists($outputDocx);

        // Verify temporary render DOCX isolated 4 items and converted wp:anchor -> wp:inline
        $this->assertIsString($capturedRenderDocxXml);
        $this->assertStringNotContainsString('wp:anchor', $capturedRenderDocxXml);
        $this->assertSame(3, substr_count($capturedRenderDocxXml, 'pageBreakBefore'));

        // Inspect output DOCX
        $outZip = new ZipArchive();
        $this->assertTrue($outZip->open($outputDocx));
        $outDocXml = $outZip->getFromName('word/document.xml');
        $outRelsXml = $outZip->getFromName('word/_rels/document.xml.rels');
        $outContentTypes = $outZip->getFromName('[Content_Types].xml');

        // Verify all 4 PNGs exist and were cropped from 400x300 down to ~232x132 (200x100 + 16px padding on each side)
        for ($i = 1; $i <= 4; $i++) {
            $pngBytes = $outZip->getFromName("word/media/rasterized_graphic_{$i}.png");
            $this->assertNotFalse($pngBytes, "Missing rasterized_graphic_{$i}.png");
            $info = getimagesizefromstring($pngBytes);
            $this->assertNotFalse($info);
            $this->assertSame(232, $info[0]);
            $this->assertSame(132, $info[1]);
        }
        $outZip->close();

        // Verify chart, canvas, and WordArt nodes were replaced by <a:blip> pictures
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($outDocXml));
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xp->registerNamespace('c', 'http://schemas.openxmlformats.org/drawingml/2006/chart');
        $xp->registerNamespace('wpc', 'http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas');
        $xp->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');

        $this->assertSame(0, $xp->query('//c:chart')->length);
        $this->assertSame(0, $xp->query('//wpc:wpc')->length);
        $this->assertSame(0, $xp->query('//mc:AlternateContent')->length);
        $this->assertSame(4, $xp->query('//a:blip')->length);

        // Verify EMF relationship target was rewritten to PNG and Content_Types registers png
        $this->assertStringContainsString('Target="media/rasterized_graphic_4.png"', $outRelsXml);
        $this->assertStringNotContainsString('image1.emf', $outRelsXml);
        $this->assertStringContainsString('Extension="png"', $outContentTypes);
    }

    private function createMinimalDocx(string $path, string $docXml, string $relsXml, bool $includePngCt = true): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $ctPng = $includePngCt ? '<Default Extension="png" ContentType="image/png"/>' : '';
        $contentTypes = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  {$ctPng}
</Types>
XML;
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('word/document.xml', $docXml);
        $zip->addFromString('word/_rels/document.xml.rels', $relsXml);
        $zip->close();
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = array_diff(scandir($dir), ['.', '..']);
        foreach ($items as $item) {
            $full = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($full) ? $this->removeDir($full) : @unlink($full);
        }
        @rmdir($dir);
    }
}
