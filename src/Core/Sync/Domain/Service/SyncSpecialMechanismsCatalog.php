<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Catalog of built-in special conversion and bridging mechanisms for Step 3 of the Sync Wizard.
 *
 * Provides ready-to-activate cross-tier transformation handlers (e.g. converting CRM contacts
 * into Helpdesk portal users and co-owners, comment authorship mapping, parent cascade hydration).
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class SyncSpecialMechanismsCatalog
{
    /**
     * Returns all available special synchronization mechanisms with default configuration.
     *
     * @param string|null $moduleName Optional module filter to highlight applicable mechanisms.
     * @return list<array<string, mixed>>
     */
    public static function getAll(?string $moduleName = null): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $mod = strtolower((string) $moduleName);
        $catalog = [
            [
                'key'             => 'contact_to_user_bridge',
                'title'           => 'Contact (CRM) <-> Portal User / Co-Owner (Helpdesk) Conversion',
                'description'     => 'Automatically provisions or links a user account in the target tier '
                    . 'from a CRM contact and assigns ticket contacts into co_owners.',
                'icon'            => 'bi bi-person-lines-fill',
                'badge'           => 'Identity & Accounts',
                'default_enabled' => true,
                'modules'         => ['tickets', 'contacts', 'companies'],
                'options'         => [
                    'crm_contacts_to_helpdesk' => [
                        'label'   => 'Ticket contact mapping mode',
                        'default' => 'co_owners_all',
                        'choices' => [
                            'co_owners_all'       => 'All linked contacts as Co-Owners (co_owners)',
                            'co_owners_requester' => 'Primary requester contact only as Co-Owner',
                        ],
                    ],
                    'helpdesk_owner_mode' => [
                        'label'   => 'Target tier record owner',
                        'default' => 'sync_system_user',
                        'choices' => [
                            'sync_system_user' => 'System integration account: synchronization',
                            'first_contact'    => 'First provisioned contact user account',
                        ],
                    ],
                ],
            ],
            [
                'key'             => 'actor_authorship_bridge',
                'title'           => 'Comment & Note Author Identity Bridge',
                'description'     => 'Translates comment authorship between CRM staff and Helpdesk portal '
                    . "users via {$panelPrefix}core_sync_actors while preserving author attribution.",
                'icon'            => 'bi bi-chat-quote',
                'badge'           => 'Authorship',
                'default_enabled' => true,
                'modules'         => ['comments', 'tickets', 'work_time', '*'],
                'options'         => [],
            ],
            [
                'key'             => 'parent_cascade_hydration',
                'title'           => 'Automatic Parent Record Cascade Hydration',
                'description'     => 'If a synchronized record references a Company or Ticket not yet '
                    . 'replicated, automatically synchronizes the parent first and remaps the foreign key.',
                'icon'            => 'bi bi-diagram-3',
                'badge'           => 'Relations & FK',
                'default_enabled' => true,
                'modules'         => ['*'],
                'options'         => [],
            ],
            [
                'key'             => 'linked_emails_bridge',
                'title'           => 'Linked Email Threads & Document Attachments Replication',
                'description'     => 'Synchronizes email messages and documents linked to a service ticket '
                    . 'across tiers while preserving thread continuity.',
                'icon'            => 'bi bi-envelope-paper',
                'badge'           => 'Sub-Entities',
                'default_enabled' => true,
                'modules'         => ['tickets', 'emails', 'documents', '*'],
                'options'         => [],
            ],
            [
                'key'             => 'privacy_internal_gate',
                'title'           => 'Internal Note Privacy & Confidential Field Gate',
                'description'     => 'Blocks internal agent notes (is_internal = 1) and strips confidential '
                    . 'financial fields before dispatching payloads to the customer portal.',
                'icon'            => 'bi bi-shield-lock',
                'badge'           => 'Security',
                'default_enabled' => true,
                'modules'         => ['*'],
                'options'         => [],
            ],
        ];

        if ($mod === '') {
            return $catalog;
        }

        foreach ($catalog as &$item) {
            $supported = $item['modules'];
            $item['is_recommended'] = in_array($mod, $supported, true) || in_array('*', $supported, true);
        }
        unset($item);

        return $catalog;
    }

    /**
     * Resolves active mechanisms state for a module row, merging stored JSON with defaults.
     *
     * @param array<string, mixed>|null $moduleRow
     * @return array<string, mixed>
     */
    public static function resolveForModule(?array $moduleRow): array
    {
        $defaults = [
            'contact_to_user_bridge'   => true,
            'actor_authorship_bridge'  => true,
            'parent_cascade_hydration' => true,
            'linked_emails_bridge'     => true,
            'privacy_internal_gate'    => true,
            'crm_contacts_to_helpdesk' => 'co_owners_all',
            'helpdesk_owner_mode'      => 'sync_system_user',
        ];

        if (!is_array($moduleRow)) {
            return $defaults;
        }

        foreach (['ownership_policy_json', 'special_mechanisms_json'] as $col) {
            if (!empty($moduleRow[$col]) && is_string($moduleRow[$col])) {
                $decoded = json_decode($moduleRow[$col], true);
                if (is_array($decoded)) {
                    $defaults = array_merge($defaults, $decoded);
                }
            }
        }

        return $defaults;
    }
}
