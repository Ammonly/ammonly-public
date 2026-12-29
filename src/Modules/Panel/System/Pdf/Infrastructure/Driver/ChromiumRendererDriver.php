<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Panel\System\Pdf\Domain\Exception\PdfRenderingException;
use Exception;

/**
 * High-performance Chromium Headless PDF Rendering Driver.
 *
 * Employs modern W3C CSS Paged Media standards, native CSS Flexbox, Grid,
 * variable webfonts, vector SVG rendering, and print-color-adjust color fidelity.
 * Supports both local headless Chromium binary execution and remote microservice backends (Gotenberg).
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Driver
 */
final class ChromiumRendererDriver implements PdfRendererDriverInterface
{
    public const array SUPPORTED_PDFA_FORMATS = ['PDF/A-1b', 'PDF/A-2b', 'PDF/A-3b'];

    /** @var string Accessibility profile Gotenberg 9 pairs with PDF/A-1, -2 and -3 in one remediate stage. */
    public const string PDFUA_PROFILE = 'PDF/UA-1';

    public const array CANDIDATE_PATHS = [
        // Linux / Unix / Container
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/snap/bin/chromium',
        // macOS
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
        // Windows
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    ];

    private ?string $resolvedBinary = null;
    private readonly ChromiumDocumentAssembler $documentAssembler;
    private readonly ChromiumProcessExecutor $processExecutor;

    /**
     * ChromiumRendererDriver constructor.
     *
     * @param PdfRendererDriverInterface|null $fallbackDriver   Fallback driver if Chromium is unavailable.
     * @param string|null                     $binaryPath       Explicit binary path override.
     * @param string|null                     $remoteUrl        Optional Gotenberg / HTTP microservice URL.
     * @param ChromiumDocumentAssembler|null  $documentAssembler Optional document assembler.
     * @param ChromiumProcessExecutor|null    $processExecutor  Optional process executor.
     */
    public function __construct(
        private readonly ?PdfRendererDriverInterface $fallbackDriver = null,
        private readonly ?string $binaryPath = null,
        private readonly ?string $remoteUrl = null,
        ?ChromiumDocumentAssembler $documentAssembler = null,
        ?ChromiumProcessExecutor $processExecutor = null
    ) {
        $this->documentAssembler = $documentAssembler ?? new ChromiumDocumentAssembler();
        $this->processExecutor = $processExecutor ?? new ChromiumProcessExecutor();
    }

    /**
     * Renders HTML content into PDF binary document using Chromium.
     *
     * @param string               $html    Composed HTML markup.
     * @param array<string, mixed> $options Rendering configuration options.
     * @return string Binary PDF document string.
     */
    public function renderPdf(string $html, array $options = []): string
    {
        $remote = $this->resolveRemoteUrl();
        if ($remote !== null) {
            try {
                return $this->renderViaRemote($remote, $html, $options);
            } catch (Exception $e) {
                if ($this->fallbackDriver === null) {
                    throw PdfRenderingException::renderingFailed($e->getMessage(), $e);
                }
            }
        }

        $binary = $this->resolveBinaryPath();
        if ($binary !== null) {
            try {
                return $this->renderViaCli($binary, $html, $options);
            } catch (Exception $e) {
                if ($this->fallbackDriver === null) {
                    throw PdfRenderingException::renderingFailed($e->getMessage(), $e);
                }
            }
        }

        if ($this->fallbackDriver !== null) {
            return $this->fallbackDriver->renderPdf($html, $options);
        }

        throw PdfRenderingException::chromiumNotAvailable(
            'Neither local Chromium executable nor remote Gotenberg endpoint is available.'
        );
    }

    /**
     * Resolves the executable Chromium / Chrome binary path.
     */
    public function resolveBinaryPath(): ?string
    {
        if ($this->resolvedBinary !== null) {
            return $this->resolvedBinary;
        }

        $candidate = $this->findCandidateBinary();
        if ($candidate !== null) {
            $this->resolvedBinary = $candidate;
        }

        return $candidate;
    }

    private function findCandidateBinary(): ?string
    {
        if ($this->binaryPath !== null && trim($this->binaryPath) !== '') {
            return $this->isValidBinaryPath($this->binaryPath) ? trim($this->binaryPath) : null;
        }

        $envBin = getenv('CHROMIUM_PATH') ?: getenv('PDF_CHROME_BIN');
        if (is_string($envBin) && trim($envBin) !== '') {
            return $this->isValidBinaryPath($envBin) ? trim($envBin) : null;
        }

        return $this->findCandidateFromDefaultPaths();
    }

