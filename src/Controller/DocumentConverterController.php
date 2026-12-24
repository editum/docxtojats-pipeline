<?php

namespace App\Controller;

use App\Form\DocToJatsFormType;
use App\Form\UploadDocFileFormType;
use App\Form\UploadDocPdfFileFormType;
use App\Form\UploadZipFileType;
use App\Service\DocConversion\App\Anonymizer;
use App\Service\DocConversion\App\DocxConverter;
use App\Service\DocConversion\App\JatsConverter;
use App\Service\DocConversion\App\JatsPublisher;
use App\Service\DocConversion\App\PdfConverter;
use App\Service\DocConversion\App\JatsConverterOptions;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Annotation\Route;

/**
 * @Route("/doc", name="app_document_converter_")
 */
class DocumentConverterController extends AbstractController implements LoggerAwareInterface
{
    private LoggerInterface $logger;
    private Filesystem $filesystem;
    private EventDispatcherInterface $eventDispatcher;
    private string $tmpdir;

    public function __construct(EventDispatcherInterface $eventDispatcher, ?string $tmpdir = null)
    {
        $this->logger = new NullLogger();
        $this->filesystem = new Filesystem();
        $this->eventDispatcher = $eventDispatcher;
        $this->tmpdir = $tmpdir ?? sys_get_temp_dir().DIRECTORY_SEPARATOR.'conversions';
    }

    /**
     * Service health.
     * @Route("/", name="status")
     */
    public function index(): JsonResponse
    {
        return $this->json([
            'success' => true,
            'message' => 'It just works!',
        ]);
    }

    /**
     * Anonymizer.
     * Converts documents to PDF and strips all data.
     * @Route("/anonymizer", name="anonymizer")
     */
    public function anonymizer(Request $request, Anonymizer $anonymizer, PdfConverter $pdfConverter): Response
    {
        // Create the form
        $form = $this->createForm(UploadDocPdfFileFormType::class);
        $form->handleRequest($request);

        // Anonymize file
        $response = $this->downloadFile(
            $request,
            $form,
            'form.html.twig',
            [
                'title' => 'Anonymizer',
                'form' => $form
            ],
            function(UploadedFile $file, string $workdir) use ($anonymizer, $pdfConverter) :string {
                $ext = $file->getClientOriginalExtension();
                if ('pdf' === $ext) {
                    $outputfile = $file->getPathname();
                // Convert to pdf before anonymize
                } else {
                    $inputfile = $file->getPathname();
                    $outputfile = pathinfo($file->getClientOriginalName())['filename'].'.pdf';
                    $pdfConverter($inputfile, $outputfile);
                }
                $anonymizer($outputfile);
                return $outputfile;
        });
        return $response;
    }

    /**
     * Normalizer.
     * Converts/clean documents and returns a docx.
     * @Route("/normalizer", name="normalizer")
     */
    public function normalizer(Request $request, DocxConverter $normalizer): Response
    {
        // Create the form
        $form = $this->createForm(UploadDocFileFormType::class);
        $form->handleRequest($request);

        // Normalize file
        $response = $this->downloadFile(
            $request,
            $form,
            'form.html.twig',
            [
                'title' => 'Normalizer',
                'form' => $form
            ],
            function(UploadedFile $file, string $workdir) use ($normalizer) :string {
                $inputfile = $file->getPathname();
                $outputfile = pathinfo($file->getClientOriginalName())['filename'].'.docx';
                $normalizer($inputfile, $outputfile);
                return $outputfile;
        });
        return $response;
    }

