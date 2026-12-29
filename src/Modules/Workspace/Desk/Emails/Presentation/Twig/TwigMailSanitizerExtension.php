<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailHtmlSanitizer;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Exposes server-side `MailHtmlSanitizer` to isolated email preview templates across all 4 tiers.
 */
final class TwigMailSanitizerExtension extends AbstractAttributeTwigExtension
{
    private MailHtmlSanitizer $sanitizer;

    public function __construct(?MailHtmlSanitizer $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? new MailHtmlSanitizer();
    }

    #[AsTwigFilter('sanitize_mail_html')]
    #[AsTwigFunction('sanitize_mail_html')]
    public function sanitizeMailHtml(mixed $rawHtml, bool $allowRemoteImages = false): string
    {
        $html = is_scalar($rawHtml) ? (string) $rawHtml : '';
        if ($html === '') {
            return '';
        }

        return $this->sanitizer->sanitize($html, $allowRemoteImages)['html'];
    }
}