    private function findCandidateFromDefaultPaths(): ?string
    {
        return array_find(
            self::CANDIDATE_PATHS,
            fn(string $path): bool => $this->isValidBinaryPath($path)
        );
    }

    private function isValidBinaryPath(?string $path): bool
    {
        if ($path === null) {
            return false;
        }

        $trimmed = trim($path);
        return $trimmed !== ''
            && file_exists($trimmed)
            && (is_executable($trimmed) || PHP_OS_FAMILY === 'Windows');
    }

    /**
     * Wraps raw HTML with modern HTML5 doctype, metadata, CSS Paged Media, and watermark.
     *
     * @param array<string, mixed> $options
     */
    public function assembleHtmlDocument(string $html, array $options): string
    {
        return $this->documentAssembler->assembleHtmlDocument($html, $options);
    }

    /**
     * Sanitizes print template macros ({PAGENO}, {nbpg}) into clean print representations.
     */
    public function sanitizeMacroPlaceholders(string $content): string
    {
        return $this->documentAssembler->sanitizeMacroPlaceholders($content);
    }

    /**
     * Renders PDF using local Chromium binary execution via proc_open.
     *
     * @param array<string, mixed> $options
     */
    private function renderViaCli(string $binary, string $html, array $options): string
    {
        $uid = bin2hex(random_bytes(8));
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ammonly_pdf_' . $uid;
        if (!is_dir($tempDir) && !mkdir($tempDir, 0700, true) && !is_dir($tempDir)) {
            throw new PdfRenderingException('Unable to create isolated Chromium temp directory.');
        }

        $htmlFile = $tempDir . DIRECTORY_SEPARATOR . 'document.html';
        $pdfFile = $tempDir . DIRECTORY_SEPARATOR . 'document.pdf';
        $assembledHtml = $this->documentAssembler->assembleHtmlDocument($html, $options);
        file_put_contents($htmlFile, $assembledHtml);

        $userDataDir = $tempDir . DIRECTORY_SEPARATOR . 'chrome_user_data';
        if (!is_dir($userDataDir) && !mkdir($userDataDir, 0700, true) && !is_dir($userDataDir)) {
            throw new PdfRenderingException('Unable to create isolated Chromium user-data directory.');
        }

        try {
            $args = $this->processExecutor->buildCliArgs($binary, $pdfFile, $htmlFile, $userDataDir);
            $this->processExecutor->executeProcess($args, $tempDir);

            if (!file_exists($pdfFile) || filesize($pdfFile) === 0) {
                throw new PdfRenderingException('Chromium execution completed but output PDF is missing or empty.');
            }

            $binaryPdf = (string)file_get_contents($pdfFile);
            if (!str_starts_with($binaryPdf, '%PDF')) {
                throw new PdfRenderingException('Chromium generated an invalid non-PDF stream.');
            }

            return $binaryPdf;
        } finally {
            $this->processExecutor->cleanupDirectory($tempDir);
        }
    }

