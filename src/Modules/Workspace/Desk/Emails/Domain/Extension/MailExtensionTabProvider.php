<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for Mail Templates.
 *
 * @package App\Modules\Workspace\Start\Users\Mail\Domain\Extension
 */
final readonly class MailExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return strtolower($moduleName) === 'mail_templates';
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        if (!$this->supports($moduleName)) {
            return [];
        }

        return [
            [
                'id'        => 'email_preview',
                'label'     => 'Template Preview',
                'category'  => 'app',
                'icon'      => 'bi bi-envelope-paper',
                'partial'   => 'engine/partials/email_preview_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
        ];
    }
}
