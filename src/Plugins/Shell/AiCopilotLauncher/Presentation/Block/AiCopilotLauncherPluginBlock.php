<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\AiCopilotLauncher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Domain\Model\AvailableAiAssistantDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic AI Copilot Topbar Launcher Page Plugin (`status` / `search` position across tiers).
 */
final readonly class AiCopilotLauncherPluginBlock extends AbstractConfigurablePluginBlock
{
    public function __construct(
        private ?AiChatAvailabilityGate $availabilityGate = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?AppTier $defaultTier = null,
        private ?AiRuntimeLimitsConfig $limitsConfig = null,
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'pill'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $currentTier = $this->resolveCurrentTier($options);
        $humanContext = $this->resolveHumanContext($options, $currentTier);
        $assistants = ($this->availabilityGate !== null && $humanContext->isAuthenticated())
            ? $this->availabilityGate->listAvailableAssistants($currentTier, $humanContext)
            : [];
        if ($assistants === []) {
            return '';
        }

        $serializedAssistants = array_map(
            static fn(AvailableAiAssistantDto $dto): array => $dto->toArray(),
            $assistants
        );
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('launcher_label', 'AI Copilot', 'ai_copilot');
        $maxPromptChars = $this->limitsConfig?->maxPromptChars($currentTier) ?? 4000;
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $isWcag = $this->isWcag($options);
        $isShop = $this->isStorefrontSurface($options);

        $this->registerCompanionTemplate($options, 'ai_copilot_drawer', 'blocks/_ai_copilot_drawer.twig', [
            'assistants'       => $serializedAssistants,
            'active_tier'      => $currentTier->value,
            'base_path'        => $basePath,
            'max_prompt_chars' => $maxPromptChars,
            'is_wcag'          => $isWcag,
            'is_shop'          => $isShop,
        ]);

        return $this->renderPluginTemplate(
            'ai_copilot_launcher',
            [
                'label'           => $label,
                'assistant_count' => count($serializedAssistants),
                'variant'         => $this->resolveVariant($options),
                'is_wcag'         => $isWcag,
                'is_shop'         => $isShop,
            ],
            'assistant/_topbar_ai_button.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @param array<string, mixed> $options */
    private function resolveCurrentTier(array $options): AppTier
    {
        $raw = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? '')));
        $parsed = $raw !== '' ? AppTier::tryFromProfile($raw) : null;

        return $parsed ?? $this->defaultTier ?? AppTier::panel();
    }

    /** @param array<string, mixed> $options */
    private function resolveHumanContext(array $options, AppTier $currentTier): PermissionContext
    {
        if (($options['permission_context'] ?? null) instanceof PermissionContext) {
            return $options['permission_context'];
        }
        if ($this->contextFactory === null) {
            return PermissionContext::anonymous('127.0.0.1', null, $currentTier->tierId());
        }

        $req = (new Psr17Factory())
            ->createServerRequest('GET', '/')
            ->withAttribute('request_tier', $currentTier)
            ->withAttribute('actor_tier_id', $currentTier->tierId());

        $fallbackUserId = $this->extractExplicitUserId($options);
        if ($fallbackUserId > 0) {
            $req = $req->withAttribute('user', ['id' => $fallbackUserId]);
        }

        return $this->contextFactory->createFromRequest($req);
    }

    /** @param array<string, mixed> $options */
    private function extractExplicitUserId(array $options): int
    {
        $customer = $options['customer'] ?? null;
        $cid = match (true) {
            is_object($customer) && method_exists($customer, 'getId') => $customer->getId(),
            is_object($customer) && isset($customer->id) => $customer->id,
            is_array($customer) => $customer['id'] ?? null,
            default => null,
        };
        if (is_numeric($cid) && (int) $cid > 0) {
            return (int) $cid;
        }
        $rawUid = $options['current_user_id'] ?? ($options['visitor_context']['user_id'] ?? null);

        return is_numeric($rawUid) && (int) $rawUid > 0 ? (int) $rawUid : 0;
    }
}
