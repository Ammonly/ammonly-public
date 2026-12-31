<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Translation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Multi-language translation resolver for template visual components and labels.
 */
final class TemplateLabelTranslator
{
    private const string LABEL_VAT_AMOUNT = 'VAT Amount';
    private const string LABEL_VERIFIED_DOC = 'Digitally Verified Document';

    /** Field label localization mapping for system fields and phrases across languages. */
    public const array TRANSLATION_MAP = [
        'invoice'           => ['pl' => 'Tax Invoice', 'en' => 'Tax Invoice'],
        'proforma'          => ['pl' => 'Proforma Invoice', 'en' => 'Proforma Invoice'],
        'total_net'         => ['pl' => 'Total Net', 'en' => 'Total Net'],
        'tax_vat'           => ['pl' => self::LABEL_VAT_AMOUNT, 'en' => self::LABEL_VAT_AMOUNT],
        'total_gross'       => ['pl' => 'Total Gross', 'en' => 'Total Gross'],
        'due_date'          => ['pl' => 'Payment Due Date', 'en' => 'Payment Due Date'],
        'issue_date'        => ['pl' => 'Date of Issue', 'en' => 'Date of Issue'],
        'bank_account'      => ['pl' => 'Bank Account', 'en' => 'Bank Account'],
        'seller'            => ['pl' => 'Seller', 'en' => 'Seller'],
        'buyer'             => ['pl' => 'Buyer', 'en' => 'Buyer'],
        'nip'               => ['pl' => 'Tax ID', 'en' => 'Tax ID'],
        'document_no'       => ['pl' => 'Document No.', 'en' => 'Document No.'],
        'page'              => ['pl' => 'Page', 'en' => 'Page'],
        'verified_doc'      => [
            'pl' => self::LABEL_VERIFIED_DOC,
            'en' => self::LABEL_VERIFIED_DOC,
        ],
        'id'                => ['pl' => 'ID', 'en' => 'ID'],
        'name'              => ['pl' => 'Name', 'en' => 'Name'],
        'quantity'          => ['pl' => 'Quantity', 'en' => 'Quantity'],
        'unit'              => ['pl' => 'Unit', 'en' => 'Unit'],
        'price_net'         => ['pl' => 'Net Price', 'en' => 'Net Price'],
        'amount_net'        => ['pl' => 'Net Amount', 'en' => 'Net Amount'],
        'vat_rate'          => ['pl' => 'VAT Rate', 'en' => 'VAT Rate'],
        'amount_vat'        => ['pl' => self::LABEL_VAT_AMOUNT, 'en' => self::LABEL_VAT_AMOUNT],
        'amount_gross'      => ['pl' => 'Gross Amount', 'en' => 'Gross Amount'],
        'created_at'        => ['pl' => 'Created At', 'en' => 'Created At'],
        'status'            => ['pl' => 'Status', 'en' => 'Status'],
        'total'             => ['pl' => 'Total', 'en' => 'Total'],
        'subtotal'          => ['pl' => 'Subtotal', 'en' => 'Subtotal'],
        'tax_total'         => ['pl' => 'Tax Total', 'en' => 'Tax Total'],
        'grand_total'       => ['pl' => 'Grand Total', 'en' => 'Grand Total'],
        'company_name'      => ['pl' => 'Company Name', 'en' => 'Company Name'],
        'tax_identifier'    => ['pl' => 'Tax Identifier', 'en' => 'Tax Identifier'],
        'verified_document' => [
            'pl' => self::LABEL_VERIFIED_DOC,
            'en' => self::LABEL_VERIFIED_DOC,
        ],
    ];

    /** @var array<string, array<string, string>> */
    private static array $pdfCatalogCache = [];

    /**
     * Resolves a localized label for a technical field key or document phrase.
     *
     * @param string      $fieldKey Technical identifier or phrase.
     * @param string|null $fallback Optional fallback text.
     * @param string      $lang     Target ISO language code.
     * @return string Escaped localized label.
     */
    public static function translate(string $fieldKey, ?string $fallback = null, string $lang = 'pl'): string
    {
        $langCode = in_array(strtolower(trim($lang)), ['pl', 'en'], true) ? strtolower(trim($lang)) : 'en';
        $catalog = self::loadPdfCatalog($langCode);
        $enCatalog = $langCode === 'en' ? $catalog : self::loadPdfCatalog('en');
        $resolved = $catalog[$fieldKey]
            ?? $enCatalog[$fieldKey]
            ?? self::TRANSLATION_MAP[$fieldKey][$langCode]
            ?? self::TRANSLATION_MAP[$fieldKey]['en']
            ?? self::TRANSLATION_MAP[$fieldKey]['pl']
            ?? (trim((string)($fallback ?? '')) !== '' ? (string)$fallback : $fieldKey);

        return htmlspecialchars($resolved, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return array<string, string> */
    private static function loadPdfCatalog(string $langCode): array
    {
        if (isset(self::$pdfCatalogCache[$langCode])) {
            return self::$pdfCatalogCache[$langCode];
        }
        $file = dirname(__DIR__, 5) . '/resources/translations/' . $langCode . '/pdf.php';
        $raw = is_file($file) ? (static fn(string $p): mixed => include $p)($file) : null;
        $clean = [];
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $clean[$k] = $v;
                }
            }
        }

        return self::$pdfCatalogCache[$langCode] = $clean;
    }
}
