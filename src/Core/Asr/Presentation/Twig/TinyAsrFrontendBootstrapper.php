<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asr\Domain\Catalog\TinyAsrPackCatalog;
use App\Core\Asr\Domain\Service\TinyAsrConfigParser;
use App\Core\Asr\Infrastructure\Repository\SqlTinyAsrIntegrationRepository;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Security\Csp\CspDynamicPolicyInterface;
use App\Core\Security\Csp\CspNonceManagerInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves tier-scoped `tinyasr_local` runtime state during SSR layout rendering,
 * emitting an RFC 4627 JSON configuration island, `'wasm-unsafe-eval'` CSP permission,
 * and on-demand `/assets/engine/asr/tinyasr-dictation.js` registration when active.
 *
 * @package App\Core\Asr\Presentation\Twig
 */
final class TinyAsrFrontendBootstrapper implements ResettableCacheInterface
{
    public const string ENGINE_CLIENT_SCRIPT_PATH = '/assets/engine/asr/tinyasr-engine-client.js';
    public const string DICTATION_SCRIPT_PATH = '/assets/engine/asr/tinyasr-dictation.js';
    private const int RFC4627_JSON_MASK = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    /** @var array<string, array<string, mixed>|null> */
    private static array $recordCache = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AppTier $activeTier,
        private readonly SessionInterface $session,
        private readonly string $basePath = '',
    ) {
        RuntimeMemoryRegistry::register(self::class);
    }

    public static function resetMemoryState(): void
    {
        self::$recordCache = [];
    }

    public function bootstrapForHtmlResponse(?CspNonceManagerInterface $cspNonceManager): string
    {
        $payload = $this->resolveFrontendPayload();
        if ($payload === null) {
            return '';
        }

        if ($cspNonceManager instanceof CspDynamicPolicyInterface) {
            $cspNonceManager->allowWasmEvaluation();
        }

        $encoded = json_encode($payload, self::RFC4627_JSON_MASK | JSON_UNESCAPED_SLASHES);

        return is_string($encoded)
            ? '<script type="application/json" id="ammonly-tinyasr-config">' . $encoded . "</script>\n"
            : '';
    }

    /** @return array<string, mixed>|null */
    public function resolveFrontendPayload(): ?array
    {
        $isBackofficeUser = (int) ($this->session->get('user_id') ?? 0) > 0;
        $isCmsCustomer = (int) ($this->session->get('cms_customer_id') ?? 0) > 0;
        $reqUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $isIntegrationsAdmin = $this->activeTier->isControlPlane()
            && $isBackofficeUser
            && str_contains($reqUri, '/integrations');

        $record = $this->loadCachedRecord(!$isIntegrationsAdmin);
        if ($record === null) {
            return null;
        }

        $cfg = TinyAsrConfigParser::parse($record['config_parameters'] ?? null);
        $isActive = ($record['status'] ?? '') === 'active'
            && ($record['setup_status'] ?? '') === 'configured'
            && $cfg['packs_ready']
            && $cfg['enabled_languages'] !== [];
        $canMount = ($isActive || $isIntegrationsAdmin)
            && $this->isActorPermittedOnTier($isBackofficeUser, $isCmsCustomer, $cfg['cms_guest_forms']);
        if (!$canMount) {
            return null;
        }

        return [
            'enabled'          => $isActive,
            'adminPreview'     => $isIntegrationsAdmin,
            'tier'             => $this->activeTier->value,
            'basePath'         => rtrim($this->basePath, '/'),
            'defaultLanguage'  => $cfg['default_language'],
            'enabledLanguages' => $cfg['enabled_languages'],
            'languages'        => $this->buildEnabledLanguageMap($cfg['enabled_languages']),
            'surfaces'         => $cfg['surfaces'],
            'wasmBaseUrl'      => '/assets/engine/asr',
            'packApiBaseUrl'   => '/api/v1/guest/asr/packs',
            'vadFile'          => TinyAsrPackCatalog::VAD_FILE,
            'paragraphFile'    => TinyAsrPackCatalog::PARAGRAPH_FILE,
        ];
    }

    private function isActorPermittedOnTier(
        bool $isBackofficeUser,
        bool $isCmsCustomer,
        bool $cmsGuestForms,
    ): bool {
        return $this->activeTier->hasCapability('cms')
            ? ($isBackofficeUser || $isCmsCustomer || $cmsGuestForms)
            : $isBackofficeUser;
    }

    /**
     * @param list<string> $enabledCodes
     * @return list<array{code: string, name: string, native: string, modelCode: string, packFile: string, mb: float}>
     */
    private function buildEnabledLanguageMap(array $enabledCodes): array
    {
        $codes = $enabledCodes !== [] ? $enabledCodes : ['pl', 'en'];
        $items = [];
        foreach ($codes as $code) {
            $desc = TinyAsrPackCatalog::describeLanguage($code);
            if ($desc !== null) {
                $items[] = $desc;
            }
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function loadCachedRecord(bool $requireActive): ?array
    {
        $gen = TinyAsrConfigParser::getCacheGeneration();
        $key = spl_object_id($this->pdo) . ':' . $this->activeTier->prefix() . ':'
            . ($requireActive ? '1' : '0') . ':' . $gen;
        if (array_key_exists($key, self::$recordCache)) {
            return self::$recordCache[$key];
        }

        try {
            $row = (new SqlTinyAsrIntegrationRepository($this->pdo))->findDriverRecord(
                $this->activeTier,
                $requireActive
            );
        } catch (Exception) {
            $row = null;
        }

        BoundedLruMap::put(self::$recordCache, $key, $row, 16, self::class);

        return $row;
    }
}
