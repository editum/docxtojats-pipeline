<?php

namespace App\Service\DocConversion\Inf;

use App\Service\DocConversion\Dom\ExternalCommand\PdfToPngInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class PdfToPng implements PdfToPngInterface
{
    private Filesystem $filesystem;
    private LoggerInterface $logger;
    private string $bin;
    private float $timeout;

    public function __construct(
        LoggerInterface $logger,
        string $pdftoppm = 'pdftoppm',
        float $conversionTimeout = 0
    ) {
        $this->filesystem = new Filesystem();
        $this->logger = $logger;
        $this->bin = $pdftoppm;
        $this->timeout = $conversionTimeout;
        assert($this->timeout >= 0);
    }

    public function __invoke(string $pdfPath, string $outputDir, int $dpi = 300): array
    {
        if (! $this->filesystem->exists($pdfPath)) {
            throw new InvalidArgumentException("Input PDF not found: $pdfPath");
        }
        if ($dpi < 72 || $dpi > 600) {
            throw new InvalidArgumentException("Invalid DPI value: $dpi");
        }

        if (! is_dir($outputDir)) {
            $this->filesystem->mkdir($outputDir);
        }

        $prefix = rtrim($outputDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'page';
        $cmd = [$this->bin, '-png', '-r', (string) $dpi, $pdfPath, $prefix];

        $process = new Process($cmd);
        if ($this->timeout > 0) {
            $process->setTimeout($this->timeout);
        }

        try {
            $process->mustRun();
        } catch (ProcessFailedException | ProcessTimedOutException $exception) {
            $this->logger->error('Error converting PDF pages to PNG.', [
                'command' => implode(' ', $cmd),
                'exception' => $exception->getMessage(),
            ]);
            throw new RuntimeException('Error converting PDF to PNG: ' . $exception->getMessage(), 0, $exception);
        }

        $files = glob($prefix . '-*.png') ?: [];
        usort($files, function (string $a, string $b): int {
            return strnatcmp(basename($a), basename($b));
        });

        return $files;
    }
}