    /**
     * Builds the Gotenberg 9 multipart/form-data payload. PDF/A and PDF/UA conformance is requested through one
     * `remediate` stage (Gotenberg 9 moved the former `pdfa` / `pdfua` fields there); every supported PDF/A-1/2/3
     * profile pairs with PDF/UA-1.
     *
     * @param array<string, mixed> $options
     */
    public function buildGotenbergMultipartBody(string $assembledHtml, string $boundary, array $options = []): string
    {
        $parts = [
            "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"files\"; filename=\"index.html\"\r\n"
            . "Content-Type: text/html; charset=utf-8\r\n\r\n"
            . $assembledHtml . "\r\n",
        ];

        $pdfua = !empty($options['pdfua']);
        $fields = [
            'printBackground' => ($options['print_background'] ?? true) === false ? 'false' : 'true',
            'nativeTaggedPdf' => ($options['tagged_pdf'] ?? true) === false && !$pdfua ? 'false' : 'true',
        ];
        if (strtolower((string) ($options['orientation'] ?? 'portrait')) === 'landscape') {
            $fields['landscape'] = 'true';
        }
        $pdfa = trim((string) ($options['pdfa'] ?? ''));
        if ($pdfa !== '' && !in_array($pdfa, self::SUPPORTED_PDFA_FORMATS, true)) {
            throw new PdfRenderingException(sprintf('Unsupported Gotenberg PDF/A format "%s".', $pdfa));
        }
        $profiles = array_values(array_filter([$pdfa, $pdfua ? self::PDFUA_PROFILE : '']));
        if ($profiles !== []) {
            $stage = ['op' => 'remediate', 'profile' => count($profiles) === 1 ? $profiles[0] : $profiles];
            $fields['stages'] = json_encode([$stage], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        foreach ($fields as $name => $value) {
            $parts[] = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n"
                . "{$value}\r\n";
        }
        $parts[] = "--{$boundary}--\r\n";

        return implode('', $parts);
    }

    /**
     * Builds HTTP stream context options for Gotenberg remote rendering with redirects disabled.
     *
     * @return array{http: array<string, mixed>}
     */
    public function buildRemoteStreamContextOptions(string $boundary, string $body): array
    {
        return [
            'http' => [
                'method'          => 'POST',
                'header'          => "Content-Type: multipart/form-data; boundary={$boundary}\r\n"
                    . "Accept: application/pdf\r\n",
                'content'         => $body,
                'timeout'         => 20.0,
                'follow_location' => 0,
                'max_redirects'   => 0,
            ],
        ];
    }

    /**
     * Verifies that PDF/A and PDF/UA XMP conformance markers are present when archival remediation was requested.
     *
     * Gotenberg 8 silently ignores Gotenberg 9 `stages` (`op: remediate`) form fields and returns HTTP 200 with a
     * non-archival PDF; this fail-close check prevents silent archival compliance degradation.
     *
     * @param array<string, mixed> $options
     */
    public function assertPdfConformanceMetadata(string $binaryPdf, array $options): void
    {
        $pdfa = trim((string) ($options['pdfa'] ?? ''));
        if ($pdfa !== '' && !str_contains($binaryPdf, 'pdfaid')) {
            throw new PdfRenderingException(sprintf(
                'Gotenberg output lacks required PDF/A (%s) XMP conformance metadata; ensure Gotenberg >= 9.',
                $pdfa
            ));
        }
        if (!empty($options['pdfua']) && !str_contains($binaryPdf, 'pdfuaid')) {
            throw new PdfRenderingException(
                'Gotenberg output lacks required PDF/UA XMP conformance metadata; ensure Gotenberg >= 9.'
            );
        }
    }

    /**
     * Renders PDF using remote Gotenberg / HTTP microservice convert endpoint.
     *
     * @param array<string, mixed> $options
     */
    private function renderViaRemote(string $remoteUrl, string $html, array $options): string
    {
        SsrfGuard::assertUrlSafe($remoteUrl, allowPrivate: true);
        $url = rtrim($remoteUrl, '/') . '/forms/chromium/convert/html';
        $assembledHtml = $this->documentAssembler->assembleHtmlDocument($html, $options);
        $boundary = '--------------------------' . bin2hex(random_bytes(16));
        $body = $this->buildGotenbergMultipartBody($assembledHtml, $boundary, $options);

        $pinnedOpts = SsrfGuard::buildPinnedCurlOptions($url, allowPrivate: true);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new PdfRenderingException('Unable to initialize HTTP client for Gotenberg rendering.');
        }

        $response = '';
        $overflow = false;
        $maxBytes = 20_971_520; // 20 MiB
        curl_setopt_array($ch, $pinnedOpts + [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                "Content-Type: multipart/form-data; boundary={$boundary}",
                'Accept: application/pdf',
            ],
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION  => static function (mixed $curl, string $chunk) use (
                &$response,
                &$overflow,
                $maxBytes
            ): int {
                $len = $curl !== false ? strlen($chunk) : 0;
                if (strlen($response) + $len > $maxBytes) {
                    $overflow = true;
                    return 0;
                }
                $response .= $chunk;
                return $len;
            },
        ]);

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($overflow || $ok === false || $httpCode !== 200 || !str_starts_with($response, '%PDF')) {
            throw new PdfRenderingException('Gotenberg remote rendering failed or returned invalid response.');
        }
        $this->assertPdfConformanceMetadata($response, $options);

        return $response;
    }

    private function resolveRemoteUrl(): ?string
    {
        if ($this->remoteUrl !== null && trim($this->remoteUrl) !== '') {
            return trim($this->remoteUrl);
        }

        $envUrl = getenv('PDF_RENDERER_URL') ?: getenv('GOTENBERG_URL');
        return is_string($envUrl) && trim($envUrl) !== '' ? trim($envUrl) : null;
    }
}