    /**
     * Jats converter.
     * Converts documents to jats.
     * @Route("/tojats", name="tojats")
     */
    public function tojats(Request $request, JatsConverter $jatsConverter, JatsConverterOptions $options)
    {
        // Create the form
        $form = $this->createForm(DocToJatsFormType::class);
        $form->handleRequest($request);

        // Doc2jats
        $response = $this->downloadFile(
            $request,
            $form,
            'form.html.twig',
            [
                'title' => 'ToJats',
                'form' => $form
            ],
            function(UploadedFile $file , string $workdir) use ($jatsConverter, $options, $form) :string {
                $data = $form->getData();
                $normalize = $data['normalize'] ?? false;
                unset($data['normalize']);
                foreach ($data as $option => $value) {
                    $options->set($option, $value);
                }
                /** @var UploadedFile $biblographyFile the uploaded file with the references */
                if ($biblographyFile = $form->get(JatsConverterOptions::BIBLIOGRAPHY_FILE)->getData()) {
                    $filePath = $biblographyFile->getPathname();
                    // REVIEW: Anystyle is sensible to the extension: add the extension to the file
                    if ($ext = $biblographyFile->getClientOriginalExtension()) {
                        $tmp = "{$filePath}.{$ext}";
                        rename($filePath, $tmp);
                        $filePath = $tmp;
                        // Delete file when done
                        register_shutdown_function(function() use ($filePath) {
                            if (file_exists($filePath)) {
                                unlink($filePath);
                            }
                        });
                    }
                    $options->set(JatsConverterOptions::BIBLIOGRAPHY_FILE, $filePath);
                }
                /** @var UploadedFile $frontFile the uploaded file with the front */
                if ($frontFile = $form->get(JatsConverterOptions::FRONT_XML_FILE)->getData()) {
                    $options->set(JatsConverterOptions::FRONT_XML_FILE, $frontFile->getPathname());
                }
                /** @var UploadedFile $xmlPatchesFile the uploaded JSON file with XML patches */
                if ($xmlPatchesFile = $form->get(JatsConverterOptions::XML_PATCHES_FILE)->getData()) {
                    $options->set(JatsConverterOptions::XML_PATCHES_FILE, $xmlPatchesFile->getPathname());
                }
                $inputFile = $file->getPathname();
                $outputFile = pathinfo($file->getClientOriginalName())['filename'].'.zip';
                $options->archive = true;

                $jatsConverter($inputFile, $outputFile, $normalize, true);
                return $outputFile;
            }
        );

        return $response;
    }

    /**
     * Jats publisher.
     * Publishes a jats to html and pdf and returns a zip file.
     * NOTE: The xml must be in the root of the zip file.
     * @Route("/jatsPublisher", name="jatsPublisher")
     */
    public function jatsPublisher(Request $request, JatsPublisher $jatsPublisher)
    {
        // Create the form
        $form = $this->createForm(UploadZipFileType::class);
        $form->handleRequest($request);

        $response = $this->downloadFile(
            $request,
            $form,
            'form.html.twig',
            [
                'title' => 'JatsPublisher',
                'description' => 'Publish the jat document to html and pdf. The zip file must include the images.',
                'form' => $form
            ],
            function(UploadedFile $uploadedFile, string $workdir) use ($jatsPublisher) :string {
                // Extract archive to woking dir
                $inputZip = new \ZipArchive();
                if ($inputZip->open($uploadedFile->getPathname()) !== true) {
                    throw new \RuntimeException('Unable to open ZIP file');
                }
                if (!$inputZip->extractTo($workdir)) {
                    $inputZip->close();
                    throw new \RuntimeException('Failed to extract ZIP');
                }
                $inputZip->close();

                // Search the xml
                //$files = glob($workdir . DIRECTORY_SEPARATOR . '*.xml');
                $files = [];
                foreach (scandir($workdir) as $file) {
                    if (preg_match('/\.xml$/i', $file)) {
                        $files[] = $workdir . DIRECTORY_SEPARATOR . $file;
                    }
                }

                if (empty($files)) {
                    throw new \RuntimeException("No JATS XML document found in ZIP file");
                }

                if (count($files) > 1) {
                    throw new \RuntimeException('Only one JATS XML document was expected');
                }

                $jatsFile = $files[0];

                // Publish
                $jatsPublisher($jatsFile, true);

                // Archive the output
                $outputName = basename($jatsFile, '.xml') . '.zip';
                $outputZip = new \ZipArchive();

                if (! $outputZip->open($outputName, \ZipArchive::CREATE)) {
                    throw new \RuntimeException('Failed to create ZIP file');
                }

                foreach (JatsPublisher::OUTPUT_FILES as $f) {
                    $outputZip->addFile($workdir . DIRECTORY_SEPARATOR . $f, $f);
                }

                $outputZip->close();

                return $outputName;
            }
        );

        return $response;
    }

