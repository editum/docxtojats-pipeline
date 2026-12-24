<?php

namespace App\Tests\Jats;

use App\Service\DocConversion\Dom\JatsXmlPatchApplier;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

class JatsXmlPatchApplierTest extends TestCase
{
    private function createSampleDom(): DOMDocument
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<article xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:mml="http://www.w3.org/1998/Math/MathML" article-type="research-article" dtd-version="1.1" xml:lang="es">
  <front>
    <journal-meta>
      <journal-title-group>
        <journal-title xml:lang="es">Anales de Psicología</journal-title>
      </journal-title-group>
    </journal-meta>
  </front>
  <body>
    <sec id="sec-1">
      <title>Introducción</title>
      <p>Texto <italic>original</italic> con <ext-link ext-link-type="uri" xlink:href="https://example.org">enlace</ext-link>.</p>
      <p>Segundo párrafo.</p>
    </sec>
  </body>
  <back>
    <fn-group>
      <fn id="fn1"><p>Nota obsoleta</p></fn>
    </fn-group>
  </back>
</article>
XML;
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $dom->loadXML($xml);
        return $dom;
    }

    public function testAppliesAllFourPatchOperationsSuccessfully(): void
    {
        $dom = $this->createSampleDom();
        $applier = new JatsXmlPatchApplier();

        $patches = [
            [
                'id' => 'p1',
                'op' => 'edit_content',
                'section' => 'body',
                'xpath' => "/article/body/sec[@id='sec-1']/p[1]",
                'tag' => 'p',
                'originalXml' => 'Texto <italic>original</italic> con <ext-link xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="https://example.org" ext-link-type="uri">enlace</ext-link>.',
                'newXml' => 'Texto <bold>editado</bold> con <ext-link ext-link-type="uri" xlink:href="https://example.org">enlace</ext-link>.',
            ],
            [
                'id' => 'p2',
                'op' => 'edit_attrs',
                'section' => 'front',
                'xpath' => '/article/front/journal-meta[1]/journal-title-group[1]/journal-title[1]',
                'tag' => 'journal-title',
                'originalAttrs' => ['xml:lang' => 'es'],
                'newAttrs' => ['xml:lang' => 'en', 'content-type' => 'main'],
                'originalXml' => 'Anales de Psicología',
            ],
            [
                'id' => 'p3',
                'op' => 'insert_element',
                'section' => 'body',
                'parentXpath' => "/article/body/sec[@id='sec-1']",
                'position' => 2,
                'tag' => 'p',
                'attrs' => ['content-type' => 'note'],
                'contentXml' => 'Nuevo <italic>párrafo</italic> insertado.',
            ],
            [
                'id' => 'p4',
                'op' => 'delete_element',
                'section' => 'back',
                'xpath' => "/article/back/fn-group[1]/fn[@id='fn1']",
                'tag' => 'fn',
                'originalAttrs' => ['id' => 'fn1'],
                'originalXml' => '<p>Nota obsoleta</p>',
            ],
        ];

        $report = $applier->apply($dom, $patches);

        $this->assertSame(4, $report['total']);
        $this->assertSame(4, $report['applied']);
        $this->assertSame(0, $report['invalid']);
        foreach ($report['patches'] as $p) {
            $this->assertSame('applied', $p['status']);
            $this->assertNull($p['invalidReason']);
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');

        $p1Bold = $xpath->query("/article/body/sec[@id='sec-1']/p[1]/bold")->item(0);
        $this->assertNotNull($p1Bold);
        $this->assertSame('editado', $p1Bold->textContent);

        $jt = $xpath->query('/article/front/journal-meta/journal-title-group/journal-title')->item(0);
        $this->assertSame('en', $jt->getAttribute('xml:lang'));
        $this->assertSame('main', $jt->getAttribute('content-type'));

        $insertedP = $xpath->query("/article/body/sec[@id='sec-1']/p[2]")->item(0);
        $this->assertNotNull($insertedP);
        $this->assertSame('note', $insertedP->getAttribute('content-type'));
        $this->assertStringContainsString('Nuevo párrafo insertado.', $insertedP->textContent);

        $deletedFn = $xpath->query("//fn[@id='fn1']");
        $this->assertSame(0, $deletedFn->length);
    }

    public function testMarksInvalidWhenPreconditionsFail(): void
    {
        $dom = $this->createSampleDom();
        $applier = new JatsXmlPatchApplier();

        $patches = [
            [
                'id' => 'bad1',
                'op' => 'edit_content',
                'section' => 'body',
                'xpath' => "/article/body/sec[@id='sec-999']/p[1]",
                'tag' => 'p',
                'originalXml' => 'Cualquier texto',
                'newXml' => 'Nuevo',
            ],
            [
                'id' => 'bad2',
                'op' => 'edit_content',
                'section' => 'body',
                'xpath' => "/article/body/sec[@id='sec-1']/p[2]",
                'tag' => 'p',
                'originalXml' => 'Texto modificado en origen que ya no coincide.',
                'newXml' => 'Nuevo',
            ],
            [
                'id' => 'bad3',
                'op' => 'delete_element',
                'section' => 'back',
                'xpath' => "/article/back/fn-group[1]/fn[@id='fn1']",
                'tag' => 'fn',
                'originalXml' => '<p>Otro contenido distinto</p>',
            ],
        ];

        $report = $applier->apply($dom, $patches);

        $this->assertSame(3, $report['total']);
        $this->assertSame(0, $report['applied']);
        $this->assertSame(3, $report['invalid']);
        $this->assertSame('xpath_not_found', $report['patches'][0]['invalidReason']);
        $this->assertSame('content_changed', $report['patches'][1]['invalidReason']);
        $this->assertSame('content_changed', $report['patches'][2]['invalidReason']);

        // Ensure untouched DOM
        $xpath = new DOMXPath($dom);
        $this->assertSame(1, $xpath->query("//fn[@id='fn1']")->length);
    }
}
