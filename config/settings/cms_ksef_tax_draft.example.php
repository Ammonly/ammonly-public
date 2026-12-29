<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * TEMPORARY CMS TAX & KSeF FA(3) DRAFT SKELETON CONFIGURATION.
 *
 * Copy to `config/settings/cms_ksef_tax_draft.php` to override per instance.
 *
 * IMPORTANT ARCHITECTURAL NOTE:
 * 1. Live KSeF communication is intentionally hard-blocked in `0.0.x` (`KsefEnvironmentSafetyGuard`).
 * 2. Zero regional defaults (`default_country_code` / `default_currency_code`) are hardcoded in `CMS` PHP code.
 * 3. XML target namespace is read offline directly from `resources/schemas/ksef/FA_3_v1-0E.xsd` (zero network/URL).
 */
$xsdRelativePath = 'resources/schemas/ksef/FA_3_v1-0E.xsd';
$xsdFullPath = dirname(__DIR__, 2) . '/' . $xsdRelativePath;
$xsdHead = is_file($xsdFullPath) ? (string) file_get_contents($xsdFullPath, false, null, 0, 1024) : '';
$xsdNamespace = preg_match('/targetNamespace="([^"]+)"/', $xsdHead, $nsMatch) === 1 ? $nsMatch[1] : '';

return [
    'schema' => [
        'namespace'         => $xsdNamespace,
        'form_code'         => 'FA',
        'system_code'       => 'FA (3)',
        'schema_version'    => '1-0E',
        'form_variant'      => '3',
        'xsd_relative_path' => $xsdRelativePath,
        'system_info'       => 'Ammonly CMS Draft Skeleton',
    ],
    'eligibility' => [
        'b2c_nip_receipt_cliff_date' => null,
        'b2c_nip_receipt_max_gross'  => null,
    ],
    'defaults' => [
        'default_country_code'  => '',
        'default_currency_code' => '',
        'default_unit'          => 'pcs',
        'draft_number_prefix'   => 'DRAFT-',
    ],
    'rate_buckets' => [
        '23'        => ['fa3_code' => '23', 'net_node' => 'P_13_1', 'vat_node' => 'P_14_1'],
        'VAT_23'    => ['fa3_code' => '23', 'net_node' => 'P_13_1', 'vat_node' => 'P_14_1'],
        '22'        => ['fa3_code' => '22', 'net_node' => 'P_13_1', 'vat_node' => 'P_14_1'],
        'VAT_22'    => ['fa3_code' => '22', 'net_node' => 'P_13_1', 'vat_node' => 'P_14_1'],
        '8'         => ['fa3_code' => '8', 'net_node' => 'P_13_2', 'vat_node' => 'P_14_2'],
        'VAT_8'     => ['fa3_code' => '8', 'net_node' => 'P_13_2', 'vat_node' => 'P_14_2'],
        '7'         => ['fa3_code' => '7', 'net_node' => 'P_13_2', 'vat_node' => 'P_14_2'],
        'VAT_7'     => ['fa3_code' => '7', 'net_node' => 'P_13_2', 'vat_node' => 'P_14_2'],
        '5'         => ['fa3_code' => '5', 'net_node' => 'P_13_3', 'vat_node' => 'P_14_3'],
        'VAT_5'     => ['fa3_code' => '5', 'net_node' => 'P_13_3', 'vat_node' => 'P_14_3'],
        '4'         => ['fa3_code' => '4', 'net_node' => 'P_13_4', 'vat_node' => 'P_14_4'],
        'VAT_4'     => ['fa3_code' => '4', 'net_node' => 'P_13_4', 'vat_node' => 'P_14_4'],
        '3'         => ['fa3_code' => '3', 'net_node' => 'P_13_4', 'vat_node' => 'P_14_4'],
        'VAT_3'     => ['fa3_code' => '3', 'net_node' => 'P_13_4', 'vat_node' => 'P_14_4'],
        '0'         => ['fa3_code' => '0 KR', 'net_node' => 'P_13_6_1', 'vat_node' => null],
        '0 KR'      => ['fa3_code' => '0 KR', 'net_node' => 'P_13_6_1', 'vat_node' => null],
        'VAT_0'     => ['fa3_code' => '0 KR', 'net_node' => 'P_13_6_1', 'vat_node' => null],
        '0 WDT'     => ['fa3_code' => '0 WDT', 'net_node' => 'P_13_6_2', 'vat_node' => null],
        'VAT_0_WDT' => ['fa3_code' => '0 WDT', 'net_node' => 'P_13_6_2', 'vat_node' => null],
        '0 EX'      => ['fa3_code' => '0 EX', 'net_node' => 'P_13_6_3', 'vat_node' => null],
        'VAT_0_EX'  => ['fa3_code' => '0 EX', 'net_node' => 'P_13_6_3', 'vat_node' => null],
        'ZW'        => ['fa3_code' => 'zw', 'net_node' => 'P_13_7', 'vat_node' => null],
        'VAT_ZW'    => ['fa3_code' => 'zw', 'net_node' => 'P_13_7', 'vat_node' => null],
        'NP'        => ['fa3_code' => 'np I', 'net_node' => 'P_13_8', 'vat_node' => null],
        'NP I'      => ['fa3_code' => 'np I', 'net_node' => 'P_13_8', 'vat_node' => null],
        'VAT_NP'    => ['fa3_code' => 'np I', 'net_node' => 'P_13_8', 'vat_node' => null],
        'NP II'     => ['fa3_code' => 'np II', 'net_node' => 'P_13_9', 'vat_node' => null],
        'VAT_NP_II' => ['fa3_code' => 'np II', 'net_node' => 'P_13_9', 'vat_node' => null],
        'OO'        => ['fa3_code' => 'oo', 'net_node' => 'P_13_10', 'vat_node' => null],
        'VAT_OO'    => ['fa3_code' => 'oo', 'net_node' => 'P_13_10', 'vat_node' => null],
    ],
];