    /**
     * Start an asynchronous JatsPublisher V2 job so reverse proxies with tight
     * timeouts (e.g. 30s) never hit 504 Gateway Timeout during PDF rendering.
     *
     * @Route("/jatsPublisherV2/jobs", name="jatsPublisherV2CreateJob", methods={"POST"})
     */
    public function jatsPublisherV2CreateJob(Request $request): JsonResponse
    {
        $form = $this->createForm(\App\Form\UploadJatsPublisherV2FormType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            return $this->json(['success' => false, 'errors' => 'Form not submitted.'], Response::HTTP_BAD_REQUEST);
        }
        if (!$form->isValid()) {
            return $this->json(['success' => false, 'errors' => $this->getFormErrors($form)], Response::HTTP_BAD_REQUEST);
        }

        $jobsBaseDir = $this->getPublisherV2JobsDir();
        $this->cleanupStaleJobs($jobsBaseDir);

        $jobId = bin2hex(random_bytes(16));
        $jobDir = $jobsBaseDir . DIRECTORY_SEPARATOR . $jobId;
        $workDir = $jobDir . DIRECTORY_SEPARATOR . 'work';
        $templatesDir = $jobDir . DIRECTORY_SEPARATOR . 'templates';

        try {
            $this->filesystem->mkdir([$workDir, $templatesDir]);

            /** @var UploadedFile $uploadedFile */
            $uploadedFile = $form->get('inputFile')->getData();
            $this->extractZipSafely($uploadedFile->getPathname(), $workDir);

            /** @var UploadedFile|null $themeFile */
            $themeFile = $form->get('themeFile')->getData();
            if (!$themeFile) {
                throw new \RuntimeException('Missing required themeFile ZIP bundle');
            }
            $this->extractZipSafely($themeFile->getPathname(), $templatesDir);

            $files = [];
            foreach (scandir($workDir) as $file) {
                if (preg_match('/\.xml$/i', $file) && is_file($workDir . DIRECTORY_SEPARATOR . $file)) {
                    $files[] = $workDir . DIRECTORY_SEPARATOR . $file;
                }
            }
            if (empty($files)) {
                throw new \RuntimeException('No JATS XML document found in ZIP file');
            }
            if (count($files) > 1) {
                throw new \RuntimeException('Only one JATS XML document was expected');
            }

            $jatsFile = $files[0];
            $theme = trim((string) ($form->get('theme')->getData() ?? 'base'));
            if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) {
                throw new \RuntimeException('Invalid theme name');
            }
            if (!is_dir($templatesDir . DIRECTORY_SEPARATOR . 'base')) {
                throw new \RuntimeException('Theme bundle is missing the required "base" directory');
            }
            if ($theme !== 'base' && !is_dir($templatesDir . DIRECTORY_SEPARATOR . $theme)) {
                throw new \RuntimeException(sprintf('Theme "%s" not found in uploaded theme bundle', $theme));
            }

            $format = $form->has('format') ? ($form->get('format')->getData() ?? 'all') : 'all';
            $preview = $form->has('preview') ? (bool) $form->get('preview')->getData() : false;

            $configPaths = [];
            if ($form->has('issueConfigFile') && ($issueConfigFile = $form->get('issueConfigFile')->getData())) {
                $dest = $jobDir . DIRECTORY_SEPARATOR . 'issue_config.json';
                copy($issueConfigFile->getPathname(), $dest);
                $configPaths[] = $dest;
            }
            if ($configFile = $form->get('configFile')->getData()) {
                $dest = $jobDir . DIRECTORY_SEPARATOR . 'article_config.json';
                copy($configFile->getPathname(), $dest);
                $configPaths[] = $dest;
            }

            $meta = [
                'jatsFile' => $jatsFile,
                'theme' => $theme,
                'templatesDir' => $templatesDir,
                'format' => $format,
                'preview' => $preview,
                'configPaths' => $configPaths,
                'outputName' => basename($jatsFile, '.xml') . '.zip',
                'createdAt' => time(),
            ];
            file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'status.json', json_encode([
                'status' => 'running',
                'startedAt' => time(),
            ]));

