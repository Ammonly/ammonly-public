<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$bankAccountsIcon = 'bi bi-bank2';

return [
    'id' => 110,
    'name' => 'bank_accounts',
    'label' => 'Bank Accounts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('bank_accounts'),
    'table_alias' => 'bnk',
    'route_url' => '/bank-accounts',
    'api_endpoint' => '/api/v1/engine/bank_accounts/list',
    'icon_class' => $bankAccountsIcon,
    'description' => 'Organizational, factor, customer, and supplier bank accounts (TRachunekBankowy & White List)',
    'tier_id' => 3,
    'tier' => 'workspace',
    'pack' => 'Accounting',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'accounting',
        'parent_label' => 'Accounting',
        'parent_icon' => 'bi bi-calculator',
        'sort_order' => 30,
        'label' => 'Bank Accounts',
        'icon' => $bankAccountsIcon,
    ],
    'dependencies' => ['companies', 'suppliers'],
    'permissions' => [
        'access' => 'Access bank accounts registry',
        'create' => 'Register bank account',
        'edit' => 'Edit bank account metadata',
        'delete' => 'Archive bank account',
    ],
    'settings' => [],
    'cron' => [],
];
