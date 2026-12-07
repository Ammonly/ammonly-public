<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Importer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Security\Sanitizer\SvgXmlSanitizerService;
use App\Core\Template\Application\Service\StorefrontThemeCloneService;
use App\Core\Template\Application\Service\TwigTemplateLinterService;
use App\Core\Template\Infrastructure\Repository\ImportedTemplateDatabasePersister;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use InvalidArgumentException;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Twig\Environment as TwigEnvironment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Imports an external `.zip` shell template package into the active Ammonly tier (`p_`, `h_`, `c_`, `s_`):
 * - Extracts & validates archive via `TemplatePackageArchiveExtractor` (`ZipSecurityGuard`)
 * - Parses `templateDetails.xml` (`LIBXML_NONET`) and `template.asset.json` / `assets.json`
 * - Transpiles `index.php`, `login.php`, `component.php`, `error.php`, and `chromes/*.php` to pure Twig
 * - Verifies every generated `.twig` template via sandboxed `TwigTemplateLinterService`
 * - Rejects `.js` assets and copies sanitized static assets to `public/assets/tiers/{tier}/templates/<slug>/`
 * - Persists `{tier_prefix}core_view_template_records` (`is_default = 0`) + `{tier_prefix}core_layout_records`
 * - Immediately deletes the uploaded `.zip` file and temporary extraction directory in `finally`
 */
