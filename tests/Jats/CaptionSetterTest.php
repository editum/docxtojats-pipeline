<?php

namespace App\Tests\Jats;

use App\Service\Automark\Dom\Caption\AbstractCaptionSetter;
use App\Service\Automark\Dom\Caption\FiguresCaptionSetter;
use App\Service\Automark\Dom\Caption\TablesCaptionSetter;
use App\Service\Automark\Inf\LookupFactory;
use DOMDocument;
use DOMXPath;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class CaptionSetterTest extends KernelTestCase
{
    private TablesCaptionSetter $tablesCaptionSetter;
    private FiguresCaptionSetter $figuresCaptionSetter;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $keywordsDir = self::getContainer()->getParameter('automark.keywords.dir');
        $lookupTablesDir = self::getContainer()->getParameter('automark.lookup_tables.dir');

        $lookupFactory = new LookupFactory($keywordsDir, $lookupTablesDir);

        $tableKeywords = $lookupFactory->getTableKeywords();
        $figureKeywords = $lookupFactory->getFigureKeywords();
        $noteKeywords = $lookupFactory->getNoteKeywords();
        $attribKeywords = $lookupFactory->getAttribKeywords();

        $this->tablesCaptionSetter = new TablesCaptionSetter($tableKeywords, $noteKeywords, $attribKeywords);
        $this->figuresCaptionSetter = new FiguresCaptionSetter($figureKeywords, $noteKeywords, $attribKeywords);
    }

    public function testTableWithTitleBeforeAndNoteAfter(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 1: Resultados del experimento.</p>
        <table-wrap id="tbl1">
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Nota: Datos recopilados durante 2024.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        // Verify title & label
        $this->assertEquals('Tabla 1', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $this->assertEquals('Resultados del experimento', $xpath->query('//table-wrap/caption/title')->item(0)->textContent);

        // Verify table-wrap-foot
        $footNodes = $xpath->query('//table-wrap/table-wrap-foot');
        $this->assertEquals(1, $footNodes->length, '<table-wrap-foot> should exist inside <table-wrap>');

        $pInFoot = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $pInFoot->length);
        $this->assertEquals('Nota: Datos recopilados durante 2024.', $pInFoot->item(0)->textContent);

        // Verify original paragraphs in body are removed
        $bodyParagraphs = $xpath->query('/article/body/p');
        $this->assertEquals(0, $bodyParagraphs->length, 'Original title and note paragraphs should have been moved/removed from body');
    }

    public function testTableWithTitleAfterAndNoteAfter(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Tabla 1: Resultados del experimento.</p>
        <p>Nota. Valores expresados en porcentajes.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        // Verify table-wrap-foot
        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $footP->length);
        $this->assertEquals('Nota. Valores expresados en porcentajes.', $footP->item(0)->textContent);

        // Verify body paragraphs removed
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testTableWithTitleBeforeAndSubtitleBefore(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 2: Crecimiento anual.</p>
        <p>Subtítulo: Desglose por regiones.</p>
        <table-wrap id="tbl2">
            <table>
                <tr><td>2</td></tr>
            </table>
        </table-wrap>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $this->assertEquals('Tabla 2', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $footP->length);
        $this->assertEquals('Subtítulo: Desglose por regiones.', $footP->item(0)->textContent);
    }

    public function testTableWithMultipleNotes(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 1: Estadísticas.</p>
        <table-wrap id="tbl1">
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Nota 1: Primer grupo de control.</p>
        <p>Nota 2: Segundo grupo de control.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(2, $footP->length, 'Both notes should be inside table-wrap-foot');
        $this->assertEquals('Nota 1: Primer grupo de control.', $footP->item(0)->textContent);
        $this->assertEquals('Nota 2: Segundo grupo de control.', $footP->item(1)->textContent);
    }

    public function testTableIgnoresNonNoteWords(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 1: Datos.</p>
        <table-wrap id="tbl1">
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Notablemente, los efectos observados fueron estadísticamente significativos.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        // table-wrap-foot should NOT be created
        $this->assertEquals(0, $xpath->query('//table-wrap/table-wrap-foot')->length);

        // Body paragraph should still remain
        $bodyP = $xpath->query('/article/body/p');
        $this->assertEquals(1, $bodyP->length);
        $this->assertStringStartsWith('Notablemente', $bodyP->item(0)->textContent);
    }

    public function testFigureWithNoteAttachedToCaption(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <p>Figura 1: Evolución temporal.</p>
        <fig id="fig1">
            <graphic xlink:href="image1.png"/>
        </fig>
        <p>Nota: Elaboración propia a partir de datos oficiales.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->figuresCaptionSetter)($xpath, false);

        $this->assertEquals('Figura 1', $xpath->query('//fig/label')->item(0)->textContent);
        $this->assertEquals('Evolución temporal', $xpath->query('//fig/caption/title')->item(0)->textContent);

        // In fig, note goes into caption/p according to JATS DTD
        $captionP = $xpath->query('//fig/caption/p');
        $this->assertEquals(1, $captionP->length, '<fig> note should be inside <caption><p>');
        $this->assertEquals('Nota: Elaboración propia a partir de datos oficiales.', $captionP->item(0)->textContent);

        // Body paragraph removed
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testTableWithInlineFormattingInNote(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 1: Resultados.</p>
        <table-wrap id="tbl1">
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p><italic>Nota.</italic> * <italic>p</italic> &lt; 0.05.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $footP->length);
        $this->assertEquals('Nota. * p < 0.05.', $footP->item(0)->textContent);

        // Verify inline italic tags were preserved
        $italics = $xpath->query('//table-wrap/table-wrap-foot/p/italic');
        $this->assertEquals(2, $italics->length, 'Inline <italic> tags should be preserved inside <table-wrap-foot>');
    }

    public function testTableWithExistingLabelAndNote(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <label>Table 1</label>
            <caption>
                <title>Pre-existing table title</title>
            </caption>
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Note: Calculated using standard deviation.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $footP->length);
        $this->assertEquals('Note: Calculated using standard deviation.', $footP->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testTableWithExistingLabelAndTitleReferenceOptionAndNoteAfter(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        // Exact scenario reported: table with existing label and caption,
        // setTitleReference=true inserts <p><xref ...></xref></p>, followed by Note.
        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <label>Table 1</label>
            <caption>
                <title>. Descriptive Statistics and Bivariate Correlations</title>
            </caption>
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>
            Note. ADSMU = average daily social media use, CO = cyberostracism, SE = self-esteem, PD = psychological distress, SMA = social media addiction, α = Cronbach’s alpha, ω = McDonald’s omega, * <italic>p</italic> &lt; .05, ** <italic>p</italic> &lt; .01.
        </p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, true); // true = $setTitleReference

        // 1. Table must have <table-wrap-foot> containing the Note
        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $footP->length, '<table-wrap-foot> must contain the note paragraph');
        $this->assertStringStartsWith('Note. ADSMU =', trim($footP->item(0)->textContent));

        // 2. The reference paragraph must remain in the body
        $bodyP = $xpath->query('/article/body/p');
        $this->assertEquals(1, $bodyP->length, 'Only the generated reference paragraph should remain in body');
        $xref = $xpath->query('/article/body/p/xref[@rid="tbl1"]');
        $this->assertEquals(1, $xref->length);
    }

    public function testTableWithTitleAfterAndTitleReferenceOptionAndNoteAfter(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Table 1: Descriptive Statistics and Bivariate Correlations</p>
        <p>
            Note. ADSMU = average daily social media use.
        </p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, true); // true = $setTitleReference

        // 1. Table must have label, caption and table-wrap-foot
        $this->assertEquals('Table 1', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $footP = $xpath->query('//table-wrap/table-wrap-foot/p');
        $this->assertEquals(1, $footP->length);
        $this->assertStringStartsWith('Note. ADSMU =', trim($footP->item(0)->textContent));

        // 2. The title paragraph was replaced by xref in body
        $bodyP = $xpath->query('/article/body/p');
        $this->assertEquals(1, $bodyP->length);
        $this->assertEquals(1, $xpath->query('/article/body/p/xref[@rid="tbl1"]')->length);
    }

    public function testTableFollowedByFigureDoNotCrossContaminateNotes(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        // Exact bug scenario: Table with title and note, followed by Figure with title and note.
        // FiguresCaptionSetter runs before TablesCaptionSetter in Automark.
        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <p>Table 5: Model Fit Indices for the Full Sample and Gender Groups</p>
        <table-wrap id="tbl5">
            <table>
                <tr><td>Model 1</td><td>114.61</td></tr>
            </table>
        </table-wrap>
        <p>Note. Models 1, 2, and 3 were initially tested in the full sample.</p>
        <p>Figure 2: Standardized Path Estimates for the Mediation Model</p>
        <fig id="fig2">
            <graphic xlink:href="image2.png"/>
        </fig>
        <p>Note. The figure presents standardized estimates for the full sample.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        // Run in the exact order as Automark: figures first, then tables
        ($this->figuresCaptionSetter)($xpath, true);
        ($this->tablesCaptionSetter)($xpath, true);

        // 1. Table 5 must have its own note in table-wrap-foot
        $tableFootP = $xpath->query('//table-wrap[@id="tbl5"]/table-wrap-foot/p');
        $this->assertEquals(1, $tableFootP->length, 'Table 5 must have exactly 1 note in table-wrap-foot');
        $this->assertStringStartsWith('Note. Models 1, 2, and 3', trim($tableFootP->item(0)->textContent));

        // 2. Figure 2 must have its own note in caption
        $figCaptionP = $xpath->query('//fig[@id="fig2"]/caption/p');
        $this->assertEquals(1, $figCaptionP->length, 'Figure 2 must have exactly 1 note in caption');
        $this->assertStringStartsWith('Note. The figure presents', trim($figCaptionP->item(0)->textContent));

        // 3. Ensure Table 5 note did NOT end up inside Figure 2
        $figAllText = $xpath->query('//fig[@id="fig2"]')->item(0)->textContent;
        $this->assertStringNotContainsString('Models 1, 2, and 3', $figAllText, 'Figure 2 must not contain Table 5 note');

        // 4. Ensure Figure 2 note did NOT end up inside Table 5
        $tableAllText = $xpath->query('//table-wrap[@id="tbl5"]')->item(0)->textContent;
        $this->assertStringNotContainsString('The figure presents', $tableAllText, 'Table 5 must not contain Figure 2 note');
    }

    public function testTableFollowedByFigureWithExistingLabelsDoNotCrossContaminateNotes(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        // Scenario where docx2jats already generated labels/captions, followed by notes in body
        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <table-wrap id="tbl5">
            <label>Table 5</label>
            <caption>
                <title>. Model Fit Indices</title>
            </caption>
            <table>
                <tr><td>1</td></tr>
            </table>
        </table-wrap>
        <p>Note. Table 5 note explaining fit indices.</p>
        <fig id="fig2">
            <label>Figure 2</label>
            <caption>
                <title>. Path Estimates</title>
            </caption>
            <graphic xlink:href="image2.png"/>
        </fig>
        <p>Note. Figure 2 note explaining path estimates.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        // Run figures first, then tables with setTitleReference = true
        ($this->figuresCaptionSetter)($xpath, true);
        ($this->tablesCaptionSetter)($xpath, true);

        // Table 5 note
        $tableFootP = $xpath->query('//table-wrap[@id="tbl5"]/table-wrap-foot/p');
        $this->assertEquals(1, $tableFootP->length);
        $this->assertEquals('Note. Table 5 note explaining fit indices.', trim($tableFootP->item(0)->textContent));

        // Figure 2 note
        $figCaptionP = $xpath->query('//fig[@id="fig2"]/caption/p');
        $this->assertEquals(1, $figCaptionP->length);
        $this->assertEquals('Note. Figure 2 note explaining path estimates.', trim($figCaptionP->item(0)->textContent));
    }

    public function testTwoConsecutiveTablesDoNotCrossContaminateNotes(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Table 1: First table title</p>
        <table-wrap id="tbl1">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Note. Note belonging to Table 1.</p>
        <p>Table 2: Second table title</p>
        <table-wrap id="tbl2">
            <table><tr><td>2</td></tr></table>
        </table-wrap>
        <p>Note. Note belonging to Table 2.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, true);

        $tbl1Foot = $xpath->query('//table-wrap[@id="tbl1"]/table-wrap-foot/p');
        $this->assertEquals(1, $tbl1Foot->length);
        $this->assertEquals('Note. Note belonging to Table 1.', trim($tbl1Foot->item(0)->textContent));

        $tbl2Foot = $xpath->query('//table-wrap[@id="tbl2"]/table-wrap-foot/p');
        $this->assertEquals(1, $tbl2Foot->length);
        $this->assertEquals('Note. Note belonging to Table 2.', trim($tbl2Foot->item(0)->textContent));
    }

    public function testAutomarkDoesNotProcessTitlesOrNotesWhenDisabled(): void
    {
        $automark = self::getContainer()->get(\App\Service\Automark\App\Automark::class);

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <p>Table 5: Model Fit Indices</p>
        <table-wrap id="tbl5">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Note. Note for Table 5.</p>
        <p>Figure 2: Model Diagram</p>
        <fig id="fig2">
            <graphic xlink:href="image2.png"/>
        </fig>
        <p>Note. Note for Figure 2.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);

        // Call automark with setFiguresTitles = false and setTablesTitles = false
        $automark(
            $dom,
            null,   // citationStyleName
            null,   // cslReferences
            false,  // generateBibliography
            false,  // generateBibliographyMixedCitations
            false,  // generateCitations
            false,  // setFiguresTitles (DISABLED)
            false,  // setTablesTitles (DISABLED)
            false   // replaceTitlesWithReferences
        );

        $xpath = new DOMXPath($dom);

        // Neither table nor figure should have titles or notes processed
        $this->assertEquals(0, $xpath->query('//table-wrap/table-wrap-foot')->length, 'No table-wrap-foot should be created when setTablesTitles is false');
        $this->assertEquals(0, $xpath->query('//table-wrap/label')->length);
        $this->assertEquals(0, $xpath->query('//fig/caption')->length, 'No fig caption should be created when setFiguresTitles is false');
        $this->assertEquals(0, $xpath->query('//fig/label')->length);

        // All 4 paragraphs must remain untouched in body
        $this->assertEquals(4, $xpath->query('/article/body/p')->length, 'All title and note paragraphs must remain intact in body');
    }

    public function testFigureWithSubletterNumbering(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <fig id="fig1">
            <graphic xlink:href="image1.png"/>
        </fig>
        <p>Figura 1a. Primeros libros documentados de impresores activos en ciudades hispanas: cronología 1472–1491</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->figuresCaptionSetter)($xpath, false);

        $this->assertEquals('Figura 1a', $xpath->query('//fig/label')->item(0)->textContent);
        $this->assertEquals(
            'Primeros libros documentados de impresores activos en ciudades hispanas: cronología 1472–1491',
            $xpath->query('//fig/caption/title')->item(0)->textContent
        );
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testFigureWithCompoundDotNumbering(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <p>Figura 1.1. Diagrama de flujo del proceso de selección</p>
        <fig id="fig1">
            <graphic xlink:href="image1.png"/>
        </fig>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->figuresCaptionSetter)($xpath, false);

        $this->assertEquals('Figura 1.1', $xpath->query('//fig/label')->item(0)->textContent);
        $this->assertEquals(
            'Diagrama de flujo del proceso de selección',
            $xpath->query('//fig/caption/title')->item(0)->textContent
        );
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testTableWithCompoundNumbering(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 2.3: Resumen de coeficientes estandarizados.</p>
        <table-wrap id="tbl1">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $this->assertEquals('Tabla 2.3', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $this->assertEquals('Resumen de coeficientes estandarizados', $xpath->query('//table-wrap/caption/title')->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testTableWithTitleNoteAndAttribAfter(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Tabla 1. Resultados del análisis.</p>
        <p>Nota. Valores expresados en porcentajes.</p>
        <p>Fuente: Elaboración propia.</p>
        <p>Párrafo de discusión posterior.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $this->assertEquals('Tabla 1', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $this->assertEquals('Resultados del análisis', $xpath->query('//table-wrap/caption/title')->item(0)->textContent);
        $this->assertEquals('Nota. Valores expresados en porcentajes.', $xpath->query('//table-wrap/table-wrap-foot/p')->item(0)->textContent);

        $attribs = $xpath->query('//table-wrap/attrib');
        $this->assertEquals(1, $attribs->length);
        $this->assertEquals('Fuente: Elaboración propia.', $attribs->item(0)->textContent);

        // Only the discussion paragraph remains in body
        $bodyP = $xpath->query('/article/body/p');
        $this->assertEquals(1, $bodyP->length);
        $this->assertEquals('Párrafo de discusión posterior.', $bodyP->item(0)->textContent);
    }

    public function testTableWithTrailingAttribNoteTitleInReverseOrderMaintainsValidJatsOrder(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Fuente: INE (2024).</p>
        <p>Nota: Datos provisionales.</p>
        <p>Tabla 1: Evolución anual.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $tableWrap = $xpath->query('//table-wrap')->item(0);
        $childTagNames = [];
        foreach ($tableWrap->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $childTagNames[] = $child->nodeName;
            }
        }

        $this->assertEquals(['label', 'caption', 'table', 'table-wrap-foot', 'attrib'], $childTagNames);
        $this->assertEquals('Tabla 1', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $this->assertEquals('Evolución anual', $xpath->query('//table-wrap/caption/title')->item(0)->textContent);
        $this->assertEquals('Nota: Datos provisionales.', $xpath->query('//table-wrap/table-wrap-foot/p')->item(0)->textContent);
        $this->assertEquals('Fuente: INE (2024).', $xpath->query('//table-wrap/attrib')->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testFigureWithTrailingNoteAttribAndTitleInAnyOrder(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <fig id="fig1">
            <graphic xlink:href="img1.png"/>
        </fig>
        <p>Nota: Valores normalizados.</p>
        <p><bold>Fuente:</bold> datos de <italic>elaboración propia</italic>.</p>
        <p>Figura 1. Distribución geográfica.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->figuresCaptionSetter)($xpath, false);

        $fig = $xpath->query('//fig')->item(0);
        $childTagNames = [];
        foreach ($fig->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $childTagNames[] = $child->nodeName;
            }
        }

        $this->assertEquals(['label', 'caption', 'graphic', 'attrib'], $childTagNames);
        $this->assertEquals('Figura 1', $xpath->query('//fig/label')->item(0)->textContent);
        $this->assertEquals('Distribución geográfica', $xpath->query('//fig/caption/title')->item(0)->textContent);
        $this->assertEquals('Nota: Valores normalizados.', $xpath->query('//fig/caption/p')->item(0)->textContent);

        // Verify <attrib> preserves inline markup (<bold>, <italic>)
        $attrib = $xpath->query('//fig/attrib')->item(0);
        $this->assertNotNull($attrib);
        $this->assertEquals('Fuente: datos de elaboración propia.', $attrib->textContent);
        $this->assertEquals(1, $xpath->query('./bold', $attrib)->length);
        $this->assertEquals(1, $xpath->query('./italic', $attrib)->length);
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testDetectionStopsImmediatelyAtFirstNonMatchingParagraph(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Tabla 1: Datos principales.</p>
        <p>Este párrafo normal interrumpe la detección.</p>
        <p>Nota: Esta nota no debe asociarse a la tabla.</p>
        <p>Fuente: Esta fuente tampoco debe asociarse.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $this->assertEquals('Tabla 1', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('//table-wrap/table-wrap-foot')->length);
        $this->assertEquals(0, $xpath->query('//table-wrap/attrib')->length);
        $this->assertEquals(3, $xpath->query('/article/body/p')->length);
    }

    public function testAttribIgnoresProseStartingWithSourceWordWithoutPunctuation(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 1: Resumen.</p>
        <table-wrap id="tbl1">
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Fuentes consultadas señalan un incremento significativo.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $this->assertEquals(0, $xpath->query('//table-wrap/attrib')->length);
        $this->assertEquals(1, $xpath->query('/article/body/p')->length);
    }

    public function testMultilingualAttribAndTitleReferenceOption(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <fig id="fig1">
            <graphic xlink:href="img1.png"/>
        </fig>
        <p>Figure 1: Trends over time.</p>
        <p>Source: World Bank (2024).</p>
        <p>Note. Data adjusted for inflation.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->figuresCaptionSetter)($xpath, true);

        $this->assertEquals('Figure 1', $xpath->query('//fig/label')->item(0)->textContent);
        $this->assertEquals('Note. Data adjusted for inflation.', $xpath->query('//fig/caption/p')->item(0)->textContent);
        $this->assertEquals('Source: World Bank (2024).', $xpath->query('//fig/attrib')->item(0)->textContent);

        // Only the generated xref paragraph remains in body
        $this->assertEquals(1, $xpath->query('/article/body/p')->length);
        $this->assertEquals(1, $xpath->query('/article/body/p/xref[@rid="fig1"]')->length);
    }

    public function testTableWithExistingLabelAndTrailingAttribAndNote(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <label>Tabla 1</label>
            <caption><title>Datos previos</title></caption>
            <table><tr><td>1</td></tr></table>
        </table-wrap>
        <p>Fuente: Elaboración propia.</p>
        <p>Nota. Detalles adicionales.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, true);

        $this->assertEquals('Nota. Detalles adicionales.', $xpath->query('//table-wrap/table-wrap-foot/p')->item(0)->textContent);
        $this->assertEquals('Fuente: Elaboración propia.', $xpath->query('//table-wrap/attrib')->item(0)->textContent);
        $this->assertEquals(1, $xpath->query('/article/body/p/xref[@rid="tbl1"]')->length);
    }

    public function testConsecutiveTablesWithAttribDoNotCrossContaminate(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 1: Primera tabla.</p>
        <table-wrap id="tbl1"><table><tr><td>1</td></tr></table></table-wrap>
        <p>Nota: Nota 1.</p>
        <p>Fuente: Fuente 1.</p>
        <p>Tabla 2: Segunda tabla.</p>
        <table-wrap id="tbl2"><table><tr><td>2</td></tr></table></table-wrap>
        <p>Fuente: Fuente 2.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false);

        $this->assertEquals('Nota: Nota 1.', $xpath->query('//table-wrap[@id="tbl1"]/table-wrap-foot/p')->item(0)->textContent);
        $this->assertEquals('Fuente: Fuente 1.', $xpath->query('//table-wrap[@id="tbl1"]/attrib')->item(0)->textContent);
        $this->assertEquals('Tabla 2', $xpath->query('//table-wrap[@id="tbl2"]/label')->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('//table-wrap[@id="tbl2"]/table-wrap-foot')->length);
        $this->assertEquals('Fuente: Fuente 2.', $xpath->query('//table-wrap[@id="tbl2"]/attrib')->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testMultiPanelTablesGroupedIntoSingleTableWrapWhenScieloEnabled(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>En la Tabla III se resumen las asociaciones principales encontradas en el estudio.</p>
        <p><bold>Panel A. Licencia de publicación y titularidad</bold></p>
        <table-wrap id="tbl1">
            <table><tbody><tr><td>Categoría</td><td>Autoría</td><td>Total</td></tr><tr><td>CC BY</td><td>85</td><td>184</td></tr></tbody></table>
        </table-wrap>
        <p><bold>Panel B. Licencia y autoarchivo</bold></p>
        <table-wrap id="tbl2">
            <table><tbody><tr><td>Categoría</td><td>Permitido</td><td>No consta</td><td>Total</td></tr><tr><td>CC BY</td><td>52</td><td>101</td><td>184</td></tr></tbody></table>
        </table-wrap>
        <p><bold>Panel C. Titularidad y autoarchivo</bold></p>
        <table-wrap id="tbl3">
            <table><tbody><tr><td>Categoría</td><td>Total</td></tr><tr><td>Autoría</td><td>308</td></tr></tbody></table>
        </table-wrap>
        <p>Tabla III. Relaciones entre licencia, titularidad y autoarchivo.</p>
        <p>Nota. Las celdas muestran n y porcentaje por fila.</p>
        <p>Fuente: elaboración propia.</p>
        <p>Párrafo posterior de discusión.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        $replacements = ($this->tablesCaptionSetter)($xpath, true, true);

        // Single merged <table-wrap id="tbl3"> with 3 <table> elements
        $this->assertEquals(0, $xpath->query('//table-wrap-group')->length);
        $wraps = $xpath->query('//table-wrap');
        $this->assertEquals(1, $wraps->length);
        $this->assertEquals('tbl3', $wraps->item(0)->getAttribute('id'));
        $this->assertEquals('Tabla III', $xpath->query('//table-wrap/label')->item(0)->textContent);
        $this->assertEquals('Relaciones entre licencia, titularidad y autoarchivo', $xpath->query('//table-wrap/caption/title')->item(0)->textContent);

        // 3 tables with panel-title rows and independent colspans (3, 4, 2)
        $tables = $xpath->query('//table-wrap/table');
        $this->assertEquals(3, $tables->length);

        $panelRows = $xpath->query('//table-wrap/table/tbody/tr[@content-type="panel-title"]/th');
        $this->assertEquals(3, $panelRows->length);
        $this->assertEquals('Panel A. Licencia de publicación y titularidad', $panelRows->item(0)->textContent);
        $this->assertEquals('3', $panelRows->item(0)->getAttribute('colspan'));
        $this->assertEquals('Panel B. Licencia y autoarchivo', $panelRows->item(1)->textContent);
        $this->assertEquals('4', $panelRows->item(1)->getAttribute('colspan'));
        $this->assertEquals('Panel C. Titularidad y autoarchivo', $panelRows->item(2)->textContent);
        $this->assertEquals('2', $panelRows->item(2)->getAttribute('colspan'));

        // Global note and attrib
        $this->assertEquals('Nota. Las celdas muestran n y porcentaje por fila.', $xpath->query('//table-wrap/table-wrap-foot/p')->item(0)->textContent);
        $this->assertEquals('Fuente: elaboración propia.', $xpath->query('//table-wrap/attrib')->item(0)->textContent);

        // Body preserves intro paragraph, generated xref paragraph, and trailing discussion paragraph
        $this->assertEquals(3, $xpath->query('/article/body/p')->length);
        $this->assertEquals(1, $xpath->query('/article/body/p/xref[@rid="tbl3"]')->length);
        $this->assertArrayHasKey('Tabla III', $replacements);
    }

    public function testMultiPanelTablesGroupedIntoTableWrapGroupWhenScieloDisabled(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>En la Tabla III se resumen las asociaciones principales.</p>
        <p>Panel A. Licencia y titularidad</p>
        <table-wrap id="tbl1">
            <table><tbody><tr><td>A</td><td>B</td></tr></tbody></table>
        </table-wrap>
        <p>Panel B. Licencia y autoarchivo</p>
        <table-wrap id="tbl2">
            <table><tbody><tr><td>C</td><td>D</td></tr></tbody></table>
        </table-wrap>
        <p>Panel C. Titularidad y autoarchivo</p>
        <table-wrap id="tbl3">
            <table><tbody><tr><td>E</td><td>F</td></tr></tbody></table>
        </table-wrap>
        <p>Tabla III. Relaciones entre variables.</p>
        <p>Nota. Porcentajes por fila.</p>
        <p>Fuente: elaboración propia.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        $replacements = ($this->tablesCaptionSetter)($xpath, false, false);

        // Single <table-wrap-group id="tbl3"> with 3 child <table-wrap>
        $groups = $xpath->query('//table-wrap-group');
        $this->assertEquals(1, $groups->length);
        $this->assertEquals('tbl3', $groups->item(0)->getAttribute('id'));
        $this->assertEquals('Tabla III', $xpath->query('//table-wrap-group/label')->item(0)->textContent);
        $this->assertEquals('Relaciones entre variables', $xpath->query('//table-wrap-group/caption/title')->item(0)->textContent);

        $children = $xpath->query('//table-wrap-group/table-wrap');
        $this->assertEquals(3, $children->length);
        $this->assertEquals('tbl3a', $children->item(0)->getAttribute('id'));
        $this->assertEquals('Panel A. Licencia y titularidad', $xpath->query('./caption/title', $children->item(0))->item(0)->textContent);
        $this->assertEquals('tbl3b', $children->item(1)->getAttribute('id'));
        $this->assertEquals('Panel B. Licencia y autoarchivo', $xpath->query('./caption/title', $children->item(1))->item(0)->textContent);
        $this->assertEquals('tbl3c', $children->item(2)->getAttribute('id'));
        $this->assertEquals('Panel C. Titularidad y autoarchivo', $xpath->query('./caption/title', $children->item(2))->item(0)->textContent);

        // Note and attrib live inside the last child <table-wrap> per JATS 1.1 DTD
        $this->assertEquals(0, $xpath->query('//table-wrap-group/table-wrap-foot')->length);
        $this->assertEquals(0, $xpath->query('//table-wrap-group/attrib')->length);
        $this->assertEquals('Nota. Porcentajes por fila.', $xpath->query('./table-wrap-foot/p', $children->item(2))->item(0)->textContent);
        $this->assertEquals('Fuente: elaboración propia.', $xpath->query('./attrib', $children->item(2))->item(0)->textContent);

        // Intro paragraph preserved in body, all panel/caption/note/attrib paragraphs consumed
        $this->assertEquals(1, $xpath->query('/article/body/p')->length);
        $this->assertEquals('En la Tabla III se resumen las asociaciones principales.', $xpath->query('/article/body/p')->item(0)->textContent);
        $this->assertArrayHasKey('Tabla III', $replacements);
    }

    public function testUngroupTablesOptionPreventsGroupingAndLeavesOnlyLastTableTitled(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Panel A. Primera parte</p>
        <table-wrap id="tbl1"><table><tbody><tr><td>1</td></tr></tbody></table></table-wrap>
        <p>Panel B. Segunda parte</p>
        <table-wrap id="tbl2"><table><tbody><tr><td>2</td></tr></tbody></table></table-wrap>
        <p>Panel C. Tercera parte</p>
        <table-wrap id="tbl3"><table><tbody><tr><td>3</td></tr></tbody></table></table-wrap>
        <p>Tabla III. Título general.</p>
        <p>Nota. Detalle.</p>
        <p>Fuente: propia.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        // Pass 'tbl3' in ungroupTablesIds (same ID the group would have had)
        ($this->tablesCaptionSetter)($xpath, false, true, ['tbl3']);

        // Tables remain 3 independent <table-wrap> elements
        $this->assertEquals(0, $xpath->query('//table-wrap-group')->length);
        $this->assertEquals(3, $xpath->query('//table-wrap')->length);

        // Panel paragraphs remain as normal body paragraphs
        $bodyP = $xpath->query('/article/body/p');
        $this->assertEquals(3, $bodyP->length);
        $this->assertEquals('Panel A. Primera parte', $bodyP->item(0)->textContent);
        $this->assertEquals('Panel B. Segunda parte', $bodyP->item(1)->textContent);
        $this->assertEquals('Panel C. Tercera parte', $bodyP->item(2)->textContent);

        // Only the last table (tbl3) receives the title, note, and attrib
        $this->assertEquals(0, $xpath->query('//table-wrap[@id="tbl1"]/label')->length);
        $this->assertEquals(0, $xpath->query('//table-wrap[@id="tbl2"]/label')->length);
        $this->assertEquals('Tabla III', $xpath->query('//table-wrap[@id="tbl3"]/label')->item(0)->textContent);
        $this->assertEquals('Nota. Detalle.', $xpath->query('//table-wrap[@id="tbl3"]/table-wrap-foot/p')->item(0)->textContent);
        $this->assertEquals('Fuente: propia.', $xpath->query('//table-wrap[@id="tbl3"]/attrib')->item(0)->textContent);
    }

    public function testMultiPanelTablesWithApaCaptionAbove(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Tabla 2: Comparativa entre cohortes.</p>
        <p>a) Cohorte 2023</p>
        <table-wrap id="tbl1"><table><tbody><tr><td>1</td><td>2</td></tr></tbody></table></table-wrap>
        <p>b) Cohorte 2024</p>
        <table-wrap id="tbl2"><table><tbody><tr><td>3</td><td>4</td></tr></tbody></table></table-wrap>
        <p>Nota. Datos ajustados.</p>
        <p>Fuente: Base propia.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false, false);

        $this->assertEquals(1, $xpath->query('//table-wrap-group[@id="tbl2"]')->length);
        $this->assertEquals('Tabla 2', $xpath->query('//table-wrap-group/label')->item(0)->textContent);
        $this->assertEquals('Comparativa entre cohortes', $xpath->query('//table-wrap-group/caption/title')->item(0)->textContent);
        $this->assertEquals('a) Cohorte 2023', $xpath->query('//table-wrap-group/table-wrap[@id="tbl2a"]/caption/title')->item(0)->textContent);
        $this->assertEquals('b) Cohorte 2024', $xpath->query('//table-wrap-group/table-wrap[@id="tbl2b"]/caption/title')->item(0)->textContent);
        $this->assertEquals('Nota. Datos ajustados.', $xpath->query('//table-wrap-group/table-wrap[@id="tbl2b"]/table-wrap-foot/p')->item(0)->textContent);
        $this->assertEquals('Fuente: Base propia.', $xpath->query('//table-wrap-group/table-wrap[@id="tbl2b"]/attrib')->item(0)->textContent);
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testAdjacentTablesWithoutSeparatorsDoNotAbsorbPrecedingBodyParagraph(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article>
    <body>
        <p>Texto normal previo a las tablas.</p>
        <table-wrap id="tbl1"><table><tbody><tr><td>1</td></tr></tbody></table></table-wrap>
        <table-wrap id="tbl2"><table><tbody><tr><td>2</td></tr></tbody></table></table-wrap>
        <p>Tabla 1: Dos bloques pegados.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false, true);

        $this->assertEquals(1, $xpath->query('//table-wrap')->length);
        $this->assertEquals(2, $xpath->query('//table-wrap/table')->length);
        $this->assertEquals(0, $xpath->query('//tr[@content-type="panel-title"]')->length);
        // Preceding body paragraph stays untouched in body
        $this->assertEquals(1, $xpath->query('/article/body/p')->length);
        $this->assertEquals('Texto normal previo a las tablas.', $xpath->query('/article/body/p')->item(0)->textContent);
    }

    public function testEquationLayoutTableIsNeverGroupedWithFollowingDataTable(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:mml="http://www.w3.org/1998/Math/MathML">
    <body>
        <table-wrap id="tbl1">
            <table><tbody><tr><td><mml:math><mml:mi>x</mml:mi></mml:math></td><td>(1)</td></tr></tbody></table>
        </table-wrap>
        <p>Donde x representa la variable dependiente.</p>
        <table-wrap id="tbl2">
            <table><tbody><tr><td>A</td><td>10</td></tr></tbody></table>
        </table-wrap>
        <p>Tabla 1: Resultados empíricos.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false, false);

        $this->assertEquals(0, $xpath->query('//table-wrap-group')->length);
        $this->assertEquals(2, $xpath->query('//table-wrap')->length);
        $this->assertEquals('Tabla 1', $xpath->query('//table-wrap[@id="tbl2"]/label')->item(0)->textContent);
        $this->assertEquals(1, $xpath->query('/article/body/p')->length);
    }

    public function testRomanNumeralWithoutSpaceAfterDotAndInlineNoteAndAttrib(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        // Regression test for docs/test.docx tbl1 when space after "Tabla I." is missing
        // and title + Nota + Fuente appear in a single paragraph
        $xml = <<<XML
<article>
    <body>
        <table-wrap id="tbl1">
            <table><tbody><tr><td>A</td><td>1</td></tr></tbody></table>
        </table-wrap>
        <p>Tabla I.Distribución general de las políticas editoriales de las revistas FECYT de Humanidades y Ciencias Sociales. Nota. N = 552 revistas. Categorías del libro de códigos definitivo. Fuente: elaboración propia.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false, false);

        $this->assertEquals('Tabla I', $xpath->query('//table-wrap[@id="tbl1"]/label')->item(0)->textContent);
        $this->assertEquals(
            'Distribución general de las políticas editoriales de las revistas FECYT de Humanidades y Ciencias Sociales',
            $xpath->query('//table-wrap[@id="tbl1"]/caption/title')->item(0)->textContent
        );
        $this->assertEquals(0, $xpath->query('//table-wrap[@id="tbl1"]/caption/p')->length);
        $this->assertEquals(
            'Nota. N = 552 revistas. Categorías del libro de códigos definitivo.',
            $xpath->query('//table-wrap[@id="tbl1"]/table-wrap-foot/p')->item(0)->textContent
        );
        $this->assertEquals(
            'Fuente: elaboración propia.',
            $xpath->query('//table-wrap[@id="tbl1"]/attrib')->item(0)->textContent
        );
        $this->assertEquals(0, $xpath->query('/article/body/p')->length);
    }

    public function testTableWrapGroupSplitsInlineNoteAndAttribFromSingleCaptionParagraph(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        // Regression test for docs/test.docx Tabla III (3 panels + single paragraph with Title + Nota + Fuente)
        $xml = <<<XML
<article>
    <body>
        <p><bold>Panel A. Licencia y titularidad</bold></p>
        <table-wrap id="tbl5"><table><tbody><tr><td>A</td></tr></tbody></table></table-wrap>
        <p><bold>Panel B. Licencia y autoarchivo</bold></p>
        <table-wrap id="tbl6"><table><tbody><tr><td>B</td></tr></tbody></table></table-wrap>
        <p>Tabla III. Relaciones entre licencia de publicación y política de autoarchivo. Nota. Las celdas muestran n y porcentaje por fila. Fuente: elaboración propia.</p>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->tablesCaptionSetter)($xpath, false, false);

        $this->assertEquals('Tabla III', $xpath->query('//table-wrap-group[@id="tbl6"]/label')->item(0)->textContent);
        $this->assertEquals(
            'Relaciones entre licencia de publicación y política de autoarchivo',
            $xpath->query('//table-wrap-group[@id="tbl6"]/caption/title')->item(0)->textContent
        );
        $this->assertEquals(0, $xpath->query('//table-wrap-group[@id="tbl6"]/caption/p')->length);
        $this->assertEquals(
            'Nota. Las celdas muestran n y porcentaje por fila.',
            $xpath->query('//table-wrap-group[@id="tbl6"]/table-wrap[@id="tbl6b"]/table-wrap-foot/p')->item(0)->textContent
        );
        $this->assertEquals(
            'Fuente: elaboración propia.',
            $xpath->query('//table-wrap-group[@id="tbl6"]/table-wrap[@id="tbl6b"]/attrib')->item(0)->textContent
        );
    }

    public function testExistingCaptionTitleStripsLeadingSeparatorPunctuationWhilePreservingInlineMarkup(): void
    {
        AbstractCaptionSetter::resetTitlePosition();

        $xml = <<<XML
<article xmlns:xlink="http://www.w3.org/1999/xlink">
    <body>
        <fig id="fig1">
            <label>Figure 1</label>
            <caption>
                <title>. Information function for <italic>WHO-5</italic> test scores</title>
            </caption>
            <graphic xlink:href="img1.png"/>
        </fig>
        <table-wrap id="tbl1">
            <label>Table 1</label>
            <caption>
                <title>. IRT models fit tested for WHO-5.</title>
            </caption>
            <table><tbody><tr><td>A</td></tr></tbody></table>
        </table-wrap>
    </body>
</article>
XML;

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->loadXML($xml);
        $xpath = new DOMXPath($dom);

        ($this->figuresCaptionSetter)($xpath, true);
        ($this->tablesCaptionSetter)($xpath, true);

        $figTitle = $xpath->query('//fig[@id="fig1"]/caption/title')->item(0);
        $this->assertEquals('Information function for WHO-5 test scores', $figTitle->textContent);
        $this->assertEquals(1, $xpath->query('./italic', $figTitle)->length);
        $this->assertEquals(
            'Figure 1: Information function for WHO-5 test scores',
            $xpath->query('//p/xref[@rid="fig1"]')->item(0)->textContent
        );

        $tblTitle = $xpath->query('//table-wrap[@id="tbl1"]/caption/title')->item(0);
        $this->assertEquals('IRT models fit tested for WHO-5.', $tblTitle->textContent);
        $this->assertEquals(
            'Table 1: IRT models fit tested for WHO-5.',
            $xpath->query('//p/xref[@rid="tbl1"]')->item(0)->textContent
        );
    }
}

