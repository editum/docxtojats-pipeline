<?php

namespace App\Tests\Jats;

use App\Component\Xml\XmlUtils;
use App\Service\Automark\App\Automark;
use App\Service\Automark\Dom\CitationGenerator;
use App\Service\Automark\Dom\CslRepositoryInterface;
use App\Service\Automark\Inf\CitationStyle\Apa;
use App\Service\Automark\Inf\HashCslRepository;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use stdClass;

class ApaCitationDetectionTest extends TestCase
{
    /**
     * Helper to build a CSL reference object.
     *
     * @param array<int, array<string, string>> $authors
     * @param mixed $issued
     */
    private function makeCsl(array $authors, $issued, string $note, array $extra = []): stdClass
    {
        $csl = new stdClass();
        if (! empty($authors)) {
            $csl->author = array_map(static function (array $a): stdClass {
                return (object) $a;
            }, $authors);
        }
        if ($issued !== null) {
            $csl->issued = $issued;
        }
        $csl->note = $note;
        foreach ($extra as $k => $v) {
            $csl->{$k} = $v;
        }
        return $csl;
    }

    /**
     * Runs CitationGenerator + XmlUtils::replaceTextWithNodes on an article XML snippet.
     *
     * @param stdClass[] $cslList
     * @return array{dom: DOMDocument, xrefs: array<int, array{rid: string, text: string}>, repo: HashCslRepository}
     */
    private function runApaAutomark(string $bodyXml, array $cslList, string $frontXml = ''): array
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><article>'
            . ($frontXml !== '' ? '<front>' . $frontXml . '</front>' : '')
            . '<body>' . $bodyXml . '</body></article>';

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadXML($xml);
        $dom->documentElement->normalize();
        $xpath = new DOMXPath($dom);

        $repo = new HashCslRepository();
        $style = Apa::create();
        foreach ($cslList as $csl) {
            $id = $style->generateId($csl->{CslRepositoryInterface::NOTE} ?? '');
            $repo->add($id, $csl);
        }

        $generator = new CitationGenerator();
        list($textReplacements, $nodeReplacements) = $generator($dom, $xpath, $repo, $style);

        if (! empty($textReplacements)) {
            XmlUtils::replaceTextWithNodes($dom, Automark::SUBS_QUERY, $textReplacements);
        }

        $xrefs = [];
        $xpathAfter = new DOMXPath($dom);
        foreach ($xpathAfter->query('//xref[@ref-type="bibr"]') as $node) {
            $xrefs[] = [
                'rid'  => $node->getAttribute('rid'),
                'text' => $node->textContent,
            ];
        }

