<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Registers the live Shop <-> CRM conversation thread and FAQ management tab on Inquiries detail views.
 */
final readonly class InquiriesExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    public function supports(string $moduleName): bool
    {
        return strtolower($moduleName) === 'inquiries';
    }

    public function getTabs(string $moduleName, string $moduleType): array
    {
        return [
            [
                'id' => 'inquiry_conversation_thread',
                'label' => 'Conversation Thread',
                'category' => 'app',
                'icon' => 'bi bi-chat-dots',
                'partial' => '@Inquiries/partials/conversation_thread.twig',
                'has_add' => false,
                'add_title' => '',
                'views' => ['detail'],
            ],
        ];
    }
}
