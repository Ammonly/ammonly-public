<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig Extension for Content Security Policy (CSP) Level 3 Helpers (`csp_nonce`, `csp_script_attr`).
 *
 * @package App\Core\Security\Csp
 */
final class TwigCspExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly CspNonceManagerInterface $nonceManager
    ) {
    }

    public function getNonceManager(): CspNonceManagerInterface
    {
        return $this->nonceManager;
    }

    #[AsTwigFunction('csp_nonce')]
    public function getNonce(): string
    {
        return $this->nonceManager->getNonce();
    }

    #[AsTwigFunction('csp_script_attr', isSafe: ['html'])]
    public function renderNonceAttr(): string
    {
        $nonce = htmlspecialchars($this->getNonce(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return sprintf('nonce="%s"', $nonce);
    }
}
