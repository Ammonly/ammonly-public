<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Presentation\Block;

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
 * Atomic AI Copilot Topbar Launcher UI Plugin Block (`status` position across all `$currentTier`s).
 *
 * Strictly enforces the 3-condition authenticated availability gate (`AiChatAvailabilityGate`).
 *
 * @package App\Core\Assistant\Presentation\Block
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

        $this->registerCompanionTemplate($options, 'ai_copilot_drawer', 'blocks/_ai_copilot_drawer.twig', [
            'assistants'       => $serializedAssistants,
            'active_tier'      => $currentTier->value,
            'base_path'        => $basePath,
            'max_prompt_chars' => $maxPromptChars,
            'is_wcag'          => $this->isWcag($options),
            'is_shop'          => $this->isStorefrontSurface($options),
        ]);

        $variant = $this->resolveVariant($options);
        $rendered = $this->renderBlockTemplate('assistant/_topbar_ai_button.twig', [
            'label'           => $label,
            'assistant_count' => count($serializedAssistants),
            'variant'         => $variant,
            'is_wcag'         => $this->isWcag($options),
            'is_shop'         => $this->isStorefrontSurface($options),
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderTriggerButton($options, $label, count($serializedAssistants), $variant);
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

    /** @param array<string, mixed> $options */
    private function renderTriggerButton(
        array $options,
        string $label,
        int $assistantCount,
        string $variant = 'default',
    ): string {
        $labelEsc = $this->esc($label);
        $countAttr = (string) $assistantCount;
        $isCompact = $variant === 'compact';
        $cls = $isCompact
            ? 'btn btn-icon btn-ghost-secondary rounded-circle position-relative flex-shrink-0'
            : 'btn btn-sm btn-ghost-secondary rounded-pill d-inline-flex align-items-center '
                . 'gap-1 px-2 position-relative flex-shrink-0';
        $inner = $isCompact
            ? '<i class="bi bi-stars fs-3 text-primary" aria-hidden="true"></i>'
            : '<i class="bi bi-stars fs-4 text-primary" aria-hidden="true"></i>'
                . '<span class="badge bg-primary-lt text-primary-emphasis fw-semibold d-none d-xl-inline-block">'
                . 'AI</span>';

        $starsIcon = '<i class="bi bi-stars" aria-hidden="true"></i>';
        if ($this->isWcag($options)) {
            $cls = 'btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1 flex-shrink-0';
            $inner = $isCompact ? $starsIcon : sprintf('%s<span>%s</span>', $starsIcon, $labelEsc);
        } elseif ($this->isStorefrontSurface($options)) {
            $cls = 'shop-btn shop-btn--ghost shop-action-pill d-inline-flex align-items-center gap-1 flex-shrink-0';
            $inner = $isCompact
                ? $starsIcon
                : sprintf('%s<span class="d-none d-xl-inline fw-semibold">%s</span>', $starsIcon, $labelEsc);
        }

        return sprintf(
            '<button type="button" id="btn-topbar-ai-copilot" class="%s" '
            . 'data-bs-toggle="offcanvas" data-bs-target="#aiCopilotDrawer" '
            . 'aria-controls="aiCopilotDrawer" data-ai-assistants-count="%s" '
            . 'title="%s" aria-label="%s">%s</button>',
            $cls,
            $countAttr,
            $labelEsc,
            $labelEsc,
            $inner
        );
    }
}
