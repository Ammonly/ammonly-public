<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;
use Yiisoft\Csrf\CsrfTokenInterface;

/**
 * Twig Extension for Universal CSRF Helpers (`csrf_token`, `csrf_field`, `csrf_meta`).
 *
 * @package App\Core\Security\Csrf
 */
final class TwigCsrfExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly CsrfTokenManagerInterface $csrfTokenManager
    ) {
    }

    #[AsTwigFunction('csrf_token')]
    public function getCsrfToken(): string
    {
        return $this->csrfTokenManager instanceof CsrfTokenInterface
            ? $this->csrfTokenManager->getValue()
            : $this->csrfTokenManager->getToken();
    }

    #[AsTwigFunction('csrf_field', isSafe: ['html'])]
    public function renderCsrfField(): string
    {
        $token = htmlspecialchars($this->getCsrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return sprintf('<input type="hidden" name="_csrf" value="%s">', $token);
    }

    #[AsTwigFunction('csrf_meta', isSafe: ['html'])]
    public function renderCsrfMeta(): string
    {
        $token = htmlspecialchars($this->getCsrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return sprintf('<meta name="csrf-token" content="%s">', $token);
    }
}