        return [
            'dom'   => $dom,
            'xrefs' => $xrefs,
            'repo'  => $repo,
        ];
    }

    public function testSingleAuthorAndMetaAnalysisAsteriskCases(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Leary', 'given' => 'T.']], '1957', 'Leary, T. (1957). Interpersonal diagnosis of personality.'),
            $this->makeCsl([['family' => 'McDonald', 'given' => 'R. P.']], '1999', 'McDonald, R. P. (1999). Test theory.'),
            $this->makeCsl([['family' => 'Russell', 'given' => 'D. W.']], '2002', 'Russell, D. W. (2002). In search of underlying dimensions.'),
            $this->makeCsl([['family' => '✱Richter', 'given' => 'L.']], '2025', '✱Richter, L. (2025). Validation of the death reflection scale.'),
            $this->makeCsl([['family' => '✱Yaakobi', 'given' => 'E.']], '2019', '✱Yaakobi, E. (2019). Fear of death mediates ostracism distress.'),
            $this->makeCsl([['family' => '✱Wittkowski', 'given' => 'J.']], '2016', '✱Wittkowski, J. (2016). Coping and attitudes toward dying.'),
            $this->makeCsl([['family' => '✱Krause', 'given' => 'N.']], '2015', '✱Krause, N. (2015). Trust in God and psychological distress.'),
            $this->makeCsl([['family' => '✱Upenieks', 'given' => 'L.']], '2023', '✱Upenieks, L. (2023). Uncertainty in faith, fear of death?'),
        ];

        $body = '<p>Models (Leary, 1957; McDonald, 1999; Russell, 2002; Richter, 2025; Yaakobi, 2019; Wittkowski, 2016; Krause, 2015; Upenieks, 2023).</p>';
        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Leary, 1957'],
            ['rid' => 'bib2', 'text' => 'McDonald, 1999'],
            ['rid' => 'bib3', 'text' => 'Russell, 2002'],
            ['rid' => 'bib4', 'text' => 'Richter, 2025'],
            ['rid' => 'bib5', 'text' => 'Yaakobi, 2019'],
            ['rid' => 'bib6', 'text' => 'Wittkowski, 2016'],
            ['rid' => 'bib7', 'text' => 'Krause, 2015'],
            ['rid' => 'bib8', 'text' => 'Upenieks, 2023'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }

    public function testEtAlAndSameAuthorDifferentYears(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Chin', 'given' => 'H.'], ['family' => 'Song', 'given' => 'H.'], ['family' => 'Baek', 'given' => 'G.']], '2023', 'Chin, H., Song, H., Baek, G. et al. (2023). Chatbots.'),
            $this->makeCsl([['family' => 'Herzog', 'given' => 'R.'], ['family' => 'Álvarez-Pasquin', 'given' => 'M. J.'], ['family' => 'Díaz', 'given' => 'C.']], '2013', 'Herzog, R., Álvarez-Pasquin, M. J., Díaz, C. (2013). Vaccines.'),
            $this->makeCsl([['family' => '✱Cetinkol', 'given' => 'G.'], ['family' => 'Bastug', 'given' => 'G.'], ['family' => 'Kizil', 'given' => 'E. T. O.']], '2020', '✱Cetinkol, G., Bastug, G. y Kizil, E. T. O. (2020).'),
            $this->makeCsl([['family' => '✱Lamba', 'given' => 'N.'], ['family' => 'Bhatia', 'given' => 'A.'], ['family' => 'Shrivastava', 'given' => 'A.']], '2022', '✱Lamba, N., Bhatia, A., Shrivastava, A. (2022).'),
            $this->makeCsl([['family' => '✱Mahdavinoor', 'given' => 'S. M. M.'], ['family' => 'Teimouri', 'given' => 'M.'], ['family' => 'Mollaei', 'given' => 'A.']], '2024', '✱Mahdavinoor, S. M. M. (2024).'),
            $this->makeCsl([['family' => '✱Reece', 'given' => 'G. A.'], ['family' => 'Tongeren', 'particle' => 'Van', 'given' => 'D. R.'], ['family' => 'Cappellen', 'particle' => 'Van', 'given' => 'P.']], '2023', '✱Reece, G. A., Van Tongeren, D. R. y Van Cappellen, P. (2023).'),
            $this->makeCsl([['family' => '✱Fung', 'given' => 'H. H.'], ['family' => 'Chu', 'given' => 'S. T. W.'], ['family' => 'Jiang', 'given' => 'D.']], '2020', '✱Fung, H. H., Chu, S. T. W., Jiang, D. (2020).'),
            $this->makeCsl([['family' => '✱Pashak', 'given' => 'T. J.'], ['family' => 'Faustin', 'given' => 'T. J.'], ['family' => 'Kraly', 'given' => 'K. J.']], '2024', '✱Pashak, T. J., Faustin, T. J., Kraly, K. J. (2024).'),
            $this->makeCsl([['family' => '✱Bodner', 'given' => 'E.'], ['family' => 'Shrira', 'given' => 'A.'], ['family' => 'Bergman', 'given' => 'Y. S.']], '2015', '✱Bodner, E., Shrira, A., Bergman, Y. S. (2015).'),
            $this->makeCsl([['family' => '✱Bodner', 'given' => 'E.'], ['family' => 'Bergman', 'given' => 'Y. S.'], ['family' => 'Shiloh-Levin', 'given' => 'S.']], '2023', '✱Bodner, E., Bergman, Y. S., Shiloh-Levin, S. (2023).'),
            $this->makeCsl([['family' => '✱Testoni', 'given' => 'I.'], ['family' => 'Bisceglie', 'given' => 'D.'], ['family' => 'Ronconi', 'given' => 'L.']], '2018', '✱Testoni, I., Bisceglie, D., Ronconi, L. (2018).'),
            $this->makeCsl([['family' => '✱Adelirad', 'given' => 'F.'], ['family' => 'Sabahiazar', 'given' => 'K.'], ['family' => 'Asghari‐Jafarabadi', 'given' => 'M.']], '2021', '✱Adelirad, F., Sabahiazar, K., Asghari‐Jafarabadi, M. (2021).'),
            $this->makeCsl([['family' => '✱Bradshaw', 'given' => 'M.'], ['family' => 'Ellison', 'given' => 'C. G.'], ['family' => 'Fang', 'given' => 'Q.']], '2015', '✱Bradshaw, M., Ellison, C. G., Fang, Q. (2015).'),
        ];

        $body = '<p>Evidence (Chin et al., 2023; Herzog et al. 2013; Cetinkol et al., 2020; Lamba et al., 2022; '
            . 'Mahdavinoor et al., 2024; Reece et al., 2023; Fung et al., 2020; Pashak et al., 2024; '
            . 'Bodner et al., 2015; Bodner et al., 2023; Testoni et al. 2018; Adelirad et al., 2021; Bradshaw et al., 2015).</p>';
        $res = $this->runApaAutomark($body, $csl);

        $this->assertCount(13, $res['xrefs']);
        $this->assertSame('bib1', $res['xrefs'][0]['rid']);
        $this->assertSame('bib2', $res['xrefs'][1]['rid']);
        $this->assertSame('Herzog et al. 2013', $res['xrefs'][1]['text']);
        // Ensure Bodner 2015 and Bodner 2023 map to their distinct references
        $this->assertSame('bib9', $res['xrefs'][8]['rid']);
        $this->assertSame('Bodner et al., 2015', $res['xrefs'][8]['text']);
        $this->assertSame('bib10', $res['xrefs'][9]['rid']);
        $this->assertSame('Bodner et al., 2023', $res['xrefs'][9]['text']);
        $this->assertSame('bib11', $res['xrefs'][10]['rid']);
        $this->assertSame('Testoni et al. 2018', $res['xrefs'][10]['text']);
    }

    public function testInternationalSpecialCharactersAndDiacriticFolding(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Özgüç', 'given' => 'S.'], ['family' => 'Kaplan Serin', 'given' => 'E.'], ['family' => 'Tanriverdi', 'given' => 'D.']], '2024', 'Özgüç, S., Kaplan Serin, E. y Tanriverdi, D. (2024).'),
            $this->makeCsl([['family' => '✱Zadworna-Cieslak', 'given' => 'M.']], '2020', '✱Zadworna-Cieslak, M. (2020). Psychometric properties.'),
            $this->makeCsl([['family' => '✱Yağan', 'given' => 'F.'], ['family' => 'Kaya', 'given' => 'Z.'], ['family' => 'Kaya', 'given' => 'S. F.']], '2025', '✱Yağan, F., Kaya, Z. y Kaya, S. F. (2025).'),
            $this->makeCsl([['family' => 'Akyıl', 'given' => 'Y.'], ['family' => 'Yılmaz', 'given' => 'A.'], ['family' => 'Demir', 'given' => 'B.']], '2025', 'Akyıl, Y., Yılmaz, A., & Demir, B. (2025).'),
            $this->makeCsl([['family' => 'Erdinç', 'given' => 'B.']], '2025', 'Erdinç, B. (2025). Dyadic mental health.'),
            $this->makeCsl([['family' => 'Rapolienė', 'given' => 'G.'], ['family' => 'Aartsen', 'given' => 'M.']], '2022', 'Rapolienė, G., & Aartsen, M. (2022).'),
            $this->makeCsl([['family' => 'Flores-Pons', 'given' => 'G.'], ['family' => 'Íñiguez-Rueda', 'given' => 'L.']], '2012', 'Flores-Pons, G., & Íñiguez-Rueda, L. (2012).'),
            $this->makeCsl([['family' => 'Sørensen', 'given' => 'K.'], ['family' => 'Müller', 'given' => 'T.']], '2021', 'Sørensen, K., & Müller, T. (2021).'),
        ];

        $body = '<p>Cross-language citations (Özgüc et al., 2024; Zadworna-Cieślak, 2020; Yağan et al., 2025; '
            . 'Akyıl et al., 2025; Erdinç, 2025; Flores-Pons e Íñiguez-Rueda, 2012; Sorensen &amp; Muller, 2021). '
            . 'Also Rapolienė and Aartsen\'s (2022) findings and Zadworna-Cieślak (2020) confirmed this.</p>';

        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Özgüc et al., 2024'],
            ['rid' => 'bib2', 'text' => 'Zadworna-Cieślak, 2020'],
            ['rid' => 'bib3', 'text' => 'Yağan et al., 2025'],
            ['rid' => 'bib4', 'text' => 'Akyıl et al., 2025'],
            ['rid' => 'bib5', 'text' => 'Erdinç, 2025'],
            ['rid' => 'bib7', 'text' => 'Flores-Pons e Íñiguez-Rueda, 2012'],
            ['rid' => 'bib8', 'text' => 'Sorensen & Muller, 2021'],
            ['rid' => 'bib6', 'text' => "Rapolienė and Aartsen's (2022)"],
            ['rid' => 'bib2', 'text' => 'Zadworna-Cieślak (2020)'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }

    public function testNarrativeCitationsIncludingPossessivesConjunctionsEtAlAndCorporate(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Barber', 'given' => 'K. C.'], ['family' => 'Moscovitch', 'given' => 'D. A.']], '2023', 'Barber, K. C. & Moscovitch, D. A. (2023).'),
            $this->makeCsl([['family' => 'Trower', 'given' => 'P.'], ['family' => 'Gilbert', 'given' => 'P.']], '1989', 'Trower, P. & Gilbert, P. (1989).'),
            $this->makeCsl([['family' => 'Wong', 'given' => 'P. T.'], ['family' => 'Reker', 'given' => 'G. T.'], ['family' => 'Gesser', 'given' => 'G.']], '1994', 'Wong, P. T., Reker, G. T., & Gesser, G. (1994).'),
            $this->makeCsl([['family' => 'Dueñas', 'given' => 'J.-M.'], ['family' => 'Ferrando', 'given' => 'P. J.'], ['family' => 'Morales', 'given' => 'F.']], '2022', 'Dueñas, J.-M., Ferrando, P. J., & Morales, F. (2022).'),
            $this->makeCsl([['family' => 'Association', 'given' => 'American Psychiatric']], '2022', 'American Psychiatric Association (2022). DSM-5-TR.'),
            $this->makeCsl([['family' => 'Richter', 'given' => 'L.']], '2025', '✱Richter, L. (2025). Validation.'),
            $this->makeCsl([['family' => 'Bergman', 'given' => 'Y. S.'], ['family' => 'Bodner', 'given' => 'E.']], '2022', '✱Bergman, Y. S. y Bodner, E. (2022).'),
            $this->makeCsl([['family' => 'Tongeren', 'particle' => 'Van', 'given' => 'D. R.']], '2021', 'Van Tongeren, D. R. (2021). Meaning.'),
        ];

        $body = '<p>These findings are consistent with Barber and Moscovitch’s (2023) findings and '
            . 'support Trower and Gilbert’s (1989) evolutionary model. '
            . 'Así, Wong et al. (1994) y Wong, et al. (1994) muestran el efecto, al igual que Dueñas’s et al. (2022). '
            . 'Furthermore, American Psychiatric Association (2022), Richter, (2025), Bergman y Bodner (2022), '
            . 'and Van Tongeren (2021) reported similar outcomes.</p>';

        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Barber and Moscovitch’s (2023)'],
            ['rid' => 'bib2', 'text' => 'Trower and Gilbert’s (1989)'],
            ['rid' => 'bib3', 'text' => 'Wong et al. (1994)'],
            ['rid' => 'bib3', 'text' => 'Wong, et al. (1994)'],
            ['rid' => 'bib4', 'text' => 'Dueñas’s et al. (2022)'],
            ['rid' => 'bib5', 'text' => 'American Psychiatric Association (2022)'],
            ['rid' => 'bib6', 'text' => 'Richter, (2025)'],
            ['rid' => 'bib7', 'text' => 'Bergman y Bodner (2022)'],
            ['rid' => 'bib8', 'text' => 'Van Tongeren (2021)'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }

    public function testApaPageNumbersAndLocatorsAndDisambiguation(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Bollen', 'given' => 'K. A.']], '1989', 'Bollen, K. A. (1989). Structural equations.'),
            $this->makeCsl([['family' => 'Burisch', 'given' => 'M.']], '1984', 'Burisch, M. (1984). You do not always get what you pay for.'),
            $this->makeCsl([['family' => 'Smith', 'given' => 'J.']], '2020', 'Smith, J. (2020). Early article. Journal, 10–30.', ['page' => '10–30']),
            $this->makeCsl([['family' => 'Smith', 'given' => 'J.']], '2020', 'Smith, J. (2020). Later article. Journal, 100–150.', ['page' => '100–150']),
            $this->makeCsl([['family' => 'García', 'given' => 'M.']], '2018', 'García, M. (2018). Métodos de investigación.'),
        ];

        $body = '<p>This is Bollen’s (1989, p. 197) definition. '
            . 'Burisch (1984, equation 4) derived the formula. '
            . 'Parenthetical pages (Smith, 2020, p. 15; Smith, 2020, pp. 110–120; García, 2018, pág. 42; '
            . 'García, 2018, págs. 45–50; García, 2018: 55-60; García, 2018, p. iv; García, 2018, cap. 3) '
            . 'and narrative García (2018, pp. 12–14) work.</p>';

        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Bollen’s (1989, p. 197)'],
            ['rid' => 'bib2', 'text' => 'Burisch (1984, equation 4)'],
            ['rid' => 'bib3', 'text' => 'Smith, 2020, p. 15'],
            ['rid' => 'bib4', 'text' => 'Smith, 2020, pp. 110–120'],
            ['rid' => 'bib5', 'text' => 'García, 2018, pág. 42'],
            ['rid' => 'bib5', 'text' => 'García, 2018, págs. 45–50'],
            ['rid' => 'bib5', 'text' => 'García, 2018: 55-60'],
            ['rid' => 'bib5', 'text' => 'García, 2018, p. iv'],
            ['rid' => 'bib5', 'text' => 'García, 2018, cap. 3'],
            ['rid' => 'bib5', 'text' => 'García (2018, pp. 12–14)'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }

    public function testFlexiblePunctuationSignalPrefixesCommaSeparatedAndMultiYear(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Chang', 'given' => 'A.'], ['family' => 'Thimm', 'given' => 'J.']], '2025', 'Chang, A., & Thimm, J. (2025).'),
            $this->makeCsl([['family' => 'Vázquez', 'given' => 'C.'], ['family' => 'Valiente', 'given' => 'C.'], ['family' => 'Rahona', 'given' => 'J.']], '2022', 'Vázquez, C., Valiente, C., & Rahona, J. (2022).'),
            $this->makeCsl([['family' => 'Ziegler', 'given' => 'M.'], ['family' => 'Kemper', 'given' => 'C.'], ['family' => 'Kruyen', 'given' => 'P.']], '2014', 'Ziegler, M., Kemper, C., & Kruyen, P. (2014).'),
            $this->makeCsl([['family' => 'Jayakumar', 'given' => 'P.'], ['family' => 'Bozic', 'given' => 'K.'], ['family' => 'Lee', 'given' => 'T.']], '2022', 'Jayakumar, P., Bozic, K., & Lee, T. (2022).'),
            $this->makeCsl([['family' => 'Bell', 'given' => 'R.'], ['family' => 'Lumsden', 'given' => 'J.']], '1980', 'Bell, R., & Lumsden, J. (1980).'),
            $this->makeCsl([['family' => 'Burisch', 'given' => 'M.']], '1984', 'Burisch, M. (1984).'),
            $this->makeCsl([['family' => 'Burisch', 'given' => 'M.']], '1997', 'Burisch, M. (1997).'),
            $this->makeCsl([['family' => 'Soto', 'given' => 'C. J.'], ['family' => 'John', 'given' => 'O. P.']], '2019', 'Soto, C. J., & John, O. P. (2019).'),
            $this->makeCsl([['family' => 'Marinho', 'given' => 'A.'], ['family' => 'Medeiros', 'given' => 'A.'], ['family' => 'Gama', 'given' => 'A.']], '2017', 'Marinho, A., Medeiros, A., & Gama, A. (2017).'),
            $this->makeCsl([['family' => 'Marinho', 'given' => 'A.'], ['family' => 'Medeiros', 'given' => 'A.'], ['family' => 'Lima', 'given' => 'E.']], '2019', 'Marinho, A., Medeiros, A., & Lima, E. (2019).'),
        ];

        $body = '<p>Mixed forms (Chang and Thimm, 2025; Vázquez et al, 2022; e.g. Ziegler at al., 2014; '
            . 'see Jayakumar et al., 2022, for a review). '
            . 'Comma-separated (e.g. Bell &amp; Lumsden, 1980, Burisch, 1984, 1997, Soto &amp; John, 2019). '
            . 'Semicolon multi-year (Marinho et al., 2017; 2019). Standalone year 2019 must stay plain.</p>';

        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Chang and Thimm, 2025'],
            ['rid' => 'bib2', 'text' => 'Vázquez et al, 2022'],
            ['rid' => 'bib3', 'text' => 'Ziegler at al., 2014'],
            ['rid' => 'bib4', 'text' => 'Jayakumar et al., 2022'],
            ['rid' => 'bib5', 'text' => 'Bell & Lumsden, 1980'],
            ['rid' => 'bib6', 'text' => 'Burisch, 1984'],
            ['rid' => 'bib7', 'text' => '1997'],
            ['rid' => 'bib8', 'text' => 'Soto & John, 2019'],
            ['rid' => 'bib9', 'text' => 'Marinho et al., 2017'],
            ['rid' => 'bib10', 'text' => '2019'],
        ];
        $this->assertSame($expected, $res['xrefs']);
        // Verify standalone "2019" outside parentheses was NOT turned into an xref
        $this->assertStringContainsString('Standalone year 2019 must stay plain.', $res['dom']->saveXML());
        // Verify bare years were NOT stored in _citations
        $this->assertNotContains('1997', $csl[6]->{CslRepositoryInterface::CITATIONS});
        $this->assertNotContains('2019', $csl[9]->{CslRepositoryInterface::CITATIONS});
    }

    public function testYearSuffixesRangesInPressDatePartsAndNoFalsePositives(): void
    {
        $datePartsIssued = (object) ['date-parts' => [[2020]]];
        $csl = [
            $this->makeCsl([['family' => 'Smith', 'given' => 'A.']], $datePartsIssued, 'Smith, A. (2020a). First paper.'),
            $this->makeCsl([['family' => 'Smith', 'given' => 'A.']], $datePartsIssued, 'Smith, A. (2020b). Second paper.'),
            $this->makeCsl([['family' => 'Muthén', 'given' => 'L. K.'], ['family' => 'Muthén', 'given' => 'B. O.']], '1998-2017', 'Muthén, L. K., & Muthén, B. O. (1998-2017). Mplus.'),
            $this->makeCsl([['family' => 'Casas', 'given' => 'J. M.'], ['family' => 'Dueñas', 'given' => 'J.-M.'], ['family' => 'Ferrando', 'given' => 'P. J.']], null, 'Casas, J. M., Dueñas, J.-M., & Ferrando, P. J. (in press). INCA.'),
            $this->makeCsl([['family' => '✱Brudek', 'given' => 'P.'], ['family' => 'Sekowski', 'given' => 'M.']], '2021', '✱Brudek, P. y Sekowski, M. (2021). Wisdom.'),
            $this->makeCsl([['family' => 'White', 'given' => 'C.']], '2020', 'White, C. (2020). Color perception.'),
            $this->makeCsl([['family' => 'Phan', 'given' => 'H.'], ['family' => 'Chen', 'given' => 'S.']], '2024', 'Phan, H., & Chen, S. (2024). Framework.'),
        ];

        $body = '<p>Valid (Smith, 2020a; Smith, 2020b; Muthén &amp; Muthén, 1998-2017; Casas et al., in press). '
            . 'Wrong year must NOT match (Brudek &amp; Sekowski, 2019). '
            . 'Second author alone must NOT match (Chen, 2024). '
            . 'Lowercase word white (2020) must NOT match.</p>';

        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Smith, 2020a'],
            ['rid' => 'bib2', 'text' => 'Smith, 2020b'],
            ['rid' => 'bib3', 'text' => 'Muthén & Muthén, 1998-2017'],
            ['rid' => 'bib4', 'text' => 'Casas et al., in press'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }

    public function testAbstractAndTableCitationsAndManualPresets(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Richter', 'given' => 'L.']], '2025', '✱Richter, L. (2025).', [
                CslRepositoryInterface::CITATIONS => ['Custom Alias, 2025'],
            ]),
        ];

        $front = '<abstract><p>Abstract citation (Richter, 2025).</p></abstract>';
        $body = '<table><tr><td>Richter (2025)</td><td><p>Custom Alias, 2025</p></td></tr></table>';

        $res = $this->runApaAutomark($body, $csl, $front);

        $expected = [
            ['rid' => 'bib1', 'text' => 'Richter, 2025'],
            ['rid' => 'bib1', 'text' => 'Richter (2025)'],
            ['rid' => 'bib1', 'text' => 'Custom Alias, 2025'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }

    public function testCorporateAcronymsBracketedCitationsSemicolonTypoAndAmpersandNarrative(): void
    {
        $csl = [
            $this->makeCsl([['family' => 'Organization', 'given' => 'World Health']], '2024', 'World Health Organization (2024). WHO-5.'),
            $this->makeCsl([['family' => 'Salud Pública', 'given' => 'Ministerio']], '2025', 'Ministerio de Salud Pública [MSP] (2025). Prevención.'),
            $this->makeCsl([['family' => 'Commission', 'given' => 'International Test']], '2017', 'International Test Commission. (2017). Guidelines.'),
            $this->makeCsl([['family' => 'Gilboa-Schechtman', 'given' => 'E.'], ['family' => 'Huppert', 'given' => 'J. D.'], ['family' => 'Ginat-Frolich', 'given' => 'R.']], '2023', 'Gilboa-Schechtman, E., Huppert, J. D., & Ginat-Frolich, R. (2023).'),
            $this->makeCsl([['family' => 'Lipkus', 'given' => 'I.'], ['family' => 'Dalbert', 'given' => 'C.'], ['family' => 'Siegler', 'given' => 'I.']], '1996', 'Lipkus, I., Dalbert, C., & Siegler, I. (1996).'),
            $this->makeCsl([['family' => 'Bergman', 'given' => 'Y. S.'], ['family' => 'Bodner', 'given' => 'E.']], '2022', '✱Bergman, Y. S. y Bodner, E. (2022).'),
        ];

        $body = '<p>Acronyms (WHO, 2024; MSP, 2025; ITC, 2017) and ITC (2017) guidelines. '
            . 'Semicolon typo (Gilboa-Schechtman et al.; 2023). '
            . 'Bracketed inside parens (Belief in a Just World [Lipkus et al., 1996]).</p>'
            . '<table><tr><td>Bergman &amp; Bodner (2022)</td></tr></table>';

        $res = $this->runApaAutomark($body, $csl);

        $expected = [
            ['rid' => 'bib1', 'text' => 'WHO, 2024'],
            ['rid' => 'bib2', 'text' => 'MSP, 2025'],
            ['rid' => 'bib3', 'text' => 'ITC, 2017'],
            ['rid' => 'bib3', 'text' => 'ITC (2017)'],
            ['rid' => 'bib4', 'text' => 'Gilboa-Schechtman et al.; 2023'],
            ['rid' => 'bib5', 'text' => 'Lipkus et al., 1996'],
            ['rid' => 'bib6', 'text' => 'Bergman & Bodner (2022)'],
        ];
        $this->assertSame($expected, $res['xrefs']);
    }
}
