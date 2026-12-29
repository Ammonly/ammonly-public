<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Model\DeclarativeTierMappingRule;
use Closure;
use DOMDocument;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Serializes, parses, and executes declarative cross-tier field mapping specifications
 * (`tier.module.field > tier.module.field` / `<->`) in JSON, XML, and compact line DSL formats.
 *
 * @package App\Core\Sync\Domain\Service
 */
final class DeclarativeTierMappingSerializer
{
    private const string SCHEMA_URI = 'urn:ammonly:schemas:tier-mapping:v1';
    private const string SCHEMA_VERSION = '1.0';

    private ?float $cachedDefaultTaxRate = null;
    private bool $defaultTaxRateResolved = false;

    /**
     * @param float|(Closure(): ?float)|null $defaultTaxRate Default VAT rate or lazy resolver callback.
     */
    public function __construct(
        private readonly float|Closure|null $defaultTaxRate = null
    ) {
    }

    /**
     * @param array<int, string|array<string, mixed>|DeclarativeTierMappingRule> $rawRules
     * @return list<DeclarativeTierMappingRule>
     */
    public function normalizeRules(
        array $rawRules,
        string $defaultSourceTier = 'workspace',
        string $defaultTargetTier = 'cms',
        string $defaultModule = 'records'
    ): array {
        $normalized = [];
        foreach ($rawRules as $item) {
            if ($item instanceof DeclarativeTierMappingRule) {
                $normalized[] = $item;
            } elseif (is_string($item) && trim($item) !== '') {
                $normalized[] = DeclarativeTierMappingRule::fromExpression(
                    $item, '', [], $defaultSourceTier, $defaultTargetTier, $defaultModule
                );
            } elseif (is_array($item)) {
                $rule = $this->fromArrayItem($item, $defaultSourceTier, $defaultTargetTier, $defaultModule);
                if ($rule !== null) {
                    $normalized[] = $rule;
                }
            }
        }

        return $normalized;
    }

