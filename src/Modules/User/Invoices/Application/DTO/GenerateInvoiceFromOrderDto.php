<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for converting a CRM Order (#69) into a CRM Invoice (#70).
 */
final class GenerateInvoiceFromOrderDto
{
    private const string ISO_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

    #[Data('invoice_kind')]
    #[In(['VAT', 'ZAL', 'ROZ', 'UPR', 'PROFORMA'])]
    public string $invoiceKind = 'VAT';

    #[Data('advance_gross_amount')]
    #[Length(max: 32, skipOnEmpty: true)]
    #[Regex('/^\d+(?:\.\d{1,2})?$/', skipOnEmpty: true)]
    public ?string $advanceGrossAmount = null;

    #[Data('margin_procedure')]
    #[In(['none', 'tourism', 'used_goods', 'art_works', 'antiques'])]
    public string $marginProcedure = 'none';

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

    /**
     * @return array<string, mixed>
     */
    public function toOptionsArray(): array
    {
        $options = [
            'invoice_kind' => $this->invoiceKind,
            'margin_procedure' => $this->marginProcedure,
        ];
        if ($this->advanceGrossAmount !== null && $this->advanceGrossAmount !== '') {
            $options['advance_gross_amount'] = $this->advanceGrossAmount;
        }
        if ($this->issueDate !== null && $this->issueDate !== '') {
            $options['issue_date'] = $this->issueDate;
        }
        if ($this->saleDate !== null && $this->saleDate !== '') {
            $options['sale_date'] = $this->saleDate;
        }
        if ($this->paymentDueDate !== null && $this->paymentDueDate !== '') {
            $options['payment_due_date'] = $this->paymentDueDate;
        }

        return $options;
    }
}
