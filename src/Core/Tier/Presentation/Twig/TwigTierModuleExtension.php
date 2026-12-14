<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Web\OpenApiDocController;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig extension exposing tier-aware module availability and tier-switching helpers to layouts.
 *
 * @package App\Core\Tier\Presentation\Twig
 */
final class TwigTierModuleExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly ?MetadataRepositoryInterface $metadataRepo,
        private readonly AppTier $activeTier,
        private readonly ?AdminTierContextServiceInterface $contextService = null
    ) {
    }

    #[AsTwigFunction('admin_tier_api_doc_url')]
    public function buildAdminTierApiDocUrl(AppTier|string $tier, ?string $csrfToken = null): string
    {
        return OpenApiDocController::buildSignedDocUrl($tier, $csrfToken);
    }

    #[AsTwigFunction('admin_tier_api_endpoint_url')]
    public function buildAdminTierApiEndpointUrl(AppTier|string $tier, ?string $csrfToken = null): string
    {
        return OpenApiDocController::buildSignedApiEndpointUrl($tier, $csrfToken);
    }

    #[AsTwigFunction('admin_active_tier')]
    public function getAdminActiveTier(): AppTier
    {
        if (!$this->activeTier->supportsMultiTierManagement()) {
            return $this->activeTier;
        }

        return $this->contextService?->getActiveTier() ?? $this->activeTier;
    }

    #[AsTwigFunction('runtime_tier')]
    public function getRuntimeTier(): AppTier
    {
        return $this->activeTier;
    }

    #[AsTwigFunction('tier_has_capability')]
    public function tierHasCapability(string $capability): bool
    {
        return $this->activeTier->hasCapability($capability);
    }

    #[AsTwigFunction('tier_supports_multi_tier_management')]
    public function tierSupportsMultiTierManagement(): bool
    {
        return $this->activeTier->supportsMultiTierManagement();
    }

    /**
     * @return list<AppTier>
     */
    #[AsTwigFunction('admin_all_tiers')]
    public function getAdminAllTiers(): array
    {
        return $this->contextService?->getAllTiers() ?? AppTier::cases();
    }

    #[AsTwigFunction('admin_tier_url')]
    public function buildAdminTierUrl(AppTier|string $tier, ?string $currentUri = null): string
    {
        $target = is_string($tier) ? (AppTier::tryFromProfile($tier) ?? AppTier::controlPlane()) : $tier;
        if ($this->contextService !== null) {
            return $this->contextService->buildTierUrl($target, $currentUri);
        }

        $uri = $currentUri ?? (string) ($_SERVER['REQUEST_URI'] ?? '');
        $parsed = \App\Shared\Http\SafeUriParser::parse($uri);
        $path = ($parsed->path ?? '') !== '' ? (string) $parsed->path : '/';
        parse_str($parsed->query ?? '', $params);
        unset($params['tier'], $params['level'], $params['tier_id'], $params['force_refresh'], $params['refresh']);

        if ($params === []) {
            return $path;
        }

        return $path . '?' . http_build_query($params);
    }

    /**
     * @return array{key: string, type: string, params: array<string, mixed>}|null
     */
    #[AsTwigFunction('consume_admin_tier_toast')]
    public function consumeAdminTierToast(): ?array
    {
        return $this->activeTier->supportsMultiTierManagement()
            ? $this->contextService?->consumePendingTierToast()
            : null;
    }

    #[AsTwigFunction('tier_has_module')]
    public function tierHasModule(string $moduleName): bool
    {
        if ($this->metadataRepo === null) {
            return false;
        }

        return array_any(
            $this->metadataRepo->findAllActiveModules(),
            fn(ModuleMetadata $module): bool => $this->matchesActiveTier($module, $moduleName)
        );
    }

    private function matchesActiveTier(ModuleMetadata $module, string $moduleName): bool
    {
        return $module->name === $moduleName
            && $module->getTier() === $this->activeTier
            && $module->isAvailableForHost($this->activeTier->tierId());
    }
}