    /** @param array<int, string|array<string, mixed>|DeclarativeTierMappingRule> $rules */
    public function toJson(
        array $rules,
        string $sourceTier = 'workspace',
        string $targetTier = 'cms',
        string $module = 'records'
    ): string {
        $typedRules = $this->normalizeRules($rules, $sourceTier, $targetTier, $module);
        $expressions = [];
        $detailed = [];
        foreach ($typedRules as $rule) {
            $expressions[] = $rule->toExpression();
            $detailed[] = $rule->toArray();
        }

        return (string) json_encode([
            '$schema'       => self::SCHEMA_URI,
            'version'       => self::SCHEMA_VERSION,
            'source_tier'   => $sourceTier,
            'target_tier'   => $targetTier,
            'rules'         => $expressions,
            'detailed_spec' => $detailed,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<int, string|array<string, mixed>|DeclarativeTierMappingRule> $rules */
    public function toXml(
        array $rules,
        string $sourceTier = 'workspace',
        string $targetTier = 'cms',
        string $module = 'records'
    ): string {
        $typedRules = $this->normalizeRules($rules, $sourceTier, $targetTier, $module);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElement('tierMapping');
        $root->setAttribute('version', self::SCHEMA_VERSION);
        $root->setAttribute('sourceTier', $sourceTier);
        $root->setAttribute('targetTier', $targetTier);
        $dom->appendChild($root);

        $rulesEl = $dom->createElement('rules');
        foreach ($typedRules as $rule) {
            $ruleEl = $dom->createElement('rule');
            $ruleEl->setAttribute('source', "{$rule->sourceTier}.{$rule->sourceModule}.{$rule->sourceField}");
            $ruleEl->setAttribute('target', "{$rule->targetTier}.{$rule->targetModule}.{$rule->targetField}");
            $ruleEl->setAttribute('operator', $rule->operator);
            $ruleEl->setAttribute('transform', $rule->transform);
            if ($rule->description !== '') {
                $ruleEl->setAttribute('description', $rule->description);
            }
            $ruleEl->appendChild($dom->createTextNode($rule->toExpression()));
            $rulesEl->appendChild($ruleEl);
        }
        $root->appendChild($rulesEl);

        return (string) $dom->saveXML();
    }

    /** @return list<DeclarativeTierMappingRule> */
    public function parseFromString(
        string $content,
        string $format = 'auto',
        string $defaultSourceTier = 'workspace',
        string $defaultTargetTier = 'cms',
        string $defaultModule = 'records'
    ): array {
        $trimmed = trim($content);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Declarative tier mapping payload cannot be empty.');
        }

        $detected = $this->detectSpecificationFormat($trimmed, $format);
        if ($detected === 'xml') {
            return $this->parseXml($trimmed, $defaultSourceTier, $defaultTargetTier, $defaultModule);
        }
        if ($detected === 'json') {
            return $this->parseJson($trimmed, $defaultSourceTier, $defaultTargetTier, $defaultModule);
        }

        $cleanLines = [];
        foreach (preg_split('/\r\n|\r|\n/', $trimmed) ?: [] as $line) {
            $lineTrimmed = trim($line);
            if ($lineTrimmed !== '' && preg_match('/^(?:#|\/{2})/', $lineTrimmed) !== 1) {
                $cleanLines[] = $lineTrimmed;
            }
        }

        return $this->normalizeRules($cleanLines, $defaultSourceTier, $defaultTargetTier, $defaultModule);
    }

    private function detectSpecificationFormat(string $trimmed, string $format): string
    {
        $detected = strtolower($format);
        if ($detected !== 'auto') {
            return $detected;
        }
        if (str_starts_with($trimmed, '<')) {
            return 'xml';
        }

        return in_array($trimmed[0], ["\x7B", '['], true) ? 'json' : 'dsl';
    }

    /**
     * @param array<string, mixed>             $sourceRecord
     * @param list<DeclarativeTierMappingRule> $rules
     * @param float|(Closure(): ?float)|null   $defaultTaxRate
     * @return array{target_payload: array<string, mixed>, mapped_fields_diff: list<array<string, mixed>>}
     */
    public function applyRules(
        array $sourceRecord,
        array $rules,
        ?string $filterModule = null,
        float|Closure|null $defaultTaxRate = null
    ): array {
        $targetPayload = [];
        $mappedDiff = [];
        $rateSource = $defaultTaxRate ?? $this->defaultTaxRate;

        foreach ($rules as $rule) {
            if ($filterModule !== null && $rule->sourceModule !== strtolower($filterModule)) {
                continue;
            }
            $sourceVal = $sourceRecord[$rule->sourceField] ?? null;
            $targetVal = $this->transformValue(
                $sourceVal, $rule->transform, $rule->valueMap, $sourceRecord, $rateSource
            );
            $targetPayload[$rule->targetField] = $targetVal;
            $mappedDiff[] = [
                'expression'   => $rule->toExpression(),
                'source_field' => $rule->sourceField,
                'target_field' => $rule->targetField,
                'transform'    => $rule->transform,
                'source_value' => is_scalar($sourceVal) ? (string) $sourceVal : json_encode($sourceVal),
                'target_value' => is_scalar($targetVal) ? (string) $targetVal : json_encode($targetVal),
            ];
        }

        return ['target_payload' => $targetPayload, 'mapped_fields_diff' => $mappedDiff];
    }

    /** @param array<string, mixed> $item */
    private function fromArrayItem(
        array $item,
        string $defaultSourceTier,
        string $defaultTargetTier,
        string $defaultModule
    ): ?DeclarativeTierMappingRule {
        $description = (string) ($item['description'] ?? '');
        $valueMap = is_array($item['value_map'] ?? null) ? $item['value_map'] : [];

        if (!empty($item['expression']) && is_string($item['expression'])) {
            return DeclarativeTierMappingRule::fromExpression(
                $item['expression'], $description, $valueMap, $defaultSourceTier, $defaultTargetTier, $defaultModule
            );
        }

        $sourceField = trim((string) ($item['source_field'] ?? $item['source'] ?? ''));
        $targetField = trim((string) ($item['target_field'] ?? $item['target'] ?? ''));
        if ($sourceField === '' || $targetField === '') {
            return null;
        }

        $sTier = strtolower(trim((string) ($item['source_tier'] ?? $defaultSourceTier))) ?: $defaultSourceTier;
        $tTier = strtolower(trim((string) ($item['target_tier'] ?? $defaultTargetTier))) ?: $defaultTargetTier;
        $sMod = strtolower(trim((string) ($item['source_module'] ?? $defaultModule))) ?: $defaultModule;
        $tMod = strtolower(trim((string) ($item['target_module'] ?? $sMod))) ?: $defaultModule;
        $op = (string) ($item['operator'] ?? (($item['direction'] ?? 'bidirectional') === 'one_way' ? '>' : '<->'));
        $transform = ltrim(trim((string) ($item['transform'] ?? 'direct')), '@') ?: 'direct';

        return new DeclarativeTierMappingRule(
            $sTier, $sMod, $sourceField, in_array($op, ['>', '<->', '<'], true) ? $op : '>',
            $tTier, $tMod, $targetField, $transform, $description, $valueMap
        );
    }

    /** @return list<DeclarativeTierMappingRule> */
    private function parseJson(
        string $json, string $defaultSourceTier, string $defaultTargetTier, string $defaultModule
    ): array {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid JSON declarative tier mapping payload.');
        }

        $sTier = (string) ($decoded['source_tier'] ?? $defaultSourceTier);
        $tTier = (string) ($decoded['target_tier'] ?? $defaultTargetTier);
        $rulesRaw = $decoded['rules'] ?? $decoded['detailed_spec'] ?? $decoded;

        return $this->normalizeRules(is_array($rulesRaw) ? $rulesRaw : [], $sTier, $tTier, $defaultModule);
    }

    /** @return list<DeclarativeTierMappingRule> */
    private function parseXml(
        string $xmlString, string $defaultSourceTier, string $defaultTargetTier, string $defaultModule
    ): array {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($xml === false) {
            throw new InvalidArgumentException('Invalid XML declarative tier mapping payload.');
        }

        $rawRules = [];
        if (isset($xml->rules->rule)) {
            foreach ($xml->rules->rule as $ruleNode) {
                $text = trim((string) $ruleNode);
                if ($text !== '') {
                    $rawRules[] = ['expression' => $text, 'description' => (string) ($ruleNode['description'] ?? '')];
                }
            }
        }

        return $this->normalizeRules(
            $rawRules,
            (string) ($xml['sourceTier'] ?? $defaultSourceTier),
            (string) ($xml['targetTier'] ?? $defaultTargetTier),
            $defaultModule
        );
    }

    /**
     * @param array<string, string>          $valueMap
     * @param array<string, mixed>           $sourceRecord
     * @param float|(Closure(): ?float)|null $rateSource
     */
    private function transformValue(
        mixed $value,
        string $transform,
        array $valueMap,
        array $sourceRecord = [],
        float|Closure|null $rateSource = null
    ): mixed {
        if ($valueMap !== [] && is_scalar($value) && isset($valueMap[(string) $value])) {
            return $valueMap[(string) $value];
        }
        $isDynVat = in_array($transform, ['gross_from_tax_rate', 'net_from_tax_rate'], true);
        if ($isDynVat || preg_match('/^net_from_gross_(\d+(?:\.\d+)?)$/', $transform, $m) === 1) {
            $effTransform = $isDynVat ? $transform : 'net_from_tax_rate';
            $effRate = $isDynVat ? $rateSource : ($rateSource ?? (float) $m[1]);

            return $this->applyDynamicVatTransform($value, $effTransform, $sourceRecord, $effRate);
        }

        return match ($transform) {
            'gross_23'  => $this->applyDynamicVatTransform($value, 'gross_from_tax_rate', $sourceRecord, $rateSource),
            'net_23'    => $this->applyDynamicVatTransform($value, 'net_from_tax_rate', $sourceRecord, $rateSource),
            'int_cast'  => (int) $value,
            'bool_flag' => !empty($value) ? 1 : 0,
            'uppercase' => is_string($value) ? strtoupper($value) : $value,
            'lowercase' => is_string($value) ? strtolower($value) : $value,
            default     => $value,
        };
    }

    /**
     * @param array<string, mixed>           $sourceRecord
     * @param float|(Closure(): ?float)|null $rateSource
     */
    private function applyDynamicVatTransform(
        mixed $value,
        string $transform,
        array $sourceRecord,
        float|Closure|null $rateSource
    ): mixed {
        if (!is_numeric($value)) {
            return $value;
        }
        $factor = 1.0 + ($this->resolveEffectiveTaxRate($sourceRecord, $rateSource) / 100.0);

        return $transform === 'gross_from_tax_rate'
            ? round(((float) $value) * $factor, 2) : round(((float) $value) / $factor, 2);
    }

    /**
     * @param array<string, mixed>           $sourceRecord
     * @param float|(Closure(): ?float)|null $rateSource
     */
    private function resolveEffectiveTaxRate(array $sourceRecord, float|Closure|null $rateSource): float
    {
        $recordRate = $sourceRecord['tax_rate'] ?? $sourceRecord['tax_percent'] ?? $sourceRecord['vat_rate'] ?? null;
        if (is_numeric($recordRate)) {
            return max(0.0, (float) $recordRate);
        }
        $fallback = $rateSource instanceof Closure ? $this->resolveClosureTaxRate($rateSource) : $rateSource;

        return is_float($fallback) ? max(0.0, $fallback) : 0.0;
    }

    /** @param Closure(): ?float $resolver */
    private function resolveClosureTaxRate(Closure $resolver): ?float
    {
        if ($resolver === $this->defaultTaxRate && $this->defaultTaxRateResolved) {
            return $this->cachedDefaultTaxRate;
        }
        $resolved = $resolver();
        if ($resolver === $this->defaultTaxRate) {
            $this->defaultTaxRateResolved = true;
            $this->cachedDefaultTaxRate = $resolved;
        }

        return $resolved;
    }
}
