<?php

namespace App\Service\DocConversion\App;

use App\Service\DocConversion\Dom\FileExistsException;
use App\Service\DocConversion\Dom\FileNotFoundException;
use App\Service\DocConversion\Dom\FileNotReadableException;
use InvalidArgumentException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use ZipArchive;

class JatsPublisherV2 implements LoggerAwareInterface
{
    const CONVERSION_ERROR      = 'Error converting document.';

    private LoggerInterface $logger;
    private Filesystem $fs;

    /** @var string command to run the publisher script (node) */
    private string $nodeBin;
    
    /** @var string script path (index.js) */
    private string $scriptPath;

    /** @var string templates directory */
    private string $templatesDir;

    private float $timeout;
    private bool $throw;

    public function __construct(
        string $scriptPath = '/opt/doc2jats-pipeline/format-jats/bin/index.js',
        string $templatesDir = '/opt/doc2jats-pipeline/format-jats/templates',
        string $nodeBin = 'node',
        float $conversionTimeout = 0,
        bool $throw = false
    ){
        $this->scriptPath = $scriptPath;
        $this->templatesDir = $templatesDir;
        $this->nodeBin = $nodeBin;
        $this->timeout = $conversionTimeout;
        $this->throw = $throw;

        $this->logger = new NullLogger();
        $this->fs = new Filesystem();
    }

    /**
     * Publish a JATS XML file to html and pdf.
     *
     * @param string $inputXml the input xml file
     * @param string $theme the theme to use
     * @param string|string[]|null $configJsonPath path (or ordered list of paths) to config json file(s)
     * @param string $outputDir output directory
     * @param string $format The output format (html, pdf, all)
     * @param bool $preview Generate a preview HTML wrapper
     * @return bool true if success
     */
    public function __invoke(string $inputXml, string $theme, $configJsonPath, string $outputDir, string $format = 'all', bool $preview = false): bool
    {
        if (!file_exists($inputXml)) {
            throw new FileNotFoundException($inputXml);
        }
        if (!is_readable($inputXml)) {
            throw new FileNotReadableException($inputXml);
        }

        // Prepare the command
        $cmd = [ 
            $this->nodeBin, 
            $this->scriptPath, 
            $inputXml,
            '--theme', $theme,
            '--out', $outputDir,
            '--templates-dir', $this->templatesDir
        ];

        if ($format === 'html') {
            $cmd[] = '--html';
        } elseif ($format === 'pdf') {
            $cmd[] = '--pdf';
        } else {
            $cmd[] = '--all';
        }

        if ($preview) {
            $cmd[] = '--preview';
        }

        $configPaths = [];
        if (is_array($configJsonPath)) {
            $configPaths = $configJsonPath;
        } elseif (is_string($configJsonPath) && $configJsonPath !== '') {
            $configPaths = [$configJsonPath];
        }

        foreach ($configPaths as $cfgPath) {
            if (is_string($cfgPath) && $cfgPath !== '' && file_exists($cfgPath)) {
                $cmd[] = '--config';
                $cmd[] = $cfgPath;
            }
        }

        $process = new Process($cmd);
        $process->setTimeout($this->timeout > 0 ? $this->timeout : 600);

        try {
            // Run the command
            $process->mustRun();
            $this->logger->info("format-jats output: " . $process->getOutput());
        } catch (ProcessFailedException $exception) {
            $this->logger->error(self::CONVERSION_ERROR, [
                'command' => implode(' ', $cmd),
                'stderr'  => $process->getErrorOutput(),
                'stdout'  => $process->getOutput(),
                'exception' => $exception->getMessage(),
            ]);
            if ($this->throw) {
                throw new RuntimeException(
                    self::CONVERSION_ERROR.' '.$exception->getMessage()."\n".$process->getErrorOutput()
                );
            }
            return false;
        } catch (TimeoutException | RuntimeException | IOException $exception) {
            // Other errors
            $this->logger->error(self::CONVERSION_ERROR, [
                'command' => implode(' ', $cmd),
                'exception' => $exception->getMessage(),
            ]);
            if ($this->throw) {
                throw new RuntimeException(self::CONVERSION_ERROR.' '.$exception->getMessage());
            }
            return false;
        }

        return $process->isSuccessful();
    }

    /**
     * Discover available themes in templatesDir and return each theme's
     * effective default config.json (merging base/config.json + <theme>/config.json).
     *
     * @return array<string, array{config: array<string, mixed>}>
     */
    public function getThemesConfig(): array
    {
        if (!is_dir($this->templatesDir)) {
            return [];
        }

        $entries = scandir($this->templatesDir);
        if (!is_array($entries)) {
            return [];
        }

        $themeNames = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $dir = $this->templatesDir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($dir)) {
                $themeNames[] = $entry;
            }
        }

        usort($themeNames, function (string $a, string $b): int {
            if ($a === 'base') {
                return -1;
            }
            if ($b === 'base') {
                return 1;
            }
            return strcmp($a, $b);
        });

        $baseConfig = $this->readConfigFile($this->templatesDir . DIRECTORY_SEPARATOR . 'base' . DIRECTORY_SEPARATOR . 'config.json');

        $themes = [];
        foreach ($themeNames as $name) {
            $themeConfig = $this->readConfigFile($this->templatesDir . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'config.json');
            $merged = ($name === 'base')
                ? $this->mergeConfigs($baseConfig)
                : $this->mergeConfigs($baseConfig, $themeConfig);

            $themes[$name] = [
                'config' => $merged,
            ];
        }

        return $themes;
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfigFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Merge PdfConfig arrays in order (matching format-jats mergePdfConfigs).
     *
     * @param array<string, mixed> ...$configs
     * @return array<string, mixed>
     */
    private function mergeConfigs(array ...$configs): array
    {
        $result = [];
        foreach ($configs as $cfg) {
            foreach ($cfg as $key => $value) {
                if ($value === null) {
                    continue;
                }
                if ($key === 'elements' && is_array($value)) {
                    $mergedElements = isset($result['elements']) && is_array($result['elements'])
                        ? $result['elements']
                        : [];
                    foreach ($value as $elId => $elOpts) {
                        if (is_array($elOpts)) {
                            $mergedElements[$elId] = array_merge(
                                isset($mergedElements[$elId]) && is_array($mergedElements[$elId]) ? $mergedElements[$elId] : [],
                                $elOpts
                            );
                        }
                    }
                    $result['elements'] = $mergedElements;
                } elseif ($key === 'note-tag' || $key === 'note_tag') {
                    $result['note-tag'] = $value;
                    unset($result['note_tag']);
                } else {
                    $result[$key] = $value;
                }
            }
        }
        return $result;
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }
}
