<?php

namespace App\Command;

use App\Service\DocConversion\App\JatsPublisherV2;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Background worker command that executes an asynchronous JatsPublisherV2 job
 * created by POST /doc/jatsPublisherV2/jobs.
 */
class JatsPublisherV2JobCommand extends Command
{
    protected static $defaultName = 'jats:publisher-v2:job';
    protected static $defaultDescription = 'Execute an asynchronous JatsPublisherV2 job by job ID.';

    private JatsPublisherV2 $jatsPublisherV2;
    private Filesystem $filesystem;
    private string $jobsBaseDir;

    public function __construct(JatsPublisherV2 $jatsPublisherV2, ?string $tmpdir = null)
    {
        parent::__construct();
        $this->jatsPublisherV2 = $jatsPublisherV2;
        $this->filesystem = new Filesystem();
        $base = $tmpdir ?? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'conversions';
        $this->jobsBaseDir = $base . DIRECTORY_SEPARATOR . 'jobs';
    }

    protected function configure(): void
    {
        $this->addArgument('jobId', InputArgument::REQUIRED, 'Hex job identifier');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $jobId = (string) $input->getArgument('jobId');
        if (!preg_match('/^[a-f0-9]{16,64}$/', $jobId)) {
            $output->writeln('<error>Invalid job ID.</error>');
            return Command::FAILURE;
        }

        $jobDir = $this->jobsBaseDir . DIRECTORY_SEPARATOR . $jobId;
        $metaPath = $jobDir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!is_dir($jobDir) || !is_file($metaPath)) {
            $output->writeln('<error>Job directory or meta.json not found.</error>');
            return Command::FAILURE;
        }

        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta) || empty($meta['jatsFile'])) {
            $this->writeStatus($jobDir, [
                'status' => 'error',
                'error' => 'Invalid job metadata.',
            ]);
            return Command::FAILURE;
        }

        $workDir = $jobDir . DIRECTORY_SEPARATOR . 'work';
        $templatesDir = isset($meta['templatesDir']) ? (string) $meta['templatesDir'] : ($jobDir . DIRECTORY_SEPARATOR . 'templates');
        $outputDir = $workDir . DIRECTORY_SEPARATOR . 'pubs';

        try {
            $jatsFile = (string) $meta['jatsFile'];
            $theme = (string) ($meta['theme'] ?? 'base');
            $format = (string) ($meta['format'] ?? 'all');
            $preview = (bool) ($meta['preview'] ?? false);
            $configPaths = isset($meta['configPaths']) && is_array($meta['configPaths']) ? $meta['configPaths'] : [];
            $outputName = (string) ($meta['outputName'] ?? (basename($jatsFile, '.xml') . '.zip'));

            $ok = ($this->jatsPublisherV2)($jatsFile, $theme, $configPaths, $outputDir, $format, $preview, $templatesDir);
            if (!$ok || !is_dir($outputDir)) {
                throw new \RuntimeException('Failed to convert JATS document');
            }

            $outputZipPath = $jobDir . DIRECTORY_SEPARATOR . 'output.zip';
            $zip = new \ZipArchive();
            if ($zip->open($outputZipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Failed to create output ZIP file');
            }
            $this->addDirToZip($outputDir, $zip, 'pubs');
            $zip->close();

            $this->writeStatus($jobDir, [
                'status' => 'done',
                'outputName' => $outputName,
                'finishedAt' => time(),
            ]);

            // Remove intermediate input/output working tree and extracted theme bundle, keeping status.json + output.zip.
            $this->filesystem->remove([$workDir, $templatesDir]);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->writeStatus($jobDir, [
                'status' => 'error',
                'error' => trim($e->getMessage()) ?: 'Error converting document.',
                'finishedAt' => time(),
            ]);
            $this->filesystem->remove([$workDir, $templatesDir]);
            return Command::FAILURE;
        }
    }

    private function writeStatus(string $jobDir, array $payload): void
    {
        $tmpPath = $jobDir . DIRECTORY_SEPARATOR . 'status.json.tmp';
        $finalPath = $jobDir . DIRECTORY_SEPARATOR . 'status.json';
        file_put_contents($tmpPath, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmpPath, $finalPath);
    }

    private function addDirToZip(string $dir, \ZipArchive $zip, string $basePath = ''): void
    {
        $realDir = realpath($dir) ?: $dir;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($realDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        if ($basePath !== '') {
            $zip->addEmptyDir($basePath);
        }

        foreach ($files as $file) {
            $filePath = $file->getRealPath();
            $relativePath = $basePath !== ''
                ? $basePath . '/' . substr($filePath, strlen($realDir) + 1)
                : substr($filePath, strlen($realDir) + 1);

            if ($file->isDir()) {
                $zip->addEmptyDir($relativePath);
            } else {
                $zip->addFile($filePath, $relativePath);
            }
        }
    }
}
