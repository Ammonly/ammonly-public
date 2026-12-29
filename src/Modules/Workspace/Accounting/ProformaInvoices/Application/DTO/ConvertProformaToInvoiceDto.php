<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\ProformaInvoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for converting a CRM Proforma (#73) into a statutory FA(3) Invoice (#70).
 */
final class ConvertProformaToInvoiceDto
{
    private const string ISO_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';
    private const string DECIMAL_PATTERN = '/^\d+(?:\.\d{1,2})?$/';

    #[Data('invoice_kind')]
    #[In(['VAT', 'ZAL'])]
    public string $invoiceKind = 'VAT';

    #[Data('advance_gross_amount')]
    #[Length(max: 32, skipOnEmpty: true)]
    #[Regex(self::DECIMAL_PATTERN, skipOnEmpty: true)]
    public ?string $advanceGrossAmount = null;

    #[Data('advance_percentage')]
    #[Length(max: 16, skipOnEmpty: true)]
    #[Regex(self::DECIMAL_PATTERN, skipOnEmpty: true)]
    public ?string $advancePercentage = null;

    #[Data('seller_bank_account_id')]
    #[Integer(min: 1, skipOnEmpty: true)]
    public ?int $sellerBankAccountId = null;

    #[Data('issue_date')]
    #[Length(max: 10, skipOnEmpty: true)]
    #[Regex(self::ISO_DATE_PATTERN, skipOnEmpty: true)]
    public ?string $issueDate = null;

    #[Data('sale_date')]
    #[Length(max: 10, skipOnEmpty: true)]
    #[Regex(self::ISO_DATE_PATTERN, skipOnEmpty: true)]
    public ?string $saleDate = null;

    #[Data('payment_due_date')]
    #[Length(max: 10, skipOnEmpty: true)]
    #[Regex(self::ISO_DATE_PATTERN, skipOnEmpty: true)]
    public ?string $paymentDueDate = null;

    /** @return array<string, mixed> */
    public function toOptionsArray(): array
    {
        $options = ['invoice_kind' => $this->invoiceKind];
        foreach ([
            'advance_gross_amount' => $this->advanceGrossAmount,
            'advance_percentage' => $this->advancePercentage,
            'issue_date' => $this->issueDate,
            'sale_date' => $this->saleDate,
            'payment_due_date' => $this->paymentDueDate,
        ] as $key => $val) {
            if ($val !== null && $val !== '') {
                $options[$key] = $val;
            }
        }
        if ($this->sellerBankAccountId !== null && $this->sellerBankAccountId > 0) {
            $options['seller_bank_account_id'] = $this->sellerBankAccountId;
        }

        return $options;
    }
}
