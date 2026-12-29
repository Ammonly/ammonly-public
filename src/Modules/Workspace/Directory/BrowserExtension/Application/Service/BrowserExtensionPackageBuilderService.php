<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception\BrowserExtensionException;
use ZipArchive;

/**
 * Builds personalized Chromium Manifest V3 `.zip` packages, universal Firefox MV3 `.xpi` archives,
 * and `AMMONLY-BEXT-v1:` runtime pairing tokens (OWASP ASVS 5.0.0 V5 / V13).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\Service
 */
final readonly class BrowserExtensionPackageBuilderService
{
    public const string XPI_FILENAME = 'ammonly-workspace-contacts-extension.xpi';
    public const string ZIP_FILENAME = 'ammonly-workspace-contacts-extension.zip';
    public const string PAIRING_TOKEN_PREFIX = 'AMMONLY-BEXT-v1:';

    private const array SHARED_FILES = [
        'background/service-worker.js',
        'content/area-snipper.js',
        'content/workspace-bridge.js',
        'crypto/webcrypto-vault.js',
        'mapper/heuristic-contact-parser.js',
        'mapper/structured-contact-parser.js',
        'sidepanel/media-and-clip-actions.js',
        'sidepanel/pairing-client.js',
        'sidepanel/sidepanel.css',
        'sidepanel/sidepanel.html',
        'sidepanel/sidepanel.js',
        'translations/en/catalog.js',
        'translations/pl/catalog.js',
    ];
    private const array CHROMIUM_ONLY_FILES = [
        'offscreen/vision-worker.html',
        'offscreen/vision-worker.js',
    ];
    private const int JSON_SAFE_MASK = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    private string $templateRoot;
    private string $tempRoot;

    public function __construct(?string $projectRoot = null, ?string $tempRoot = null)
    {
        $root = $projectRoot ?? dirname(__DIR__, 7);
        $this->templateRoot = rtrim($root, '/\\') . '/resources/browser-extension/chrome-contacts';
        $this->tempRoot = $tempRoot ?? sys_get_temp_dir();
    }

    /**
     * Encodes a compact, single-display `AMMONLY-BEXT-v1:` runtime pairing token for universal `.xpi` extensions.
     */
    public function encodePairingToken(
        string $crmOrigin,
        string $pairingId,
        string $rawPairingKey,
        string $keyHint,
        string $locale = 'pl',
    ): string {
        $normalizedOrigin = $this->assertValidHttpOrigin($crmOrigin);
        $json = (string) json_encode([
            'schema_version' => 1,
            'crm_origin'     => $normalizedOrigin,
            'pairing_id'     => $pairingId,
            'pairing_key'    => $rawPairingKey,
            'key_hint'       => $keyHint,
            'locale'         => $locale === 'en' ? 'en' : 'pl',
        ], JSON_UNESCAPED_SLASHES | self::JSON_SAFE_MASK | JSON_THROW_ON_ERROR);

        return self::PAIRING_TOKEN_PREFIX . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Assembles a single universal, user-agnostic Firefox MV3 `.xpi` archive (or returns a pre-signed AMO `.xpi`).
     */
    public function buildUniversalXpiArchive(): string
    {
        [$path, $isTemp] = $this->buildUniversalXpiFile();
        try {
            return (string) file_get_contents($path);
        } finally {
            if ($isTemp && is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Resolves a pre-signed persistent `.xpi` path or assembles a temporary `.xpi` file ready for streaming.
     *
     * @return array{0: string, 1: bool} [filePath, isTemporary]
     */
    public function buildUniversalXpiFile(): array
    {
        $signedPath = SafeStoragePathResolver::resolve($this->templateRoot, 'dist/' . self::XPI_FILENAME);
        if ($signedPath !== null && is_file($signedPath)) {
            return [$signedPath, false];
        }

        $manifestPath = SafeStoragePathResolver::resolve($this->templateRoot, 'manifest.firefox.json');
        if ($manifestPath === null || !is_file($manifestPath)) {
            throw new BrowserExtensionException('Firefox browser extension manifest template is missing.');
        }

        return [
            $this->assembleArchiveTempFile((string) file_get_contents($manifestPath), null, self::SHARED_FILES, '.xpi'),
            true,
        ];
    }

    /**
     * Assembles and returns the binary `.zip` archive bytes for a single-use Chromium pairing download.
     */
    public function buildZipArchive(
        string $crmOrigin,
        string $pairingId,
        string $rawPairingKey,
        string $keyHint,
        string $locale = 'pl',
    ): string {
        $tmpArchivePath = $this->buildZipArchiveTempFile($crmOrigin, $pairingId, $rawPairingKey, $keyHint, $locale);
        try {
            return (string) file_get_contents($tmpArchivePath);
        } finally {
            if (is_file($tmpArchivePath)) {
                @unlink($tmpArchivePath);
            }
        }
    }

    /**
     * Assembles a temporary `.zip` file on disk for streaming Chromium extension delivery.
     */
    public function buildZipArchiveTempFile(
        string $crmOrigin,
        string $pairingId,
        string $rawPairingKey,
        string $keyHint,
        string $locale = 'pl',
    ): string {
        $normalizedOrigin = $this->assertValidHttpOrigin($crmOrigin);
        $manifestPath = SafeStoragePathResolver::resolve($this->templateRoot, 'manifest.template.json');
        if ($manifestPath === null || !is_file($manifestPath)) {
            throw new BrowserExtensionException('Browser extension manifest template is missing.');
        }

        $manifestRaw = (string) file_get_contents($manifestPath);
        $originPattern = $normalizedOrigin . '/*';
        $manifestJson = str_replace('__CRM_ORIGIN_MATCH__', addslashes($originPattern), $manifestRaw);
        $preconfigJson = (string) json_encode([
            'schema_version' => 1,
            'crm_origin'     => $normalizedOrigin,
            'pairing_id'     => $pairingId,
            'pairing_key'    => $rawPairingKey,
            'key_hint'       => $keyHint,
            'locale'         => $locale === 'en' ? 'en' : 'pl',
            'generated_at'   => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | self::JSON_SAFE_MASK | JSON_THROW_ON_ERROR);

        return $this->assembleArchiveTempFile(
            $manifestJson,
            $preconfigJson,
            [...self::SHARED_FILES, ...self::CHROMIUM_ONLY_FILES],
            '.zip'
        );
    }

    private function assertValidHttpOrigin(string $crmOrigin): string
    {
        $parsed = parse_url($crmOrigin);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw BrowserExtensionException::invalidOrigin();
        }

        return rtrim($crmOrigin, '/');
    }

    /** @param list<string> $templateFiles */
    private function assembleArchiveTempFile(
        string $manifestJson,
        ?string $preconfigJson,
        array $templateFiles,
        string $extSuffix,
    ): string {
        $tmpName = 'ammonly_bext_' . bin2hex(random_bytes(12)) . $extSuffix;
        $tmpArchivePath = SafeStoragePathResolver::resolveWritable($this->tempRoot, $tmpName);
        if ($tmpArchivePath === null) {
            throw new BrowserExtensionException('Unable to allocate temporary path for extension archive.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpArchivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BrowserExtensionException('Failed to initialize extension archive builder.');
        }

        $isOpen = true;
        $completed = false;
        try {
            $zip->addFromString('manifest.json', $manifestJson);
            if ($preconfigJson !== null) {
                $zip->addFromString('config/preconfig.json', $preconfigJson);
            }
            foreach ([16, 48, 128] as $size) {
                $zip->addFromString("icons/icon-{$size}.png", $this->generateSolidBrandPng($size));
            }
            foreach ($templateFiles as $relFile) {
                $resolved = SafeStoragePathResolver::resolve($this->templateRoot, $relFile);
                if ($resolved === null || !is_file($resolved)) {
                    throw new BrowserExtensionException("Missing extension template asset: {$relFile}");
                }
                $zip->addFromString($relFile, (string) file_get_contents($resolved));
            }
            $zip->close();
            $isOpen = false;
            $completed = true;

            return $tmpArchivePath;
        } finally {
            if ($isOpen) {
                $zip->close();
            }
            if (!$completed && is_file($tmpArchivePath)) {
                @unlink($tmpArchivePath);
            }
        }
    }

    /**
     * Generates a valid, dependency-free PNG icon in Ammonly brand cobalt (`#206bc4`) using pure zlib/CRC32.
     */
    private function generateSolidBrandPng(int $size): string
    {
        $dim = max(16, min(256, $size));
        $row = "\x00" . str_repeat("\x20\x6b\xc4", $dim);
        $rawScanlines = str_repeat($row, $dim);
        $compressed = (string) zlib_encode($rawScanlines, ZLIB_ENCODING_DEFLATE, 6);
        $ihdr = pack('NNCCCCC', $dim, $dim, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n"
            . $this->pngChunk('IHDR', $ihdr)
            . $this->pngChunk('IDAT', $compressed)
            . $this->pngChunk('IEND', '');
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
