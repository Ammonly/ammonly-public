<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\RecordView;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Domain\Contract\RecordViewProviderInterface;

/**
 * Custom single-record view provider mounting the interactive Workflow DAG Configuration & Monitor
 * directly on `/automation/workflows/{id}` without requiring list-level tree mode.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\RecordView
 */
final readonly class WorkflowConfigurationRecordViewProvider implements RecordViewProviderInterface
{
    public const string PROVIDER_KEY = 'workflow_configuration';

    public function getProviderKey(): string
    {
        return self::PROVIDER_KEY;
    }

    public function getTemplatePath(): string
    {
        return '@Workflows/partials/workflows_manager_board.twig';
    }

    /** {@inheritdoc} */
    public function getStylesheets(): array
    {
        return [
            '/assets/css/engine-configuration-boards.css',
            '/assets/css/workflow/workflow_editor.css',
        ];
    }

    /** {@inheritdoc} */
    public function getScripts(): array
    {
        return [
            '/assets/engine/record/record-fields-customizer.js',
            '/assets/js/workflow/ammonly-dag-renderer.js',
            '/assets/js/workflow/ammonly-dag-canvas.js',
            '/assets/js/workflow/workflow_nodes.js',
            '/assets/js/workflow/workflow_editor.js',
            '/assets/engine/workflow_wizard.js',
            '/assets/engine/workflow_suite.js',
            '/assets/modules/workflows/workflow-command-picker.js',
            '/assets/modules/workflows/workflows-manager.js',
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
        return [
            'record_view_mode'    => true,
            'workflow_record_id'  => $recordId,
            'workflow_record_row' => $record,
        ];
    }
}
