<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;
use Yiisoft\Session\SessionInterface;

/**
 * Twig Extension for Sudo Mode / Step-Up Re-Authentication Status.
 *
 * @package App\Core\Security\StepUp\Presentation\Twig
 */
final class TwigSudoExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly ReAuthenticationServiceInterface $reAuthService,
        private readonly ?SessionInterface $session = null
    ) {
    }

    #[AsTwigFunction('is_sudo_elevated')]
    public function isSudoElevated(): bool
    {
        if ($this->session === null) {
            return false;
        }

        return $this->reAuthService->hasFreshAuth($this->session);
    }

    #[AsTwigFunction('sudo_remaining_seconds')]
    public function getSudoRemainingSeconds(): int
    {
        if ($this->session === null) {
            return 0;
        }

        return $this->reAuthService->getRemainingFreshSeconds($this->session);
    }

    #[AsTwigFunction('sudo_max_window')]
    public function getSudoMaxWindow(): int
    {
        return ReAuthenticationServiceInterface::DEFAULT_FRESHNESS_WINDOW;
    }
}
