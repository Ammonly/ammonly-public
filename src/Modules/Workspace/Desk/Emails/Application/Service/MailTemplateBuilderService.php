<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailTemplateRepositoryInterface;

/**
 * Application service providing email template lookup and visual block persistence for `MailTemplateWebController`.
 */
final readonly class MailTemplateBuilderService
{
    public function __construct(private ?MailTemplateRepositoryInterface $templateRepository = null)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findTemplate(int $templateId, ?string $prefixOverride = null): ?array
    {
        return $this->templateRepository?->findById($templateId, $prefixOverride);
    }

    public function saveTemplateBlocks(
        int $templateId,
        string $blocksJson,
        string $compiledHtml,
        string $cssStyles,
        ?string $prefixOverride = null
    ): void {
        $this->templateRepository?->updateBlocks(
            $templateId,
            $blocksJson !== '' ? $blocksJson : null,
            $compiledHtml,
            $cssStyles !== '' ? $cssStyles : null,
            $prefixOverride
        );
    }
}
