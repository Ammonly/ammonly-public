<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMElement;

/**
 * Serializes FA(3) `<Rozliczenie>`, `<Platnosc>` (partial payments, `TerminOpis`, `TRachunekBankowy`,
 * factor accounts, `Skonto`, `IPKSeF`), and `<WarunkiTransakcji>` nodes in strict XSD sequence order.
 */
final readonly class Fa3PaymentAndTermsXmlBuilder
{
    public function __construct(
        private Fa3PartyAndFooterXmlBuilder $domHelper,
    ) {
    }

    /** @param array<string, mixed> $invoice */
    public function appendSettlement(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $settlement = $this->domHelper->decodeBag($invoice['settlement_json'] ?? ($invoice['settlement'] ?? []));
        $charges = is_array($settlement['charges'] ?? null) ? $settlement['charges'] : [];
        $deductions = is_array($settlement['deductions'] ?? null) ? $settlement['deductions'] : [];
        if ($charges === [] && $deductions === []) {
            return;
        }

        $node = $this->domHelper->addChild($dom, $fa, $ns, 'settlement');
        $this->appendSettlementEntries($dom, $node, $ns, $charges, 'surcharges', 'surcharges_total');
        $this->appendSettlementEntries($dom, $node, $ns, $deductions, 'deductions', 'deductions_total');

        if (!empty($invoice['amount_to_pay'])) {
            $toPay = BigDecimal::of((string) $invoice['amount_to_pay'])->toScale(2, RoundingMode::HalfUp);
            $targetKey = $toPay->isNegative() ? 'amount_to_settle' : 'amount_to_pay';
            $this->domHelper->addText($dom, $node, $ns, $targetKey, $toPay->abs()->__toString());
        }
    }

    /** @param list<mixed> $entries */
    private function appendSettlementEntries(
        DOMDocument $dom,
        DOMElement $node,
        string $ns,
        array $entries,
        string $itemKey,
        string $totalKey,
    ): void {
        $sum = BigDecimal::zero();
        foreach ($entries as $item) {
            if (!is_array($item) || empty($item['amount']) || empty($item['reason'])) {
                continue;
            }
            $amt = BigDecimal::of((string) $item['amount'])->toScale(2, RoundingMode::HalfUp);
            $sum = $sum->plus($amt);
            $entryNode = $this->domHelper->addChild($dom, $node, $ns, $itemKey);
            $this->domHelper->addText($dom, $entryNode, $ns, 'settlement_amount', $amt->__toString());
            $reason = mb_substr((string) $item['reason'], 0, 256);
            $this->domHelper->addText($dom, $entryNode, $ns, 'settlement_reason', $reason);
        }
        if ($sum->isGreaterThan(BigDecimal::zero())) {
            $this->domHelper->addText($dom, $node, $ns, $totalKey, $sum->__toString());
        }
    }

    /** @param array<string, mixed> $invoice */
    public function appendPayment(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $pay = $this->domHelper->addChild($dom, $fa, $ns, 'payment');
        $this->appendPaymentStatusOrPartials($dom, $pay, $ns, $invoice);
        $this->appendDueDateAndDescription($dom, $pay, $ns, $invoice);
        $this->appendPaymentMethod($dom, $pay, $ns, $invoice);
        $this->appendBankAccounts($dom, $pay, $ns, $invoice);
        $this->appendSkontoAndPaymentLinks($dom, $pay, $ns, $invoice);
    }

    /** @param array<string, mixed> $invoice */
    public function appendTransactionTerms(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $termsBag = $this->domHelper->decodeBag($invoice['transaction_terms_json'] ?? []);
        $hasContract = !empty($invoice['contract_number_ref']) || !empty($termsBag['contracts']);
        $hasOrder = !empty($invoice['order_number_ref']) || !empty($termsBag['orders']);
        $delivery = trim((string) (
            $invoice['delivery_terms_note']
            ?? $invoice['incoterms_delivery_conditions']
            ?? $invoice['incoterms_code']
            ?? ($termsBag['delivery_terms'] ?? '')
        ));
        $agreedCur = strtoupper(trim((string) ($invoice['agreed_currency'] ?? ($termsBag['agreed_currency'] ?? ''))));
        $agreedRate = trim((string) ($invoice['agreed_exchange_rate'] ?? ($termsBag['agreed_exchange_rate'] ?? '')));
        $isIntermediary = !empty($invoice['is_intermediary_entity']) || !empty($termsBag['is_intermediary_entity']);
        $transportCode = trim((string) ($invoice['transport_type_code'] ?? ''));

        $hasAnyTerms = $hasContract || $hasOrder || $delivery !== ''
            || $agreedRate !== '' || $isIntermediary || $transportCode !== '';
        if (!$hasAnyTerms) {
            return;
        }

        $terms = $this->domHelper->addChild($dom, $fa, $ns, 'transaction_terms');
        $this->appendContractAndOrderRefs($dom, $terms, $ns, $invoice, $termsBag);

        foreach (is_array($termsBag['batch_numbers'] ?? null) ? $termsBag['batch_numbers'] : [] as $batch) {
            if (is_string($batch) && trim($batch) !== '') {
                $this->domHelper->addText($dom, $terms, $ns, 'batch_number', mb_substr(trim($batch), 0, 256));
            }
        }
        if ($delivery !== '') {
            $this->domHelper->addText($dom, $terms, $ns, 'delivery_terms', mb_substr($delivery, 0, 256));
        }
        if ($agreedRate !== '' && $agreedCur !== '' && $agreedCur !== 'PLN') {
            $scaled = BigDecimal::of($agreedRate)->toScale(6, RoundingMode::HalfUp)->__toString();
            $this->domHelper->addText($dom, $terms, $ns, 'agreed_rate', $scaled);
            $this->domHelper->addText($dom, $terms, $ns, 'agreed_currency', $agreedCur);
        }
        if ($transportCode !== '') {
            $this->appendTransportSubnode($dom, $terms, $ns, $transportCode, $invoice);
        }
        if ($isIntermediary) {
            $this->domHelper->addText($dom, $terms, $ns, 'intermediary_entity', '1');
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendTransportSubnode(
        DOMDocument $dom,
        DOMElement $terms,
        string $ns,
        string $transportCode,
        array $invoice,
    ): void {
        $tr = $this->domHelper->addChild($dom, $terms, $ns, 'transport');
        if ($transportCode === 'other' && !empty($invoice['transport_custom_desc'])) {
            $this->domHelper->addText($dom, $tr, $ns, 'other_transport_flag', '1');
            $desc = mb_substr(trim((string) $invoice['transport_custom_desc']), 0, 50);
            $this->domHelper->addText($dom, $tr, $ns, 'other_transport_desc', $desc);
        } elseif (in_array((int) $transportCode, [1, 2, 3, 4, 5, 7, 8], true)) {
            $this->domHelper->addText($dom, $tr, $ns, 'transport_type', (string) (int) $transportCode);
        }
        if (!empty($invoice['shipping_document_no'])) {
            $shipNo = trim((string) $invoice['shipping_document_no']);
            $this->domHelper->addText($dom, $tr, $ns, 'shipping_order_no', $shipNo);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendPaymentStatusOrPartials(DOMDocument $dom, DOMElement $pay, string $ns, array $invoice): void
    {
        $rawPartials = $invoice['partial_payments'] ?? ($invoice['partial_payments_json'] ?? []);
        $partials = $this->domHelper->decodeBag($rawPartials);
        if ($partials !== []) {
            $flag = ($invoice['payment_status'] ?? '') === 'paid' ? '2' : '1';
            $this->domHelper->addText($dom, $pay, $ns, 'partial_payment_flag', $flag);
            foreach ($partials as $part) {
                if (!is_array($part) || empty($part['amount']) || empty($part['date'])) {
                    continue;
                }
                $pNode = $this->domHelper->addChild($dom, $pay, $ns, 'partial_payment');
                $amt = BigDecimal::of((string) $part['amount'])->toScale(2, RoundingMode::HalfUp)->__toString();
                $this->domHelper->addText($dom, $pNode, $ns, 'partial_payment_amount', $amt);
                $this->domHelper->addText($dom, $pNode, $ns, 'partial_payment_date', (string) $part['date']);
            }
            return;
        }
        if (($invoice['payment_status'] ?? '') === 'paid' && !empty($invoice['paid_date'])) {
            $this->domHelper->addText($dom, $pay, $ns, 'paid_flag', '1');
            $this->domHelper->addText($dom, $pay, $ns, 'paid_date', (string) $invoice['paid_date']);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendDueDateAndDescription(DOMDocument $dom, DOMElement $pay, string $ns, array $invoice): void
    {
        $dueDate = trim((string) ($invoice['payment_due_date'] ?? ''));
        $termQty = (int) ($invoice['payment_term_quantity'] ?? $invoice['payment_term_count'] ?? 0);
        $termUnit = trim((string) ($invoice['payment_term_unit'] ?? ''));
        $termEvent = trim((string) ($invoice['payment_term_event'] ?? $invoice['payment_term_start_event'] ?? ''));
        $hasTermDesc = $termQty > 0 && $termUnit !== '' && $termEvent !== '';

        if ($dueDate === '' && !$hasTermDesc) {
            return;
        }
        $dueNode = $this->domHelper->addChild($dom, $pay, $ns, 'due_date_node');
        if ($dueDate !== '') {
            $this->domHelper->addText($dom, $dueNode, $ns, 'due_date', $dueDate);
        }
        if ($hasTermDesc) {
            $descNode = $this->domHelper->addChild($dom, $dueNode, $ns, 'due_desc_node');
            $this->domHelper->addText($dom, $descNode, $ns, 'due_desc_qty', (string) $termQty);
            $this->domHelper->addText($dom, $descNode, $ns, 'due_desc_unit', mb_substr($termUnit, 0, 50));
            $this->domHelper->addText($dom, $descNode, $ns, 'due_desc_event', mb_substr($termEvent, 0, 256));
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendPaymentMethod(DOMDocument $dom, DOMElement $pay, string $ns, array $invoice): void
    {
        $code = trim((string) ($invoice['payment_method_code'] ?? ''));
        $custom = trim((string) ($invoice['payment_method_custom'] ?? $invoice['payment_method_other_desc'] ?? ''));
        if ($code === 'other' || ($custom !== '' && !in_array((int) $code, [1, 2, 3, 4, 5, 6, 7], true))) {
            $this->domHelper->addText($dom, $pay, $ns, 'other_payment_flag', '1');
            $desc = mb_substr($custom !== '' ? $custom : 'Other', 0, 256);
            $this->domHelper->addText($dom, $pay, $ns, 'other_payment_desc', $desc);
            return;
        }
        if ($code !== '' && in_array((int) $code, [1, 2, 3, 4, 5, 6, 7], true)) {
            $this->domHelper->addText($dom, $pay, $ns, 'payment_method', (string) (int) $code);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendBankAccounts(DOMDocument $dom, DOMElement $pay, string $ns, array $invoice): void
    {
        $accounts = $this->domHelper->decodeBag($invoice['bank_accounts'] ?? ($invoice['bank_accounts_json'] ?? []));
        $singleSellerAcc = $this->domHelper->decodeBag($invoice['seller_bank_account'] ?? []);
        if ($accounts === [] && $singleSellerAcc !== []) {
            $accounts = [$singleSellerAcc];
        }
        if ($accounts === [] && !empty($invoice['bank_account_iban'])) {
            $accounts = [[
                'iban' => (string) $invoice['bank_account_iban'],
                'swift' => $invoice['bank_account_swift'] ?? null,
                'bank_name' => $invoice['bank_name'] ?? null,
                'own_bank_account_type' => $invoice['own_bank_account_type'] ?? null,
                'account_description' => $invoice['bank_account_description'] ?? null,
            ]];
        }
        foreach ($accounts as $acc) {
            if (!is_array($acc) || empty($acc['iban'])) {
                continue;
            }
            $tag = !empty($acc['is_factor_account']) ? 'factor_bank_account' : 'bank_account';
            $this->appendSingleBankAccountNode($dom, $pay, $ns, $tag, $acc);
        }

        $factorAcc = $this->domHelper->decodeBag($invoice['factor_bank_account'] ?? []);
        if ($factorAcc !== [] && !empty($factorAcc['iban'])) {
            $this->appendSingleBankAccountNode($dom, $pay, $ns, 'factor_bank_account', $factorAcc);
        }
    }

    /** @param array<string, mixed> $acc */
    private function appendSingleBankAccountNode(
        DOMDocument $dom,
        DOMElement $pay,
        string $ns,
        string $nodeKey,
        array $acc,
    ): void {
        $iban = (string) preg_replace('/\s+/', '', (string) $acc['iban']);
        if (strlen($iban) < 10 || strlen($iban) > 34) {
            return;
        }
        $rb = $this->domHelper->addChild($dom, $pay, $ns, $nodeKey);
        $this->domHelper->addText($dom, $rb, $ns, 'iban', $iban);
        $swift = $acc['swift'] ?? $acc['swift_bic'] ?? null;
        if (!empty($swift)) {
            $this->domHelper->addText($dom, $rb, $ns, 'swift', strtoupper(trim((string) $swift)));
        }
        $ownType = (int) ($acc['own_bank_account_type'] ?? $acc['bank_own_account_type'] ?? 0);
        if (in_array($ownType, [1, 2, 3], true)) {
            $this->domHelper->addText($dom, $rb, $ns, 'own_bank_type', (string) $ownType);
        }
        if (!empty($acc['bank_name'])) {
            $this->domHelper->addText($dom, $rb, $ns, 'bank_name', mb_substr(trim((string) $acc['bank_name']), 0, 256));
        }
        if (!empty($acc['account_description'])) {
            $desc = mb_substr(trim((string) $acc['account_description']), 0, 256);
            $this->domHelper->addText($dom, $rb, $ns, 'account_desc', $desc);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendSkontoAndPaymentLinks(DOMDocument $dom, DOMElement $pay, string $ns, array $invoice): void
    {
        $skontoTerms = trim((string) (
            $invoice['skonto_conditions'] ?? $invoice['skonto_terms'] ?? $invoice['cash_discount_terms'] ?? ''
        ));
        $skontoAmt = trim((string) (
            $invoice['skonto_amount_desc'] ?? $invoice['skonto_amount'] ?? $invoice['cash_discount_amount'] ?? ''
        ));
        if ($skontoTerms !== '' && $skontoAmt !== '') {
            $sk = $this->domHelper->addChild($dom, $pay, $ns, 'skonto');
            $this->domHelper->addText($dom, $sk, $ns, 'skonto_terms', mb_substr($skontoTerms, 0, 256));
            $this->domHelper->addText($dom, $sk, $ns, 'skonto_amount', mb_substr($skontoAmt, 0, 256));
        }
        if (!empty($invoice['payment_link_url'])) {
            $this->domHelper->addText($dom, $pay, $ns, 'payment_link', trim((string) $invoice['payment_link_url']));
        }
        if (!empty($invoice['ksef_payment_id'])) {
            $this->domHelper->addText($dom, $pay, $ns, 'ksef_payment_id', trim((string) $invoice['ksef_payment_id']));
        }
    }

    /**
     * @param array<string, mixed>     $invoice
     * @param array<int|string, mixed> $termsBag
     */
    private function appendContractAndOrderRefs(
        DOMDocument $dom,
        DOMElement $terms,
        string $ns,
        array $invoice,
        array $termsBag,
    ): void {
        if (!empty($invoice['contract_number_ref'])) {
            $cnt = $this->domHelper->addChild($dom, $terms, $ns, 'contract_ref');
            if (!empty($invoice['contract_date_ref'])) {
                $this->domHelper->addText($dom, $cnt, $ns, 'contract_date', (string) $invoice['contract_date_ref']);
            }
            $this->domHelper->addText($dom, $cnt, $ns, 'contract_number', (string) $invoice['contract_number_ref']);
        }
        if (!empty($invoice['order_number_ref'])) {
            $ord = $this->domHelper->addChild($dom, $terms, $ns, 'order_ref');
            if (!empty($invoice['order_date_ref'])) {
                $this->domHelper->addText($dom, $ord, $ns, 'order_date', (string) $invoice['order_date_ref']);
            }
            $this->domHelper->addText($dom, $ord, $ns, 'order_number', (string) $invoice['order_number_ref']);
        }
        foreach (is_array($termsBag['orders'] ?? null) ? $termsBag['orders'] : [] as $oRef) {
            if (!is_array($oRef) || empty($oRef['number'])) {
                continue;
            }
            $ord = $this->domHelper->addChild($dom, $terms, $ns, 'order_ref');
            if (!empty($oRef['date'])) {
                $this->domHelper->addText($dom, $ord, $ns, 'order_date', (string) $oRef['date']);
            }
            $this->domHelper->addText($dom, $ord, $ns, 'order_number', (string) $oRef['number']);
        }
    }
}
