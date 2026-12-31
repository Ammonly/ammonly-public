<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use PDO;

/**
 * Payload builder mapping Inquiries, Carts, Opportunities, Quotes, and generic `#1019` records
 * onto target CRM/Helpdesk entities using declarative `#1019 data_mapping` and `#87` / `#8` rules.
 */
final readonly class SalesConversionPayloadBuilder
{
    public function __construct(
        private ?DataMappingApplicationService $dataMappingService = null,
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?MetadataRepositoryInterface $metadataRepo = null,
    ) {
    }

    /**
     * @param array<string, mixed>      $inquiry
     * @param array<string, mixed>|null $preloadedSpec
     * @return array<string, mixed>
     */
    public function buildInquiryToOpportunityData(
        array $inquiry,
        int $sourceId,
        int $sourceModuleId = 0,
        int $targetModuleId = 0,
        ?array $preloadedSpec = null,
    ): array {
        $spec = $this->resolveSpec($preloadedSpec, 'inquiries', 'opportunities');
        $data = $this->applyDeclarativeMapping($inquiry, $spec, $sourceModuleId, $targetModuleId);
        $data['subject'] = $this->nonEmptyString($data['subject'] ?? ($inquiry['subject'] ?? null))
            ?? "Inquiry #{$sourceId}";
        $data['inquiry_id'] = $sourceId;

        if (!empty($inquiry['company_id']) && (int) $inquiry['company_id'] > 0) {
            $data['company_id'] = (int) $inquiry['company_id'];
        }
        if (empty($data['description'])) {
            $data['description'] = $this->buildInquiryDescription($inquiry);
        }

        return $data;
    }

    /**
     * @param array<string, mixed>             $cart
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<string, mixed>             $summary
     * @param array<string, mixed>|null        $preloadedSpec
     * @return array<string, mixed>
     */
    public function buildCartToOpportunityData(
        array $cart,
        int $sourceId,
        array $rawItems,
        array $summary,
        int $sourceModuleId = 0,
        int $targetModuleId = 0,
        ?array $preloadedSpec = null,
    ): array {
        $spec = $this->resolveSpec($preloadedSpec, 'carts', 'opportunities');
        $baseCurrency = SqlConversionMappingRepository::resolveBaseCurrency($this->pdo, $this->tablePrefix);
        $data = $this->applyDeclarativeMapping($cart, $spec, $sourceModuleId, $targetModuleId);
        $data['subject'] = $this->nonEmptyString($data['subject'] ?? ($cart['subject'] ?? null))
            ?? "Cart #{$sourceId}";
        $data['cart_id'] = $sourceId;
        $data['currency'] = (string) ($summary['currency'] ?? ($cart['currency'] ?? $baseCurrency));
        $data['value'] = $rawItems !== []
            ? (float) ($summary['total_gross'] ?? 0.0)
            : (float) ($cart['grand_total'] ?? 0.0);

        if (!empty($cart['company_id']) && (int) $cart['company_id'] > 0) {
            $data['company_id'] = (int) $cart['company_id'];
        }
        if (empty($data['description']) && !empty($cart['description'])) {
            $data['description'] = (string) $cart['description'];
        }

        return $data;
    }

    /**
     * @param array<string, mixed>             $cart
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<int, array<string, mixed>>                        $preparedItems
     * @param array<string, mixed>                                    $summary
     * @param array{source?: int, target?: int, spec?: array<string, mixed>} $moduleIds
     * @return array<string, mixed>
     */
    public function buildCartToDocumentData(
        array $cart,
        int $sourceId,
        string $targetModule,
        array $rawItems,
        array $preparedItems,
        array $summary,
        array $moduleIds = [],
    ): array {
        $preloadedSpec = is_array($moduleIds['spec'] ?? null) ? $moduleIds['spec'] : null;
        $spec = $this->resolveSpec($preloadedSpec, 'carts', $targetModule);
        $baseCurrency = SqlConversionMappingRepository::resolveBaseCurrency($this->pdo, $this->tablePrefix);
        $data = $this->applyDeclarativeMapping(
            $cart,
            $spec,
            (int) ($moduleIds['source'] ?? 0),
            (int) ($moduleIds['target'] ?? 0)
        );
        $data['subject'] = $this->nonEmptyString($data['subject'] ?? ($cart['subject'] ?? null))
            ?? "Cart #{$sourceId}";
        $data['cart_id'] = $sourceId;
        $data['currency'] = (string) ($summary['currency'] ?? ($cart['currency'] ?? $baseCurrency));
        $data['exchange_rate'] = (float) ($summary['exchange_rate'] ?? ($cart['exchange_rate'] ?? 1.0));
        $data['subtotal'] = $rawItems !== []
            ? (float) ($summary['total_net'] ?? 0.0)
            : (float) ($cart['subtotal'] ?? 0.0);
        $data['discount_total'] = $rawItems !== []
            ? (float) ($summary['total_discount'] ?? 0.0)
            : (float) ($cart['discount_total'] ?? 0.0);
        $data['tax_total'] = $rawItems !== []
            ? (float) ($summary['total_tax'] ?? 0.0)
            : (float) ($cart['tax_total'] ?? 0.0);
        $data['grand_total'] = $rawItems !== []
            ? (float) ($summary['total_gross'] ?? 0.0)
            : (float) ($cart['grand_total'] ?? 0.0);
        $data['category'] = $this->nonEmptyString($data['category'] ?? null) ?? $this->detectCategory($preparedItems);

        $this->assignPartyFields($data, $cart);

        return $data;
    }

    /**
     * @param array<string, mixed>      $quote
     * @param array<string, mixed>|null $preloadedSpec
     * @return array<string, mixed>
     */
    public function buildQuoteToOrderData(
        array $quote,
        int $sourceId,
        int $quoteModuleId = 0,
        int $orderModuleId = 0,
        ?array $preloadedSpec = null,
    ): array {
        $spec = $this->resolveSpec($preloadedSpec, 'quotes', 'orders');
        $data = $this->applyDeclarativeMapping($quote, $spec, $quoteModuleId, $orderModuleId);
        if (empty($data['subject'])) {
            $quoteSubject = $this->nonEmptyString($quote['subject'] ?? null) ?? "Quote #{$sourceId}";
            $data['subject'] = isset($quote['subject']) && trim((string) $quote['subject']) !== ''
                ? (string) $quote['subject']
                : "Order from {$quoteSubject}";
        }
        if (isset($quote['account_id']) && empty($data['account_id'])) {
            $data['account_id'] = $quote['account_id'];
        }
        $data['order_status'] = $this->nonEmptyString($data['order_status'] ?? null) ?? 'created';
        $data['order_source'] = $this->nonEmptyString($data['order_source'] ?? null) ?? 'quote_conversion';
        $data['quote_id'] = $sourceId;

        return $data;
    }

    /**
     * @param array<string, mixed>      $opportunity
     * @param array<string, mixed>|null $preloadedSpec
     * @return array<string, mixed>
     */
    public function buildOpportunityToQuoteData(
        array $opportunity,
        int $sourceId,
        int $sourceModuleId = 0,
        int $targetModuleId = 0,
        ?array $preloadedSpec = null,
    ): array {
        $spec = $this->resolveSpec($preloadedSpec, 'opportunities', 'quotes');
        $baseCurrency = SqlConversionMappingRepository::resolveBaseCurrency($this->pdo, $this->tablePrefix);
        $data = $this->applyDeclarativeMapping($opportunity, $spec, $sourceModuleId, $targetModuleId);
        $data['subject'] = $this->nonEmptyString($data['subject'] ?? ($opportunity['subject'] ?? null))
            ?? "Opportunity #{$sourceId}";
        $data['opportunity_id'] = $sourceId;
        $data['currency'] = $this->nonEmptyString($data['currency'] ?? ($opportunity['currency'] ?? null))
            ?? $baseCurrency;

        return $data;
    }

    /**
     * Builds target payload for any generic declarative `#1019` conversion rule.
     *
     * @param array<string, mixed> $sourceRecord
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function buildGenericTransitionData(
        array $sourceRecord,
        int $sourceId,
        array $spec,
        int $sourceModuleId = 0,
        int $targetModuleId = 0,
    ): array {
        $data = $this->applyDeclarativeMapping($sourceRecord, $spec, $sourceModuleId, $targetModuleId);
        $srcMod = strtolower(trim((string) ($spec['sourceModuleName'] ?? '')));
        if ($srcMod === 'tickets' && !isset($data['source_ticket_id'])) {
            $data['source_ticket_id'] = $sourceId;
        }
        $rules = is_array($spec['mappingRules'] ?? null) ? $spec['mappingRules'] : [];
        $polyTargetField = $rules['polymorphic_target_link_field'] ?? null;
        if (is_string($polyTargetField) && $polyTargetField !== '' && $srcMod !== '' && $sourceId > 0) {
            $data[$polyTargetField] = "{$srcMod}:{$sourceId}";
        }
        $todayField = $rules['default_today_date_field'] ?? null;
        if (is_string($todayField) && $todayField !== '' && empty($data[$todayField])) {
            $data[$todayField] = date('Y-m-d');
        }

        return $data;
    }

    /**
     * @param array<string, mixed>|null $preloadedSpec
     * @return array<string, mixed>|null
     */
    private function resolveSpec(?array $preloadedSpec, string $sourceMod, string $targetMod): ?array
    {
        if ($preloadedSpec !== null && array_key_exists('defaultTargetValues', $preloadedSpec)) {
            return $preloadedSpec;
        }

        return SqlConversionMappingRepository::findTransition($sourceMod, $targetMod, $this->pdo, $this->tablePrefix);
    }

    /**
     * @param array<string, mixed>      $sourceRecord
     * @param array<string, mixed>|null $spec
     * @return array<string, mixed>
     */
    private function applyDeclarativeMapping(
        array $sourceRecord,
        ?array $spec,
        int $sourceModuleId,
        int $targetModuleId
    ): array {
        $effectiveSrcId = $sourceModuleId > 0 ? $sourceModuleId : (int) ($spec['sourceModuleId'] ?? 0);
        $effectiveDstId = $targetModuleId > 0 ? $targetModuleId : (int) ($spec['targetModuleId'] ?? 0);
        $autoCopyEnabled = ($spec['mappingRules']['auto_copy_matching_fields'] ?? true) !== false;
        $autoCopied = $autoCopyEnabled
            ? ConversionFieldAutoCopyHelper::copyMatchingFields(
                $sourceRecord,
                ConversionFieldAutoCopyHelper::resolveTargetFieldKeys($this->metadataRepo, $effectiveDstId)
            )
            : [];
        $defaults = is_array($spec['defaultTargetValues'] ?? null) ? $spec['defaultTargetValues'] : [];
        $data = array_merge($autoCopied, $defaults);
        $rules = is_array($spec['mappingRules']['fields'] ?? null) ? $spec['mappingRules']['fields'] : [];
        $this->applyFieldRules($data, $rules, $sourceRecord);

        $loadedFromDb = !empty($spec['loadedFromDb']);
        if (!$loadedFromDb && $this->dataMappingService !== null && $effectiveSrcId > 0 && $effectiveDstId > 0) {
            $overrideMapped = $this->dataMappingService->mapRecordData($effectiveSrcId, $effectiveDstId, $sourceRecord);
            if ($overrideMapped !== []) {
                $data = array_merge($data, $overrideMapped);
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, mixed>    $rules
     * @param array<string, mixed> $sourceRecord
     */
    private function applyFieldRules(array &$data, array $rules, array $sourceRecord): void
    {
        foreach ($rules as $rule) {
            if (!is_array($rule) || empty($rule['target_field'])) {
                continue;
            }
            $srcKey = (string) ($rule['source_field'] ?? '');
            $dstKey = (string) $rule['target_field'];
            $type = (string) ($rule['type'] ?? 'copy');
            if ($type === 'copy' && $srcKey !== '' && isset($sourceRecord[$srcKey])) {
                $data[$dstKey] = $sourceRecord[$srcKey];
            } elseif ($type === 'static' && isset($rule['static_value'])) {
                $data[$dstKey] = $rule['static_value'];
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $cart
     */
    private function assignPartyFields(array &$data, array $cart): void
    {
        if (!empty($cart['company_id']) && (int) $cart['company_id'] > 0) {
            $data['company_id'] = (int) $cart['company_id'];
        }
        if (!empty($cart['contact_id']) && (int) $cart['contact_id'] > 0 && empty($data['account_id'])) {
            $data['account_id'] = (int) $cart['contact_id'];
        }
        if (!empty($cart['opportunity_id']) && (int) $cart['opportunity_id'] > 0) {
            $data['opportunity_id'] = (int) $cart['opportunity_id'];
        }
        if (empty($data['description']) && !empty($cart['description'])) {
            $data['description'] = (string) $cart['description'];
        }
    }

    /** @param array<int, array<string, mixed>> $items */
    private function detectCategory(array $items): string
    {
        $hasProducts = false;
        $hasServices = false;
        foreach ($items as $item) {
            $type = strtolower((string) ($item['item_type'] ?? 'product'));
            if (in_array($type, ['service', 'services'], true)) {
                $hasServices = true;
            } else {
                $hasProducts = true;
            }
        }

        if ($hasProducts && $hasServices) {
            return 'mixed';
        }

        return $hasServices ? 'services' : 'products';
    }

    /** @param array<string, mixed> $inquiry */
    private function buildInquiryDescription(array $inquiry): string
    {
        $parts = [];
        if (!empty($inquiry['question_body'])) {
            $parts[] = trim((string) $inquiry['question_body']);
        }
        if (!empty($inquiry['public_answer'])) {
            $parts[] = trim((string) $inquiry['public_answer']);
        }

        return implode("\n\n", $parts);
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
