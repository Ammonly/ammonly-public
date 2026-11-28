<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Domain\Contract\RecordViewProviderInterface;

/**
 * Mounts `AmmonlyCalendarEngine` as a standalone single-record view scoped to the active parent record.
 *
 * @package App\Core\RecordView\Application\Provider
 */
final readonly class EmbeddedCalendarRecordViewProvider implements RecordViewProviderInterface
{
    public const string PROVIDER_KEY = 'embedded_calendar';

    public function getProviderKey(): string
    {
        return self::PROVIDER_KEY;
    }

    public function getTemplatePath(): string
    {
        return 'engine/partials/embedded_calendar_view.twig';
    }

    /** {@inheritdoc} */
    public function getStylesheets(): array
    {
        return [];
    }

    /** {@inheritdoc} */
    public function getScripts(): array
    {
        return ['/assets/engine/calendar/ammonly-calendar-engine.js'];
    }

    /** {@inheritdoc} */
    public function buildViewContext(
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        $cfg = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        $targetModule = isset($cfg['target_module']) && is_string($cfg['target_module']) && $cfg['target_module'] !== ''
            ? $cfg['target_module']
            : $moduleName;

        return [
            'calendar_embed_scope' => [
                'target_module'    => $targetModule,
                'parent_module'    => $targetModule !== $moduleName ? $moduleName : null,
                'parent_record_id' => $targetModule !== $moduleName ? $recordId : null,
                'date_start_field' => isset($cfg['date_start_field']) ? (string) $cfg['date_start_field'] : null,
                'date_end_field'   => isset($cfg['date_end_field']) ? (string) $cfg['date_end_field'] : null,
                'density'          => 'full',
            ],
        ];
    }
}
