<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Access\Application\RecordView;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Domain\Contract\RecordViewProviderInterface;

/**
 * Custom single-record view provider mounting the dedicated Data Access Management matrix
 * and sharing rules console directly on `/system/access/{id}`.
 *
 * @package App\Modules\Panel\Identity\Access\Application\RecordView
 */
final readonly class AccessConfigurationRecordViewProvider implements RecordViewProviderInterface
{
    public const string PROVIDER_KEY = 'access_configuration';

    public function getProviderKey(): string
    {
        return self::PROVIDER_KEY;
    }

    public function getTemplatePath(): string
    {
        return 'engine/partials/access_manager_board.twig';
    }

    /** {@inheritdoc} */
    public function getStylesheets(): array
    {
        return [
            '/assets/css/engine-configuration-boards.css',
            '/assets/access/access-matrix.css',
        ];
    }

    /** {@inheritdoc} */
    public function getScripts(): array
    {
        return [
            '/assets/engine/record/record-fields-customizer.js',
            '/assets/access/access-rules-pagination.js',
            '/assets/access/access-rules-modal.js',
            '/assets/modules/access/access-manager-renderers.js',
            '/assets/modules/access/access-manager.js',
        ];
    }

    /** {@inheritdoc} */
    public function buildViewContext(
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        unset($moduleName, $context, $level);

        return [
            'record_view_mode'  => true,
            'access_record_id'  => $recordId,
            'access_record_row' => $record,
        ];
    }
}
