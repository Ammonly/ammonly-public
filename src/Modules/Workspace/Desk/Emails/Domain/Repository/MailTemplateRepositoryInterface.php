<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain Repository Contract for Email Templates.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Repository
 */
interface MailTemplateRepositoryInterface
{
    /**
     * Finds email template row by primary ID.
     *
     * @param int                    $templateId     Primary key ID.
     * @param string|null            $prefixOverride Optional tier table prefix override.
     * @param PermissionContext|null $context        Optional permission context for owner-scope enforcement.
     * @return array<string, mixed>|null Associative row or null.
     */
    public function findById(
        int $templateId,
        ?string $prefixOverride = null,
        ?PermissionContext $context = null,
    ): ?array;

    /**
     * Finds active email templates by module category.
     *
     * @param string                 $category       Module category name.
     * @param PermissionContext|null $context        Optional permission context for owner scope filtering.
     * @param string|null            $prefixOverride Optional tier table prefix override.
     * @return array<int, array<string, mixed>> List of matching active templates.
     */
    public function findActiveByCategory(
        string $category,
        ?PermissionContext $context = null,
        ?string $prefixOverride = null
    ): array;

    /**
     * Updates email template visual blocks, compiled HTML and CSS styles.
     *
     * @param int         $templateId     Primary key ID.
     * @param string|null $blocksJson     Raw JSON blocks representation or null.
     * @param string      $compiledHtml   Rendered HTML body.
     * @param string|null $cssStyles      Styles block or null.
     * @param string|null $prefixOverride Optional tier table prefix override.
     * @return bool True if updated successfully.
     */
    public function updateBlocks(
        int $templateId,
        ?string $blocksJson,
        string $compiledHtml,
        ?string $cssStyles,
        ?string $prefixOverride = null
    ): bool;

    /**
     * Persists a Webmail Quick Response into `{prefix}mod_mail_template_records`.
     *
     * @return array{id: int, code: string, name: string, subject: string, body_html: string}|null
     */
    public function createQuickTemplate(
        string $name,
        string $subject,
        string $sanitizedHtml,
        int $actorUserId,
        ?string $prefixOverride = null,
    ): ?array;
}
