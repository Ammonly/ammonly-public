<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\TwigLoaderPathRegistrar;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Template\Application\Importer\TemplateManifestAndAssetParser;
use App\Core\Template\Application\Importer\TemplatePackageImportException;
use App\Core\Template\Infrastructure\Repository\ClonedStorefrontThemeDatabasePersister;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Infrastructure\Http\ClusterHttpTransportClient;
use App\Core\Updater\Service\AtomicFileWriter;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use PDO;

/**
 * Clones an existing Storefront theme into an update-safe child-override theme package
 * under `storage/tiers/shop/custom_templates/shop/themes/<slug>/` without mutating Clean Core.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class StorefrontThemeCloneService
{
    private const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,47}$/';
    private const string SAFE_OVERRIDE_PATTERN = '/^(?:partials|cms)\/[a-z0-9_\/-]+\.twig$/';
    private const string UNSAFE_CSS_RX = '/(?:@import\s+(?:url\s*\(\s*)?[\'"]?(?:https?:|\/\/|data:)|'
        . 'url\s*\(\s*[\'"]?\s*(?:https?:|\/\/|javascript:|vbscript:|data\s*:\s*text\/html)|'
        . 'expression\s*\(|-moz-binding\s*:|behavior\s*:)/i';
    private const array RESERVED_STOREFRONT_SLUGS = [
        'storefront_pro',
        'storefront_atelier',
        'storefront_bento',
        'storefront_wcag',
        'custom',
        'default',
        'layout_tabler',
    ];
    private const int MAX_SEED_OVERRIDES = 10;
    private const string CANONICAL_CLUSTER_CLONE_PATH = '/api/v1/cluster/view-templates/clone';

    private ClonedStorefrontThemeDatabasePersister $persister;
    private TierStoragePathResolver $pathResolver;
    private ClusterPeerKeyStore $peerKeyStore;

    public function __construct(
        PDO|ClonedStorefrontThemeDatabasePersister $pdoOrPersister,
        private string $basePath,
        ?TierStoragePathResolver $pathResolver = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        private ?ClusterHttpTransportClient $transport = null,
    ) {
        $this->persister = $pdoOrPersister instanceof ClonedStorefrontThemeDatabasePersister
            ? $pdoOrPersister
            : new ClonedStorefrontThemeDatabasePersister($pdoOrPersister);
        $this->pathResolver = $pathResolver ?? new TierStoragePathResolver();
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore($this->basePath);
    }

    public static function fromPdo(?PDO $pdo, ?string $basePath = null): ?self
    {
        return $pdo !== null ? new self($pdo, $basePath ?? dirname(__DIR__, 5)) : null;
    }

    /**
     * Clones a Storefront theme in `child_override` mode into writable Shop tier storage.
     *
     * @param list<string> $seedOverrides Optional relative Shop Twig partials (e.g. `partials/hero.twig`) to seed.
     * @return array<string, mixed>
     */
    public function cloneChildTheme(
        string $rawSlug,
        string $name,
        ?int $sourceTemplateId = null,
        bool $setAsDefault = false,
        array $seedOverrides = [],
        string $customCss = '',
        int $actorUserId = 1,
    ): array {
        $slug = $this->validateTargetSlug($rawSlug);
        $this->assertSafeCustomCss($customCss);
        $sourceRow = $this->resolveSourceThemeRow($sourceTemplateId);

        $copiedOverrides = $this->provisionChildThemeFiles($slug, $sourceRow, $seedOverrides, $customCss);
        $templateId = $this->persister->persistClonedTheme($slug, trim($name), $sourceRow, $setAsDefault, $actorUserId);

        ViewTemplateResolverService::resetMemoryState();
        TwigLoaderPathRegistrar::resetMemoryState();

        return [
            'template_id'    => $templateId,
            'code'           => 'theme_' . $slug,
            'package_code'   => 'template_' . $slug,
            'theme_slug'     => $slug,
            'name'           => trim($name),
            'clone_mode'     => 'child_override',
            'is_default'     => $setAsDefault,
            'seed_overrides' => $copiedOverrides,
            'storage_dir'    => 'storage/tiers/shop/custom_templates/shop/themes/' . $slug,
        ];
    }

    /**
     * Dispatches the clone command to a paired remote `shop` cluster node when running on `panel`.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null Decoded remote `data` array if `shop` is remote-paired, or `null` if local.
     */
    public function dispatchToRemoteShopIfPaired(array $payload): ?array
    {
        $shop = AppTier::from('shop');
        $peer = $this->peerKeyStore->getPeer($shop);
        $apiBase = is_array($peer) ? rtrim(trim((string) ($peer['api_base_url'] ?? '')), '/') : '';
        $signingKey = is_array($peer) ? (string) ($peer['pair_signing_key'] ?? '') : '';
        if ($apiBase === '' || $signingKey === '') {
            return null;
        }

        $body = (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $bearer = (string) ($peer['cluster_bearer_token'] ?? '');
        $headers = $this->buildSignedHeaders($shop, $signingKey, $bearer, $body);
        $tierSeg = '/api/v1/' . $shop->folderName();
        $url = (str_ends_with($apiBase, $tierSeg) ? $apiBase : $apiBase . $tierSeg) . '/cluster/view-templates/clone';
        $tlsPin = is_string($peer['tls_cert_fingerprint'] ?? null) ? $peer['tls_cert_fingerprint'] : null;
        $client = $this->transport ?? new ClusterHttpTransportClient($this->basePath, true);
        $res = $client->send('POST', $url, $headers, $body, $tlsPin);

        $decoded = json_validate($res['body']) ? json_decode($res['body'], true) : null;
        $isValidData = $res['status'] >= 200 && $res['status'] < 300
            && is_array($decoded)
            && is_array($decoded['data'] ?? null);
        if (!$isValidData) {
            throw new TemplatePackageImportException('Remote shop node rejected theme clone request.', 502);
        }

        return $decoded['data'];
    }

    private function validateTargetSlug(string $rawSlug): string
    {
        $slug = strtolower(trim($rawSlug));
        if (str_starts_with($slug, 'template_')) {
            $slug = substr($slug, 9);
        }
        $isReserved = in_array($slug, self::RESERVED_STOREFRONT_SLUGS, true)
            || TemplateManifestAndAssetParser::isReservedThemeSlug($slug);
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || $isReserved) {
            throw new TemplatePackageImportException(
                'Invalid or reserved storefront theme slug. Choose a custom alphanumeric slug.',
                422
            );
        }

        return $slug;
    }

    private function assertSafeCustomCss(string $customCss): void
    {
        if ($customCss !== '' && preg_match(self::UNSAFE_CSS_RX, $customCss) === 1) {
            throw new TemplatePackageImportException(
                'Custom CSS contains forbidden external @import or script URI expressions.',
                422
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveSourceThemeRow(?int $sourceTemplateId): array
    {
        $found = $this->persister->findSourceStorefrontTheme($sourceTemplateId);
        if ($found !== null) {
            return $found;
        }
        if ($sourceTemplateId !== null && $sourceTemplateId > 0) {
            throw new TemplatePackageImportException('Source storefront theme template not found.', 404);
        }

        return [
            'package_code'      => 'template_storefront_pro',
            'layout_mode'       => 'full_width',
            'header_variant'    => 'standard',
            'container_width'   => 'container-xl',
            'sticky_header'     => 1,
            'fluid_container'   => 0,
            'twig_template'     => 'shop/layout.twig',
            'style_config_json' => '{"preset":"orbital-pro","theme_mode":"dark"}',
        ];
    }

    /**
     * @param array<string, mixed> $sourceRow
     * @param list<string> $seedOverrides
     * @return list<string>
     */
    private function provisionChildThemeFiles(
        string $slug,
        array $sourceRow,
        array $seedOverrides,
        string $customCss,
    ): array {
        $customRoot = $this->pathResolver->getCustomTemplatesPath($this->basePath, AppTier::from('shop'));
        $themesBase = $customRoot . '/shop/themes';
        SafeDirectory::ensure($themesBase, 0750);
        $targetThemeDir = $themesBase . '/' . $slug;
        if (is_link($targetThemeDir)) {
            throw new TemplatePackageImportException('Refusing symlinked custom theme directory.', 422);
        }
        SafeDirectory::ensure($targetThemeDir, 0750);

        $copied = $this->copyRequestedSeedOverrides($targetThemeDir, $sourceRow, $seedOverrides);
        $cssBody = trim($customCss) !== ''
            ? trim($customCss) . "\n"
            : "/* Child theme stylesheet for {$slug} — inherits Clean Core Storefront templates. */\n";
        AtomicFileWriter::writeAtomically($targetThemeDir . '/theme.css', $cssBody, 0640);

        return $copied;
    }

    /**
     * @param array<string, mixed> $sourceRow
     * @param list<string> $seedOverrides
     * @return list<string>
     */
    private function copyRequestedSeedOverrides(string $targetThemeDir, array $sourceRow, array $seedOverrides): array
    {
        $uniqueOverrides = array_slice(array_values(array_unique($seedOverrides)), 0, self::MAX_SEED_OVERRIDES);
        if ($uniqueOverrides === []) {
            return [];
        }

        $sourceSlug = StorefrontPackageTemplateResolver::normalizeThemeSlug(
            is_string($sourceRow['package_code'] ?? null) ? $sourceRow['package_code'] : null
        );
        $shopTemplatesRoot = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/resources/templates/shop';
        $copied = [];

        foreach ($uniqueOverrides as $rawRel) {
            $rel = ltrim(trim((string) $rawRel), '/');
            if (str_starts_with($rel, 'shop/')) {
                $rel = substr($rel, 5);
            }
            if (preg_match(self::SAFE_OVERRIDE_PATTERN, $rel) !== 1) {
                throw new TemplatePackageImportException('Unsupported seed override path requested.', 422);
            }

            $srcFile = $this->resolveSourcePartialFile($shopTemplatesRoot, $sourceSlug, $rel);
            $destPath = $targetThemeDir . '/' . $rel;
            SafeDirectory::ensure(dirname($destPath), 0750);
            AtomicFileWriter::writeAtomically($destPath, (string) file_get_contents($srcFile), 0640);
            $copied[] = $rel;
        }

        return $copied;
    }

    private function resolveSourcePartialFile(string $shopTemplatesRoot, ?string $sourceSlug, string $rel): string
    {
        if ($sourceSlug !== null) {
            $themedCandidate = SafeStoragePathResolver::resolve($shopTemplatesRoot . '/themes/' . $sourceSlug, $rel);
            if ($themedCandidate !== null && !is_link($themedCandidate) && is_file($themedCandidate)) {
                return $themedCandidate;
            }
        }

        $baseCandidate = SafeStoragePathResolver::resolve($shopTemplatesRoot, $rel);
        if ($baseCandidate === null || is_link($baseCandidate) || !is_file($baseCandidate)) {
            throw new TemplatePackageImportException('Requested seed override template does not exist.', 422);
        }

        return $baseCandidate;
    }

    /** @return list<string> */
    private function buildSignedHeaders(AppTier $shop, string $signingKey, string $bearer, string $body): array
    {
        $panel = AppTier::from('panel');
        $signer = new TierCryptographicSigner([$panel->value => $signingKey]);
        $ts = time();
        $nonce = $signer->generateNonce();
        $sig = $signer->sign(
            $panel,
            TierSignaturePayload::fromRaw('POST', self::CANONICAL_CLUSTER_CLONE_PATH, $ts, $nonce, $body)
        );
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Tier-Id: panel',
            'X-Cluster-Role: panel',
            'X-App-Tier: ' . $shop->value,
            'X-Signature: ' . $sig,
            'X-Timestamp: ' . $ts,
            'X-Nonce: ' . $nonce,
        ];

        return $bearer !== '' ? [...$headers, 'Authorization: Bearer ' . $bearer] : $headers;
    }
}
