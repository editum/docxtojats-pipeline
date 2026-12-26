<?php

namespace App\Tests\Jats;

use App\Service\DocConversion\App\DocxConverter;
use App\Service\DocConversion\Dom\DocConversionHandler;
use App\Service\DocConversion\Dom\DocxToJats;
use App\Service\DocConversion\Dom\ExternalCommand\LibreOfficeInterface;
use docx2jats\objectModel\SymbolFontMapper;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class SymbolConversionTest extends TestCase
{
    public function testSymbolFontMapperDecodesSymbolWingdingsAndUnicode(): void
    {
        $this->assertSame('Δ', SymbolFontMapper::decodeSym('Symbol', 'F044'));
        $this->assertSame('χ', SymbolFontMapper::decodeSym('Symbol', 'F063'));
        $this->assertSame('≥', SymbolFontMapper::decodeSym('Symbol', 'F0B3'));
        $this->assertSame('≤', SymbolFontMapper::decodeSym('Symbol', 'F0A3'));
        $this->assertSame('±', SymbolFontMapper::decodeSym('Symbol', 'F0B1'));
        $this->assertSame('α', SymbolFontMapper::decodeSym('Symbol', '0061'));
        $this->assertSame('ω', SymbolFontMapper::decodeSym('Symbol', 'F077'));
        $this->assertSame('✓', SymbolFontMapper::decodeSym('Wingdings', 'F0FC'));
        $this->assertSame('Δ', SymbolFontMapper::decodeSym('Times New Roman', '0394'));

        // Legacy Symbol font text runs (ASCII & PUA)
        $this->assertSame('Δχ', SymbolFontMapper::decodeText('Dc', 'Symbol'));
        $this->assertSame('Δχ≥', SymbolFontMapper::decodeText("\u{F044}\u{F063}\u{F0B3}", null));
    }

    public function testDocxToJatsPreservesSymElementsInParagraphsAndTables(): void
    {
        $tmpDocx = $this->createSyntheticDocxWithSymbols();
        try {
            $docxToJats = new DocxToJats($tmpDocx);
            $xml = $docxToJats->getContents();

            $this->assertStringContainsString('≥ .80', $xml);
            $this->assertStringContainsString('Δχ² (Δdf)', $xml);
            $this->assertStringContainsString('χ2', $xml);
            $this->assertStringContainsString('ΔR', $xml);
            $this->assertStringNotContainsString("\u{F044}", $xml);
            $this->assertStringNotContainsString("\u{F063}", $xml);
        } finally {
            @unlink($tmpDocx);
        }
    }

    public function testDocxConverterNormalizesSymbolsBeforeLibreOffice(): void
    {
        $tmpDocx = $this->createSyntheticDocxWithSymbols();
        $outDocx = $tmpDocx . '.out.docx';
        $capturedDocXml = null;

        $mockLibreOffice = new class($capturedDocXml) implements LibreOfficeInterface {
            /** @var ?string */
            public $captured;

            public function __construct(&$captured)
            {
                $this->captured = &$captured;
            }

            public function __invoke(string $input, string $output, string $format = 'docx'): bool
            {
                $zip = new ZipArchive();
                if ($zip->open($input) === true) {
                    $this->captured = $zip->getFromName('word/document.xml');
                    $zip->close();
                }
                return copy($input, $output);
            }
        };

        try {
            $handler = new DocConversionHandler();
            $converter = new DocxConverter($handler, $mockLibreOffice);
            $ok = ($converter)($tmpDocx, $outDocx, true);

            $this->assertTrue($ok);
            $this->assertIsString($capturedDocXml);
            $this->assertStringNotContainsString(':sym', $capturedDocXml, 'All <w:sym> tags should be normalized before LibreOffice');
            $this->assertStringContainsString('Δ', $capturedDocXml);
            $this->assertStringContainsString('χ', $capturedDocXml);
            $this->assertStringContainsString('≥', $capturedDocXml);
        } finally {
            @unlink($tmpDocx);
            @unlink($outDocx);
        }
    }

    private function createSyntheticDocxWithSymbols(): string
    {
        $path = sys_get_temp_dir() . '/sym_test_' . uniqid('', true) . '.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>');

        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>');

        $zip->addFromString('word/styles.xml', '<?xml version="1.0" encoding="UTF-8"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>');

        $docXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . '<w:p>'
            . '<w:r><w:t xml:space="preserve">Loadings around </w:t></w:r>'
            . '<w:r><w:sym w:font="Symbol" w:char="F0B3"/></w:r>'
            . '<w:r><w:t xml:space="preserve"> .80.</w:t></w:r>'
            . '</w:p>'
            . '<w:tbl>'
            . '<w:tblGrid><w:gridCol w:w="2000"/><w:gridCol w:w="2000"/></w:tblGrid>'
            . '<w:tr>'
            . '<w:tc><w:p><w:r><w:sym w:font="Symbol" w:char="F044"/></w:r><w:r><w:t>χ² (</w:t></w:r><w:r><w:sym w:font="Symbol" w:char="F044"/></w:r><w:r><w:t>df)</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:p><w:r><w:sym w:font="Symbol" w:char="F063"/></w:r><w:r><w:t>2</w:t></w:r></w:p></w:tc>'
            . '</w:tr>'
            . '<w:tr>'
            . '<w:tc><w:p><w:r><w:sym w:font="Symbol" w:char="F044"/></w:r><w:r><w:t>R</w:t></w:r><w:r><w:rPr><w:vertAlign w:val="superscript"/></w:rPr><w:t>2</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:p><w:r><w:rPr><w:rFonts w:ascii="Symbol" w:hAnsi="Symbol"/></w:rPr><w:t>D</w:t></w:r></w:p></w:tc>'
            . '</w:tr>'
            . '</w:tbl>'
            . '</w:body></w:document>';
        $zip->addFromString('word/document.xml', $docXml);

        $zip->close();
        return $path;
    }
}
