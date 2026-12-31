<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Builds categorized available variable catalogs for visual template designers.
 *
 * @package App\Core\Template\Application\Service\Catalog
 */
final class TemplateVariableCatalogResolver
{
    /**
     * Compiles complete categorized variable tree.
     *
     * @param string                            $moduleName Target module machine name.
     * @param array<int, array<string, mixed>>  $fields     Module field definitions.
     * @return array<string, mixed> Categorized dictionary for frontend Variable Picker.
     */
    public function resolveCatalog(string $moduleName, array $fields): array
    {
        $recordVariables = [];
        foreach ($fields as $field) {
            $key = (string)($field['field_key'] ?? '');
            $label = (string)($field['label'] ?? $key);
            if ($key !== '') {
                $recordVariables[] = [
                    'token' => 'record.' . $key,
                    'label' => $label,
                    'type'  => (string)($field['category'] ?? 'textual'),
                ];
            }
        }

        return [
            'module' => $moduleName,
            'groups' => [
                [
                    'name'      => 'Record fields (' . $moduleName . ')',
                    'variables' => $recordVariables,
                ],
                [
                    'name'      => 'Issuer / Company details (Structure)',
                    'variables' => [
                        ['token' => 'issuer.name', 'label' => 'Issuer company name'],
                        ['token' => 'issuer.tax_identifier', 'label' => 'Issuer NIP / Tax ID'],
                        ['token' => 'issuer.address', 'label' => 'Issuer full address'],
                        ['token' => 'issuer.email', 'label' => 'Issuer email address'],
                        ['token' => 'issuer.phone', 'label' => 'Issuer phone number'],
                        ['token' => 'issuer.website', 'label' => 'Issuer website URL'],
                        ['token' => 'issuer.bank_name', 'label' => 'Issuer bank name'],
                        ['token' => 'issuer.bank_account', 'label' => 'Issuer bank account (IBAN)'],
                    ],
                ],
                [
                    'name'      => 'Logged in user (Author)',
                    'variables' => [
                        ['token' => 'user.full_name', 'label' => 'Author full name'],
                        ['token' => 'user.email', 'label' => 'Author email address'],
                        ['token' => 'user.phone', 'label' => 'Author phone number'],
                        ['token' => 'user.job_title', 'label' => 'Author job title'],
                        ['token' => 'user.signature_html', 'label' => 'Author HTML signature'],
                    ],
                ],
                [
                    'name'      => 'System and context variables',
                    'variables' => [
                        ['token' => 'system.company_name', 'label' => 'Company name'],
                        ['token' => 'system.app_name', 'label' => 'Application name'],
                        ['token' => 'system.app_url', 'label' => 'Base application URL'],
                        ['token' => 'context.today', 'label' => 'Current date (YYYY-MM-DD)'],
                        ['token' => 'context.date', 'label' => 'Current date (DD.MM.YYYY)'],
                        ['token' => 'context.locale', 'label' => 'Template language (pl, en, de)'],
                        [
                            'token' => 'related_modules_summary',
                            'label' => 'Related modules summary (non-empty modules)',
                        ],
                    ],
                ],
            ],
        ];
    }
}
