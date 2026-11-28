<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for custom domain workspaces mounted as independent single-record views.
 *
 * @package App\Core\RecordView\Domain\Contract
 */
interface RecordViewProviderInterface
{
    /**
     * Returns the unique whitelisted provider key stored in `core_record_view_records.provider_key`.
     */
    public function getProviderKey(): string;

    /**
     * Returns the Twig partial path rendered inside `#engine-record-view-outlet`.
     */
    public function getTemplatePath(): string;

    /**
     * Returns CSS stylesheet asset paths required exclusively when this view is active.
     *
     * @return list<string>
     */
    public function getStylesheets(): array;

    /**
     * Returns JS script asset paths required exclusively when this view is active.
     *
     * @return list<string>
     */
    public function getScripts(): array;

    /**
     * Builds domain-specific Twig template variables for the custom workspace.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function buildViewContext(
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        ?string $level = null,
    ): array;
}