final readonly class ShellTemplatePackageImporter
{
    private const array ALLOWED_STATIC_EXTS = ['css', 'svg', 'png', 'jpg', 'jpeg', 'webp', 'woff', 'woff2'];
    private const array FORBIDDEN_EXECUTABLE_EXTS = ['js', 'mjs', 'cjs'];
    private const array ENTRY_LAYOUT_BASES = ['index', 'login', 'component', 'error'];
    private const string TWIG_EXT = '.twig';
    private const string MEDIA_DEST_RX = '/^[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*$/';
    private const string MALICIOUS_SVG_RX = '/<\s*(?:script|foreignObject|animate|animateTransform|animateMotion|'
        . 'set|handler)\b|<!(?:DOCTYPE|ENTITY)\b|\bon[a-z]{2,24}\s*=|javascript\s*:|vbscript\s*:|'
        . 'data\s*:\s*text\/html/i';
    private const string UNSAFE_CSS_RX = '/(?:@import\s+(?:url\s*\(\s*)?[\'"]?(?:https?:|\/\/|data:)|'
        . 'url\s*\(\s*[\'"]?\s*(?:https?:|\/\/|javascript:|vbscript:|data\s*:\s*text\/html)|'
        . 'expression\s*\(|-moz-binding\s*:|behavior\s*:)/i';

    private TemplateManifestAndAssetParser $manifestParser;
    private TemplateLayoutToTwigTranspiler $transpiler;
    private TemplatePackageArchiveExtractor $extractor;
    private TierStoragePathResolver $tierPathResolver;
    private TwigTemplateLinterService $twigLinter;
    private ImportedTemplateDatabasePersister $persister;
    private SvgXmlSanitizerService $svgSanitizer;

    public function __construct(
        private PDO $pdo,
        private string $basePath,
        private ?TwigEnvironment $twig = null,
        ?TemplateManifestAndAssetParser $manifestParser = null,
        ?TemplateLayoutToTwigTranspiler $transpiler = null,
        ?ZipSecurityGuard $zipGuard = null,
        ?TierStoragePathResolver $tierPathResolver = null,
        ?ImportedTemplateDatabasePersister $persister = null,
        ?TemplatePackageArchiveExtractor $extractor = null,
        ?SvgXmlSanitizerService $svgSanitizer = null,
    ) {
        $this->manifestParser = $manifestParser ?? new TemplateManifestAndAssetParser();
        $this->transpiler = $transpiler ?? new TemplateLayoutToTwigTranspiler();
        $this->extractor = $extractor ?? new TemplatePackageArchiveExtractor($zipGuard);
        $this->tierPathResolver = $tierPathResolver ?? new TierStoragePathResolver();
        $this->twigLinter = new TwigTemplateLinterService(
            $this->twig ?? self::createValidationTwigEnvironment(),
            TemplateLayoutSecuritySanitizer::createImportSandboxPolicy(),
            TemplateLayoutSecuritySanitizer::ALLOWED_IMPORT_INCLUDES
        );
        $this->persister = $persister ?? new ImportedTemplateDatabasePersister($this->pdo);
        $this->svgSanitizer = $svgSanitizer ?? new SvgXmlSanitizerService();
    }

    public static function fromPdo(?PDO $pdo, ?string $basePath = null): ?self
    {
        return $pdo !== null ? new self($pdo, $basePath ?? dirname(__DIR__, 5)) : null;
    }

    public function createStorefrontCloneService(): StorefrontThemeCloneService
    {
        return new StorefrontThemeCloneService($this->pdo, $this->basePath);
    }

    public static function createValidationTwigEnvironment(): TwigEnvironment
    {
        $twig = new TwigEnvironment(new ArrayLoader(), ['cache' => false, 'auto_reload' => true]);
        foreach ([
            'csrf_meta', 'csp_script_attr', 'asset',
            'render_position', 'has_position', 'count_position', 'render_plugin',
            'render_position_companions', 'has_configured_plugins',
        ] as $fn) {
            $twig->addFunction(new TwigFunction($fn, static fn(): string => ''));
        }
        $twig->addFilter(new TwigFilter('trans', static fn(mixed $v): string => (string) $v));
        $twig->addExtension(new SandboxExtension(TemplateLayoutSecuritySanitizer::createImportSandboxPolicy(), true));

        return $twig;
    }

    /**
     * @return array{
     *     template_id: int, code: string, theme_slug: string, name: string, tier: string,
     *     positions: list<string>, uses_fontawesome: bool, uses_main_shell_for_login: bool
     * }
     */
    public function importZipPackage(
        string $zipPath,
        AppTier $tier,
        ?string $slugOverride = null,
        int $actorUserId = 1,
    ): array {
        $tempDir = $this->basePath . '/storage/temp/tpl_import_' . bin2hex(random_bytes(8));
        try {
            $packageDir = $this->extractor->validateAndExtract($zipPath, $tempDir);
            $manifest = $this->manifestParser->parseManifestXml(
                (string) file_get_contents($packageDir . '/templateDetails.xml'),
                $slugOverride
            );
            $slug = $manifest['slug'];
            $assetJson = $this->loadAssetJson($packageDir, $manifest['media_destination']);
            $copiedAssets = $this->stageAndCopyStaticAssets($packageDir, $tier, $slug, $assetJson);
            $compiled = $this->transpileAndLintAllTemplates(
                $packageDir,
                $slug,
                $copiedAssets,
                $assetJson['uses_fontawesome']
            );
            $this->writeVerifiedTwigFiles($tier, $slug, $compiled['files']);

            $templateId = $this->persister->persist(
                $tier,
                $manifest,
                $compiled['files'],
                $compiled['uses_fontawesome'],
                $actorUserId
            );
            UiPreferencesContract::registerTierAllowedThemes($tier->value, [$slug, 'imported_' . $slug]);

            return [
                'template_id'               => $templateId,
                'code'                      => 'imported_' . $slug,
                'theme_slug'                => $slug,
                'name'                      => $manifest['name'],
                'tier'                      => $tier->value,
                'positions'                 => $manifest['positions'],
                'uses_fontawesome'          => $compiled['uses_fontawesome'],
                'uses_main_shell_for_login' => !isset($compiled['files']['login' . self::TWIG_EXT]),
            ];
        } finally {
            $this->extractor->cleanup($tempDir, $zipPath);
        }
    }

    /** @return array{css_files: list<string>, js_files: list<string>, uses_fontawesome: bool} */
    private function loadAssetJson(string $packageDir, string $mediaDest): array
    {
        $cleanDest = trim($mediaDest, '/');
        if ($cleanDest !== '' && preg_match(self::MEDIA_DEST_RX, $cleanDest) !== 1) {
            throw new TemplatePackageImportException('Unsafe media destination path in templateDetails.xml.');
        }

        $candidates = [
            'template.asset.json',
            'assets.json',
            'media/template.asset.json',
            'media/assets.json',
        ];
        if ($cleanDest !== '') {
            $candidates[] = 'media/' . $cleanDest . '/template.asset.json';
            $candidates[] = 'media/' . $cleanDest . '/assets.json';
        }

        foreach ($candidates as $relCandidate) {
            $resolved = SafeStoragePathResolver::resolve($packageDir, $relCandidate);
            if ($resolved !== null) {
                return $this->manifestParser->parseAssetJson((string) file_get_contents($resolved));
            }
        }
        return ['css_files' => [], 'js_files' => [], 'uses_fontawesome' => false];
    }

    /**
     * @param array{css_files: list<string>, js_files: list<string>, uses_fontawesome: bool} $assetJson
     * @return array{css_uris: list<string>, js_uris: list<string>}
     */
    private function stageAndCopyStaticAssets(string $packageDir, AppTier $tier, string $slug, array $assetJson): array
    {
        $storageAssetsRoot = $this->tierPathResolver->getImportedTemplatesPath($this->basePath, $tier)
            . '/' . $slug . '/assets';
        SafeDirectory::ensure($storageAssetsRoot, 0750);
        $publicRoot = rtrim($this->basePath, '/\\') . '/public';
        $publicAssetsRoot = $this->tierPathResolver->getImportedTemplateAssetsPath($publicRoot, $tier) . '/' . $slug;
        $mirrorToPublic = SafeDirectory::ensureIfWritable($publicAssetsRoot, 0755);
        $publicPrefix = '/assets/tiers/' . $tier->value . '/templates/' . $slug . '/';
        $copiedRel = [];

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($packageDir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $file */
        foreach ($iter as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $ext = strtolower($file->getExtension());
            $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($packageDir))), '/');
            if (in_array($ext, self::FORBIDDEN_EXECUTABLE_EXTS, true)) {
                throw new TemplatePackageImportException(
                    'Executable JavaScript assets are forbidden in imported template packages: ' . $rel
                );
            }
            if (!in_array($ext, self::ALLOWED_STATIC_EXTS, true)) {
                continue;
            }
            $content = $this->sanitizeStaticAssetContent($ext, (string) file_get_contents($file->getPathname()), $rel);
            $storageDest = TemplateLayoutSecuritySanitizer::resolveAndPrepareWritablePath($storageAssetsRoot, $rel);
            file_put_contents($storageDest, $content);
            SafeDirectory::chmodQuietly($storageDest, 0640);
            if ($mirrorToPublic) {
                $dest = TemplateLayoutSecuritySanitizer::resolveAndPrepareWritablePath($publicAssetsRoot, $rel, 0755);
                file_put_contents($dest, $content);
                SafeDirectory::chmodQuietly($dest, 0644);
            }
            $copiedRel[$rel] = $publicPrefix . $rel;
        }

        return [
            'css_uris' => $this->matchAssetUris($copiedRel, $assetJson['css_files'], '.css'),
            'js_uris'  => [],
        ];
    }

    private function sanitizeStaticAssetContent(string $ext, string $content, string $rel): string
    {
        if ($ext === 'svg') {
            if (preg_match(self::MALICIOUS_SVG_RX, $content) === 1) {
                throw new TemplatePackageImportException('Malicious SVG script payload rejected in ' . $rel);
            }
            try {
                return $this->svgSanitizer->sanitize($content);
            } catch (InvalidArgumentException) {
                throw new TemplatePackageImportException('Malformed or unsafe SVG rejected in ' . $rel);
            }
        }
        if ($ext === 'css' && preg_match(self::UNSAFE_CSS_RX, $content) === 1) {
            throw new TemplatePackageImportException('External or unsafe CSS URL/directive rejected in ' . $rel);
        }

        return $content;
    }

    /**
     * @param array<string, string> $copiedRel
     * @param list<string>          $requested
     * @return list<string>
     */
    private function matchAssetUris(array $copiedRel, array $requested, string $extSuffix): array
    {
        $uris = [];
        foreach ($requested as $req) {
            foreach ($copiedRel as $rel => $pubUri) {
                if ($rel === $req || str_ends_with($rel, '/' . ltrim($req, '/'))) {
                    $uris[] = $pubUri;
                }
            }
        }
        if ($uris === [] && $extSuffix === '.css') {
            foreach ($copiedRel as $rel => $pubUri) {
                if (str_ends_with($rel, 'template.min.css') || str_ends_with($rel, 'template.css')) {
                    $uris[] = $pubUri;
                }
            }
        }
        return array_values(array_unique($uris));
    }

    /**
     * @param array{css_uris: list<string>, js_uris: list<string>} $copiedAssets
     * @return array{files: array<string, string>, uses_fontawesome: bool}
     */
    private function transpileAndLintAllTemplates(
        string $packageDir,
        string $slug,
        array $copiedAssets,
        bool $manifestUsesFa,
    ): array {
        if (!is_file($packageDir . '/index.php')) {
            throw new TemplatePackageImportException('Missing index.php entry shell in template package.');
        }
        $files = [];
        $usesFa = $manifestUsesFa;

        foreach (self::ENTRY_LAYOUT_BASES as $baseName) {
            $phpFile = $baseName . '.php';
            $twigFile = $baseName . self::TWIG_EXT;
            $full = $packageDir . '/' . $phpFile;
            if (!is_file($full)) {
                continue;
            }
            $res = $this->transpiler->transpileLayout(
                (string) file_get_contents($full),
                $slug,
                $copiedAssets['css_uris'],
                $copiedAssets['js_uris'],
                $usesFa
            );
            $usesFa = $usesFa || $res['uses_fontawesome'];
            $lintErr = $this->twigLinter->lintSource($res['twig'], $slug . '/' . $twigFile);
            if ($lintErr !== null) {
                throw new TemplatePackageImportException('Generated Twig failed AST verification: ' . $lintErr);
            }
            $files[$twigFile] = $res['twig'];
        }

        foreach (['html/layouts/chromes', 'layouts/chromes'] as $chromeSubDir) {
            foreach (glob($packageDir . '/' . $chromeSubDir . '/*.php') ?: [] as $chromePhp) {
                $cName = pathinfo($chromePhp, PATHINFO_FILENAME);
                $cTwig = $this->transpiler->transpileChrome((string) file_get_contents($chromePhp), $cName);
                $relChrome = 'chromes/' . $cName . self::TWIG_EXT;
                $lintErr = $this->twigLinter->lintSource($cTwig, $slug . '/' . $relChrome);
                if ($lintErr !== null) {
                    throw new TemplatePackageImportException('Generated chrome Twig failed verification: ' . $lintErr);
                }
                $files[$relChrome] = $cTwig;
            }
        }

        return ['files' => $files, 'uses_fontawesome' => $usesFa];
    }

    /** @param array<string, string> $files */
    private function writeVerifiedTwigFiles(AppTier $tier, string $slug, array $files): void
    {
        $tplBase = $this->tierPathResolver->getImportedTemplatesPath($this->basePath, $tier) . '/' . $slug;
        SafeDirectory::ensure($tplBase, 0750);
        foreach ($files as $relTwig => $content) {
            $dest = TemplateLayoutSecuritySanitizer::resolveAndPrepareWritablePath($tplBase, $relTwig, 0750);
            file_put_contents($dest, $content);
        }
    }
}
