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

    private float $timeout;
    private bool $throw;

    public function __construct(
        string $scriptPath = '/opt/doc2jats-pipeline/format-jats/bin/index.js',
        string $nodeBin = 'node',
        float $conversionTimeout = 0,
        bool $throw = false
    ){
        $this->scriptPath = $scriptPath;
        $this->nodeBin = $nodeBin;
        $this->timeout = $conversionTimeout;
        $this->throw = $throw;

        $this->logger = new NullLogger();
        $this->fs = new Filesystem();
    }

    /**
     * Publish a JATS XML file to html and pdf using a caller-supplied templates directory.
     *
     * @param string $inputXml the input xml file
     * @param string $theme the theme to use
     * @param string|string[]|null $configJsonPath path (or ordered list of paths) to config json file(s)
     * @param string $outputDir output directory
     * @param string $format The output format (html, pdf, all)
     * @param bool $preview Generate a preview HTML wrapper
     * @param string|null $templatesDir Directory containing extracted theme bundle (must include base/ and <theme>/)
     * @return bool true if success
     */
    public function __invoke(
        string $inputXml,
        string $theme,
        $configJsonPath,
        string $outputDir,
        string $format = 'all',
        bool $preview = false,
        ?string $templatesDir = null
    ): bool {
        if (!file_exists($inputXml)) {
            throw new FileNotFoundException($inputXml);
        }
        if (!is_readable($inputXml)) {
            throw new FileNotReadableException($inputXml);
        }
        if ($templatesDir === null || $templatesDir === '' || !is_dir($templatesDir . DIRECTORY_SEPARATOR . 'base')) {
            throw new InvalidArgumentException('A valid templates directory containing the "base" theme must be supplied.');
        }
        if ($theme !== 'base' && !is_dir($templatesDir . DIRECTORY_SEPARATOR . $theme)) {
            throw new InvalidArgumentException(sprintf('Theme "%s" was not found in the supplied theme bundle.', $theme));
        }

        // Prepare the command
        $cmd = [ 
            $this->nodeBin, 
            $this->scriptPath, 
            $inputXml,
            '--theme', $theme,
            '--out', $outputDir,
            '--templates-dir', $templatesDir
        ];

        $normalizedFormat = strtolower(trim($format));
        if ($normalizedFormat === '' || $normalizedFormat === 'all') {
            $cmd[] = '--all';
        } else {
            $tokens = array_unique(array_filter(array_map('trim', explode(',', $normalizedFormat))));
            $flagMap = [
                'html' => '--html',
                'pdf' => '--pdf',
                'epub' => '--epub',
                'epub-unpacked' => '--epub-unpacked',
            ];
            $addedFlags = 0;
            foreach ($tokens as $token) {
                if (isset($flagMap[$token])) {
                    $cmd[] = $flagMap[$token];
                    $addedFlags++;
                }
            }
            if ($addedFlags === 0) {
                $cmd[] = '--all';
            }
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

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }
}