            $phpBin = $this->resolvePhpCliBinary();
            $consolePath = $this->getParameter('kernel.project_dir') . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'console';
            $workerLog = $jobDir . DIRECTORY_SEPARATOR . 'worker.log';
            $cmd = sprintf(
                'nohup %s %s jats:publisher-v2:job %s > %s 2>&1 < /dev/null &',
                escapeshellarg($phpBin),
                escapeshellarg($consolePath),
                escapeshellarg($jobId),
                escapeshellarg($workerLog)
            );
            exec($cmd);

            return $this->json([
                'success' => true,
                'jobId' => $jobId,
                'status' => 'running',
            ], Response::HTTP_ACCEPTED);
        } catch (\Throwable $e) {
            $this->filesystem->remove($jobDir);
            $this->logger->error('Failed to start JatsPublisherV2 job: ' . $e->getMessage());
            return $this->json([
                'success' => false,
                'errors' => $this->getCommandErrors($e->getMessage()),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Poll the status of an asynchronous JatsPublisher V2 job.
     *
     * @Route("/jatsPublisherV2/jobs/{jobId}", name="jatsPublisherV2JobStatus", methods={"GET"}, requirements={"jobId"="[a-f0-9]{16,64}"})
     */
    public function jatsPublisherV2JobStatus(string $jobId): JsonResponse
    {
        $jobDir = $this->getPublisherV2JobsDir() . DIRECTORY_SEPARATOR . $jobId;
        $statusPath = $jobDir . DIRECTORY_SEPARATOR . 'status.json';

        if (!is_file($statusPath)) {
            return $this->json(['success' => false, 'errors' => 'Job not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode((string) file_get_contents($statusPath), true);
        if (!is_array($data)) {
            return $this->json(['success' => true, 'jobId' => $jobId, 'status' => 'running']);
        }

        return $this->json([
            'success' => true,
            'jobId' => $jobId,
            'status' => $data['status'] ?? 'running',
            'error' => $data['error'] ?? null,
        ]);
    }

    /**
     * Download the resulting ZIP of a finished JatsPublisher V2 job and clean up.
     *
     * @Route("/jatsPublisherV2/jobs/{jobId}/download", name="jatsPublisherV2JobDownload", methods={"GET"}, requirements={"jobId"="[a-f0-9]{16,64}"})
     */
    public function jatsPublisherV2JobDownload(string $jobId): Response
    {
        $jobDir = $this->getPublisherV2JobsDir() . DIRECTORY_SEPARATOR . $jobId;
        $statusPath = $jobDir . DIRECTORY_SEPARATOR . 'status.json';
        $outputZipPath = $jobDir . DIRECTORY_SEPARATOR . 'output.zip';

        if (!is_file($statusPath)) {
            return $this->json(['success' => false, 'errors' => 'Job not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode((string) file_get_contents($statusPath), true);
        if (!is_array($data) || ($data['status'] ?? '') !== 'done' || !is_file($outputZipPath)) {
            return $this->json([
                'success' => false,
                'errors' => $data['error'] ?? 'Job output is not ready.',
            ], Response::HTTP_CONFLICT);
        }

        $outputName = $data['outputName'] ?? 'article.zip';
        $this->eventDispatcher->addListener(KernelEvents::TERMINATE, function () use ($jobDir) {
            $this->filesystem->remove($jobDir);
        });

        $response = new BinaryFileResponse($outputZipPath);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($outputName));
        return $response;
    }

    private function getPublisherV2JobsDir(): string
    {
        return $this->tmpdir . DIRECTORY_SEPARATOR . 'jobs';
    }

    private function cleanupStaleJobs(string $jobsBaseDir): void
    {
        if (!is_dir($jobsBaseDir)) {
            return;
        }
        $threshold = time() - 7200;
        foreach (array_diff(scandir($jobsBaseDir) ?: [], ['.', '..']) as $entry) {
            $path = $jobsBaseDir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && @filemtime($path) < $threshold) {
                $this->filesystem->remove($path);
            }
        }
    }

    private function extractZipSafely(string $zipPath, string $destDir): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Unable to open ZIP file');
        }
        $realDest = realpath($destDir);
        if ($realDest === false) {
            $zip->close();
            throw new \RuntimeException('Destination directory does not exist');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || strpos($name, '..') !== false || strpos($name, "\0") !== false) {
                $zip->close();
                throw new \RuntimeException('Invalid path in ZIP archive');
            }
            $canonical = Path::canonicalize($realDest . DIRECTORY_SEPARATOR . ltrim($name, '/\\'));
            if ($canonical !== $realDest && strpos($canonical, $realDest . DIRECTORY_SEPARATOR) !== 0) {
                $zip->close();
                throw new \RuntimeException('ZIP entry escapes working directory');
            }
        }

        if (!$zip->extractTo($destDir)) {
            $zip->close();
            throw new \RuntimeException('Failed to extract ZIP');
        }
        $zip->close();
    }

    private function resolvePhpCliBinary(): string
    {
        foreach (['/usr/local/bin/php', '/usr/bin/php', '/opt/homebrew/bin/php'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return 'php';
    }

    /**
     * Jats publisher V2.
     * Publishes a jats to html and pdf and returns a zip file with 'pubs/' dir inside.
     * NOTE: The xml must be in the root of the zip file.
     * @Route("/jatsPublisherV2", name="jatsPublisherV2")
     */
    public function jatsPublisherV2(Request $request, \App\Service\DocConversion\App\JatsPublisherV2 $jatsPublisherV2)
    {
        // Create the form
        $form = $this->createForm(\App\Form\UploadJatsPublisherV2FormType::class);
        $form->handleRequest($request);

        $response = $this->downloadFile(
            $request,
            $form,
            'form.html.twig',
            [
                'title' => 'JatsPublisher V2',
                'description' => 'Publish the jats document to html and pdf. The zip file must include the images.',
                'form' => $form
            ],
            function(UploadedFile $uploadedFile, string $workdir) use ($jatsPublisherV2, $form) :string {
                // Extract article archive safely
                $this->extractZipSafely($uploadedFile->getPathname(), $workdir);

                // Extract caller-supplied theme bundle safely
                /** @var UploadedFile|null $themeFile */
                $themeFile = $form->get('themeFile')->getData();
                if (!$themeFile) {
                    throw new \RuntimeException('Missing required themeFile ZIP bundle');
                }
                $templatesDir = $workdir . DIRECTORY_SEPARATOR . '_templates';
                $this->filesystem->mkdir($templatesDir);
                $this->extractZipSafely($themeFile->getPathname(), $templatesDir);

                // Search the xml
                $files = [];
                foreach (scandir($workdir) as $file) {
                    if (preg_match('/\.xml$/i', $file) && is_file($workdir . DIRECTORY_SEPARATOR . $file)) {
                        $files[] = $workdir . DIRECTORY_SEPARATOR . $file;
                    }
                }

                if (empty($files)) {
                    throw new \RuntimeException("No JATS XML document found in ZIP file");
                }

                if (count($files) > 1) {
                    throw new \RuntimeException('Only one JATS XML document was expected');
                }

                $jatsFile = $files[0];

                // Get theme, config(s) and format
                $theme = trim((string) ($form->get('theme')->getData() ?? 'base'));
                if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) {
                    throw new \RuntimeException('Invalid theme name');
                }
                if (!is_dir($templatesDir . DIRECTORY_SEPARATOR . 'base')) {
                    throw new \RuntimeException('Theme bundle is missing the required "base" directory');
                }
                if ($theme !== 'base' && !is_dir($templatesDir . DIRECTORY_SEPARATOR . $theme)) {
                    throw new \RuntimeException(sprintf('Theme "%s" not found in uploaded theme bundle', $theme));
                }

                $format = $form->has('format') ? ($form->get('format')->getData() ?? 'all') : 'all';
                $preview = $form->has('preview') ? (bool) $form->get('preview')->getData() : false;
                $configPaths = [];
                if ($form->has('issueConfigFile') && ($issueConfigFile = $form->get('issueConfigFile')->getData())) {
                    $configPaths[] = $issueConfigFile->getPathname();
                }
                if ($configFile = $form->get('configFile')->getData()) {
                    $configPaths[] = $configFile->getPathname();
                }

                $outputDir = $workdir . DIRECTORY_SEPARATOR . 'pubs';

                // Publish V2 using the uploaded theme bundle (never local templates)
                if (!$jatsPublisherV2($jatsFile, $theme, $configPaths, $outputDir, $format, $preview, $templatesDir)) {
                    throw new \RuntimeException('Failed to convert JATS document');
                }

                // Archive the output
                $outputName = basename($jatsFile, '.xml') . '.zip';
                $outputZip = new \ZipArchive();

                if (! $outputZip->open($outputName, \ZipArchive::CREATE)) {
                    throw new \RuntimeException('Failed to create ZIP file');
                }

                // Add everything in pubs to the zip, under the pubs/ folder
                $this->addDirToZip($outputDir, $outputZip, 'pubs');
                $outputZip->close();

                return $outputName;
            }
        );

        return $response;
    }

    private function addDirToZip(string $dir, \ZipArchive $zip, string $basePath = '')
    {
        $realDir = realpath($dir) ?: $dir;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($realDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        // Add the base directory itself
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

    /**
     * Auxiliar function to get the 'inputFile' from a form and return a file calling a callback function.
     * It will create a temporal directory and change to it.
     * The file in the response will have the name returned by the callback.
     * Flags url:
     *  - noattachment: will not return the file as an attachment
     *
     * @param Request $request
     * @param FormInterface $form
     * @param string $view template to render
     * @param array $parameters with the template parameters
     * @param callable $callback function (UploadedFile $file, string $workdir): string with the output file
     * @param ?callable $onFailure alternative callable to render errors
     * @return null|JsonResponse|BinaryFileResponse null when the form is not submitted, JsonResponse on error
     */
    private function downloadFile(
        Request $request,
        FormInterface $form,
        string $view,
        array $parameters,
        callable $callback,
        ?callable $onFailure = null
    ): ?Response {
        // Consider is an api call when the header Accept contains application/json
        $acceptTypes = array_map('trim', explode(',', $request->headers->get('Accept')));
        $isApiCall = false;
        foreach ($acceptTypes as $type) {
            if (str_starts_with($type, 'application/json')) {
                $this->logger->debug('Api call');
                $isApiCall = true;
                break;
            }
        }

        // Function to show errors, it will render a json or template depending onf the header Accept
        if (! $onFailure) {
            $onFailure = function ($message, int $code = Response::HTTP_BAD_REQUEST) use ($isApiCall, $form, $view, $parameters): Response {
                if ($isApiCall) {
                    return $this->json(['success' => false, 'errors' => $message], $code);
                }
                if (is_string($message)) {
                    $form->addError(new FormError($message));
                }
                return $this->renderForm($view, $parameters);
            };
        }

        // Render form
        if (! $form->isSubmitted()) {
            if ($isApiCall) {
                $this->logger->error('Form not submitted.');
                return $onFailure('Form not submitted.', Response::HTTP_BAD_REQUEST);
            }
            return $this->renderForm($view, $parameters);
        }

        // Render form with errors
        // TODO add validation callback
        if (! $form->isValid()) {
            $errors = $this->getFormErrors($form);
            if ($isApiCall) {
                try {
                    $this->logger->error(json_encode($errors));
                } catch (\Throwable $th) {
                    $this->logger->error(serialize($errors));
                }
            }
            return $onFailure($errors, Response::HTTP_BAD_REQUEST);
        }

        $data = $form->getData();
        /** @var UploadedFile the uploaded file */
        $inputFile = $form->get('inputFile')->getData();
        /** @var string original uploaded file name */
        $name = $inputFile->getClientOriginalName();
        /** @var string current temporal working directory */
        $workdir = $this->tmpdir.DIRECTORY_SEPARATOR.pathinfo($inputFile->getPathname())['basename'];
        $workdir = Path::canonicalize($workdir);
        /** @var array for log purposes */
        $logContext = [
            'name' => $name,
            'file' => $inputFile->getPathname(),
            'work_dir' => $workdir,
        ];

        // Create and chdir to work directory, it will deleted when the work is done
        try {
            $this->filesystem->mkdir($workdir);
            if (! chdir($workdir)) {
                throw new \Exception("Unable to set current directory.", 1);
            }
            // Delete the working directory after the file has been sent
            $this->eventDispatcher->addListener(KernelEvents::TERMINATE, function () use ($workdir, $logContext) {
                $this->logger->debug('Cleaning conversion working directory.', $logContext);
                $this->filesystem->remove($workdir);
            });
        } catch (\Throwable $th) {
            $this->logger->error($th->getMessage());
            return $onFailure('Error creating temporal working directory.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Do the conversion using the callback
        try {
            $this->logger->info('Starting conversion.', $logContext);
            ob_start();
            try {
                $outputFile = $callback($inputFile, $workdir);
            } finally {
                ob_end_clean();
            }
            if (! $this->filesystem->exists($outputFile)) {
                throw new \RuntimeException('Error converting file.');
            }
        } catch (\Throwable $th) {
            // Conversion failed
            $errors = $this->getCommandErrors($th->getMessage());
            $this->logger->error($errors, $logContext);
            return $onFailure($errors, Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Conversion successful, return the file as attachment with same name
        $this->logger->info('Conversion success: '.$outputFile, $logContext);
        $response = (new BinaryFileResponse($outputFile))->deleteFileAfterSend(true);
        return $isApiCall ? $response : $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $outputFile);
    }

    /**
     * Cleans the error output from a command.
     * @param string $str the error
     * @return string
     */
    private function getCommandErrors(string $errors): string
    {
        return trim(str_replace('\n','\\n', $errors));
    }

    /**
     * Gets all errors from the form.
     */
    private function getFormErrors(FormInterface $form): array
    {
        $errors = [];
        
        // Obtener errores de los campos del formulario
        foreach ($form->all() as $child) {
            if ($child->isSubmitted() && !$child->isValid()) {
                $errors[$child->getName()] = array_map(
                    fn($error) => $error->getMessage(),
                    iterator_to_array($child->getErrors())
                );
            }
        }

        // Obtener errores globales del formulario
        foreach ($form->getErrors() as $error) {
            $errors['form'][] = $error->getMessage();
        }

        return $errors;
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }
}
