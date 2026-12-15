<?php

namespace App\Tests\Jats;

use App\Service\DocConversion\App\JatsPublisherV2;
use App\Validator\File as FileConstraint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class JatsPublisherV2Test extends TestCase
{
    public function testGetThemesConfigDiscoversBundledTemplates(): void
    {
        $templatesDir = dirname(__DIR__, 2) . '/format-jats/templates';
        $publisher = new JatsPublisherV2('/nonexistent/index.js', $templatesDir);

        $themes = $publisher->getThemesConfig();

        $this->assertArrayHasKey('base', $themes);
        $this->assertArrayHasKey('analesps', $themes);
        $this->assertSame('base', array_key_first($themes));

        $analespsConfig = $themes['analesps']['config'];
        $this->assertSame('#one-line-authors-compact#', $analespsConfig['heading_text'] ?? null);
        $this->assertSame('<article-title>', $analespsConfig['heading_text_alt'] ?? null);
        $this->assertSame('center', $analespsConfig['heading_align'] ?? null);
        $this->assertSame('top-alternate', $analespsConfig['page_num_position'] ?? null);
        $this->assertSame('alternate', $analespsConfig['footer_align'] ?? null);
        $this->assertSame(1, $analespsConfig['columns'] ?? null);
    }

    public function testGetThemesConfigMergesBaseAndThemeConfigs(): void
    {
        $tmpDir = sys_get_temp_dir() . '/jatspub_themes_test_' . uniqid();
        mkdir($tmpDir . '/base', 0777, true);
        mkdir($tmpDir . '/custom', 0777, true);

        try {
            file_put_contents($tmpDir . '/base/config.json', json_encode([
                'heading_align' => 'left',
                'columns' => 2,
                'note_tag' => 'italic',
                'elements' => [
                    'tbl1' => ['style' => 'line-borders'],
                ],
            ]));
            file_put_contents($tmpDir . '/custom/config.json', json_encode([
                'heading_align' => 'center',
                'issue_title' => '(january-april)',
                'elements' => [
                    'tbl1' => ['scale' => 0.8],
                    'fig1' => ['float' => 'top'],
                ],
            ]));

            $publisher = new JatsPublisherV2('/nonexistent/index.js', $tmpDir);
            $themes = $publisher->getThemesConfig();

            $this->assertSame(['base', 'custom'], array_keys($themes));
            $this->assertSame('left', $themes['base']['config']['heading_align']);
            $this->assertSame('italic', $themes['base']['config']['note-tag']);
            $this->assertArrayNotHasKey('note_tag', $themes['base']['config']);

            $custom = $themes['custom']['config'];
            $this->assertSame('center', $custom['heading_align']);
            $this->assertSame(2, $custom['columns']);
            $this->assertSame('(january-april)', $custom['issue_title']);
            $this->assertSame('italic', $custom['note-tag']);
            $this->assertSame([
                'tbl1' => ['style' => 'line-borders', 'scale' => 0.8],
                'fig1' => ['float' => 'top'],
            ], $custom['elements']);
        } finally {
            @unlink($tmpDir . '/base/config.json');
            @unlink($tmpDir . '/custom/config.json');
            @rmdir($tmpDir . '/base');
            @rmdir($tmpDir . '/custom');
            @rmdir($tmpDir);
        }
    }

    public function testCustomFileConstraintAllowsNullWhenOptional(): void
    {
        $validator = Validation::createValidator();

        $optionalConstraint = new FileConstraint([
            'required' => false,
            'maxSize' => 5,
            'extensions' => ['json' => ['application/json', 'text/plain']],
        ]);
        $violations = $validator->validate(null, $optionalConstraint);
        $this->assertCount(0, $violations);

        $requiredConstraint = new FileConstraint([
            'maxSize' => 5,
            'extensions' => ['json' => ['application/json', 'text/plain']],
        ]);
        $requiredViolations = $validator->validate(null, $requiredConstraint);
        $this->assertCount(1, $requiredViolations);
    }
}
